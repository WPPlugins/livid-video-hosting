<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrate Vimeo references stored in ACF field values.
 *
 * Unlike the render-controlled strategies, this only rewrites the stored value
 * — how a theme/template/block consumes the field is outside our control, so
 * the admin surface gates this behind explicit, caveated opt-in.
 *
 * Handles top-level scalar fields only (text/textarea/url/oembed/wysiwyg). Nested
 * fields (repeater/flexible/group) and options-page values are out of scope.
 *
 * Two detection modes:
 *  - Vimeo URLs, always. Found cheaply via the scan job's '%vimeo%' meta branch.
 *  - Bare numeric IDs, opt-in. Found via a targeted numeric-REGEXP meta branch.
 *    The Livid backend is the real arbiter — a bare number only survives if it
 *    matches a video's external Vimeo ID in the user's library.
 */
final class Acf_Field_Strategy implements Strategy_Interface, Meta_Keys_Provider {

    public const OPTION_BARE_IDS = 'livid_acf_match_bare_ids';

    /**
     * ACF matching is opt-in: set only when the user ticks "also check ACF
     * fields" in the main scan, so ACF is inert by default.
     */
    public const OPTION_ACF_ENABLED = 'livid_acf_enabled';

    /** Inner pattern (no anchors) shared by the PHP and MySQL numeric checks. */
    public const NUMERIC_ID_PATTERN = '[1-9][0-9]{5,11}';

    // Discover numeric definitions too so duplicate names resolve accurately,
    // but never migrate numeric controls to alphanumeric Livid IDs.
    private const SCALAR_TYPES = [ 'text', 'textarea', 'url', 'oembed', 'wysiwyg', 'number' ];

    /** @var array<string, array{key: string, label: string, type: string}>|null */
    private $fields_cache = null;

    public function get_type(): string {
        return 'acf';
    }

    public function get_source(): string {
        return 'acf';
    }

    /** @return string[] */
    public function get_meta_source_keys(): array {
        return self::acf_enabled() ? array_keys( $this->fields() ) : [];
    }

    /** @return string[] */
    public function get_numeric_meta_source_keys(): array {
        return ( self::acf_enabled() && self::bare_ids_enabled() )
            ? array_keys( $this->fields() )
            : [];
    }

    public function scan( int $post_id, string $content ): array {
        if ( ! self::acf_enabled() ) {
            return [];
        }

        $fields = $this->fields();
        if ( empty( $fields ) ) {
            return [];
        }

        $bare    = self::bare_ids_enabled();
        $matches = [];

        foreach ( $fields as $name => $def ) {
            $value = get_post_meta( $post_id, $name, true );
            if ( ! is_string( $value ) || $value === '' ) {
                continue;
            }

            $reference = (string) get_post_meta( $post_id, '_' . $name, true );
            $definitions = $def['definitions'] ?? [ $def['key'] => $def ];
            if ( $reference !== '' ) {
                if ( ! isset( $definitions[ $reference ] ) ) { continue; }
                $def = $definitions[ $reference ];
            } elseif ( count( $definitions ) !== 1 ) {
                // An unreferenced duplicate name cannot be assigned safely.
                continue;
            }
            // An alphanumeric Livid ID cannot be stored in a numeric control.
            if ( $def['type'] === 'number' ) { continue; }
            $units = self::url_units( $value );
            $kind = 'url';
            if ( ! $units && $bare && preg_match( '/^' . self::NUMERIC_ID_PATTERN . '$/', trim( $value ) ) ) {
                $kind = 'id';
                $units = [ [ 'text' => trim( $value ), 'offset' => strpos( $value, trim( $value ) ) ] ];
            }
            foreach ( $units as $index => $unit ) {
                $vimeo_id = $kind === 'id' ? $unit['text'] : Vimeo_Url_Parser::extract_id( html_entity_decode( $unit['text'], ENT_QUOTES, 'UTF-8' ) );
                if ( $vimeo_id === null ) { continue; }
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(), $post_id, $this->get_type(), $vimeo_id,
                    [ 'meta_key' => $name, 'field_key' => $def['key'], 'field_reference' => $reference,
                      'kind' => $kind, 'match_text' => $unit['text'], 'unit_index' => $index,
                      'target' => self::is_iframe_src( $value, $unit['offset'] ) ? 'player' : 'watch',
                    ] + Unit_Locator::fields( $unit['text'], array_column( $units, 'text' ) ),
                    [ 'label' => $def['label'], 'field' => $def['label'], 'value' => $unit['text'] ]
                );
            }
        }

        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator    = $match->get_locator();
        $kind       = $locator['kind'] ?? 'url';
        $match_text = (string) ( $locator['match_text'] ?? '' );
        $livid_id   = self::livid_id_from_url( $context->get_livid_url() );
        $replace    = $kind === 'id' ? $livid_id : ( ( $locator['target'] ?? '' ) === 'player' ? $context->get_livid_player_url() : $context->get_livid_url() );

