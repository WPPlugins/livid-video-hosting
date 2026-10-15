<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates Vimeo embeds inside Bricks' _bricks_page_content_2 element list
 * (a flat array of elements linked by parent/children ids, delivered to the
 * strategy as a PHP-serialized string via the meta_serialized source).
 *
 * Handles three element shapes:
 *
 *   - video               — Bricks' built-in Video element set to Vimeo.
 *                           Rewrite: convert the element to livid-video and
 *                           remap settings; style (_*) settings are kept.
 *
 *   - text / text-basic   — Rich-text elements containing one or more Vimeo
 *                           iframes. Rewrite: swap the iframe src(s) in
 *                           place. Element type unchanged.
 *
 * Bricks' code element is deliberately NOT handled: its output is verified
 * against a signature stored alongside the code, so rewriting the HTML
 * would break rendering of the whole element.
 *
 * Already-migrated elements are name=livid-video and not matched by scan,
 * so re-running rewrite is a no-op.
 */
final class Bricks_Strategy implements Strategy_Interface {

    public const LIVID_ELEMENT_NAME = 'livid-video';

    private const UNIVERSAL_IFRAME_PARAMS = [ 'autoplay', 'loop', 'muted' ];

    private const TEXT_ELEMENTS = [ 'text', 'text-basic' ];

    public function get_type(): string {
        return 'bricks';
    }

    public function get_source(): string {
        return 'meta_serialized:_bricks_page_content_2';
    }

