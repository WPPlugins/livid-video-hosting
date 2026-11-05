<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Divi's native Video, Video Slider and Slider/Fullwidth Slider child modules.
 * These fields use Divi's oEmbed renderer, including their responsive/hover
 * variants. Preserve the module, overlays and layout; replace only its URL.
 * Self-hosted src_webm and background_video_* fields are not oEmbed fields.
 */
final class Divi_Strategy implements Strategy_Interface {

    private const ATTRIBUTES = [
        'et_pb_video'             => 'src',
        'et_pb_video_slider_item' => 'src',
        'et_pb_slide'             => 'video_url',
    ];

    private const VIEWS = [ '' => 'default', '_tablet' => 'tablet', '_phone' => 'phone', '__hover' => 'hover' ];

    public function get_type(): string {
        return 'divi';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        $units        = self::units( $post_content );
        $fingerprints = array_map( [ self::class, 'fingerprint' ], $units );
        $matches      = [];
        foreach ( $units as $key => $unit ) {
            if ( $unit['inactive'] || $unit['token'] === null ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['url'] );
            if ( $vimeo_id === null ) {
                continue;
            }
            $matches[] = new Embed_Match(
                wp_generate_uuid4(), $post_id, $this->get_type(), $vimeo_id,
                [ 'unit_key' => $key, 'element' => $unit['tag'], 'attribute' => $unit['attribute'] ]
                    + Unit_Locator::fields( self::fingerprint( $unit ), $fingerprints ),
                [ 'label' => sprintf( 'Divi %s, %s (video %s)', self::label( $unit['tag'] ), $unit['view'], $vimeo_id ) ]
            );
        }
        return $matches;
    }

    public function rewrite( string $post_content, Embed_Match $match, Rewrite_Context $context ): string {
        $units       = self::units( $post_content );
        $locator     = $match->get_locator();
        $original    = json_decode( (string) ( $locator['fingerprint'] ?? '' ), true );
        $replacement = self::transfer_options( is_array( $original ) ? (string) ( $original[2] ?? '' ) : '', $context->get_livid_url() );
        $expected    = is_array( $original ) && count( $original ) === 3
            ? wp_json_encode( [ $original[0], $original[1], $replacement ] ) : null;
        $target = Unit_Locator::resolve(
            $locator, (string) ( $locator['unit_key'] ?? '' ), $units,
            [ self::class, 'fingerprint' ],
            static function ( array $unit ) use ( $expected ) {
                return $expected !== null && self::fingerprint( $unit ) === $expected;
            }
        );
        if ( $target === null ) {
            return $post_content;
        }
        $unit = $units[ $target ];
        return substr_replace( $post_content, esc_attr( $replacement ), $unit['value_offset'], strlen( $unit['token'][0] ) );
    }

    /**
     * Include the module's identity attributes and selected field. Mask sibling
     * video values so independent selections survive their siblings' rewrites.
     * The same signature with the exact replacement URL also verifies retries.
     */
    public static function fingerprint( array $unit ): ?string {
        return $unit['inactive'] || $unit['token'] === null ? null
            : wp_json_encode( [ $unit['structure'], $unit['attribute'], $unit['url'] ] );
    }

    private static function label( string $tag ): string {
        return $tag === 'et_pb_video' ? 'Video' : ( $tag === 'et_pb_video_slider_item' ? 'Video Slider item' : 'Slider video' );
    }

