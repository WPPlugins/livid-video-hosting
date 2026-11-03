<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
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

    /**
     * Units are every vc_video element and every iframe inside every raw
     * HTML/JS block, numbered per shortcode tag in document order. A
     * migrated element still counts, so later indexes do not move.
     */
    public function scan( int $post_id, string $post_content ): array {
        $units        = self::units( $post_content );
        $fingerprints = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches      = [];

        foreach ( $units as $unit ) {
            $fingerprint = self::unit_fingerprint( $unit );
            if ( $fingerprint === null ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $fingerprint );
            if ( $vimeo_id === null ) {
                continue;
            }

            $locator = [
                'element'         => $unit['tag'],
                'shortcode_index' => $unit['shortcode_index'],
            ];
            if ( $unit['kind'] === 'iframe' ) {
                $locator['iframe_index'] = $unit['iframe_index'];
                $label                   = sprintf( 'WPBakery %s block iframe (video %s)', $unit['tag'], $vimeo_id );
            } else {
                $label = sprintf( 'WPBakery Video element (video %s)', $vimeo_id );
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                $locator + Unit_Locator::fields( $fingerprint, $fingerprints ),
                [ 'label' => $label ]
            );
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator = $match->get_locator();
        $units   = self::units( $post_content );

        $key = self::unit_key(
            (string) ( $locator['element'] ?? '' ),
            (int) ( $locator['shortcode_index'] ?? -1 ),
            isset( $locator['iframe_index'] ) ? (int) $locator['iframe_index'] : null
        );

        $target = Unit_Locator::resolve(
            $locator,
            $key,
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $context ) {
                return $unit['kind'] === 'video'
                    ? Unit_Locator::is_watch_replacement( $unit['link'], $context )
                    : Unit_Locator::is_player_replacement( $unit['src'], $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $unit     = $units[ $target ];
        $existing = $unit['text'];

        if ( $unit['kind'] === 'video' ) {
            $replacement = self::rewrite_video_element( $existing, $context );
        } else {
            $replacement = self::rewrite_raw_block( $existing, $unit['tag'], $unit['iframe_index'], $context );
        }

        if ( $replacement === null || $replacement === $existing ) {
            return $post_content;
        }

        return substr_replace( $post_content, $replacement, $unit['offset'], strlen( $existing ) );
    }

    public static function unit_fingerprint( array $unit ): ?string {
        if ( $unit['kind'] === 'video' ) {
            return $unit['link'] !== '' ? $unit['link'] : null;
        }
        return is_string( $unit['src'] ) ? $unit['src'] : null;
    }

    private static function unit_key( string $tag, int $shortcode_index, ?int $iframe_index ): string {
        return $iframe_index === null
            ? "{$tag}#{$shortcode_index}"
            : "{$tag}#{$shortcode_index}:{$iframe_index}";
    }

    /**
     * @return array<string, array> Units keyed by tag, per-tag ordinal and (for raw blocks) iframe index.
     */
    private static function units( string $post_content ): array {
        $units = [];
        if ( $post_content === '' ) {
            return $units;
        }
        if (
            stripos( $post_content, '[vc_video' ) === false &&
            stripos( $post_content, '[vc_raw_html' ) === false &&
            stripos( $post_content, '[vc_raw_js' ) === false
        ) {
            return $units;
        }

        $regex = '/' . get_shortcode_regex( self::TAGS ) . '/';
        if ( ! preg_match_all( $regex, $post_content, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return $units;
        }

        $counts = [];
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $post_content );
        foreach ( $all as $m ) {
            // Escaped shortcode: [[vc_video]] renders literally — skip.
            if ( ( $m[1][0] ?? '' ) === '[' && ( $m[6][0] ?? '' ) === ']' ) {
                continue;
            }

            $full   = $m[0][0];
            $offset = $m[0][1];
            $tag    = $m[2][0];
            $n      = $counts[ $tag ] ?? 0;
            $is_inactive = \Livid\Avada\Dynamic_Sources::offset_is_inactive( $offset, $inactive );

            $counts[ $tag ] = $n + 1;

            if ( $tag === 'vc_video' ) {
                $atts = shortcode_parse_atts( $m[3][0] ?? '' );
                $link = is_array( $atts ) ? (string) ( $atts['link'] ?? '' ) : '';

                $units[ self::unit_key( $tag, $n, null ) ] = [
                    'kind'            => 'video',
                    'tag'             => $tag,
                    'shortcode_index' => $n,
                    'offset'          => $offset,
                    'text'            => $full,
                    'link'            => $is_inactive ? '' : $link,
                    'src'             => null,
                    'iframe_index'    => null,
                ];
                continue;
            }

            $html = self::decode_raw( $m[5][0] ?? '' );
            if ( $html === null ) {
                continue;
            }
            $processor = new \WP_HTML_Tag_Processor( $html );
            $idx       = 0;
            while ( $processor->next_tag( 'iframe' ) ) {
                $src = $processor->get_attribute( 'src' );

                $units[ self::unit_key( $tag, $n, $idx ) ] = [
                    'kind'            => 'iframe',
                    'tag'             => $tag,
                    'shortcode_index' => $n,
                    'offset'          => $offset,
                    'text'            => $full,
                    'link'            => '',
                    'src'             => ! $is_inactive && is_string( $src ) ? $src : null,
                    'iframe_index'    => $idx,
                ];
                $idx++;
            }
        }

        return $units;
    }

    // ---------------------------------------------------------------
    // vc_video
    // ---------------------------------------------------------------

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
