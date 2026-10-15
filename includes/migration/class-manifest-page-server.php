<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Serves a scan's manifest to the V2 popup one page at a time.
 *
 * The popup asks for pages sequentially from zero, each with an item cap and
 * a byte cap measured on the JavaScript side as UTF-8 JSON.stringify({items}).
 * Page boundaries are computed on first request and cached per scan, so a
 * retried request returns the same items, and the popup stops on its own
 * after exactly totalItems.
 */
final class Manifest_Page_Server {

    /** Share of the popup's byte cap PHP aims for, leaving headroom for JS serialisation. */
    private const BYTE_HEADROOM = 0.8;

    /** Contract ceiling on items per page, applied even if the popup asks for more. */
    private const MAX_ITEMS_PER_PAGE = 500;

    /** @var Manifest_Builder */
    private $manifest_builder;

    public function __construct( Manifest_Builder $manifest_builder ) {
        $this->manifest_builder = $manifest_builder;
    }

    /**
     * Build page $page of the manifest for $run_id.
     *
     * @return array{page:int,items:array[],offset:int,total:int}
     * @throws \OutOfRangeException  When the page is not the next one or an already served one.
     * @throws \RuntimeException     When the scan has no results.
     */
    public function page( string $run_id, int $page, int $max_items, int $max_bytes, array $site_context ): array {
        $total = Scan_Results::count( $run_id );
        if ( $total === 0 ) {
            throw new \RuntimeException( 'This scan has no results' );
        }

        $max_items = max( 1, min( self::MAX_ITEMS_PER_PAGE, $max_items ) );
        $budget    = max( 1024, (int) floor( $max_bytes * self::BYTE_HEADROOM ) );

        $pages = get_option( self::key( $run_id ), [] );
        $pages = is_array( $pages ) ? $pages : [];

        if ( $page < 0 || $page > count( $pages ) ) {
            throw new \OutOfRangeException( sprintf( 'Page %d is not the next page (%d pages served)', $page, count( $pages ) ) );
        }

        $all = Scan_Results::all( $run_id );

        if ( $page < count( $pages ) ) {
            $offset = (int) $pages[ $page ]['offset'];
            $length = (int) $pages[ $page ]['length'];
            $items  = $this->build( array_slice( $all, $offset, $length ), $site_context );
            return [ 'page' => $page, 'items' => $items, 'offset' => $offset, 'total' => $total ];
        }

        $offset = $page === 0 ? 0 : (int) $pages[ $page - 1 ]['offset'] + (int) $pages[ $page - 1 ]['length'];
        if ( $offset >= $total ) {
            throw new \OutOfRangeException( 'Every item has already been served' );
        }

        // Build up to the item cap, then trim to the byte budget. Never
        // return an empty page: a single oversized item still goes alone.
        $candidates = $this->build( array_slice( $all, $offset, $max_items ), $site_context );
        $items      = [];
        $bytes      = strlen( '{"items":[]}' );
        foreach ( $candidates as $item ) {
            $item_bytes = strlen( self::encode( $item ) ) + ( empty( $items ) ? 0 : 1 );
            if ( ! empty( $items ) && $bytes + $item_bytes > $budget ) {
                break;
            }
            $items[] = $item;
            $bytes  += $item_bytes;
        }

        $pages[ $page ] = [ 'offset' => $offset, 'length' => count( $items ) ];
        update_option( self::key( $run_id ), $pages, false );

        return [ 'page' => $page, 'items' => $items, 'offset' => $offset, 'total' => $total ];
    }

    /** Pages served so far for a run. */
    public function served( string $run_id ): array {
        $pages = get_option( self::key( $run_id ), [] );
        return is_array( $pages ) ? $pages : [];
    }

    public function forget( string $run_id ): void {
        delete_option( self::key( $run_id ) );
    }

    private function build( array $matches, array $site_context ): array {
        if ( empty( $matches ) ) {
            return [];
        }
        return $this->manifest_builder->build( $matches, $site_context )['items'];
    }

    /**
     * Mirror JavaScript's JSON.stringify as closely as PHP allows: no escaped
     * slashes, no \u escapes for non-ASCII.
     */
    public static function encode( $value ): string {
        return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    private static function key( string $run_id ): string {
        return "livid_scan_{$run_id}_v2_pages";
    }
}
