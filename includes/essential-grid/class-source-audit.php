<?php

namespace Livid\Essential_Grid;

use Livid\Config;
use Livid\Migration\Strategies\Essential_Grid_Strategy;

/** Read-only native source coverage; never resolve post metadata or render grids. */
final class Source_Audit {
    private const GRID_LIMIT = 500;
    private const BATCH_SIZE = 50;
    private const ROW_BYTE_LIMIT = 2097152;
    private const ITEM_LIMIT = 1000;
    private const FINDING_LIMIT = 1000;

    /** The optional clock permits deterministic budget tests without sleeping. */
    public static function build( $wpdb, ?Grid_Repository $repository = null, ?callable $clock = null ): array {
        $repository = $repository ?? new Grid_Repository( $wpdb );
        $clock = $clock ?? static function (): float { return microtime( true ); };
        $started = $clock();
        $report = [
            'available' => false, 'complete' => true, 'coverage_complete' => true,
            'readiness' => 'no_unhandled_sources_found',
            'grids_inspected' => 0, 'custom_grids' => 0, 'post_grids' => 0, 'other_grids' => 0,
            'custom_items_inspected' => 0, 'custom_vimeo_values' => 0, 'supported_matches' => 0, 'already_migrated_values' => 0,
            'grid_limit' => self::GRID_LIMIT, 'row_byte_limit' => self::ROW_BYTE_LIMIT,
            'finding_count' => 0, 'findings' => [],
            'scope' => 'Native Essential Grid rows, up to 500 grids, 2 MiB per row, 1000 custom items per grid, 1000 findings and a five-second processing budget. Counts describe inspected sources only.',
            'note' => 'Read-only source readiness, not proof of browser compatibility. Post-source grids require a separate metadata and rendered-item review even when exported Vimeo metadata is empty. Findings contain grid/item identities and reasons only; no titles, URLs, hashes or source values.',
        ];
        try {
            $report['available'] = $repository->is_available();
            if ( ! $report['available'] ) {
                self::incomplete( $report, 'storage_unavailable_or_unsupported' );
                return self::finish( $report );
            }
            $cursor = 0;
            do {
                if ( $clock() - $started >= 5.0 ) { self::incomplete( $report, 'inspection_budget_reached' ); break; }
                $rows = $repository->fetch_page( $cursor, self::BATCH_SIZE + 1 );
                $has_more = count( $rows ) > self::BATCH_SIZE;
                foreach ( array_slice( $rows, 0, self::BATCH_SIZE ) as $row ) {
                    if ( $clock() - $started >= 5.0 ) { self::incomplete( $report, 'inspection_budget_reached' ); break 2; }
                    $grid_id = $row['id'] ?? 0;
                    if ( ! is_int( $grid_id ) || $grid_id <= $cursor ) {
                        self::incomplete( $report, 'non_advancing_source_query' );
                        break 2;
                    }
                    $cursor = $grid_id;
                    ++$report['grids_inspected'];
                    $bytes = 0;
                    foreach ( $row as $value ) { if ( is_string( $value ) ) { $bytes += strlen( $value ); } }
                    if ( $bytes > self::ROW_BYTE_LIMIT ) {
                        self::add( $report, $grid_id, 'row_inspection_size_limit_reached' );
                        self::incomplete( $report, 'row_inspection_size_limit_reached' );
                    } else {
                        self::inspect( $row, $report );
                    }
                    if ( $clock() - $started >= 5.0 ) { self::incomplete( $report, 'inspection_budget_reached' ); break 2; }
                    if ( count( $report['findings'] ) >= self::FINDING_LIMIT ) {
                        self::incomplete( $report, 'finding_limit_reached' );
                        break 2;
                    }
                }
                if ( $has_more && $report['grids_inspected'] >= self::GRID_LIMIT ) {
                    self::incomplete( $report, 'grid_limit_reached' );
                    break;
                }
            } while ( $has_more );
        } catch ( \Throwable $e ) {
            // Database errors can include source values; never export them.
            self::incomplete( $report, 'storage_read_failed' );
        }
        return self::finish( $report );
    }

