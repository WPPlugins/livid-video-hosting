<?php

namespace Livid\Divi;

use Livid\Migration\Scanner;
use Livid\Migration\Strategies\Divi_Strategy;

/** Read-only source ownership/readiness audit; never execute Divi callbacks. */
final class Source_Audit {
    private const POST_LIMIT = 500;
    private const BATCH_SIZE = 50;
    private const CONTENT_LIMIT = 262144;
    private const FINDING_LIMIT = 2000;
    private const NATIVE_FIELDS = [ 'et_pb_video' => 'src', 'et_pb_video_slider_item' => 'src', 'et_pb_slide' => 'video_url' ];
    private const SUFFIXES = [ '', '_tablet', '_phone', '__hover' ];

    public static function build( $wpdb ): array {
        $report = [
            'complete' => true, 'readiness' => 'no_unhandled_sources_found', 'posts_inspected' => 0,
            'post_limit' => self::POST_LIMIT, 'finding_count' => 0, 'posts_requiring_review' => [], 'findings' => [],
            'scope' => 'Current public content and registered builder layouts containing Divi shortcodes or Divi blocks, including content with no literal Vimeo URL. At most 500 posts, 256 KiB per post, 2000 findings and a five-second processing budget.',
            'note' => 'Read-only candidates, not proof of complete compatibility. Dynamic/global owners and custom SDK hooks require review even when another video in the same post is detected. No source values, URLs, hashes, field values or callbacks are exported or executed. Disabled variants are not active-source gaps.',
        ];
        $types = Scanner::content_post_types();
        if ( ! $types ) { return $report; }
        $placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
        $cursor = 0;
        $started = microtime( true );
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID AS source_post_id, post_type, SUBSTRING(post_content, 1, %d) AS post_content, LENGTH(post_content) AS content_bytes FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$placeholders}) AND post_status IN ('publish','future','draft','pending','private') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT %d",
                ...array_merge( [ self::CONTENT_LIMIT, $cursor ], $types, [ '%[et\\_pb\\_%', '%<!-- wp:divi/%', self::BATCH_SIZE + 1 ] )
            ), ARRAY_A );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
                $report['complete'] = false;
                $report['incomplete_reason'] = 'database_query_failed';
                break;
            }
            $has_more = count( $rows ) > self::BATCH_SIZE;
            foreach ( array_slice( $rows, 0, self::BATCH_SIZE ) as $row ) {
                $post_id = (int) $row['source_post_id'];
                if ( $post_id <= $cursor ) {
                    $report['complete'] = false;
                    $report['incomplete_reason'] = 'non_advancing_source_query';
                    break 2;
                }
                $cursor = $post_id;
                ++$report['posts_inspected'];
                $content = (string) $row['post_content'];
                $before = count( $report['findings'] );
                self::walk( $content, $post_id, (string) $row['post_type'], 'post_content', $report, 0 );
                if ( (int) ( $row['content_bytes'] ?? strlen( $content ) ) > self::CONTENT_LIMIT ) {
                    self::add( $report, $post_id, (string) $row['post_type'], 'post_content', 'divi', 'post_content', 'content_inspection_truncated' );
                    $report['complete'] = false;
                }
                if ( count( $report['findings'] ) > $before ) {
                    $report['posts_requiring_review'][] = [
                        'post_id' => $post_id, 'static_native_matches' => count( ( new Divi_Strategy() )->scan( $post_id, $content ) ),
                        'finding_count' => count( $report['findings'] ) - $before, 'migration_status' => 'review_required',
                    ];
                }
                if ( count( $report['findings'] ) >= self::FINDING_LIMIT || microtime( true ) - $started > 5.0 ) {
                    $report['complete'] = false;
                    $report['incomplete_reason'] = 'inspection_budget_reached';
                    break 2;
                }
            }
            if ( $has_more && $report['posts_inspected'] >= self::POST_LIMIT ) {
                $report['complete'] = false;
                $report['incomplete_reason'] = 'post_limit_reached';
                break;
            }
        } while ( $has_more );
        $report['finding_count'] = count( $report['findings'] );
        $report['readiness'] = $report['finding_count'] ? 'review_required' : ( $report['complete'] ? 'no_unhandled_sources_found' : 'inspection_incomplete' );
        return $report;
    }

    private static function walk( string $content, int $post_id, string $post_type, string $path, array &$report, int $depth ): void {
        if ( $depth > 64 ) { $report['complete'] = false; return; }
        if ( $depth === 0 && preg_match( '~<!--\s+wp:divi/(?:video|slide|slider|fullwidth-slider)\b~i', $content ) ) {
            self::add( $report, $post_id, $post_type, $path, 'divi_block', 'block_attributes', 'divi_native_block_requires_review' );
        }
        if ( ! preg_match_all( '/\[\[?(et_pb_[a-zA-Z0-9_-]+)/', $content, $names ) ) { return; }
        $parsed = preg_match_all( '/' . get_shortcode_regex( array_values( array_unique( $names[1] ) ) ) . '/', $content, $matches, PREG_SET_ORDER );
        if ( $parsed === false ) { $report['complete'] = false; return; }
        if ( ! $parsed ) { return; }
        foreach ( $matches as $index => $match ) {
            if ( $match[1] === '[' && ( $match[6] ?? '' ) === ']' ) { continue; }
            $tag = $match[2];
            $atts = shortcode_parse_atts( $match[3] );
            $atts = is_array( $atts ) ? $atts : [];
            $location = $path . '/' . $tag . '#' . $index;
            $body = (string) ( $match[5] ?? '' );
            if ( ! empty( $atts['global_module'] ) ) {
                self::add( $report, $post_id, $post_type, $location, $tag, 'global_module', 'linked_global_source_ownership' );
                // Copied descendants may be replaced entirely by the Library.
                continue;
            }
            $fields = isset( self::NATIVE_FIELDS[ $tag ] ) ? [ self::NATIVE_FIELDS[ $tag ] ] : [];
            foreach ( array_merge( $fields, [ 'content', 'content_new', 'raw_content' ] ) as $base ) {
                foreach ( self::SUFFIXES as $suffix ) {
                    $field = $base . $suffix;
                    if ( ! self::enabled( $atts, $base, $suffix ) ) { continue; }
                    if ( self::bound( $atts, $field ) || ( $suffix !== '' && self::bound( $atts, $base ) ) ) {
                        self::add( $report, $post_id, $post_type, $location, $tag, $field, 'dynamic_source_ownership' );
                    }
                }
            }
            foreach ( $atts as $field => $value ) {
                if ( ! is_string( $field ) || ! is_string( $value ) ) { continue; }
                if ( preg_match( '/^(background_video_(?:mp4|webm)|src_webm)(?:_tablet|_phone|__hover)?$/D', $field ) && self::contains_vimeo( $value ) ) {
                    $base = preg_replace( '/(?:_tablet|_phone|__hover)$/', '', $field );
                    if ( self::enabled( $atts, $base, substr( $field, strlen( $base ) ) ) ) {
                        self::add( $report, $post_id, $post_type, $location, $tag, $field, 'vimeo_in_self_hosted_video_field' );
                    }
                }
                if ( preg_match( '/^(?:raw_)?content(?:_new)?(?:_tablet|_phone|__hover)?$/D', $field ) && self::contains_vimeo( $value ) ) {
                    $base = preg_replace( '/(?:_tablet|_phone|__hover)$/', '', $field );
                    if ( self::enabled( $atts, $base, substr( $field, strlen( $base ) ) ) ) {
                        self::add( $report, $post_id, $post_type, $location, $tag, $field, 'encoded_or_attribute_content_requires_review' );
                    }
                }
            }
            if ( in_array( $tag, [ 'et_pb_code', 'et_pb_fullwidth_code', 'et_pb_text' ], true ) ) {
                $decoded = self::decode( $body );
                if ( self::contains_vimeo( $decoded ) && $decoded !== $body && ! preg_match( '/<iframe\b/i', $body ) ) {
                    self::add( $report, $post_id, $post_type, $location, $tag, 'content', 'encoded_content_requires_review' );
                }
                if ( preg_match( '/\bVimeo\s*(?:\.\s*Player\b|\[)/', $decoded ) ) {
                    self::add( $report, $post_id, $post_type, $location, $tag, 'content', 'custom_vimeo_sdk_hooks_require_review' );
                }
            }
            if ( $body !== '' && ! self::bound( $atts, 'content' ) && ! self::bound( $atts, 'content_new' ) ) {
                self::walk( $body, $post_id, $post_type, $location, $report, $depth + 1 );
            }
        }
    }

    private static function enabled( array $atts, string $base, string $suffix ): bool {
        if ( $suffix === '' ) { return true; }
        $value = (string) ( $atts[ $base . ( $suffix === '__hover' ? '__hover_enabled' : '_last_edited' ) ] ?? '' );
        return $suffix === '__hover' ? strpos( $value, 'on' ) === 0 : explode( '|', $value )[0] === 'on';
    }

    private static function bound( array $atts, string $field ): bool {
        if ( in_array( $field, array_map( 'trim', explode( ',', (string) ( $atts['_dynamic_attributes'] ?? '' ) ) ), true )
            || strpos( (string) ( $atts[ $field ] ?? '' ), '@ET-DC@' ) !== false ) { return true; }
        $raw = (string) ( $atts['__dynamic_content'] ?? '' );
        if ( $raw === '' ) { return false; }
        $json = json_decode( self::decode( $raw ), true );
        return ! is_array( $json ) || array_key_exists( $field, $json );
    }

    private static function decode( string $value ): string {
        for ( $i = 0; $i < 2; ++$i ) {
            $value = html_entity_decode( str_replace( [ '%91', '%93', '%92' ], [ '[', ']', '\\' ], $value ), ENT_QUOTES, 'UTF-8' );
            $value = rawurldecode( $value );
            $trimmed = trim( $value );
            if ( strlen( $trimmed ) >= 12 && preg_match( '~^[A-Za-z0-9+/]+={0,2}$~D', $trimmed ) ) {
                $decoded = base64_decode( $trimmed, true );
                if ( is_string( $decoded ) && preg_match( '/[<{\[]|vimeo/i', $decoded ) ) { $value = $decoded; }
            }
        }
        return $value;
    }

    private static function contains_vimeo( string $value ): bool {
        return preg_match( '~(?:^|[^a-z0-9.-])(?:player\.)?vimeo\.com(?:[/:?\s]|$)~i', self::decode( $value ) ) === 1;
    }

    private static function add( array &$report, int $post_id, string $post_type, string $path, string $tag, string $field, string $reason ): void {
        if ( count( $report['findings'] ) >= self::FINDING_LIMIT ) { $report['complete'] = false; return; }
        $report['findings'][] = [ 'post_id' => $post_id, 'post_type' => $post_type, 'path' => $path, 'module' => $tag, 'field' => $field, 'reason' => $reason ];
    }
}
