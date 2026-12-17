<?php

namespace Jovian\Media\VLC\Providers;

use Surface\Media\MediaPlayerManager;
use Jovian\Media\VLC\Media\VLCPlayer;
use Voyager\NutsAndBolts\ServiceProvider;

class VLCServiceProvider extends ServiceProvider
{
    /**
     * Adds this library's player to topside's manager, for config.media.player to name.
     */
    public function register(): void
    {
        $this->callAfterResolving(
            MediaPlayerManager::class,
            fn(MediaPlayerManager $players) => $players->extend('vlc', fn() => new VLCPlayer()),
        );
    }
}
