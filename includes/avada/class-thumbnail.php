<?php

namespace Livid\Avada;

use Livid\Iframe_Renderer;

defined( 'ABSPATH' ) || exit;

/** Same-site metadata access for facade previews edited in Avada Live Builder. */
final class Thumbnail {

    public static function register_route(): void {
        register_rest_route( 'livid/v1', '/avada-thumbnail', [
            'methods' => 'GET',
            'permission_callback' => [ self::class, 'can_preview' ],
            'callback' => [ self::class, 'response' ],
            'args' => [ 'url' => [
                'required' => true,
                'type' => 'string',
                'validate_callback' => static function ( $url ) { return is_string( $url ) && Native_Surfaces::is_livid_url( $url ); },
            ] ],
        ] );
    }

    public static function can_preview(): bool {
        return current_user_can( 'edit_posts' );
    }

    public static function editor_config(): array {
        return self::can_preview() ? [
            'thumbnailEndpoint' => rest_url( 'livid/v1/avada-thumbnail' ),
            'nonce' => wp_create_nonce( 'wp_rest' ),
        ] : [];
    }

    public static function response( $request ): array {
        return [ 'thumbnail_url' => self::resolve( (string) $request->get_param( 'url' ) ) ];
    }

    public static function resolve( string $url ): ?string {
        if ( ! Native_Surfaces::is_livid_url( $url ) ) {
            return null;
        }
        $parts = wp_parse_url( $url );
        preg_match( '~^/(?:watch|video|embed)/([A-Za-z0-9_-]+)/?$~D', $parts['path'], $id );
        $origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
        return Iframe_Renderer::thumbnail( $id[1], $origin );
    }
}
