<?php

namespace Livid\Avada;

use Livid\Migration\Vimeo_Url_Parser;

/**
 * Avada merges content-layout metadata before considering pyre_* promotion.
 * Its layout resolver uses the current query and can mutate metadata, so a
 * background migration must not invoke it for an arbitrary source post.
 */
final class Legacy_Layout_Guard {
    public static function inspect( $wpdb = null ): array {
        $result = [ 'eligible' => true, 'complete' => true, 'status' => 'no_content_override', 'content_layouts' => [] ];
        if ( ! class_exists( 'Fusion_Template_Builder' ) && ! in_array( 'fusion_tb_layout', get_post_types(), true ) ) {
            return $result;
        }
        $wpdb = $wpdb ?: ( $GLOBALS['wpdb'] ?? null );
        if ( ! $wpdb || ! isset( $wpdb->posts ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return self::unknown( $result );
        }

        // Global content sections are initialized before custom conditions.
        $raw = get_option( 'fusion_tb_layout_default', '' );
        $global = self::decode( $raw );
        if ( $global === null ) { return self::unknown( $result ); }
        $template_id = self::published_content( $global );
        if ( $template_id < 0 ) { return self::unknown( $result ); }
        if ( $template_id ) {
            $result['content_layouts'][] = [ 'layout_id' => 'global', 'template_id' => $template_id ];
            $result['eligible'] = false;
            $result['status'] = 'content_override_present';
        }

        // Native get_registered_layouts_posts() includes non-trash layouts,
        // including drafts. Never assume a saved condition is inactive from
        // the background worker's unrelated WordPress query context.
        $rows = $wpdb->get_results( "SELECT ID AS layout_id, post_content FROM {$wpdb->posts} WHERE post_type = 'fusion_tb_layout' AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY ID", ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { return self::unknown( $result ); }
        foreach ( $rows as $row ) {
            $data = self::decode( $row['post_content'] ?? '' );
            if ( $data === null ) { $result = self::unknown( $result ); continue; }
            $template_id = self::published_content( $data );
            if ( $template_id < 0 ) { $result = self::unknown( $result ); continue; }
            if ( ! $template_id ) { continue; }
            $result['content_layouts'][] = [ 'layout_id' => (int) $row['layout_id'], 'template_id' => $template_id ];
            $result['eligible'] = false;
            if ( $result['status'] === 'no_content_override' ) { $result['status'] = 'content_override_possible'; }
        }
        foreach ( [ 'fusion_tb_override', 'fusion_get_override', 'fusion_layout_section_id', 'fusion_set_overrides' ] as $hook ) {
            if ( function_exists( 'has_filter' ) && has_filter( $hook ) !== false ) {
                $result['eligible'] = false;
                if ( $result['status'] === 'no_content_override' ) { $result['status'] = 'filtered_override_possible'; }
            }
        }
        return $result;
    }

    /** Exact owners and public IDs only; no source values or private hashes. */
    public static function audit( $wpdb ): array {
        $report = self::inspect( $wpdb );
        $report['excluded_sources'] = [];
        $report['note'] = 'Legacy pyre video fields are excluded when a content layout or override filter could suppress them. Custom-layout applicability depends on render context and is not executed during discovery. Header/footer-only layouts do not trigger this exclusion.';
        if ( $report['eligible'] ) { return $report; }
        $types = array_values( array_unique( array_merge( get_post_types( [ 'public' => true ] ), array_intersect( [ 'fusion_template', 'fusion_element', 'fusion_tb_section', 'awb_off_canvas' ], get_post_types() ) ) ) );
        $types = array_values( array_diff( $types, [ 'revision', 'attachment', 'nav_menu_item' ] ) );
        if ( ! $types ) { return $report; }
        $placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID AS source_post_id, p.post_type, pm.meta_key, pm.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE p.post_type IN ({$placeholders}) AND p.post_status IN ('publish','future','draft','pending','private') AND pm.meta_key IN ('pyre_video_url','pyre_video','pyre_vimeo_id') ORDER BY p.ID, pm.meta_key",
            ...$types
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { $report['complete'] = false; return $report; }
        foreach ( $rows as $row ) {
            $id = (int) $row['source_post_id'];
            if ( get_post_meta( $id, '_fusion', true ) !== '' ) { continue; }
            $value = (string) $row['meta_value'];
            $ids = [];
            if ( $row['meta_key'] === 'pyre_vimeo_id' && preg_match( '/^\d+$/D', trim( $value ) ) ) { $ids[] = trim( $value ); }
            foreach ( Vimeo_Url_Parser::urls_in_text( $value ) as $url ) {
                $video_id = Vimeo_Url_Parser::find_id_in_text( $url );
                if ( $video_id !== null ) { $ids[] = $video_id; }
            }
            if ( ! $ids ) { continue; }
            $report['excluded_sources'][] = [ 'post_id' => $id, 'post_type' => (string) $row['post_type'], 'meta_key' => (string) $row['meta_key'], 'vimeo_ids' => array_values( array_unique( $ids ) ), 'migration_status' => 'potentially_inactive_legacy_source' ];
        }
        return $report;
    }

    private static function decode( $raw ): ?array {
        if ( $raw === '' || $raw === false ) { return []; }
        if ( ! is_string( $raw ) ) { return null; }
        $value = json_decode( wp_unslash( $raw ), true );
        return is_array( $value ) ? $value : null;
    }

    private static function published_content( array $data ): int {
        $id = $data['template_terms']['content'] ?? null;
        if ( $id === null || $id === '' || $id === false || $id === 0 || $id === '0' ) { return 0; }
        if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9]\d*$/D', (string) $id ) ) { return -1; }
        $post = get_post( (int) $id );
        return $post && $post->post_status === 'publish' ? (int) $id : 0;
    }

    private static function unknown( array $result ): array {
        $result['eligible'] = false;
        $result['complete'] = false;
        $result['status'] = 'unreadable_layout_configuration';
        return $result;
    }
}
