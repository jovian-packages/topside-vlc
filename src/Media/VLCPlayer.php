<?php

namespace Jovian\Media\VLC\Media;

use libvlc_media_t;
use libvlc_instance_t;
use libvlc_media_player_t;
use Surface\Contracts\Media\PlaysMedia;
use Surface\Contracts\Media\VideoFrame;
use Surface\Contracts\Media\MediaStatus;

/**
 * Plays a source with libVLC, which plays the sound itself. Its pictures are written as BGRA, which is
 * ARGB8888 in memory, into buffers lent to it.
 *
 * VLC works on threads of its own. It asks for a buffer and tells that a picture was shown through
 * callbacks, which run on this thread between two steps of PHP.
 *
 * A source is opened paused. VLC shows no new picture for a move made while it is paused, so such a
 * move opens the source again at the new place.
 */
class VLCPlayer implements PlaysMedia
{
    /** One for every player of this thread, as it loads all of VLC's plugins. */
    private static ?libvlc_instance_t $vlc = null;

    private ?libvlc_media_t $media = null;

    private ?libvlc_media_player_t $player = null;

    private ?VLCPictures $pictures = null;

    private MediaStatus $status = MediaStatus::EMPTY;

    private ?string $error = null;

    private float $volume = 1.0;

    private bool $muted = false;

    private bool $loop = false;

    private ?float $duration = null;

    /** The place the clock was last set to, in seconds. */
    private float $place = 0.0;

    /** When the clock was set there; null while it stands still. */
    private ?float $since = null;

    /** The time VLC told last, in milliseconds. It tells a new one about three times a second. */
    private int $told = 0;

    /** Whether the next picture shown is wanted though nothing plays: the first one at a new place. */
    private bool $awaited = false;

    /** Whether it was moved while paused, and the source is still to be opened there. */
    private bool $moved = false;

    /** When the source was last opened, and the place it was opened at. */
    private ?float $begun = null;

    private float $opened = 0.0;

    /** Until when stopping VLC would hold PHP up. */
    private float $sounding = 0.0;

    public function open(string $source): bool
    {
        $this->error = null;
        $address = preg_match('#^[a-z][a-z0-9+.-]*://#i', $source) === 1;

        if (!$address && !is_file($source)) {
            $this->error = "There is no file [{$source}].";
        } elseif (!$this->load()) {
            $this->error = 'libVLC could not start. Its plugins may be missing.';
        } else {
            $this->media = $address
                ? libvlc_media_new_location(self::$vlc, $source)
                : libvlc_media_new_path(self::$vlc, realpath($source));
            libvlc_media_add_option($this->media, ':start-paused');

            $this->player = libvlc_media_player_new_from_media($this->media);
            libvlc_video_set_callbacks(
                $this->player,
                fn(): array => $this->pictures?->lend() ?? [],
                null,
                fn(int $picture) => $this->shown($picture),
            );
            $this->setVolume($this->volume);
            $this->setMuted($this->muted);
            libvlc_media_player_play($this->player);
            $this->status = MediaStatus::OPENING;
        }

        return !is_null($this->player);
    }

    public function close(): void
    {
        if ($this->player) {
            libvlc_media_player_stop($this->player);
            libvlc_media_player_release($this->player);
            libvlc_media_release($this->media);
        }

        $this->player = null;
        $this->media = null;
        $this->pictures = null;
        $this->duration = null;
        $this->place = 0.0;
        $this->since = null;
        $this->told = 0;
        $this->awaited = false;
        $this->moved = false;
        $this->begun = null;
        $this->opened = 0.0;
        $this->sounding = 0.0;
        $this->error = null;
        $this->status = MediaStatus::EMPTY;
    }

    public function play(): void
    {
        if ($this->moved || (libvlc_media_player_get_state($this->player) === libvlc_Ended)) {
            $this->begin();
        }

        libvlc_media_player_set_pause($this->player, 0);
        $this->awaited = false;
        $this->status = MediaStatus::PLAYING;
    }

    public function pause(): void
    {
        $this->place = $this->position();
        $this->since = null;
        libvlc_media_player_set_pause($this->player, 1);
        $this->sound();
        $this->status = MediaStatus::PAUSED;
    }

    public function seek(float $seconds): void
    {
        $this->place = $seconds;
        $this->since = null;
        $this->pictures?->forget();

        if ($this->status === MediaStatus::PLAYING) {
            $this->told = $this->milliseconds();
            libvlc_media_player_set_time($this->player, $this->told);
        } else {
            $this->moved = true;

            if ($this->status === MediaStatus::ENDED) {
                $this->status = MediaStatus::PAUSED;
            }
        }
    }

    public function setVolume(float $volume): void
    {
        $this->volume = $volume;

        if ($this->player) {
            libvlc_audio_set_volume($this->player, (int) round($volume * 100));
        }
    }

    public function setMuted(bool $muted): void
    {
        $this->muted = $muted;

        if ($this->player) {
            libvlc_audio_set_mute($this->player, (int) $muted);
        }
    }

    public function setLoop(bool $loop): void
    {
        $this->loop = $loop;
    }

    public function turn(): void
    {
        $state = libvlc_media_player_get_state($this->player);
        $failed = $state === libvlc_Error;

        if ($this->status === MediaStatus::OPENING) {
            // A source VLC cannot read ends without ever having been opened.
            $failed = $failed || ($state === libvlc_Ended);

            if (($state === libvlc_Paused) || ($state === libvlc_Playing)) {
                $this->begun ??= microtime(true);

                // VLC opens any file, and one that is no media has no track. A stream's can come a little later.
                if ($this->hasTracks()) {
                    $this->status = MediaStatus::READY;
                } else {
                    $failed = microtime(true) - $this->begun > 2.0;
                }
            }
        }

        if ($failed && ($this->status !== MediaStatus::FAILED)) {
            $this->error = 'VLC cannot play this source.';
            $this->status = MediaStatus::FAILED;
        }

        match ($this->status) {
            MediaStatus::READY, MediaStatus::PAUSED => $this->settle(),
            MediaStatus::PLAYING => $this->follow($state),
            default => null,
        };
    }