    /** @return array<string, array> Every source field, including non-Vimeo and inactive units. */
    private static function units( string $content ): array {
        $units  = [];
        $counts = [];
        $ranges = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $content );
        self::walk( $content, 0, $units, $counts, $ranges, 0 );
        return $units;
    }

    /** Recurse through Divi wrappers without interpreting their attributes as content. */
    private static function walk( string $content, int $base, array &$units, array &$counts, array $inactive_ranges, int $depth, bool $inactive_ancestor = false ): void {
        if ( $depth > 64 || ! preg_match_all( '/\[\[?(et_pb_[a-zA-Z0-9_-]+)/', $content, $names ) ) {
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
            $tag      = $match[2][0];
            $atts     = shortcode_parse_atts( $match[3][0] );
            $atts     = is_array( $atts ) ? $atts : [];
            // A linked global module can replace both these attributes and its
            // children from a Library/Theme Builder post. Selective sync also
            // depends on external metadata and native field definitions, so a
            // copied URL alone cannot establish its source owner. Scan the saved
            // layout itself; conservatively leave linked local overrides alone.
            $inactive = $inactive_ancestor || ! empty( $atts['global_module'] )
                || \Livid\Avada\Dynamic_Sources::offset_is_inactive( $base + $match[0][1], $inactive_ranges );
            if ( isset( self::ATTRIBUTES[ $tag ] ) ) {
                $index           = $counts[ $tag ] ?? 0;
                $counts[ $tag ]   = $index + 1;
                $attribute       = self::ATTRIBUTES[ $tag ];
                $opening         = substr( $match[0][0], 0, strpos( $match[0][0], ']' ) + 1 );
                $opening_offset  = $base + $match[0][1];
                $attributes_base = $base + $match[3][1];
                $tokens          = [];
                foreach ( self::VIEWS as $suffix => $view ) {
                    $tokens[ $suffix ] = self::attribute_token( $match[3][0], $attribute . $suffix );
                }
                $structure = $opening;
                $ordered   = array_filter( array_values( $tokens ) );
                usort( $ordered, static function ( array $a, array $b ) { return $b[1] <=> $a[1]; } );
                foreach ( $ordered as $token ) {
                    $structure = substr_replace( $structure, '{video-source}', $attributes_base - $opening_offset + $token[1], strlen( $token[0] ) );
                }
                foreach ( self::VIEWS as $suffix => $view ) {
                    $field = $attribute . $suffix;
                    $token = $tokens[ $suffix ];
                    $units[ $tag . '#' . $index . ':' . $field ] = [
                        'tag'          => $tag,
                        'attribute'    => $field,
                        'view'         => $view,
                        'structure'    => $structure,
                        'token'        => $token,
                        'value_offset' => $token === null ? -1 : $attributes_base + $token[1],
                        'url'          => html_entity_decode( (string) ( $atts[ $field ] ?? '' ), ENT_QUOTES, 'UTF-8' ),
                        'inactive'     => $inactive || ! self::view_enabled( $atts, $attribute, $suffix )
                            || self::is_bound( $atts, $attribute ) || self::is_bound( $atts, $field ),
                    ];
                }
            }
            if ( isset( $match[5] ) && $match[5][1] >= 0 && $match[5][0] !== '' ) {
                self::walk( $match[5][0], $base + $match[5][1], $units, $counts, $inactive_ranges, $depth + 1,
                    $inactive || self::is_bound( $atts, 'content' ) || self::is_bound( $atts, 'content_new' ) );
            }
        }
    }

    private static function view_enabled( array $atts, string $attribute, string $suffix ): bool {
        if ( $suffix === '' ) {
            return true;
        }
        $flag = $attribute . ( $suffix === '__hover' ? '__hover_enabled' : '_last_edited' );
        $value = (string) ( $atts[ $flag ] ?? '' );
        return $suffix === '__hover' ? strpos( $value, 'on' ) === 0 : explode( '|', $value )[0] === 'on';
    }

    /** Fail closed for metadata whose source owner cannot be determined. */
    private static function is_bound( array $atts, string $attribute ): bool {
        // Third-party modules may opt native fields into Divi's dynamic source
        // resolver. Never rewrite their authored fallback as if it were active.
        if ( in_array( $attribute, array_map( 'trim', explode( ',', (string) ( $atts['_dynamic_attributes'] ?? '' ) ) ), true ) ) {
            return true;
        }
        $raw = $atts['__dynamic_content'] ?? '';
        if ( $raw === '' ) {
            return false;
        }
        $raw = html_entity_decode( (string) $raw, ENT_QUOTES, 'UTF-8' );
        $json = json_decode( $raw, true );
        if ( ! is_array( $json ) ) {
            // Divi's shortcode JSON protects brackets as %91 and %93.
            $json = json_decode( rawurldecode( str_replace( [ '%91', '%93' ], [ '[', ']' ], $raw ) ), true );
        }
        return ! is_array( $json ) || array_key_exists( $attribute, $json );
    }

    /** One unambiguous attribute token, including unquoted URLs. */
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

    private static function transfer_options( string $source, string $target ): string {
        // Native Divi sources feed the same Livid renderer as the other
        // builders: preserve supported flags and normalize Vimeo start times.
        return Playback_Url_Options::transfer( $source, $target );
    }
}
