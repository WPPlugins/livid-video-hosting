<?php

namespace Livid\Avada;

use Livid\Migration\Strategies\Avada_Code_Strategy;
use Livid\Migration\Vimeo_Url_Parser;

/** Read authored bindings without invoking arbitrary dynamic callbacks. */
final class Dynamic_Audit {
    private const SOURCES = [
        'fusion_vimeo' => 'id', 'fusion_livid_video' => 'url',
        'fusion_lightbox' => 'video_url', 'fusion_button' => 'link',
        'fusion_builder_container' => 'video_url', 'fusion_builder_column' => 'link',
        'fusion_builder_column_inner' => 'link', 'fusion_code' => 'element_content',
    ];
    private const TEMPLATES = [ 'fusion_template', 'fusion_element', 'fusion_tb_section', 'awb_off_canvas' ];

    public static function build( $wpdb ): array {
        $types = array_values( array_unique( array_merge( get_post_types( [ 'public' => true ] ), array_intersect( self::TEMPLATES, get_post_types() ) ) ) );
        $types = array_values( array_diff( $types, [ 'revision', 'attachment', 'nav_menu_item' ] ) );
        $report = [
            'complete' => true, 'bindings' => [], 'binding_count' => 0,
            'scope' => 'All current public content and registered Avada templates, saved elements, layout sections and off-canvas records containing Fusion shortcodes or dynamic metadata, including native inline expressions. No sample limit.',
            'note' => 'Bindings are preserved. Known custom fields are inspected read-only; arbitrary callbacks are never executed. Template bindings without a fixed post ID depend on the page where the template renders.',
        ];
        if ( ! $types ) { return $report; }
        $placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID AS source_post_id, post_type, post_content FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) AND post_status IN ('publish','future','draft','pending','private') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID",
            ...array_merge( $types, [ '%dynamic_params%', '%{%', '%[fusion_%' ] )
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            $report['complete'] = false;
            return $report;
        }
        foreach ( (array) $rows as $row ) {
            self::walk( (string) $row['post_content'], (int) $row['source_post_id'], (string) $row['post_type'], 'post_content', $report, 0 );
        }
        $report['binding_count'] = count( $report['bindings'] );
        return $report;
    }

    private static function walk( string $content, int $post_id, string $post_type, string $path, array &$report, int $depth ): void {
        if ( $depth > 64 ) { $report['complete'] = false; return; }
        if ( ! preg_match_all( '/\[\[?(fusion_[a-zA-Z0-9_-]+)/', $content, $names ) ) { return; }
        if ( ! preg_match_all( '/' . get_shortcode_regex( array_values( array_unique( $names[1] ) ) ) . '/', $content, $matches, PREG_SET_ORDER ) ) { return; }
        foreach ( $matches as $index => $match ) {
            if ( $match[1] === '[' && ( $match[6] ?? '' ) === ']' ) { continue; }
            $tag = $match[2];
            $atts = shortcode_parse_atts( $match[3] );
            $atts = is_array( $atts ) ? $atts : [];
            $location = $path . '/' . $tag . '#' . $index;
            $attributes = isset( self::SOURCES[ $tag ] ) ? [ self::SOURCES[ $tag ] ] : [];
            if ( Dynamic_Sources::is_bound( $atts, 'element_content' ) && ! in_array( 'element_content', $attributes, true ) ) {
                $attributes[] = 'element_content';
            }
            foreach ( $attributes as $attribute ) {
                $params = Dynamic_Sources::params( $atts['dynamic_params'] ?? '' );
                $binding = $params[ $attribute ] ?? null;
                if ( $params === null || array_key_exists( $attribute, $params ) ) {
                    $report['bindings'][] = self::describe( $post_id, $post_type, $location, $tag, $attribute, is_array( $binding ) ? $binding : [] );
                } elseif ( ( $atts['dynamic_params'] ?? '' ) === '' && ( $atts['disable_idd'] ?? '' ) !== 'yes' ) {
                    foreach ( Dynamic_Sources::inline_bindings( (string) ( $atts[ $attribute ] ?? '' ) ) as $expression_index => $inline ) {
                        $record = self::describe( $post_id, $post_type, $location, $tag, $attribute, $inline );
                        $record['inline_expression_index'] = $expression_index;
                        $report['bindings'][] = $record;
                    }
                }
            }
            // These authored children are fallback content, not the content
            // Avada resolves from the binding. Audit the owning binding only.
            if ( Dynamic_Sources::is_bound( $atts, 'element_content' ) ) { continue; }
            $inner = $match[5] ?? '';
            if ( $tag === 'fusion_code' ) {
                $decoded = Avada_Code_Strategy::decode_payload( $inner );
                $inner = $decoded ?? $inner;
                $location .= '/decoded';
            }
            if ( $inner !== '' ) { self::walk( $inner, $post_id, $post_type, $location, $report, $depth + 1 ); }
        }
    }

    private static function describe( int $post_id, string $post_type, string $path, string $tag, string $attribute, array $binding ): array {
        $kind = is_string( $binding['data'] ?? null ) ? $binding['data'] : 'unresolved_inline_or_metadata';
        $numeric = in_array( $tag, [ 'fusion_vimeo', 'fusion_builder_container' ], true );
        $record = [ 'post_id' => $post_id, 'post_type' => $post_type, 'path' => $path . '/@' . $attribute, 'source_kind' => $kind,
            'migration_status' => 'binding_preserved', 'fallback_video_ids' => self::ids( $binding['fallback'] ?? '', $numeric ) ];
        if ( $kind !== 'post_custom_field' || ! is_string( $binding['key'] ?? null ) || $binding['key'] === '' ) { return $record; }
        $key = $binding['key'];
        if ( preg_match( '/password|passwd|secret|token|api.?key|private.?key|credential/i', $key ) ) {
            $record['source_status'] = 'credential_field_omitted';
            return $record;
        }
        $fixed = isset( $binding['post_id'] ) && is_scalar( $binding['post_id'] ) && preg_match( '/^[1-9]\d*$/D', (string) $binding['post_id'] );
        $record['meta_key'] = $key;
        if ( ! $fixed && in_array( $post_type, self::TEMPLATES, true ) ) {
            $record['source_status'] = 'render_context_dependent';
            return $record;
        }
        $owner = $fixed ? (int) $binding['post_id'] : $post_id;
        $record['source_post_id'] = $owner;
        $record['source_status'] = $fixed ? 'explicit_post_field' : 'default_page_field_candidate';
        if ( ! $fixed ) {
            $record['owner_note'] = 'Avada applies fusion_dynamic_post_id at render time; this stored page is the default candidate, not an executed callback result.';
        }
        $value = get_post_meta( $owner, $key, true );
        $record['source_video_ids'] = self::ids( $value, $numeric );
        return $record;
    }

    private static function ids( $value, bool $numeric ): array {
        if ( ! is_scalar( $value ) ) { return []; }
        $value = (string) $value;
        if ( $numeric && preg_match( '/^\d+$/D', trim( $value ) ) ) { return [ trim( $value ) ]; }
        $ids = [];
        foreach ( Vimeo_Url_Parser::urls_in_text( $value ) as $url ) {
            $id = Vimeo_Url_Parser::find_id_in_text( $url );
            if ( $id !== null ) { $ids[] = $id; }
        }
        return array_values( array_unique( $ids ) );
    }
}