        $units = $kind === 'id'
            ? [ [ 'text' => trim( $content ), 'offset' => strpos( $content, trim( $content ) ) ] ]
            : self::url_units( $content );
        if ( isset( $locator['unit_index'] ) ) {
            $target = Unit_Locator::resolve( $locator, (int) $locator['unit_index'], $units,
                static function ( $unit ) { return $unit['text']; },
                static function ( $unit ) use ( $replace ) { return $unit['text'] === $replace; }
            );
            if ( $target === null ) { return $content; }
        } else {
            // Older ACF locators had no occurrence index. Only relocate a
            // unique complete token; never replace URL prefixes or all copies.
            $hits = array_keys( array_filter( $units, static function ( $unit ) use ( $match_text ) { return $unit['text'] === $match_text; } ) );
            if ( count( $hits ) !== 1 ) {
                if ( ! $hits && ! Unit_Locator::is_v2( $locator ) ) { return $content; }
                if ( ! $hits && in_array( $replace, array_column( $units, 'text' ), true ) ) { return $content; }
                throw new Locator_Conflict_Exception( 'The selected ACF video changed or cannot be identified uniquely. Run a new search.' );
            }
            $target = $hits[0];
        }
        $unit = $units[ $target ];
        return substr_replace( $content, $replace, $unit['offset'], strlen( $unit['text'] ) );
    }

    /** Identify iframe src attributes without altering stored escape sequences. */
    private static function is_iframe_src( string $value, int $offset ): bool {
        $prefix = stripslashes( substr( $value, 0, $offset ) );
        return (bool) preg_match( '~<iframe\b[^>]*\ssrc\s*=\s*["\']$~i', $prefix );
    }

    /** All URL tokens, including non-Vimeo URLs, keep occurrence positions stable. */
    private static function url_units( string $value ): array {
        // A rich-text [embed] URL may directly touch its closing shortcode.
        // Keep that delimiter out of the URL token, including when a query
        // string would otherwise make the parser accept it as part of the URL.
        preg_match_all( '~(?<![a-z0-9_./:?&%-])(?:https?:)?//(?:(?!\[/embed\])[^\s"\'<>\\\\])+~i', $value, $matches, PREG_OFFSET_CAPTURE );
        return array_map( static function ( $hit ) { return [ 'text' => $hit[0], 'offset' => $hit[1] ]; }, $matches[0] );
    }

    /**
     * Discover top-level scalar ACF fields, keyed by field name (the post-meta
     * key holding the value). Memoised for the request.
     *
     * @return array<string, array{key: string, label: string, type: string}>
     */
    private function fields(): array {
        if ( $this->fields_cache !== null ) {
            return $this->fields_cache;
        }
        $this->fields_cache = [];

        if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
            return $this->fields_cache;
        }

        foreach ( acf_get_field_groups() as $group ) {
            $group_key = $group['key'] ?? ( $group['ID'] ?? null );
            if ( ! $group_key ) {
                continue;
            }

            $fields = acf_get_fields( $group_key );
            if ( ! is_array( $fields ) ) {
                continue;
            }

            foreach ( $fields as $field ) {
                if ( ! isset( $field['type'], $field['name'], $field['key'] ) ) {
                    continue;
                }
                if ( $field['name'] === '' || ! in_array( $field['type'], self::SCALAR_TYPES, true ) ) {
                    continue;
                }
                $definition = [
                    'key'   => $field['key'],
                    'label' => ! empty( $field['label'] ) ? $field['label'] : $field['name'],
                    'type'  => $field['type'],
                ];
                if ( ! isset( $this->fields_cache[ $field['name'] ] ) ) {
                    $this->fields_cache[ $field['name'] ] = $definition;
                }
                $this->fields_cache[ $field['name'] ]['definitions'][ $field['key'] ] = $definition;
            }
        }

        return $this->fields_cache;
    }

    private static function bare_ids_enabled(): bool {
        return (bool) get_option( self::OPTION_BARE_IDS, false );
    }

    private static function acf_enabled(): bool {
        return (bool) get_option( self::OPTION_ACF_ENABLED, false );
    }

    /**
     * Extract the trailing Livid video ID from a watch URL
     * (https://livid.com/watch/<id> → <id>).
     */
    private static function livid_id_from_url( string $url ): string {
        $path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
        if ( $path === '' ) {
            return '';
        }
        $parts = explode( '/', $path );
        return (string) end( $parts );
    }
}
