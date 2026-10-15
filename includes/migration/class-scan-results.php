<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Per-batch storage for scan results.
 *
 * The scan used to accumulate every match into one option, re-reading and
 * re-serializing the whole blob after each batch of posts. On a site with
 * ten thousand embeds that is a multi-megabyte option rewritten twenty-plus
 * times. Each batch now lands in its own non-autoloaded option and readers
 * concatenate on demand. Runs stored by older plugin versions in the single
 * option are still readable.
 */
final class Scan_Results {

    public static function reset( string $run_id ): void {
        self::delete( $run_id );
        update_option( self::key( $run_id, 'batch_count' ), 0, false );
        update_option( self::key( $run_id, 'total' ), 0, false );
    }

    /**
     * @param array[] $matches Match arrays (Embed_Match::to_array()).
     */
    public static function append( string $run_id, array $matches ): void {
        if ( empty( $matches ) ) {
            return;
        }

        $index = (int) get_option( self::key( $run_id, 'batch_count' ), 0 );
        update_option( self::batch_key( $run_id, $index ), array_values( $matches ), false );
        update_option( self::key( $run_id, 'batch_count' ), $index + 1, false );
        update_option(
            self::key( $run_id, 'total' ),
            (int) get_option( self::key( $run_id, 'total' ), 0 ) + count( $matches ),
            false
        );
    }

    /**
     * Every stored match, in scan order.
     *
     * @return array[]
     */
    public static function all( string $run_id ): array {
        $batch_count = get_option( self::key( $run_id, 'batch_count' ), null );
        if ( $batch_count === null || $batch_count === false ) {
            $legacy = get_option( "livid_scan_{$run_id}", [] );
            return is_array( $legacy ) ? array_values( $legacy ) : [];
        }

        $all = [];
        for ( $i = 0; $i < (int) $batch_count; $i++ ) {
            $batch = get_option( self::batch_key( $run_id, $i ), [] );
            if ( ! is_array( $batch ) ) {
                continue;
            }
            foreach ( $batch as $match ) {
                $all[] = $match;
            }
        }
        return $all;
    }

    public static function count( string $run_id ): int {
        $batch_count = get_option( self::key( $run_id, 'batch_count' ), null );
        if ( $batch_count === null || $batch_count === false ) {
            return count( self::all( $run_id ) );
        }
        return (int) get_option( self::key( $run_id, 'total' ), 0 );
    }

    public static function delete( string $run_id ): void {
        $batch_count = (int) get_option( self::key( $run_id, 'batch_count' ), 0 );
        for ( $i = 0; $i < $batch_count; $i++ ) {
            delete_option( self::batch_key( $run_id, $i ) );
        }
        delete_option( self::key( $run_id, 'batch_count' ) );
        delete_option( self::key( $run_id, 'total' ) );
        delete_option( "livid_scan_{$run_id}" );
    }

    private static function key( string $run_id, string $suffix ): string {
        return "livid_scan_{$run_id}_{$suffix}";
    }

    private static function batch_key( string $run_id, int $index ): string {
        return "livid_scan_{$run_id}_b{$index}";
    }
}
