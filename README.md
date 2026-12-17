# jovian/topside-vlc

VLC for Venusian Topside: a media player. It plays a file or an address, sound included, and hands a video's pictures over for any painter to draw.

## Requirements

- PHP 8.4.27+ or 8.5.12+, on Linux or macOS
- ext-vlc 0.11, and ext-posi with `MAP_ANON` for the picture buffers
- libVLC 3. On Debian and Ubuntu: `libvlc-dev` and `vlc-plugin-base`. On macOS: VLC.app in `/Applications`.

## Install

```bash
composer require jovian/topside-vlc
```

Name the driver in `config/media.php`, or in the environment:

```
MEDIA_PLAYER=vlc
```

On macOS the package points `VLC_PLUGIN_PATH` at VLC.app's plugins, unless it is already set.

## Use

```php
$this->player = Media::player();
$this->player->open(storage_path('media/launch.mp4'));
$this->player->play();

// where the application paints
$this->picture = $this->player->frame() ?? $this->picture;

if ($this->picture) {
    $buffer->drawImage($this->picture, $from, $onto);
}
```

- It plays whatever the installed VLC plugins play, from a file path or an address with a scheme.
- VLC does not tell a picture's time, so `time()` is estimated from its clock. It is usually within a frame or two, and can be up to 0.3 s ahead just after a sound device has been started.
- Four picture buffers are shared by VLC and whoever holds pictures. While all of them are held, new pictures are dropped.
- Moving a paused source opens it again at the new place, since VLC shows no new picture otherwise. From a slow address that takes as long as opening it did.
- Closing a source in its last second can hold PHP up for what is left of that second: VLC waits for the sound it has already decoded. Moving a paused one there waits on the loop instead, so its picture comes that much later.

## License

MIT. See [LICENSE](LICENSE).
