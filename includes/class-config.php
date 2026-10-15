<?php

namespace Livid;

final class Config {

    private const ENVIRONMENTS = [
        'production'  => [ 'web' => 'https://livid.com',         'api' => 'https://api.livid.com/v1' ],
        'staging'     => [ 'web' => 'https://staging.livid.com', 'api' => 'https://staging-api.livid.com/v1' ],
        'stub'        => [ 'web' => 'http://localhost:3091',     'api' => 'http://livid-stub:3091/api' ],
        // In `livid-dev` the browser sees URLs at localhost:3000 (the host),
        // but server-side calls from inside the WP Docker container can't
        // resolve `localhost` to the host — they need host.docker.internal.
        'livid-dev'   => [
            'web'         => 'http://localhost:3000',
            'api'         => 'http://host.docker.internal:3001/v1',
            'server_web'  => 'http://host.docker.internal:3000',
        ],
    ];

    public static function env(): string {
        if ( defined( 'LIVID_ENV' ) && isset( self::ENVIRONMENTS[ LIVID_ENV ] ) ) {
            return LIVID_ENV;
        }
        return 'production';
    }

    public static function web_url(): string {
        return self::ENVIRONMENTS[ self::env() ]['web'];
    }

    /**
     * Host name suitable for server-to-server HTTP calls. Mostly identical to
     * web_url(), but local-dev environments override this so the WP container
     * can reach the host's services via host.docker.internal.
     */
    public static function server_web_url(): string {
        $env = self::ENVIRONMENTS[ self::env() ];
        return $env['server_web'] ?? $env['web'];
    }

    public static function api_url(): string {
        return self::ENVIRONMENTS[ self::env() ]['api'];
    }

    public static function web_host(): string {
        return wp_parse_url( self::web_url(), PHP_URL_HOST );
    }

    /**
     * Livid destination selected for rewritten video URLs. This is independent
     * of LIVID_ENV, which selects the coordination API/popup environment.
     */
    public static function migration_target_env(): string {
        $target = get_option( 'livid_target_env', 'production' );
        return in_array( $target, [ 'production', 'staging' ], true )
            ? $target
            : 'production';
    }

    public static function migration_target_web_url(): string {
        return self::ENVIRONMENTS[ self::migration_target_env() ]['web'];
    }

    public static function migration_target_server_web_url(): string {
        $env = self::ENVIRONMENTS[ self::migration_target_env() ];
        return $env['server_web'] ?? $env['web'];
    }

    public static function popup_url(): string {
        return self::web_url() . '/x-site-migration';
    }

    /**
     * The V2 popup lives at its own route. Older Livid deployments may not
     * serve it; the admin JS falls back to popup_url() only on an explicit
     * restart by the user, never mid-transfer.
     */
    public static function popup_v2_url(): string {
        return self::web_url() . '/x-site-migration-v2';
    }

    /**
     * Persistent identifier for this plugin installation, generated once.
     * Sent to Livid as siteIdentifier; it creates no durable state there.
     */
    public static function site_identifier(): string {
        $id = get_option( 'livid_site_identifier' );
        if ( ! is_string( $id ) || $id === '' ) {
            $id = wp_generate_uuid4();
            add_option( 'livid_site_identifier', $id, '', false );
            $id = (string) get_option( 'livid_site_identifier', $id );
        }
        return $id;
    }
}
