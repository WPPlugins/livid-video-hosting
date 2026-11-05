<?php

namespace Livid\Avada;

defined( 'ABSPATH' ) || exit;

/** Adapt existing Avada lightbox and container controls to Livid URLs. */
final class Native_Surfaces {

    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
        add_filter( 'do_shortcode_tag', [ $this, 'background' ], 10, 3 );
        add_filter( 'do_shortcode_tag', [ $this, 'code_players' ], 10, 2 );
        add_filter( 'do_shortcode_tag', [ $this, 'lightboxes' ], 20 );
        add_filter( 'the_content', [ $this, 'lightboxes' ], 20 );
        add_filter( 'embed_oembed_html', [ $this, 'preserve_iframe_sources' ], 30 );
        // Fusion_Images replaces iframe sources at the_content priority 999.
        add_filter( 'the_content', [ $this, 'preserve_iframe_sources' ], 998 );
    }

    public function enqueue(): void {
        if ( ! function_exists( 'fusion_builder_map' ) ) {
            return;
        }
        wp_enqueue_script(
            'livid-avada-native',
            LIVID_PLUGIN_URL . 'assets/js/livid-avada-native.js',
            [ 'jquery', 'livid-avada-player' ],
            \Livid\Assets::version( 'assets/js/livid-avada-native.js' ),
            true
        );
        wp_add_inline_script(
            'livid-avada-native',
            'window.lividAvadaNative = ' . wp_json_encode( [
                'hosts' => Element_Video::allowed_hosts(),
                'title' => __( 'Livid video', 'livid' ),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
            'before'
        );
    }

    /**
     * Avada 3.16.2's container sets video-background for video_url, but only
     * emits a player for the YouTube and Vimeo providers. Supply the same
     * background wrapper for a validated Livid URL. Keep Avada's original
     * container, background image, overlay, content and responsive settings.
     *
     * @param array|string $attrs Native shortcode attributes.
     */
    public function background( string $output, string $tag, $attrs ): string {
        if ( $tag !== 'fusion_builder_container' || ! is_array( $attrs ) || $output === '' ) {
            return $output;
        }
        // WordPress passes authored attributes to do_shortcode_tag. Avada's
        // renderer resolved its dynamic fields independently; use the same
        // resolver so a bound Livid background is adapted too.
        $resolved = apply_filters( 'awb_pre_shortcode_atts', $attrs, [], $tag );
        $attrs = is_array( $resolved ) ? $resolved : $attrs;
        if ( ! is_scalar( $attrs['video_url'] ?? '' ) ) {
            return $output;
        }
        $url = trim( (string) ( $attrs['video_url'] ?? '' ) );
        if ( ! self::is_livid_url( $url ) ) {
            return $output;
        }
        $html = new \WP_HTML_Tag_Processor( $output );
        // Anchors and parallax wrappers may precede the actual container.
        // The fullwidth element owns the background, even when it is nested.
        while ( $html->next_tag( 'DIV' ) ) {
            if ( $html->has_class( 'fusion-fullwidth' ) ) {
                break;
            }
        }
        if ( $html->get_tag() !== 'DIV' || ! $html->has_class( 'fusion-fullwidth' ) || $html->get_attribute( 'data-livid-avada-background-owner' ) !== null ) {
            return $output;
        }
        $marker = wp_generate_uuid4();
        $html->set_attribute( 'data-livid-avada-background-owner', $marker );
        $updated = $html->get_updated_html();
        $position = null;
        // Match the unique attribute just placed by the HTML parser, allowing
        // quoted greater-than signs and ignoring preceding wrappers/comments.
        preg_match_all( '/<div\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $updated, $openings, PREG_OFFSET_CAPTURE );
        foreach ( $openings[0] as $opening ) {
            if ( strpos( $opening[0], 'data-livid-avada-background-owner="' . $marker . '"' ) !== false ) {
                $position = $opening[1] + strlen( $opening[0] );
                break;
            }
        }
        if ( $position === null ) {
            return $output;
        }
        $output = $updated;
        $ratio = (string) ( $attrs['video_aspect_ratio'] ?? '16:9' );
        if ( ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*:\s*(\d+(?:\.\d+)?)\s*$/D', $ratio, $parts )
            || (float) $parts[1] <= 0 || (float) $parts[2] <= 0
            || (float) $parts[1] / (float) $parts[2] <= 0
            || ! is_finite( (float) $parts[1] / (float) $parts[2] )
        ) {
            $ratio = '16:9';
        }
        $wrapper = sprintf(
            '<div class="fusion-background-video-wrapper livid-avada-background" aria-hidden="true" inert data-livid-avada-background="%s" data-mute="%s" data-loop="%s" data-video-aspect-ratio="%s" style="position:absolute;inset:0;overflow:hidden;pointer-events:none;"></div>',
            esc_url( $url ),
            ( $attrs['video_mute'] ?? 'yes' ) === 'no' ? 'no' : 'yes',
            ( $attrs['video_loop'] ?? 'yes' ) === 'no' ? 'no' : 'yes',
            esc_attr( $ratio )
        );
        return substr_replace( $output, $wrapper, $position, 0 );
    }

    /** Preserve native group identity before Avada's JavaScript URL whitelist. */
    public function lightboxes( string $output ): string {
        $html = new \WP_HTML_Tag_Processor( $output );
        while ( $html->next_tag( 'A' ) ) {
            $href = $html->get_attribute( 'href' );
            if ( ! is_string( $href ) || ! self::is_livid_url( $href ) || $html->has_class( 'fusion-no-lightbox' ) ) {
                continue;
            }
            $rel = $html->get_attribute( 'data-rel' );
            if ( ! is_string( $rel ) || $rel === '' ) {
                $rel = $html->get_attribute( 'rel' );
            }
            $native_rel = is_string( $rel ) && preg_match( '/^(?:iLightbox|prettyPhoto)(?:\[[^\]]*\])?$/D', $rel );
            if ( ! $native_rel && ! $html->has_class( 'lightbox-link' ) && ! $html->has_class( 'fusion-lightbox-link' ) && $html->get_attribute( 'id' ) !== 'lightbox-link' ) {
                continue;
            }
            $html->set_attribute( 'data-livid-avada-lightbox', '1' );
            if ( $native_rel ) {
                $html->set_attribute( 'data-livid-avada-rel', $rel );
            }
        }
        return $html->get_updated_html();
    }

    /** Native Code Blocks decode their content before this render filter runs. */
    public function code_players( string $output, string $tag ): string {
        if ( $tag !== 'fusion_code' ) {
            return $output;
        }
        $html = new \WP_HTML_Tag_Processor( $output );
        while ( $html->next_tag( 'IFRAME' ) ) {
            $src = $html->get_attribute( 'src' );
            if ( is_string( $src ) && self::is_livid_url( $src )
                && preg_match( '~^/embed/[A-Za-z0-9_-]+/?$~D', wp_parse_url( $src, PHP_URL_PATH ) ?? '' )
            ) {
                $html->set_attribute( 'data-livid-avada-player', '1' );
                // Avada's iframe lazy loader replaces src with an SVG and
                // navigates contentWindow separately. Keep a verifiable src
                // while retaining browser-native lazy loading.
                $html->add_class( 'disable-lazyload' );
                if ( $html->get_attribute( 'loading' ) === null ) {
                    $html->set_attribute( 'loading', 'lazy' );
                }
            }
        }
        return $html->get_updated_html();
    }

    /**
     * Keep fullscreen available for pasted URLs and other rendered Livid embeds.
     * Avada's loader leaves src pointing at an SVG while navigating the frame
     * separately. The allow="fullscreen" policy then targets that placeholder's
     * origin instead of the player. Use native browser lazy loading instead,
     * including for cached oEmbed responses, without changing player permissions
     * or opting ordinary embeds into Avada's playback lifecycle.
     */
    public function preserve_iframe_sources( string $output ): string {
        if ( ! defined( 'FUSION_BUILDER_VERSION' ) && ! function_exists( 'fusion_builder_map' ) ) {
            return $output;
        }
        $html = new \WP_HTML_Tag_Processor( $output );
        while ( $html->next_tag( 'IFRAME' ) ) {
            $src = $html->get_attribute( 'src' );
            if ( ! is_string( $src ) || ! self::is_livid_url( $src )
                || ! preg_match( '~^/embed/[A-Za-z0-9_-]+/?$~D', wp_parse_url( $src, PHP_URL_PATH ) ?? '' )
            ) {
                continue;
            }
            $html->add_class( 'disable-lazyload' );
            if ( $html->get_attribute( 'loading' ) === null ) {
                $html->set_attribute( 'loading', 'lazy' );
            }
        }
        return $html->get_updated_html();
    }

    public static function is_livid_url( string $url ): bool {
        $parts = wp_parse_url( $url );
        return is_array( $parts )
            && isset( $parts['scheme'], $parts['host'] )
            && in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true )
            && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && in_array( preg_replace( '/^www\./', '', strtolower( $parts['host'] ) ), Element_Video::allowed_hosts(), true )
            && (bool) preg_match( '~^/(?:watch|video|embed)/[A-Za-z0-9_-]+/?$~D', $parts['path'] ?? '' );
    }
}