    private static function inspect( array $row, array &$report ): void {
        $id = $row['id'];
        $params = json_decode( $row['postparams'] ?? '' );
        if ( ! $params instanceof \stdClass || ! is_string( $params->{'source-type'} ?? null ) || self::duplicate_keys( $row['postparams'] ) ) {
            ++$report['other_grids'];
            self::add( $report, $id, 'invalid_source_configuration' );
            self::incomplete( $report, 'malformed_source_data' );
            return;
        }
        if ( $params->{'source-type'} === 'post' ) {
            ++$report['post_grids'];
            self::add( $report, $id, 'post_source_metadata_requires_review' );
            return;
        }
        if ( $params->{'source-type'} !== 'custom' ) {
            ++$report['other_grids'];
            self::add( $report, $id, 'unsupported_source_type' );
            return;
        }
        ++$report['custom_grids'];
        $items = json_decode( $row['layers'] ?? '' );
        if ( ! is_array( $items ) ) {
            self::add( $report, $id, 'invalid_custom_layers' );
            self::incomplete( $report, 'malformed_source_data' );
            return;
        }
        if ( count( $items ) > self::ITEM_LIMIT ) {
            self::add( $report, $id, 'custom_item_limit_reached' );
            self::incomplete( $report, 'custom_item_limit_reached' );
            return;
        }
        $supported = [];
        foreach ( ( new Essential_Grid_Strategy() )->scan( $id, Grid_Repository::encode( $row ) ) as $match ) {
            $supported[ $match->get_locator()['item_index'] ] = true;
        }
        $report['supported_matches'] += count( $supported );
        foreach ( $items as $index => $raw ) {
            ++$report['custom_items_inspected'];
            $item = is_string( $raw ) ? json_decode( $raw ) : null;
            if ( ! $item instanceof \stdClass || self::duplicate_keys( $raw ) ) {
                self::add( $report, $id, 'invalid_custom_item', $index );
                self::incomplete( $report, 'malformed_source_data' );
            } elseif ( property_exists( $item, 'custom-vimeo' ) && ! is_string( $item->{'custom-vimeo'} ) ) {
                self::add( $report, $id, 'invalid_custom_vimeo_value', $index );
            } elseif ( trim( $item->{'custom-vimeo'} ?? '' ) !== '' ) {
                ++$report['custom_vimeo_values'];
                if ( ( $item->{'custom-type'} ?? '' ) !== 'vimeo' ) {
                    self::add( $report, $id, 'custom_vimeo_in_inactive_item', $index );
                } elseif ( isset( $supported[ $index ] ) ) {
                    continue;
                } elseif ( self::is_migrated( $item->{'custom-vimeo'} ) ) {
                    ++$report['already_migrated_values'];
                } else {
                    self::add( $report, $id, 'custom_vimeo_value_not_supported', $index );
                }
            } elseif ( ( $item->{'custom-type'} ?? '' ) === 'vimeo' ) {
                self::add( $report, $id, 'vimeo_item_source_empty', $index );
            }
            if ( count( $report['findings'] ) >= self::FINDING_LIMIT ) { return; }
        }
    }

    /** Match the runtime's exact configured origins and accepted video paths. */
    private static function is_migrated( string $value ): bool {
        $parts = wp_parse_url( trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) ) );
        if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] )
            || ! preg_match( '~^/(?:watch|video|embed)/[A-Za-z0-9_-]+/?$~D', $parts['path'] ?? '' ) ) { return false; }
        foreach ( [ Config::web_url(), Config::migration_target_web_url() ] as $base ) {
            $origin = wp_parse_url( $base );
            $scheme = strtolower( $parts['scheme'] ?? '' );
            if ( in_array( $scheme, [ 'http', 'https' ], true ) && $scheme === strtolower( $origin['scheme'] ?? '' )
                && strtolower( $parts['host'] ?? '' ) === strtolower( $origin['host'] ?? '' )
                && ( $parts['port'] ?? ( $scheme === 'https' ? 443 : 80 ) ) === ( $origin['port'] ?? ( $scheme === 'https' ? 443 : 80 ) ) ) { return true; }
        }
        return false;
    }

    /** JSON decoding keeps only the final duplicate key; that is not an audit. */
    private static function duplicate_keys( string $json ): bool {
        if ( preg_match_all( '/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:,]/s', $json, $matches ) === false ) {
            return true; // Key uniqueness cannot be verified when tokenization fails.
        }
        $tokens = $matches[0];
        $stack = [];
        foreach ( $tokens as $index => $token ) {
            if ( $token === '{' || $token === '[' ) { $stack[] = $token === '{' ? [] : null; }
            elseif ( $token === '}' || $token === ']' ) { array_pop( $stack ); }
            elseif ( isset( $token[0] ) && $token[0] === '"' && ( $tokens[ $index + 1 ] ?? '' ) === ':' ) {
                $depth = count( $stack ) - 1;
                $key = json_decode( $token );
                if ( $depth >= 0 && is_array( $stack[ $depth ] ) ) {
                    if ( array_key_exists( $key, $stack[ $depth ] ) ) { return true; }
                    $stack[ $depth ][ $key ] = true;
                }
            }
        }
        return false;
    }

    private static function add( array &$report, int $grid_id, string $reason, ?int $item_index = null ): void {
        if ( count( $report['findings'] ) >= self::FINDING_LIMIT ) { return; }
        $finding = [ 'grid_id' => $grid_id, 'reason' => $reason ];
        if ( $item_index !== null ) { $finding['item_index'] = $item_index; }
        $report['findings'][] = $finding;
    }

    private static function incomplete( array &$report, string $reason ): void {
        $report['complete'] = false;
        if ( ! isset( $report['incomplete_reason'] ) ) { $report['incomplete_reason'] = $reason; }
    }

    private static function finish( array $report ): array {
        $report['finding_count'] = count( $report['findings'] );
        $report['coverage_complete'] = $report['complete'] && $report['finding_count'] === 0;
        $report['readiness'] = $report['finding_count'] ? 'review_required' : ( $report['complete'] ? 'no_unhandled_sources_found' : 'inspection_incomplete' );
        return $report;
    }
}
