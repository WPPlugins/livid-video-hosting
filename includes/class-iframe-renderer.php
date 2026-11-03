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
     * @param string $web_url           Optional Livid origin to embed from; defaults to the
     *                                  configured environment. Pass the origin of a pasted
     *                                  URL so a livid.com link keeps working on staging/dev.
     */
    public static function render( string $video_id, array $attributes, string $wrapper_attribute = '', string $inner_style = '', string $web_url = '' ): string {
        $inner_attr = $inner_style !== '' ? sprintf( ' style="%s"', esc_attr( $inner_style ) ) : '';

        return sprintf(
            '<figure %1$s><div class="livid-video-embed"%3$s>%2$s</div></figure>',
            $wrapper_attribute,
            self::iframe( $video_id, $attributes, $web_url ),
            $inner_attr
        );
    }

    /**
     * Render the bare <iframe>, for hosts that supply their own wrapper and
     * sizing (e.g. Bricks' Video element, whose CSS positions any child
     * iframe to fill the element box).
     *
     * @param string $video_id   Already-parsed Livid video ID.
     * @param array  $attributes Boolean flags (autoplay, muted, …) and optional startAt.
     * @param string $web_url    Optional Livid origin; see render().
     * @param string $title      Accessible iframe title; defaults to "Livid video".
     */
    public static function iframe( string $video_id, array $attributes, string $web_url = '', string $title = '' ): string {
        return sprintf(
            '<iframe src="%1$s" %2$s></iframe>',
            esc_url( self::build_embed_url( $video_id, $attributes, $web_url ) ),
            self::iframe_attributes( $title )
        );
    }

    /**
     * The iframe's attributes other than src, pre-escaped. Exposed so a host
     * can stage them on a click-to-load placeholder (Bricks copies every
     * attribute of its preview element onto the iframe it creates).
     */
    public static function iframe_attributes( string $title = '' ): string {
        return sprintf(
            'allow="autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share" allowfullscreen referrerpolicy="strict-origin-when-cross-origin" sandbox="allow-scripts allow-same-origin allow-popups allow-presentation" loading="lazy" title="%s"',
            $title !== '' ? esc_attr( $title ) : esc_attr__( 'Livid video', 'livid' )
        );
    }

    /**
     * Build the iframe src URL from the video ID and user-configured options.
     */
    public static function build_embed_url( string $video_id, array $attributes, string $web_url = '' ): string {
        $base = ( $web_url !== '' ? rtrim( $web_url, '/' ) : Config::web_url() ) . '/embed/' . rawurlencode( $video_id );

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
     * Resolve a video's aspect ratio (e.g. "9 / 16") from Livid's oEmbed
     * endpoint, so a non-16:9 video isn't letterboxed into the default box.
     * Returns null when the ratio can't be determined; callers should then
     * fall back to the CSS default.
     */
    public static function aspect_ratio( string $video_id, string $web_url = '' ): ?string {
        return self::oembed_meta( $video_id, $web_url )['ratio'] ?? null;
    }

    /**
     * The video's title from Livid's oEmbed endpoint, for an accessible
     * iframe title. Null when unknown.
     */
    public static function title( string $video_id, string $web_url = '' ): ?string {
        return self::oembed_meta( $video_id, $web_url )['title'] ?? null;
    }

    /** Public oEmbed poster, cached separately from long-lived title/dimensions. */
    public static function thumbnail( string $video_id, string $web_url = '' ): ?string {
        $web_url = $web_url !== '' ? rtrim( $web_url, '/' ) : Config::web_url();
        $key = 'livid_thumbnail_' . md5( $web_url . '|' . $video_id );
        $cached = get_transient( $key );
        if ( is_string( $cached ) ) {
            return $cached !== '' ? $cached : null;
        }
        $meta = self::fetch_oembed_meta( $video_id, $web_url );
        $thumbnail = $meta['thumbnail'] ?? '';
        // Thumbnail URLs can change independently of a video's dimensions.
        set_transient( $key, $thumbnail, $thumbnail !== '' ? HOUR_IN_SECONDS : 300 );
        return $thumbnail !== '' ? $thumbnail : null;
    }

    /**
     * Cached oEmbed metadata (ratio, title) per video and origin. Dimensions
     * and titles rarely change, so a hit is served for a month and a miss
     * (unreachable endpoint, unknown video) is remembered briefly to avoid
     * blocking every render on the same failure.
     *
     * @return array{ratio?:string,title?:string}
     */
    private static function oembed_meta( string $video_id, string $web_url = '' ): array {
        $web_url   = $web_url !== '' ? rtrim( $web_url, '/' ) : Config::web_url();
        $cache_key = 'livid_oembed_' . md5( $web_url . '|' . $video_id );

        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $meta = self::fetch_oembed_meta( $video_id, $web_url ) ?? [];
        // Posters have their own cache. A poster alone must not turn missing
        // title/dimensions into a successful, month-long metadata cache entry.
        unset( $meta['thumbnail'] );

        set_transient( $cache_key, $meta, $meta ? MONTH_IN_SECONDS : HOUR_IN_SECONDS );

        return $meta;
    }

    private static function fetch_oembed_meta( string $video_id, string $web_url ): ?array {
        // The configured environment may need a distinct server-reachable
        // host (local dev); any other origin is reached directly.
        $server = $web_url === Config::web_url() ? Config::server_web_url() : $web_url;

        $endpoint = add_query_arg(
            [
                'url'    => $web_url . '/embed/' . rawurlencode( $video_id ),
                'format' => 'json',
            ],
            $server . '/oembed'
        );

        $response = wp_safe_remote_get( $endpoint, [ 'timeout' => 4 ] );
        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            return null;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) ) {
            return null;
        }

        $meta   = [];
        $width  = isset( $data['width'] ) ? (int) $data['width'] : 0;
        $height = isset( $data['height'] ) ? (int) $data['height'] : 0;
        if ( $width > 0 && $height > 0 ) {
            $meta['ratio'] = $width . ' / ' . $height;
        }
        if ( isset( $data['title'] ) && is_string( $data['title'] ) && trim( $data['title'] ) !== '' ) {
            $meta['title'] = trim( wp_strip_all_tags( $data['title'] ) );
        }
        if ( isset( $data['thumbnail_url'] ) && is_string( $data['thumbnail_url'] ) ) {
            $thumbnail = trim( $data['thumbnail_url'] );
            $parts = wp_parse_url( $thumbnail );
            if ( is_array( $parts ) && isset( $parts['host'], $parts['scheme'] )
                && in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true )
                && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
                && ! preg_match( '/[\x00-\x20]/', $thumbnail )
            ) {
                $meta['thumbnail'] = $thumbnail;
            }
        }

        return $meta;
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
