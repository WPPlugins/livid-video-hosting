<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

final class OEmbed {

    public function __construct() {
        $this->register_provider();
        add_filter( 'embed_oembed_html', [ $this, 'make_livid_embed_portable' ], 10, 4 );
        add_filter( 'embed_oembed_html', [ $this, 'fix_livid_sandbox_attribute' ], 20, 4 );
        add_filter( 'http_request_host_is_external', [ $this, 'allow_livid_host' ], 10, 2 );
        add_filter( 'http_allowed_safe_ports', [ $this, 'allow_livid_port' ], 10, 2 );
    }

    /**
     * Allow wp_safe_remote_get to reach the configured Livid server host
     * even when it resolves to a private IP (host.docker.internal in
     * local-dev). Without this, WP's wp_http_validate_url silently rejects
     * the oEmbed fetch and the editor shows "could not be embedded".
     *
     * Only flips false → true; never overrides an already-allowed request.
     */
    public function allow_livid_host( $external, $host ) {
        if ( $external ) {
            return $external;
        }
        $server_host = wp_parse_url( Config::server_web_url(), PHP_URL_HOST );
        return $server_host && strcasecmp( $host, $server_host ) === 0;
    }

    /**
     * Allow wp_safe_remote_get to reach a non-standard port on the Livid
     * server host (e.g. :3000 in local-dev). WP's port allowlist defaults
     * to [80, 443, 8080]; we add the configured Livid port for matching
     * hosts only.
     */
    public function allow_livid_port( $ports, $host ) {
        $server_url = Config::server_web_url();
        $server_host = wp_parse_url( $server_url, PHP_URL_HOST );
        if ( ! $server_host || strcasecmp( $host, $server_host ) !== 0 ) {
            return $ports;
        }
        $server_port = wp_parse_url( $server_url, PHP_URL_PORT );
        if ( $server_port && ! in_array( (int) $server_port, $ports, true ) ) {
            $ports[] = (int) $server_port;
        }
        return $ports;
    }

    public function register_provider(): void {
        // Keep the runtime endpoint authoritative when the migration target
        // uses the same browser-facing host.
        $providers = [ Config::web_url() => Config::server_web_url() ];
        $target_web = Config::migration_target_web_url();
        if ( ! array_key_exists( $target_web, $providers ) ) {
            $providers[ $target_web ] = Config::migration_target_server_web_url();
        }

        foreach ( $providers as $web => $server_web ) {
            // The content pattern is browser-facing, while local development
            // needs a distinct server-reachable host for the oEmbed request.
            $endpoint = $server_web . '/oembed';
            wp_oembed_add_provider( $web . '/watch/*', $endpoint );
            wp_oembed_add_provider( $web . '/video/*', $endpoint );
            wp_oembed_add_provider( $web . '/embed/*', $endpoint );
        }
    }

    private const LIVID_HOSTS = [
        'livid.com',
        'staging.livid.com',
    ];

    /**
     * Make Livid oEmbed markup portable across host wrappers.
     *
     * Livid's oEmbed returns a self-contained responsive embed: an outer
     * <div style="padding:X%;position:relative"> holding an absolutely
     * positioned, height:100% iframe. That renders correctly on its own (WP
     * classic/Gutenberg), but WPBakery's vc_video wraps every embed in its own
     * responsive box (.wpb_video_wrapper). The two nested wrappers collide and
     * the inner one collapses to height 0, leaving a blank square.
     *
     * We strip Livid's wrapper and give the iframe height:100% with an
     * aspect-ratio fallback. Inside a host wrapper that sets a definite height
     * (WPBakery's vc_video box), height:100% fills it exactly like a plain
     * YouTube/Vimeo iframe does. On its own — where the parent height is auto —
     * the percentage height resolves to auto, so the aspect-ratio drives a
     * responsive size instead.
     *
     * @param string $html    The oEmbed HTML.
     * @param string $url     The original URL.
     * @param array  $attr    Embed attributes.
     * @param int    $post_id Post ID.
     * @return string
     */
    public function make_livid_embed_portable( $html, $url, $attr, $post_id ) {
        if ( ! $this->is_livid_content( $url, $html ) ) {
            return $html;
        }
        if ( ! preg_match( '#<iframe\b[^>]*>\s*</iframe>#i', $html, $m ) ) {
            return $html;
        }

        $processor = new \WP_HTML_Tag_Processor( $m[0] );
        if ( ! $processor->next_tag( 'iframe' ) ) {
            return $html;
        }

        $width  = (int) $processor->get_attribute( 'width' );
        $height = (int) $processor->get_attribute( 'height' );
        $aspect = ( $width > 0 && $height > 0 ) ? "{$width}/{$height}" : '16/9';

        $processor->set_attribute( 'style', "display:block;width:100%;height:100%;aspect-ratio:{$aspect};border:0;" );

        return $processor->get_updated_html();
    }

    /**
     * Ensure Livid oEmbed iframes include allow-same-origin in their sandbox attribute.
     *
     * Matches any known Livid host, not just the currently configured environment,
     * because migrated content may point to production or staging regardless of LIVID_ENV.
     *
     * @param string $html    The oEmbed HTML.
     * @param string $url     The original URL.
     * @param array  $attr    Embed attributes.
     * @param int    $post_id Post ID.
     * @return string
     */
    public function fix_livid_sandbox_attribute( $html, $url, $attr, $post_id ) {
        if ( ! $this->is_livid_content( $url, $html ) ) {
            return $html;
        }

        $html = preg_replace_callback(
            '/sandbox=(["\'])([^"\']*)\1/',
            function ( $m ) {
                $tokens = preg_split( '/\s+/', trim( $m[2] ) );
                if ( ! in_array( 'allow-same-origin', $tokens, true ) ) {
                    $tokens[] = 'allow-same-origin';
                }
                return 'sandbox="' . trim( implode( ' ', array_filter( $tokens ) ) ) . '"';
            },
            $html
        );

        return $html;
    }

    private function is_livid_content( string $url, string $html ): bool {
        $haystack = $url . ' ' . $html;
        foreach ( self::LIVID_HOSTS as $host ) {
            if ( strpos( $haystack, $host ) !== false ) {
                return true;
            }
        }
        $configured_host = Config::web_host();
        return strpos( $haystack, $configured_host ) !== false;
    }
}
