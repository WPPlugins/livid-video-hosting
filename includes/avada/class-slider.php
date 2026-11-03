<?php

namespace Livid\Avada;

use Livid\Migration\Strategies\Avada_Url_Options;

defined( 'ABSPATH' ) || exit;

/** Render a migrated Avada Slider ID through its native iframe filter. */
final class Slider {

    public function __construct() {
        // Run before Avada's Vimeo privacy adapter sees the constructed URL.
        add_filter( 'privacy_iframe_embed', [ $this, 'iframe' ], 0 );
        add_filter( 'do_shortcode_tag', [ $this, 'shortcode' ], 0, 2 );
    }

    /** Core's shortcode has its own template and skips privacy_iframe_embed. */
    public function shortcode( string $output, string $tag ): string {
        if ( $tag !== 'fusion_fusionslider' ) {
            return $output;
        }
        return preg_replace_callback(
            '~<iframe\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>\s*</iframe>~i',
            function ( array $match ) { return $this->iframe( $match[0] ); },
            $output
        ) ?? $output;
    }

    public function iframe( string $output ): string {
        $html = new \WP_HTML_Tag_Processor( $output );
        if ( ! $html->next_tag( 'IFRAME' ) || $html->get_attribute( 'data-fusion-no-placeholder' ) === null ) {
            return $output;
        }
        $source = $html->get_attribute( 'src' );
        // This exact suffix is emitted by fusion-core/fusion-slider/templates/
        // slider.php. An ordinary Vimeo iframe or another provider is untouched.
        if ( ! is_string( $source ) || ! preg_match(
            '~^https://player\.vimeo\.com/video/(.+)\?title=0&byline=0&portrait=0&color=ffffff&badge=0&(?:autopause|title)=0((?:&(?:autoplay|muted|loop)=1)*)$~sD',
            $source,
            $native
        ) ) {
            return $output;
        }
        $url = trim( $native[1] );
        if ( ! Native_Surfaces::is_livid_url( $url ) ) {
            return $output;
        }
        $parts = wp_parse_url( $url );
        $id = basename( rtrim( $parts['path'], '/' ) );
        $origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
        $embed = Avada_Url_Options::transfer( $url, $origin . '/embed/' . $id );
        $embed_parts = wp_parse_url( $embed );
        $flags = [];
        parse_str( $embed_parts['query'] ?? '', $flags );
        $native_flags = [];
        parse_str( ltrim( $native[2], '&' ), $native_flags );
        $flags = array_merge( $flags, $native_flags );
        foreach ( [ 'autoplay', 'muted', 'loop' ] as $flag ) {
            $html->set_attribute( 'data-livid-' . $flag, ( $flags[ $flag ] ?? '0' ) === '1' ? '1' : '0' );
        }
        // Hidden slides must not start before the shared lifecycle adapter has
        // identified the active FlexSlider slide and completed its handshake.
        $flags['autoplay'] = '0';
        $embed = $origin . '/embed/' . $id . '?' . http_build_query( $flags );
        if ( isset( $embed_parts['fragment'] ) ) {
            $embed .= '#' . $embed_parts['fragment'];
        }
        $html->set_attribute( 'src', $embed );
        $html->set_attribute( 'data-livid-avada-player', '1' );
        $html->set_attribute( 'title', __( 'Livid slide video', 'livid' ) );
        $html->set_attribute( 'style', 'position:relative;border:0;' );
        // Avada's custom iframe loader leaves src pointing at an SVG and
        // navigates contentWindow directly. Its native opt-out preserves the
        // real source needed to authenticate Player.js messages.
        $html->add_class( 'disable-lazyload' );
        if ( $html->get_attribute( 'loading' ) === null ) {
            $html->set_attribute( 'loading', 'lazy' );
        }
        if ( $html->get_attribute( 'allow' ) === null ) {
            $html->set_attribute( 'allow', 'autoplay; fullscreen' );
        }
        Bootstrap::enqueue();

        // Avada initializes Vimeo only for direct iframe children of its
        // data-vimeo-video-id wrapper. Its resizeVideo() deliberately searches
        // all descendant iframes. This neutral nesting retains native sizing,
        // cover/contain, overlays and captions without sending Vimeo SDK calls
        // to Livid, even when Avada's scripts initialize before ours.
        return '<div class="livid-avada-slider-frame" style="position:relative;">' . $html->get_updated_html() . '</div>';
    }
}
