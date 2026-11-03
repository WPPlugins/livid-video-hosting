<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/** Migrates Avada's Vimeo elements without flattening their builder containers. */
final class Avada_Strategy implements Strategy_Interface {

    private const TAGS = [ 'fusion_vimeo', 'fusion_livid_video' ];

    public function get_type(): string {
        return 'avada';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        $units        = self::units( $post_content );
        $fingerprints = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches      = [];

        foreach ( $units as $index => $unit ) {
            if ( $unit['vimeo_id'] === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $unit['vimeo_id'],
                [ 'shortcode_index' => $index ] + Unit_Locator::fields( $unit['text'], $fingerprints ),
                [ 'label' => sprintf( 'Avada Vimeo element (video %s)', $unit['vimeo_id'] ) ]
            );
        }

        return $matches;
    }

    public function rewrite( string $post_content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator = $match->get_locator();
        $units   = self::units( $post_content );
        $target  = Unit_Locator::resolve(
            $locator,
            (int) ( $locator['shortcode_index'] ?? -1 ),
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $context ) {
                return empty( $unit['inactive'] ) && $unit['tag'] === 'fusion_livid_video'
                    && Unit_Locator::is_watch_replacement( $unit['atts']['url'] ?? null, $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $unit = $units[ $target ];
        if ( $unit['vimeo_id'] === null ) {
            return $post_content;
        }

        // Edit only the shortcode names and its ID attribute. In particular,
        // css_id, quoted attribute contents and surrounding Fusion rows remain
        // byte-for-byte intact, rather than being reserialized by an HTML API.
        $edits = [
            [ $unit['tag_offset'], strlen( 'fusion_vimeo' ), 'fusion_livid_video' ],
            [ $unit['id_name_offset'], strlen( 'id' ), 'url' ],
            [ $unit['id_value_offset'], $unit['id_value_length'], esc_attr( $context->get_livid_url() ) ],
        ];
        if ( $unit['closing_tag_offset'] !== null ) {
            $edits[] = [ $unit['closing_tag_offset'], strlen( 'fusion_vimeo' ), 'fusion_livid_video' ];
        }
        usort( $edits, static function ( array $a, array $b ) {
            return $b[0] <=> $a[0];
        } );

        $replacement = $unit['text'];
        foreach ( $edits as $edit ) {
            $replacement = substr_replace( $replacement, $edit[2], $edit[0], $edit[1] );
        }

        return substr_replace( $post_content, $replacement, $unit['offset'], strlen( $unit['text'] ) );
    }

    public static function unit_fingerprint( array $unit ): ?string {
        return empty( $unit['inactive'] ) && $unit['tag'] === 'fusion_vimeo' ? $unit['text'] : null;
    }

    /**
     * All original and migrated elements share one ordinal sequence. This
     * preserves saved selections when a previous element has been migrated.
     *
     * @return array<int, array>
     */
    private static function units( string $post_content ): array {
        $units = [];
        if ( ! preg_match_all( '/' . get_shortcode_regex( self::TAGS ) . '/', $post_content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return $units;
        }

        $escaped_ranges = self::escaped_ranges( $post_content );
        $inactive_ranges = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $post_content );

        foreach ( $matches as $match ) {
            if ( ( $match[1][0] ?? '' ) === '[' && ( $match[6][0] ?? '' ) === ']' ) {
                continue;
            }
            foreach ( $escaped_ranges as $range ) {
                if ( $match[0][1] >= $range[0] && $match[0][1] < $range[1] ) {
                    continue 2;
                }
            }

            $raw_atts = $match[3][0];
            $atts     = shortcode_parse_atts( $raw_atts );
            $unit     = [
                'tag'                => $match[2][0],
                'tag_offset'         => $match[2][1] - $match[0][1],
                'text'               => $match[0][0],
                'offset'             => $match[0][1],
                'atts'               => is_array( $atts ) ? $atts : [],
                'vimeo_id'           => null,
                'inactive'           => \Livid\Avada\Dynamic_Sources::offset_is_inactive( $match[0][1], $inactive_ranges ),
                'closing_tag_offset' => isset( $match[5] ) && $match[5][1] >= 0
                    ? $match[5][1] + strlen( $match[5][0] ) + 2 - $match[0][1]
                    : null,
            ];

            // A static ID may only be a fallback for a dynamic binding. Until
            // the binding itself is migrated, replacing that fallback would
            // misrepresent which video the page actually renders.
            if ( $unit['inactive'] || $unit['tag'] !== 'fusion_vimeo' || \Livid\Avada\Dynamic_Sources::is_bound( $unit['atts'], 'id' ) ) {
                $units[] = $unit;
                continue;
            }

            $id_tokens = [];
            preg_match_all( get_shortcode_atts_regex(), $raw_atts, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
            foreach ( $tokens as $token ) {
                foreach ( [ 1, 3, 5 ] as $key ) {
                    if ( isset( $token[ $key ] ) && strtolower( $token[ $key ][0] ) === 'id' ) {
                        $id_tokens[] = [ $token[ $key ], $token[ $key + 1 ] ];
                    }
                }
            }

            // Ambiguous source attributes must be fixed by the author before
            // converting them to the Livid element's single URL field.
            if ( count( $id_tokens ) !== 1 || array_key_exists( 'url', $unit['atts'] ) ) {
                $units[] = $unit;
                continue;
            }

            $id       = trim( (string) ( $unit['atts']['id'] ?? '' ) );
            $vimeo_id = preg_match( '/^\d+$/D', $id ) ? $id : Vimeo_Url_Parser::extract_id( $id );
            $base     = $match[3][1] - $match[0][1];
            $unit['vimeo_id']        = $vimeo_id;
            $unit['id_name_offset']  = $base + $id_tokens[0][0][1];
            $unit['id_value_offset'] = $base + $id_tokens[0][1][1];
            $unit['id_value_length'] = strlen( $id_tokens[0][1][0] );
            $units[] = $unit;
        }

        return $units;
    }

    /** Escaping an enclosing Fusion shortcode also makes its children literal. */
    private static function escaped_ranges( string $content, int $base = 0, int $depth = 0 ): array {
        if ( $depth > 64 || ! preg_match_all( '/\[\[?(fusion_[a-zA-Z0-9_-]+)/', $content, $names ) ) {
            return [];
        }
        $tags = array_values( array_unique( $names[1] ) );
        preg_match_all( '/' . get_shortcode_regex( $tags ) . '/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
        $ranges = [];
        foreach ( $matches as $match ) {
            if ( $match[1][0] === '[' && ( $match[6][0] ?? '' ) === ']' ) {
                $ranges[] = [ $base + $match[0][1], $base + $match[0][1] + strlen( $match[0][0] ) ];
            } elseif ( isset( $match[5] ) && $match[5][1] >= 0 && $match[5][0] !== '' ) {
                $ranges = array_merge( $ranges, self::escaped_ranges( $match[5][0], $base + $match[5][1], $depth + 1 ) );
            }
        }
        return $ranges;
    }
}
