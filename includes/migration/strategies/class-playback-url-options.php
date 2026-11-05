<?php

namespace Livid\Migration\Strategies;

/** Carry supported playback settings without copying Vimeo's origin or ID. */
final class Playback_Url_Options {

    public static function transfer( string $source, string $target ): string {
        $parts = wp_parse_url( html_entity_decode( trim( $source ), ENT_QUOTES, 'UTF-8' ) );
        if ( ! is_array( $parts ) ) {
            return $target;
        }
        $query = [];
        parse_str( (string) ( $parts['query'] ?? '' ), $query );
        $keep = [];
        foreach ( [ 'autoplay', 'muted', 'loop', 'playsinline', 'dnt', 'transparent' ] as $name ) {
            if ( ! isset( $query[ $name ] ) || ! is_string( $query[ $name ] ) ) {
                continue;
            }
            $value = strtolower( trim( $query[ $name ] ) );
            if ( in_array( $value, [ '1', 'true', 'yes', 'on' ], true ) ) {
                $keep[ $name ] = '1';
            } elseif ( in_array( $value, [ '0', 'false', 'no', 'off' ], true ) ) {
                $keep[ $name ] = '0';
            }
        }
        if ( $keep ) {
            $target .= ( strpos( $target, '?' ) === false ? '?' : '&' ) . http_build_query( $keep );
        }

        $start = self::seconds( $query['start'] ?? null );
        if ( $start === null ) {
            $fragment = [];
            parse_str( (string) ( $parts['fragment'] ?? '' ), $fragment );
            $start = self::seconds( $fragment['t'] ?? null );
        }
        return $start === null ? $target : $target . '#t=' . rawurlencode( $start );
    }

    private static function seconds( $value ): ?string {
        if ( ! is_string( $value ) ) {
            return null;
        }
        $value = trim( $value );
        if ( preg_match( '/^\d+(?:\.\d+)?$/D', $value ) ) {
            $seconds = (float) $value;
        } elseif ( preg_match( '/^(?:(\d+)m)?(?:(\d+(?:\.\d+)?)s)?$/D', $value, $parts ) && $value !== '' ) {
            // Vimeo documents fragments such as #t=1m2s; Livid uses seconds.
            $seconds = (float) ( $parts[1] ?? 0 ) * 60 + (float) ( $parts[2] ?? 0 );
        } else {
            return null;
        }
        return is_finite( $seconds ) && $seconds > 0 ? (string) $seconds : null;
    }
}
