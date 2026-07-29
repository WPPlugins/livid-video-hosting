<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Livid embed iframe HTML.
 *
 * Shared by the Gutenberg block, the Elementor widget, and any future
 * surface that needs to render a Livid video. Centralising it keeps the
 * markup, query-param mapping, and sandbox attributes identical across
 * editors.
 */
final class Iframe_Renderer {

    private const BOOL_PARAM_MAP = [
        'autoplay'    => 'autoplay',
        'muted'       => 'muted',
        'loop'        => 'loop',
        'transparent' => 'transparent',
        'playsinline' => 'playsinline',
        'dnt'         => 'dnt',
    ];

    /**
     * Render the iframe wrapped in a <figure> with the given wrapper attributes.
     *
     * @param string $video_id          Already-parsed Livid video ID.
     * @param array  $attributes        Boolean flags (autoplay, muted, …) and optional startAt.
     * @param string $wrapper_attribute Pre-rendered HTML attributes for the wrapping <figure>.
     * @param string $inner_style       Optional CSS to inline on the .livid-video-embed div.
     *                                  Used (e.g.) to set --livid-aspect-ratio for non-16:9 ratios.
     */
    public static function render( string $video_id, array $attributes, string $wrapper_attribute = '', string $inner_style = '' ): string {
        $embed_url  = self::build_embed_url( $video_id, $attributes );
        $inner_attr = $inner_style !== '' ? sprintf( ' style="%s"', esc_attr( $inner_style ) ) : '';

        return sprintf(
            '<figure %1$s><div class="livid-video-embed"%4$s><iframe src="%2$s" allow="autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" sandbox="allow-scripts allow-same-origin allow-popups allow-presentation" loading="lazy" title="%3$s"></iframe></div></figure>',
            $wrapper_attribute,
            esc_url( $embed_url ),
            esc_attr__( 'Livid video', 'livid' ),
            $inner_attr
        );
    }

    /**
     * Build the iframe src URL from the video ID and user-configured options.
     */
    public static function build_embed_url( string $video_id, array $attributes ): string {
        $base = Config::web_url() . '/embed/' . rawurlencode( $video_id );

        $query = [];
        foreach ( self::BOOL_PARAM_MAP as $attr_key => $param_key ) {
            if ( ! empty( $attributes[ $attr_key ] ) ) {
                $query[ $param_key ] = '1';
            }
        }

        if ( ! empty( $query ) ) {
            $base = add_query_arg( $query, $base );
        }

        if ( isset( $attributes['startAt'] ) && is_numeric( $attributes['startAt'] ) && (float) $attributes['startAt'] > 0 ) {
            $base .= '#t=' . rawurlencode( (string) (float) $attributes['startAt'] );
        }

        return $base;
    }

    /**
     * Extract a Livid video ID from a URL.
     *
     * Accepts /watch/{id}, /video/{id}, /embed/{id} or a bare ID.
     */
    public static function parse_video_id( string $url ): ?string {
        if ( preg_match( '#/(?:watch|video|embed)/([A-Za-z0-9_-]+)#', $url, $m ) ) {
            return $m[1];
        }
        if ( preg_match( '#^[A-Za-z0-9_-]+$#', $url ) ) {
            return $url;
        }
        return null;
    }
}
