<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates Vimeo embeds authored with WPBakery Page Builder, which stores its
 * elements as shortcodes inline in post_content.
 *
 * Two shapes are handled:
 *
 *   - vc_video   — WPBakery's Video Player element. The Vimeo URL lives in the
 *                  `link` attribute and is oEmbedded at render time.
 *                  Rewrite: swap only the `link` value for the Livid watch URL,
 *                  leaving every other attribute (title, css, animation, width)
 *                  intact. Livid is a registered oEmbed provider, so WPBakery
 *                  embeds the Livid URL the same way it embedded the Vimeo one.
 *
 *   - vc_raw_html / vc_raw_js — Raw HTML / JavaScript blocks whose content is
 *                  base64(rawurlencode(markup)). May contain one or more Vimeo
 *                  iframes. Rewrite: decode, swap the iframe src in place,
 *                  re-encode. Block type unchanged.
 *
 * Already-migrated content (a Livid `link`, or a Livid iframe src) is not
 * matched by scan, so re-running rewrite is a no-op.
 */
final class Wpbakery_Strategy implements Strategy_Interface {

    private const TAGS = [ 'vc_video', 'vc_raw_html', 'vc_raw_js' ];

    private const UNIVERSAL_IFRAME_PARAMS = [ 'autoplay', 'loop', 'muted' ];

    /**
     * Stable, phase-aligned base64 encodings of "vimeo". Because base64 encodes
     * in 3-byte groups, "vimeo" inside a raw-HTML block's base64 payload appears
     * as one of these three substrings depending on its byte offset. The scan
     * job ORs these into its candidate LIKE query so raw-HTML posts (whose
     * payload never contains the literal "vimeo") still get scanned.
     */
    public const VIMEO_BASE64_MARKERS = [ 'dmltZW', 'ZpbWVv', '2aW1lb' ];

    public function get_type(): string {
        return 'wpbakery';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        if ( $post_content === '' ) {
            return [];
        }
        if (
            stripos( $post_content, '[vc_video' ) === false &&
            stripos( $post_content, '[vc_raw_html' ) === false &&
            stripos( $post_content, '[vc_raw_js' ) === false
        ) {
            return [];
        }

        $regex = '/' . get_shortcode_regex( self::TAGS ) . '/';
        if ( ! preg_match_all( $regex, $post_content, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return [];
        }

        $matches = [];
        foreach ( $all as $m ) {
            // Escaped shortcode: [[vc_video]] renders literally — skip.
            if ( ( $m[1][0] ?? '' ) === '[' && ( $m[6][0] ?? '' ) === ']' ) {
                continue;
            }

            $full   = $m[0][0];
            $offset = $m[0][1];
            $tag    = $m[2][0];

            if ( $tag === 'vc_video' ) {
                $embed = $this->scan_video_element( $m[3][0] ?? '' );
                if ( $embed === null ) {
                    continue;
                }
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $embed,
                    [
                        'element'          => 'vc_video',
                        'shortcode_offset' => $offset,
                        'shortcode_length' => strlen( $full ),
                    ],
                    [ 'label' => sprintf( 'WPBakery Video element (video %s)', $embed ) ]
                );
                continue;
            }

            // vc_raw_html | vc_raw_js
            $html = self::decode_raw( $m[5][0] ?? '' );
            if ( $html === null ) {
                continue;
            }
            foreach ( self::scan_vimeo_iframes( $html ) as $iframe_index => $vimeo_id ) {
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $vimeo_id,
                    [
                        'element'          => $tag,
                        'shortcode_offset' => $offset,
                        'shortcode_length' => strlen( $full ),
                        'iframe_index'     => $iframe_index,
                    ],
                    [ 'label' => sprintf( 'WPBakery %s block iframe (video %s)', $tag, $vimeo_id ) ]
                );
            }
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator = $match->get_locator();
        $offset  = $locator['shortcode_offset'] ?? null;
        $length  = $locator['shortcode_length'] ?? null;
        $element = $locator['element'] ?? '';

        if ( ! is_int( $offset ) || ! is_int( $length ) ) {
            throw new Rewrite_Exception( 'Missing shortcode_offset/shortcode_length in locator' );
        }

        $existing = substr( $post_content, $offset, $length );
        if ( stripos( $existing, '[' . $element ) !== 0 ) {
            return $post_content;
        }

        if ( $element === 'vc_video' ) {
            $replacement = self::rewrite_video_element( $existing, $context );
        } else {
            $iframe_index = isset( $locator['iframe_index'] ) ? (int) $locator['iframe_index'] : 0;
            $replacement  = self::rewrite_raw_block( $existing, $element, $iframe_index, $context );
        }

        if ( $replacement === null || $replacement === $existing ) {
            return $post_content;
        }

        return substr_replace( $post_content, $replacement, $offset, $length );
    }

