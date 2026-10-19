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
 * v1 handles top-level scalar fields only (text/textarea/url/oembed). Nested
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

    // 'number' is included because a bare Vimeo ID most naturally lives in a
    // number field; note it can only ever hold an ID, not a URL.
    private const SCALAR_TYPES = [ 'text', 'textarea', 'url', 'oembed', 'number' ];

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

            $hit = self::detect( $value, $bare );
            if ( $hit === null ) {
                continue;
            }

            [ $vimeo_id, $kind, $match_text ] = $hit;

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [
                    'meta_key'   => $name,
                    'field_key'  => $def['key'],
                    'kind'       => $kind,
                    'match_text' => $match_text,
                ] + Unit_Locator::fields( $match_text, array_fill( 0, max( 1, substr_count( $value, $match_text ) ), $match_text ) ),
                [
                    'label' => $def['label'],
                    'field' => $def['label'],
                    'value' => $match_text,
                ]
            );
        }

        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator    = $match->get_locator();
        $kind       = $locator['kind'] ?? 'url';
        $match_text = (string) ( $locator['match_text'] ?? '' );
        $livid_id   = self::livid_id_from_url( $context->get_livid_url() );
        $replace    = $kind === 'id' ? $livid_id : $context->get_livid_url();

        if ( $match_text === '' || strpos( $content, $match_text ) === false ) {
            if ( ! Unit_Locator::is_v2( $locator ) ) {
                return $content;
            }
            // Verified locator: the original is gone. Either this exact
            // replacement is already in place (a replay), or the field was
            // edited and a human needs to look.
            if ( $replace !== '' && strpos( $content, $replace ) !== false ) {
                return $content;
            }
            throw new Locator_Conflict_Exception( 'The ACF field no longer holds the Vimeo reference found when the site was searched' );
        }

        if ( $kind === 'id' ) {
            return $livid_id === '' ? $content : str_replace( $match_text, $livid_id, $content );
        }

        return str_replace( $match_text, $context->get_livid_url(), $content );
    }

    /**
     * Detect a Vimeo reference in a single field value.
     *
     * @return array{0: string, 1: string, 2: string}|null [vimeo_id, kind, match_text]
     */
    private static function detect( string $value, bool $bare ): ?array {
        $trimmed = trim( $value );

        // Whole value is a Vimeo URL (url/oembed fields, or a pasted link).
        $id = Vimeo_Url_Parser::extract_id( $trimmed );
        if ( $id !== null ) {
            return [ $id, 'url', $trimmed ];
        }

        // A Vimeo URL embedded in longer text (textarea prose).
        if ( preg_match( '~(?<![a-z0-9_./:?&%-])(?:https?:)?//(?:www\.|player\.)?vimeo\.com/[^\s"\'<>\\\\]*~i', $value, $m ) ) {
            $embedded = Vimeo_Url_Parser::extract_id( $m[0] ) ?? Vimeo_Url_Parser::find_id_in_text( $m[0] );
            if ( $embedded !== null ) {
                return [ $embedded, 'url', $m[0] ];
            }
        }

        // Bare numeric ID — only when the whole value is the number, and only
        // when opted in. The library match downstream is the real filter.
        if ( $bare && preg_match( '/^' . self::NUMERIC_ID_PATTERN . '$/', $trimmed ) ) {
            return [ $trimmed, 'id', $trimmed ];
        }

        return null;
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
                $this->fields_cache[ $field['name'] ] = [
                    'key'   => $field['key'],
                    'label' => $field['label'] !== '' ? $field['label'] : $field['name'],
                    'type'  => $field['type'],
                ];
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