    public function status(): MediaStatus
    {
        return $this->status;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function position(): float
    {
        $results = $this->place;

        if (!is_null($this->since)) {
            $told = libvlc_media_player_get_time($this->player);

            if (($told >= 0) && ($told !== $this->told)) {
                $this->told = $told;
                $this->place = $told / 1000;
                $this->since = microtime(true);
            }

            $results = $this->place + microtime(true) - $this->since;
        }

        return min($results, $this->duration() ?? $results);
    }

    public function duration(): ?float
    {
        if (is_null($this->duration) && $this->player) {
            $length = libvlc_media_player_get_length($this->player);
            $this->duration = $length > 0 ? $length / 1000 : null;
        }

        return $this->duration;
    }

    public function size(): ?array
    {
        return $this->pictures ? [$this->pictures->width, $this->pictures->height] : null;
    }

    public function frame(): ?VideoFrame
    {
        return $this->pictures?->take();
    }

    /**
     * Starts libVLC, once for every player.
     */
    private function load(): bool
    {
        if (is_null(self::$vlc)) {
            $plugins = '/Applications/VLC.app/Contents/MacOS/plugins';

            // VLC.app's library finds its plugins only through the environment.
            if ((getenv('VLC_PLUGIN_PATH') === false) && is_dir($plugins)) {
                putenv("VLC_PLUGIN_PATH={$plugins}");
            }

            $arguments = ['--quiet', '--no-video-title-show', '--no-osd'];
            self::$vlc = libvlc_new(count($arguments), $arguments);
        }

        return !is_null(self::$vlc);
    }

    /**
     * Opens the source again, paused at the place it was moved to.
     */
    private function begin(): void
    {
        $this->moved = false;
        $this->awaited = false;
        libvlc_media_player_stop($this->player);

        // What VLC showed before it stopped can still be told after this, and is of the old place.
        $this->pictures?->reset();
        $this->awaited = true;
        $this->begun = microtime(true);
        $this->opened = $this->place;
        libvlc_media_player_play($this->player);
        $this->told = $this->milliseconds();
        libvlc_media_player_set_time($this->player, $this->told);
        $this->sound();
    }

    /**
     * Notes how long stopping would take. Within about a second of the end VLC has decoded all the sound,
     * and stops only once the time it would have taken to hear it has passed, even when it is paused.
     */
    private function sound(): void
    {
        $left = ($this->duration() ?? INF) - $this->place;
        $this->sounding = $left < 1.5 ? microtime(true) + $left : 0.0;
    }

    /**
     * Work left for a source that is not playing. A new move waits for the last one's picture, so a place
     * that is dragged about opens the source no more often than it can be shown.
     */
    private function settle(): void
    {
        $this->measure();

        $now = microtime(true);

        if ($this->moved && ($now > $this->sounding) && (!$this->awaited || ($now - $this->begun > 0.5))) {
            $this->begin();
        }
    }

    private function follow(int $state): void
    {
        $this->measure();

        // Without pictures to start the clock, it starts when VLC says it plays.
        if (is_null($this->since) && is_null($this->pictures) && ($state === libvlc_Playing)) {
            $this->since = microtime(true);
        }

        if ($state === libvlc_Ended) {
            $this->since = null;

            if ($this->loop) {
                $this->place = 0.0;
                $this->begin();
                libvlc_media_player_set_pause($this->player, 0);
            } else {
                $this->place = $this->duration() ?? $this->place;
                $this->status = MediaStatus::ENDED;
            }
        }
    }

    /**
     * Makes the buffers once the picture's size is known, and has VLC show the first picture. VLC could
     * ask for the size through a callback instead, but stopping it then would wait for PHP, which waits
     * for it to stop.
     */
    private function measure(): void
    {
        if (is_null($this->pictures) && (libvlc_video_get_size($this->player, 0, $width, $height) === 0) && $width && $height) {
            // VLC asks for planes and rows aligned to 32 bytes.
            $pitch = ($width * 4 + 31) & ~31;
            $this->pictures = new VLCPictures($width, $height, $pitch, 4);
            libvlc_video_set_format($this->player, 'BGRA', $width, $height, $pitch);

            if (($this->status !== MediaStatus::PLAYING) && !$this->moved) {
                $this->awaited = true;
                $this->begun = microtime(true);
                libvlc_media_player_set_time($this->player, 0);
            }
        }
    }

    /**
     * VLC shows the same picture again and again while it is paused, and only the first is wanted.
     */
    private function shown(int $picture): void
    {
        $playing = $this->status === MediaStatus::PLAYING;
        $wanted = $playing || $this->awaited || ($this->status === MediaStatus::ENDED);

        // One that comes while a paused source is moved again is still of the place it was opened at.
        $time = $this->awaited ? $this->opened : $this->position();

        if ($wanted && $this->pictures?->shown($picture, $time)) {
            $this->awaited = false;

            if ($playing) {
                $this->since ??= microtime(true);
            }
        }
    }

    private function hasTracks(): bool
    {
        $results = libvlc_media_tracks_get($this->media, $tracks);

        if ($results > 0) {
            libvlc_media_tracks_release($tracks, $results);
        }

        return $results > 0;
    }

    private function milliseconds(): int
    {
        return (int) round($this->place * 1000);
    }
}
