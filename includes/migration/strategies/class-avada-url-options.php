<?php

namespace Livid\Migration\Strategies;

/** Compatibility entry point for Avada's shared playback URL normalization. */
final class Avada_Url_Options {

    public static function transfer( string $source, string $target ): string {
        return Playback_Url_Options::transfer( $source, $target );
    }
}
