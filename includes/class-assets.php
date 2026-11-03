<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

/** Keep replaced assets fresh even when development builds share a version. */
final class Assets {

    private static $versions = [];

    public static function version( string $relative_path ): string {
        $relative_path = ltrim( $relative_path, '/' );
        if ( ! isset( self::$versions[ $relative_path ] ) ) {
            $path = dirname( __DIR__ ) . '/' . $relative_path;
            $hash = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;
            self::$versions[ $relative_path ] = LIVID_VERSION . ( $hash ? '-' . substr( $hash, 0, 12 ) : '' );
        }
        return self::$versions[ $relative_path ];
    }

    /** Avada supplies its own ver parameter, so keep our cache key separate. */
    public static function url( string $relative_path ): string {
        return add_query_arg( [ 'livid_asset' => self::version( $relative_path ) ], LIVID_PLUGIN_URL . ltrim( $relative_path, '/' ) );
    }
}
