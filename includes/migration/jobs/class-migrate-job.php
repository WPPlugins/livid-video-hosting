<?php

namespace Livid\Migration\Jobs;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Embed_Match;
use Livid\Migration\Migrator;
use Livid\Migration\Rewrite_Context;

class Migrate_Job {

    public const HOOK = 'livid_migrate_embed';

    /** @var Migrator */
    private $migrator;

    /** @var array<int, string> Failures keyed by the input match index. */
    private $enqueue_failures = [];

    // The bundled Action Scheduler DB store accepts at most 8,000 JSON bytes.
    private const MAX_INLINE_ARGS_BYTES = 8000;

    public function __construct( Migrator $migrator ) {
        $this->migrator = $migrator;
    }

    public function register(): void {
        add_action( self::HOOK, [ $this, 'handle' ], 10, 2 );
    }

    /**
     * Schedule one job per post, grouping all embeds that target the same post.
     *
     * Calling this again for the same run (another manifest page) adds to the
     * embed total rather than resetting it, so the done/failed counters the
     * jobs increment keep lining up with one progress bar.
     *
     * @param Embed_Match[]     $matches  Embeds to migrate.
     * @param Rewrite_Context[] $contexts Parallel array of contexts (one per match).
     * @param string            $run_id   Migration run ID.
     */
    public function schedule_batch( array $matches, array $contexts, string $run_id ): void {
        $this->enqueue_failures = [];
        update_option( "livid_run_{$run_id}_status", 'migrating' );
        update_option(
            "livid_run_{$run_id}_embed_total",
            (int) get_option( "livid_run_{$run_id}_embed_total", 0 ) + count( $matches ),
            false
        );
        add_option( "livid_run_{$run_id}_embed_done", 0, '', false );
        add_option( "livid_run_{$run_id}_embed_failed", 0, '', false );

        $by_post = [];
        foreach ( $matches as $i => $match ) {
            $pid = $match->get_source_key();
            $by_post[ $pid ]['items'][] = [
                'match'   => $match->to_array(),
                'context' => $contexts[ $i ]->to_array(),
            ];
            $by_post[ $pid ]['indices'][] = $i;
        }

        foreach ( $by_post as $source => $group ) {
            try {
                $args = [ 'items' => $group['items'], 'run_id' => $run_id ];
                $encoded = wp_json_encode( $args );
                if ( ! is_string( $encoded ) ) {
                    throw new \RuntimeException( 'Migration job could not be encoded.' );
                }
                if ( strlen( $encoded ) > self::MAX_INLINE_ARGS_BYTES ) {
                    $digest = hash( 'sha256', $encoded );
                    $name = self::payload_option_name( $run_id, $digest );
                    // Retain immutable payloads with the run's backup/history
                    // records: completed or cancelled AS actions can be retried.
                    // They must not expire while a queued action references them.
                    if ( ! add_option( $name, $args, '', false ) && get_option( $name, null ) !== $args ) {
                        throw new \RuntimeException( 'Migration job payload could not be saved.' );
                    }
                    $args['items'] = [ 'payload_ref' => $name, 'sha256' => $digest,
                        'source_key' => $source, 'count' => count( $group['items'] ) ];
                }
                if ( ! \as_enqueue_async_action( self::HOOK, $args, "livid-migration-{$run_id}" ) ) {
                    throw new \RuntimeException( 'Migration job could not be queued.' );
                }
            } catch ( \Throwable $e ) {
                foreach ( $group['indices'] as $index ) {
                    $this->enqueue_failures[ $index ] = 'Migration job could not be queued. Retry this selection.';
                }
                self::increment_failure( $run_id, count( $group['items'] ) );
                self::log( "[{$run_id}] FAIL: could not enqueue source {$source}" );
            }
        }
    }

    /** @return array<int, string> Failures from the most recent schedule_batch. */
    public function get_enqueue_failures(): array {
        return $this->enqueue_failures;
    }

    private static function payload_option_name( string $run_id, string $digest ): string {
        return 'livid_queue_' . hash( 'sha256', $run_id . '\0' . $digest );
    }

    /** Resolve an immutable payload without accepting another run or source. */
    private static function load_payload( array $reference, string $run_id ): array {
        $digest = $reference['sha256'] ?? '';
        $name = $reference['payload_ref'] ?? '';
        if ( ! is_string( $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $digest )
            || $name !== self::payload_option_name( $run_id, $digest ) ) {
            throw new \RuntimeException( 'Invalid migration job payload reference.' );
        }
        $payload = get_option( $name, null );
        $encoded = wp_json_encode( $payload );
        if ( ! is_array( $payload ) || ! is_string( $encoded ) || ! hash_equals( $digest, hash( 'sha256', $encoded ) )
            || ( $payload['run_id'] ?? null ) !== $run_id || ! isset( $payload['items'] ) || ! is_array( $payload['items'] )
            || ! $payload['items'] || count( $payload['items'] ) !== ( $reference['count'] ?? null ) ) {
            throw new \RuntimeException( 'Migration job payload is missing or changed.' );
        }
        foreach ( $payload['items'] as $item ) {
            $match = Embed_Match::from_array( $item['match'] );
            $context = Rewrite_Context::from_array( $item['context'] );
            if ( $match->get_source_key() !== ( $reference['source_key'] ?? null ) || $context->get_migration_run_id() !== $run_id ) {
                throw new \RuntimeException( 'Migration job payload crosses source or run boundaries.' );
            }
        }
        return $payload['items'];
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

        if ( is_array( $items ) && isset( $items['payload_ref'] ) ) {
            try {
                $items = self::load_payload( $items, $run_id );
            } catch ( \Throwable $e ) {
                self::increment_failure( $run_id, max( 1, (int) ( $items['count'] ?? 1 ) ) );
                self::log( "[{$run_id}] FAIL: migration job payload unavailable or invalid" );
                return;
            }
        }

        foreach ( $items as $item ) {
            try {
                $match_data   = $item['match'];
                $context_data = $item['context'];
                $context      = Rewrite_Context::from_array( $context_data );
                $match        = Embed_Match::from_array( $match_data );

                self::log( "[{$run_id}] Processing embed_id={$match_data['embed_id']} type={$match_data['type']} post_id={$match_data['post_id']}" );
                $this->migrator->migrate( $match, $context );
            } catch ( \Throwable $e ) {
                self::log( "[{$run_id}] EXCEPTION: " . $e->getMessage() );
                self::increment_failure( $run_id );
            }
        }
    }

    /**
     * Legacy handler for single-embed jobs already in the queue.
     */
    private function handle_single( array $match_data, array $context_data ): void {
        $run_id = (string) ( $context_data['migration_run_id'] ?? 'unknown' );

        if ( get_option( "livid_run_{$run_id}_cancelled" ) ) {
            return;
        }

        try {
            $context = Rewrite_Context::from_array( $context_data );
            $match   = Embed_Match::from_array( $match_data );
            $this->migrator->migrate( $match, $context );
        } catch ( \Throwable $e ) {
            self::log( "[{$run_id}] EXCEPTION: " . $e->getMessage() );
            self::increment_failure( $run_id );
        }
    }

    private static function increment_failure( string $run_id, int $count = 1 ): void {
        $option = "livid_run_{$run_id}_embed_failed";
        $value  = (int) get_option( $option, 0 );
        update_option( $option, $value + $count, false );
    }

    private static function log( string $message ): void {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( '[Livid Migration] ' . $message );
        }
    }
}
