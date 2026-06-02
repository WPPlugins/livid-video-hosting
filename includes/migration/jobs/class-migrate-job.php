<?php

namespace Livid\Migration\Jobs;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Embed_Match;
use Livid\Migration\Migrator;
use Livid\Migration\Rewrite_Context;

class Migrate_Job {

    private const HOOK = 'livid_migrate_embed';

    /** @var Migrator */
    private $migrator;

    public function __construct( Migrator $migrator ) {
        $this->migrator = $migrator;
    }

    public function register(): void {
        add_action( self::HOOK, [ $this, 'handle' ], 10, 2 );
    }

    /**
     * Schedule one job per post, grouping all embeds that target the same post.
     *
     * @param Embed_Match[]     $matches  Embeds to migrate.
     * @param Rewrite_Context[] $contexts Parallel array of contexts (one per match).
     * @param string            $run_id   Migration run ID.
     */
    public function schedule_batch( array $matches, array $contexts, string $run_id ): void {
        update_option( "livid_run_{$run_id}_status", 'migrating' );
        update_option( "livid_run_{$run_id}_embed_total", count( $matches ), false );
        update_option( "livid_run_{$run_id}_embed_done", 0, false );
        update_option( "livid_run_{$run_id}_embed_failed", 0, false );

        $by_post = [];
        foreach ( $matches as $i => $match ) {
            $pid = $match->get_post_id();
            $by_post[ $pid ]['items'][] = [
                'match'   => $match->to_array(),
                'context' => $contexts[ $i ]->to_array(),
            ];
        }

        foreach ( $by_post as $items ) {
            \as_enqueue_async_action(
                self::HOOK,
                [ 'items' => $items['items'], 'run_id' => $run_id ],
                "livid-migration-{$run_id}"
            );
        }
    }

    /**
     * Process all embeds for a single post.
     *
     * Accepts both the new grouped format (items array) and the legacy
     * single-embed format (match + context) for backwards compatibility
     * with any jobs already in the queue.
     */
    public function handle( $first_arg, $second_arg = null ): void {
        if ( $second_arg !== null && is_array( $first_arg ) && isset( $first_arg['embed_id'] ) ) {
            $this->handle_single( $first_arg, $second_arg );
            return;
        }

        $items  = $first_arg['items'] ?? $first_arg;
        $run_id = $second_arg ?? ( $first_arg['run_id'] ?? 'unknown' );

        if ( get_option( "livid_run_{$run_id}_cancelled" ) ) {
            self::log( "[{$run_id}] SKIP: run cancelled" );
            return;
        }

        foreach ( $items as $item ) {
            $match_data   = $item['match'];
            $context_data = $item['context'];
            $context      = Rewrite_Context::from_array( $context_data );
            $match        = Embed_Match::from_array( $match_data );

            self::log( "[{$run_id}] Processing embed_id={$match_data['embed_id']} type={$match_data['type']} post_id={$match_data['post_id']}" );

            try {
                $this->migrator->migrate( $match, $context );
            } catch ( \Throwable $e ) {
                self::log( "[{$run_id}] EXCEPTION: " . $e->getMessage() );
            }
        }
    }

    /**
     * Legacy handler for single-embed jobs already in the queue.
     */
    private function handle_single( array $match_data, array $context_data ): void {
        $context = Rewrite_Context::from_array( $context_data );
        $run_id  = $context->get_migration_run_id();

        if ( get_option( "livid_run_{$run_id}_cancelled" ) ) {
            return;
        }

        $match = Embed_Match::from_array( $match_data );

        try {
            $this->migrator->migrate( $match, $context );
        } catch ( \Throwable $e ) {
            self::log( "[{$run_id}] EXCEPTION: " . $e->getMessage() );
        }
    }

    private static function log( string $message ): void {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( '[Livid Migration] ' . $message );
        }
    }
}
