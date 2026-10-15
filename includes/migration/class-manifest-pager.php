<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Splits a run's scan results into manifest pages sized to Livid's limits.
 *
 * Livid's confirm step posts every selected externalRef back through a 1 MiB
 * JSON body limit, and the manifest itself is capped at 10 MiB. Rather than
 * relying on those limits growing, a large scan is sent to Livid one page at
 * a time. Page boundaries are computed once per run from the encoded ref
 * sizes and cached, so they are stable across requests.
 */
final class Manifest_Pager {

    /** Bytes of externalRef per page: comfortably under the 1 MiB confirm body. */
    public const DEFAULT_REF_BYTES_PER_PAGE = 600000;

    /** Estimated manifest bytes per page: comfortably under the 10 MiB manifest body. */
    public const DEFAULT_MANIFEST_BYTES_PER_PAGE = 6000000;

    /** Allowance per item for label, group, permalink, snippet and thumbnail. */
    private const ITEM_OVERHEAD_BYTES = 1024;

    /** @var Manifest_Builder */
    private $manifest_builder;

    public function __construct( Manifest_Builder $manifest_builder ) {
        $this->manifest_builder = $manifest_builder;
    }

    /**
     * Page boundaries for a run, computed on first use and cached.
     *
     * @return array<int, array{offset:int,length:int}>
     */
    public function pages( string $run_id ): array {
        $cached = get_option( self::key( $run_id, 'pages' ), null );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $pages = $this->paginate( Scan_Results::all( $run_id ) );
        update_option( self::key( $run_id, 'pages' ), $pages, false );
        return $pages;
    }

    /**
     * Split an ordered list of match arrays into byte-budgeted pages.
     *
     * @param array[] $matches
     * @return array<int, array{offset:int,length:int}>
     */
    public function paginate( array $matches ): array {
        $ref_budget      = (int) apply_filters( 'livid_manifest_page_ref_bytes', self::DEFAULT_REF_BYTES_PER_PAGE );
        $manifest_budget = (int) apply_filters( 'livid_manifest_page_bytes', self::DEFAULT_MANIFEST_BYTES_PER_PAGE );

        $pages          = [];
        $offset         = 0;
        $length         = 0;
        $ref_bytes      = 0;
        $manifest_bytes = 0;

        foreach ( array_values( $matches ) as $i => $match ) {
            $ref_len  = strlen( $this->manifest_builder->encode_external_ref( $match ) );
            $item_len = $ref_len + self::ITEM_OVERHEAD_BYTES;

            $over_budget = $ref_bytes + $ref_len > $ref_budget
                || $manifest_bytes + $item_len > $manifest_budget;

            if ( $length > 0 && $over_budget ) {
                $pages[]        = [ 'offset' => $offset, 'length' => $length ];
                $offset         = $i;
                $length         = 0;
                $ref_bytes      = 0;
                $manifest_bytes = 0;
            }

            $length++;
            $ref_bytes      += $ref_len;
            $manifest_bytes += $item_len;
        }

        if ( $length > 0 ) {
            $pages[] = [ 'offset' => $offset, 'length' => $length ];
        }

        return $pages;
    }

    public function page_count( string $run_id ): int {
        return count( $this->pages( $run_id ) );
    }

    /**
     * @return array[] Match arrays for one page, or [] for an unknown page.
     */
    public function page_matches( string $run_id, int $page ): array {
        $pages = $this->pages( $run_id );
        if ( ! isset( $pages[ $page ] ) ) {
            return [];
        }
        return array_slice( Scan_Results::all( $run_id ), $pages[ $page ]['offset'], $pages[ $page ]['length'] );
    }

    /** @return int[] Sorted page indexes already handed to Livid and picked up. */
    public function pages_done( string $run_id ): array {
        $done = get_option( self::key( $run_id, 'pages_done' ), [] );
        if ( ! is_array( $done ) ) {
            return [];
        }
        $done = array_values( array_unique( array_map( 'intval', $done ) ) );
        sort( $done );
        return $done;
    }

    public function is_done( string $run_id, int $page ): bool {
        return in_array( $page, $this->pages_done( $run_id ), true );
    }

    public function mark_done( string $run_id, int $page ): void {
        $done = $this->pages_done( $run_id );
        if ( ! in_array( $page, $done, true ) ) {
            $done[] = $page;
            sort( $done );
        }
        update_option( self::key( $run_id, 'pages_done' ), $done, false );
    }

    /** First page not yet done, or null when every page is done (or there are none). */
    public function next_page( string $run_id ): ?int {
        $done = $this->pages_done( $run_id );
        foreach ( array_keys( $this->pages( $run_id ) ) as $page ) {
            if ( ! in_array( $page, $done, true ) ) {
                return $page;
            }
        }
        return null;
    }

    /**
     * Remember which page a Livid session was opened for, so a later resume
     * (which only knows the session id) can mark the right page done.
     */
    public function remember_session( string $run_id, string $session_id, int $page ): void {
        $map = get_option( self::key( $run_id, 'session_pages' ), [] );
        if ( ! is_array( $map ) ) {
            $map = [];
        }
        $map[ $session_id ] = $page;
        update_option( self::key( $run_id, 'session_pages' ), $map, false );
    }

    public function page_for_session( string $run_id, string $session_id ): ?int {
        $map = get_option( self::key( $run_id, 'session_pages' ), [] );
        if ( is_array( $map ) && isset( $map[ $session_id ] ) ) {
            return (int) $map[ $session_id ];
        }
        return null;
    }

    private static function key( string $run_id, string $suffix ): string {
        return "livid_scan_{$run_id}_{$suffix}";
    }
}
