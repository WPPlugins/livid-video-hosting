<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Native Avada URL fields. Keep each native element and change only its URL;
 * the Avada compatibility integration supplies Livid lightbox/background
 * playback without discarding the author's column, button or container.
 *
 * Field names are declared by Avada's WPML integration, not inferred from
 * arbitrary attributes containing a Vimeo URL.
 */
final class Avada_Attribute_Strategy implements Strategy_Interface {

    private const ATTRIBUTES = [
        'fusion_lightbox'             => 'video_url',
        'fusion_button'               => 'link',
        'fusion_builder_column'       => 'link',
        'fusion_builder_column_inner' => 'link',
        'fusion_builder_container'    => 'video_url',
    ];

    public function get_type(): string {
        return 'avada_attributes';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        $units        = self::units( $post_content );
        $fingerprints = array_map( static function ( array $unit ) { return $unit['inactive'] ? null : $unit['opening']; }, $units );
        $matches      = [];
        foreach ( $units as $key => $unit ) {
            if ( $unit['vimeo_id'] === null ) {
                continue;
            }
            $matches[] = new Embed_Match(
                wp_generate_uuid4(), $post_id, $this->get_type(), $unit['vimeo_id'],
                [ 'unit_key' => $key, 'element' => $unit['tag'], 'attribute' => $unit['attribute'] ]
                    + Unit_Locator::fields( $unit['opening'], $fingerprints ),
                [ 'label' => sprintf( 'Avada %s (video %s)', $unit['label'], $unit['vimeo_id'] ) ]
            );
        }
        return $matches;
    }

    public function rewrite( string $post_content, Embed_Match $match, Rewrite_Context $context ): string {
        $units   = self::units( $post_content );
        $locator = $match->get_locator();
        // Derive playback options from the fingerprint itself, so a stored
        // selection and its replay agree on one exact authorized replacement.
        $original_units = self::units( (string) ( $locator['fingerprint'] ?? '' ) );
        $original       = reset( $original_units );
        $replacement    = Avada_Url_Options::transfer( $original['url'] ?? '', $context->get_livid_url() );
        $target  = Unit_Locator::resolve(
            $locator, (string) ( $locator['unit_key'] ?? '' ), $units,
            static function ( array $unit ) { return $unit['inactive'] ? null : $unit['opening']; },
            static function ( array $unit ) use ( $replacement ) {
                return ! $unit['inactive'] && $unit['url'] === $replacement;
            }
        );
        if ( $target === null ) {
            return $post_content;
        }
        $unit = $units[ $target ];
        return substr_replace(
            $post_content, esc_attr( $replacement ),
            $unit['value_offset'], $unit['value_length']
        );
    }

    /** @return array<string, array> */
    private static function units( string $content ): array {
        $units  = [];
        $counts = [];
        self::walk( $content, 0, $units, $counts, 0 );
        return $units;
    }

    /**
     * Recurse through native Fusion wrappers. Fingerprints cover the opening
     * shortcode only, so rewriting a selected descendant never invalidates
     * the independently selected background or column URL of its ancestor.
     */
    private static function walk( string $content, int $offset, array &$units, array &$counts, int $depth, bool $inactive_ancestor = false ): void {
        if ( $depth > 64 || ! preg_match_all( '/\[\[?(fusion_[a-zA-Z0-9_-]+)/', $content, $names ) ) {
            return;
        }
        $tags = array_values( array_unique( $names[1] ) );
        if ( ! preg_match_all( '/' . get_shortcode_regex( $tags ) . '/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return;
        }

        foreach ( $matches as $match ) {
            if ( $match[1][0] === '[' && ( $match[6][0] ?? '' ) === ']' ) {
                continue;
            }

            $tag = $match[2][0];
            $atts = shortcode_parse_atts( $match[3][0] );
            $atts = is_array( $atts ) ? $atts : [];
            if ( isset( self::ATTRIBUTES[ $tag ] ) ) {
                $index          = $counts[ $tag ] ?? 0;
                $counts[ $tag ] = $index + 1;
                $attribute      = self::ATTRIBUTES[ $tag ];
                $token          = self::attribute_token( $match[3][0], $attribute );
                $url            = html_entity_decode( (string) ( $atts[ $attribute ] ?? '' ), ENT_QUOTES, 'UTF-8' );
                $vimeo_id       = ! $inactive_ancestor && self::active_source( $tag, $atts ) && $token !== null
                    ? Vimeo_Url_Parser::extract_id( $url ) : null;
                // fusion_builder_get_video_provider() explicitly treats a
                // bare numeric container source as Vimeo. Other URL fields
                // do not share that provider contract.
                if ( $vimeo_id === null && $tag === 'fusion_builder_container'
                    && ! $inactive_ancestor && self::active_source( $tag, $atts ) && $token !== null
                    && preg_match( '/^\d+$/D', trim( $url ) ) ) {
                    $vimeo_id = trim( $url );
                }
                $opening        = substr( $match[0][0], 0, strpos( $match[0][0], ']' ) + 1 );
                $units[ $tag . '#' . $index ] = [
                    'tag'          => $tag,
                    'attribute'    => $attribute,
                    'opening'      => $opening,
                    'url'          => $url,
                    'vimeo_id'     => $vimeo_id,
                    'inactive'     => $inactive_ancestor,
                    'value_offset' => $token === null ? -1 : $offset + $match[3][1] + $token[1],
                    'value_length' => $token === null ? 0 : strlen( $token[0] ),
                    'label'        => $tag === 'fusion_builder_container' ? 'container video background'
                        : ( $tag === 'fusion_lightbox' ? 'Lightbox video'
                            : ( $tag === 'fusion_button' ? 'button video link' : 'column video link' ) ),
                ];
            }

            if ( isset( $match[5] ) && $match[5][1] >= 0 && $match[5][0] !== '' ) {
                self::walk( $match[5][0], $offset + $match[5][1], $units, $counts, $depth + 1,
                    $inactive_ancestor || \Livid\Avada\Dynamic_Sources::is_bound( $atts, 'element_content' ) );
            }
        }
    }

    private static function active_source( string $tag, array $atts ): bool {
        if ( \Livid\Avada\Dynamic_Sources::is_bound( $atts, self::ATTRIBUTES[ $tag ] ) ) {
            return false;
        }
        if ( $tag === 'fusion_lightbox' ) {
            return ( $atts['type'] ?? '' ) === 'video';
        }
        if ( $tag === 'fusion_button' && ! empty( $atts['modal'] ) ) {
            return false;
        }
        // Avada gives a nonempty container video_url precedence over its
        // self-hosted fallback files, so keep those files untouched too.
        return true;
    }

    /** One unambiguous raw value token, preserving its quote style and spacing. */
    private static function attribute_token( string $attributes, string $name ): ?array {
        preg_match_all( get_shortcode_atts_regex(), $attributes, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
        $values = [];
        foreach ( $tokens as $token ) {
            foreach ( [ 1, 3, 5 ] as $key ) {
                if ( isset( $token[ $key ] ) && strtolower( $token[ $key ][0] ) === $name ) {
                    $values[] = $token[ $key + 1 ];
                }
            }
        }
        return count( $values ) === 1 ? $values[0] : null;
    }
}