    // ---------------------------------------------------------------
    // vc_video
    // ---------------------------------------------------------------

    private function scan_video_element( string $attr_string ): ?string {
        $atts = shortcode_parse_atts( $attr_string );
        $link = is_array( $atts ) ? (string) ( $atts['link'] ?? '' ) : '';
        if ( $link === '' ) {
            return null;
        }
        return Vimeo_Url_Parser::extract_id( $link );
    }

    private static function rewrite_video_element( string $existing, Rewrite_Context $context ): ?string {
        if ( ! preg_match( '/\blink\s*=\s*(["\'])(.*?)\1/i', $existing, $lm ) ) {
            return null;
        }
        if ( ! Vimeo_Url_Parser::is_vimeo_url( $lm[2] ) ) {
            return null;
        }

        $livid_url = $context->get_livid_url();
        return preg_replace_callback(
            '/\blink\s*=\s*(["\']).*?\1/i',
            static function ( $mm ) use ( $livid_url ) {
                return 'link=' . $mm[1] . $livid_url . $mm[1];
            },
            $existing,
            1
        );
    }

    // ---------------------------------------------------------------
    // vc_raw_html / vc_raw_js
    // ---------------------------------------------------------------

    /**
     * Decode a raw block's payload: base64(rawurlencode(markup)). Returns null
     * for empty or non-base64 content (nothing this strategy can act on).
     */
    private static function decode_raw( string $payload ): ?string {
        $payload = trim( $payload );
        if ( $payload === '' ) {
            return null;
        }
        $decoded = base64_decode( $payload, true );
        if ( $decoded === false ) {
            return null;
        }
        return rawurldecode( $decoded );
    }

    private static function encode_raw( string $markup ): string {
        return base64_encode( rawurlencode( $markup ) );
    }

    private static function rewrite_raw_block(
        string $existing,
        string $tag,
        int $iframe_index,
        Rewrite_Context $context
    ): ?string {
        if ( ! preg_match( '/' . get_shortcode_regex( [ $tag ] ) . '/', $existing, $m ) ) {
            return null;
        }
        $payload = trim( $m[5] ?? '' );
        $html    = self::decode_raw( $payload );
        if ( $html === null ) {
            return null;
        }

        $new_html = self::rewrite_vimeo_iframe_src( $html, $iframe_index, $context );
        if ( $new_html === $html ) {
            return null;
        }

        return str_replace( $payload, self::encode_raw( $new_html ), $existing );
    }

    // ---------------------------------------------------------------
    // iframe scan/rewrite (operates on decoded markup)
    // ---------------------------------------------------------------

    /**
     * @return string[] absolute iframe index → Vimeo ID, for Vimeo iframes only.
     */
    private static function scan_vimeo_iframes( string $html ): array {
        $out       = [];
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            $src = $processor->get_attribute( 'src' );
            if ( is_string( $src ) ) {
                $vimeo_id = Vimeo_Url_Parser::extract_id( $src );
                if ( $vimeo_id !== null ) {
                    $out[ $index ] = $vimeo_id;
                }
            }
            $index++;
        }
        return $out;
    }

    /**
     * Swap the src of the iframe at absolute position $target_index for the
     * Livid player URL, carrying over universal params. No-op if that iframe is
     * absent or no longer a Vimeo iframe (already migrated).
     */
    private static function rewrite_vimeo_iframe_src( string $html, int $target_index, Rewrite_Context $context ): string {
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            if ( $index === $target_index ) {
                $src = $processor->get_attribute( 'src' );
                if ( is_string( $src ) && Vimeo_Url_Parser::extract_id( $src ) !== null ) {
                    $processor->set_attribute(
                        'src',
                        self::transfer_universal_params( $src, $context->get_livid_player_url() )
                    );
                    return $processor->get_updated_html();
                }
                return $html;
            }
            $index++;
        }
        return $html;
    }

    private static function transfer_universal_params( string $vimeo_src, string $livid_url ): string {
        $vimeo_query = wp_parse_url( $vimeo_src, PHP_URL_QUERY );
        if ( empty( $vimeo_query ) ) {
            return $livid_url;
        }
        parse_str( $vimeo_query, $params );
        $keep = array_intersect_key( $params, array_flip( self::UNIVERSAL_IFRAME_PARAMS ) );
        if ( empty( $keep ) ) {
            return $livid_url;
        }
        $separator = ( strpos( $livid_url, '?' ) !== false ) ? '&' : '?';
        return $livid_url . $separator . http_build_query( $keep );
    }
}
