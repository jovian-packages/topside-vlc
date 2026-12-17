<?php

namespace Jovian\Media\VLC\Media;

use Surface\Muxing\PixelBuffer;
use Surface\Contracts\Media\VideoFrame;

/**
 * The picture buffers VLC writes into, all of one size. One is being written, one is the newest picture,
 * and the others are held by whoever took them or are free.
 */
final class VLCPictures
{
    /** @var list<PixelBuffer> */
    private array $free = [];

    private ?PixelBuffer $writing = null;

    private ?PixelBuffer $newest = null;

    private float $time = 0.0;

    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly int $pitch,
        int $buffers,
    ) {
        for ($made = 0; $made < $buffers; $made++) {
            if ($buffer = PixelBuffer::make($pitch, $height)) {
                $this->free[] = $buffer;
            }
        }
    }

    /**
     * Where VLC writes its next picture. With none free it answers no plane, and VLC drops that picture.
     *
     * @return list<int>
     */
    public function lend(): array
    {
        // One that is still being written was never shown, so it is written again.
        $this->writing ??= array_pop($this->free);

        return $this->writing ? [$this->writing->memory()->address] : [];
    }

    /**
     * Keeps the picture VLC has just shown as the newest one.
     *
     * @return bool false when it is not the one being written, so it was lent before a reset
     */
    public function shown(int $address, float $time): bool
    {
        $results = $this->writing?->memory()->address === $address;

        if ($results) {
            if ($this->newest) {
                $this->free[] = $this->newest;
            }

            $this->newest = $this->writing;
            $this->writing = null;
            $this->time = $time;
        }

        return $results;
    }

    /**
     * Drops a newest picture nobody took.
     */
    public function forget(): void
    {
        if ($this->newest) {
            $this->free[] = $this->newest;
            $this->newest = null;
        }
    }

    /**
     * Forgets the picture being written too. Only for a VLC that has been stopped, and writes no more.
     */
    public function reset(): void
    {
        $this->forget();

        if ($this->writing) {
            $this->free[] = $this->writing;
            $this->writing = null;
        }
    }

    public function take(): ?VideoFrame
    {
        $results = null;

        if ($taken = $this->newest) {
            $this->newest = null;
            $results = new VideoFrame(
                $this->width,
                $this->height,
                $taken->memory(),
                $this->time,
                function () use ($taken): void {
                    $this->free[] = $taken;
                },
            );
        }

        return $results;
    }
}