    /**
     * Units are keyed by element id: the Video element itself, and every
     * iframe (Vimeo or not) inside a text element by absolute index. Migrated
     * elements (livid-video) stay in the unit set so a replay can recognise
     * them.
     */
    public function scan( int $post_id, string $content ): array {
        $elements = self::decode( $content );
        if ( $elements === null ) {
            return [];
        }

        $units        = self::units( $elements );
        $fingerprints = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches      = [];

        foreach ( $units as $unit ) {
            if ( $unit['kind'] === 'video' ) {
                if ( $unit['vimeo_id'] === null ) {
                    continue;
                }
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    'bricks',
                    $unit['vimeo_id'],
                    [
                        'element_id'   => $unit['element_id'],
                        'element_name' => 'video',
                    ] + Unit_Locator::fields( $unit['text'], $fingerprints ),
                    [ 'label' => sprintf( 'Bricks Video element (video %s)', $unit['vimeo_id'] ) ]
                );
                continue;
            }

            if ( ! is_string( $unit['src'] ) ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['src'] );
            if ( $vimeo_id === null ) {
                continue;
            }
            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                'bricks',
                $vimeo_id,
                [
                    'element_id'   => $unit['element_id'],
                    'element_name' => $unit['element_name'],
                    'iframe_index' => $unit['iframe_index'],
                ] + Unit_Locator::fields( $unit['src'], $fingerprints ),
                [ 'label' => sprintf( 'Bricks %s element iframe (video %s)', $unit['element_name'], $vimeo_id ) ]
            );
        }

        return $matches;
    }

    public function rewrite(
        string $content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $elements = self::decode( $content );
        if ( $elements === null ) {
            return $content;
        }

        $locator      = $match->get_locator();
        $element_id   = $locator['element_id']   ?? null;
        $element_name = $locator['element_name'] ?? null;
        if ( ! is_string( $element_id ) || ! is_string( $element_name ) ) {
            throw new Rewrite_Exception( 'Missing element_id/element_name in locator' );
        }

        $units = self::units( $elements );
        $key   = $element_name === 'video'
            ? $element_id
            : $element_id . ':' . (int) ( $locator['iframe_index'] ?? 0 );

        $target = Unit_Locator::resolve(
            $locator,
            $key,
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $context ) {
                if ( $unit['kind'] === 'video' ) {
                    return $unit['element_name'] === self::LIVID_ELEMENT_NAME
                        && Unit_Locator::is_watch_replacement( $unit['livid_url'], $context );
                }
                return Unit_Locator::is_player_replacement( $unit['src'], $context );
            }
        );
        if ( $target === null ) {
            return $content;
        }

        $unit    = $units[ $target ];
        $changed = false;
        foreach ( $elements as &$element ) {
            if ( ! is_array( $element ) || ( $element['id'] ?? '' ) !== $unit['element_id'] ) {
                continue;
            }

            if ( $unit['kind'] === 'video' ) {
                $element = self::rewrite_video_element( $element, $context );
                $changed = true;
                break;
            }

            $html     = (string) ( $element['settings']['text'] ?? '' );
            $new_html = self::rewrite_iframe_at( $html, $unit['iframe_index'], $context );
            if ( $new_html !== $html ) {
                $element['settings']['text'] = $new_html;
                $changed                     = true;
            }
            break;
        }
        unset( $element );

        if ( ! $changed ) {
            return $content;
        }

        return self::encode( $elements );
    }

    public static function unit_fingerprint( array $unit ): ?string {
        return $unit['kind'] === 'video' ? $unit['text'] : $unit['src'];
    }

    /**
     * @return array<string, array> Units keyed by element id (Video elements) or "id:index" (iframes).
     */
    private static function units( array $elements ): array {
        $units = [];
        foreach ( $elements as $element ) {
            if ( ! is_array( $element ) ) {
                continue;
            }
            $name       = (string) ( $element['name'] ?? '' );
            $element_id = $element['id'] ?? '';
            $settings   = $element['settings'] ?? [];
            if ( ! is_string( $element_id ) || $element_id === '' || ! is_array( $settings ) ) {
                continue;
            }

            if ( $name === 'video' || $name === self::LIVID_ELEMENT_NAME ) {
                $vimeo_id = $name === 'video' ? self::scan_video_element( $settings ) : null;

                $units[ $element_id ] = [
                    'kind'         => 'video',
                    'element_id'   => $element_id,
                    'element_name' => $name,
                    'vimeo_id'     => $vimeo_id,
                    'text'         => $vimeo_id !== null ? (string) ( $settings['vimeoId'] ?? '' ) : null,
                    'livid_url'    => $name === self::LIVID_ELEMENT_NAME ? (string) ( $settings['url'] ?? '' ) : '',
                    'src'          => null,
                ];
                continue;
            }

            if ( in_array( $name, self::TEXT_ELEMENTS, true ) ) {
                $html = (string) ( $settings['text'] ?? '' );
                if ( $html === '' ) {
                    continue;
                }
                $processor = new \WP_HTML_Tag_Processor( $html );
                $idx       = 0;
                while ( $processor->next_tag( 'iframe' ) ) {
                    $src = $processor->get_attribute( 'src' );

                    $units[ $element_id . ':' . $idx ] = [
                        'kind'         => 'iframe',
                        'element_id'   => $element_id,
                        'element_name' => $name,
                        'iframe_index' => $idx,
                        'src'          => is_string( $src ) ? $src : null,
                        'text'         => null,
                    ];
                    $idx++;
                }
            }
        }
        return $units;
    }

    // ---------------------------------------------------------------
    // Video element scan/rewrite
    // ---------------------------------------------------------------

    /**
     * Detect a Vimeo video behind a Bricks Video element. The vimeoId field
     * accepts a bare numeric ID or any Vimeo URL, so both are handled.
     */
    private static function scan_video_element( array $settings ): ?string {
        if ( ( $settings['videoType'] ?? '' ) !== 'vimeo' ) {
            return null;
        }
        $vimeo_id = trim( (string) ( $settings['vimeoId'] ?? '' ) );
        if ( $vimeo_id === '' ) {
            return null;
        }
        if ( preg_match( '/^\d+$/', $vimeo_id ) ) {
            return $vimeo_id;
        }
        return Vimeo_Url_Parser::find_id_in_text( $vimeo_id );
    }

    /**
     * Convert a Bricks video element to a livid-video element, carrying over
     * autoplay/mute/loop/dnt when set. Style settings (underscore-prefixed,
     * e.g. _margin, _width) apply to any element and are preserved.
     */
    private static function rewrite_video_element( array $element, Rewrite_Context $context ): array {
        $old = is_array( $element['settings'] ?? null ) ? $element['settings'] : [];

        $new_settings = [
            'url' => $context->get_livid_url(),
        ];
        foreach ( [
            'vimeoAutoplay'   => 'autoplay',
            'vimeoLoop'       => 'loop',
            'vimeoMute'       => 'muted',
            'vimeoDoNotTrack' => 'dnt',
        ] as $old_key => $new_key ) {
            if ( ! empty( $old[ $old_key ] ) ) {
                $new_settings[ $new_key ] = true;
            }
        }
        foreach ( $old as $key => $value ) {
            if ( strpos( (string) $key, '_' ) === 0 ) {
                $new_settings[ $key ] = $value;
            }
        }

        $element['name']     = self::LIVID_ELEMENT_NAME;
        $element['settings'] = $new_settings;
        return $element;
    }

    // ---------------------------------------------------------------
    // text / text-basic iframe scan/rewrite
    // ---------------------------------------------------------------

    /**
     * Replace the src of the iframe at absolute position $target_index with
     * the Livid player URL, carrying over universal params. The position has
     * already been verified by Unit_Locator::resolve().
     */
    private static function rewrite_iframe_at( string $html, int $target_index, Rewrite_Context $context ): string {
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            if ( $index === $target_index ) {
                $src = (string) $processor->get_attribute( 'src' );
                $processor->set_attribute( 'src', self::transfer_universal_params( $src, $context->get_livid_player_url() ) );
                return $processor->get_updated_html();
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

    // ---------------------------------------------------------------
    // (De)serialisation
    // ---------------------------------------------------------------

    /**
     * Decode the serialized element list. Returns null if it isn't a
     * serialized array (e.g. empty meta, or a post that isn't a Bricks page).
     */
    private static function decode( string $content ): ?array {
        if ( $content === '' ) {
            return null;
        }
        $elements = @unserialize( $content, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
        return is_array( $elements ) ? $elements : null;
    }

    /**
     * serialize() is deterministic, so a round-trip on an untouched list
     * produces an identical string.
     */
    private static function encode( array $elements ): string {
        return serialize( $elements ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
    }
}
