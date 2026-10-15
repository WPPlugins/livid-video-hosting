<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

use Livid\Config;
use Livid\Migration\Jobs\Migrate_Job;

/**
 * Receives a confirmed V2 selection from the Livid popup, one page at a time,
 * and stages it durably before the admin JS acknowledges the page.
 *
 * State per scan (run id), all non-autoloaded options:
 *
 *  - livid_transfer_{run}                      the transfer record: which
 *    transfer id is active, how many pages are in, whether it is complete,
 *    and whether replacement jobs have been scheduled.
 *  - livid_transfer_{run}_{transfer}_p{N}      one page of mappings, created
 *    with atomic add semantics and keyed by a content hash so a replayed page
 *    is recognised and a different page under the same number is refused.
 *  - livid_transfer_{run}_{transfer}_refs      every embed id accepted so far,
 *    so a ref can only be staged once per transfer.
 *
 * Nothing is rewritten until the final page is in and the unique mapping
 * count equals totalSelected. Completion is recorded together with a durable
 * intent to schedule, then an Action Scheduler action does the scheduling;
 * reconcile() repairs a crash between the two.
 */
final class Transfer_Receiver {

    public const SCHEDULE_HOOK = 'livid_v2_schedule_transfer';

    public const MAX_PAGE_ITEMS = 250;
    public const MAX_SELECTED   = 50000;

    /** Seconds a staging lock is honoured before it is considered abandoned. */
    private const LOCK_TTL = 60;

    /** @var Manifest_Builder */
    private $manifest_builder;

    /** @var Migrate_Job */
    private $migrate_job;

    /** @var Livid_Url_Validator */
    private $url_validator;

    /** @var callable(string): bool Whether replacement jobs already exist for a run. */
    private $job_probe;

    public function __construct(
        Manifest_Builder $manifest_builder,
        Migrate_Job $migrate_job,
        ?Livid_Url_Validator $url_validator = null,
        ?callable $job_probe = null
    ) {
        $this->manifest_builder = $manifest_builder;
        $this->migrate_job      = $migrate_job;
        $this->url_validator    = $url_validator ?? new Livid_Url_Validator( Config::migration_target_web_url() );
        $this->job_probe        = $job_probe ?? [ self::class, 'run_has_replacement_jobs' ];
    }

    /**
     * Stage one selection page. Returns only after the page is persisted.
     *
     * @param array $selection Items of {externalRef, lividUrl, lividPlayerUrl}.
     * @return array{status:string,page:int,pages_received:int,complete:bool}
     * @throws Transfer_Exception
     */
    public function stage(
        string $run_id,
        string $transfer_id,
        int $page,
        int $total_selected,
        bool $final_page,
        array $selection,
        int $user_id
    ): array {
        if ( ! self::is_uuid( $transfer_id ) ) {
            throw new Transfer_Exception( 'invalid_transfer', 'The transfer id is not valid.' );
        }
        if ( $page < 0 ) {
            throw new Transfer_Exception( 'invalid_page', 'The page number is not valid.' );
        }
        if ( $total_selected < 1 || $total_selected > self::MAX_SELECTED ) {
            throw new Transfer_Exception( 'invalid_page', 'totalSelected is out of range.' );
        }
        if ( count( $selection ) < 1 || count( $selection ) > self::MAX_PAGE_ITEMS ) {
            throw new Transfer_Exception( 'invalid_page', sprintf( 'A page must hold between 1 and %d mappings.', self::MAX_PAGE_ITEMS ) );
        }

        $index = self::scan_index( $run_id );
        if ( empty( $index ) ) {
            throw new Transfer_Exception( 'scan_not_found', 'We couldn\'t find that scan. Run a new search and try again.' );
        }
        if ( $total_selected > count( $index ) ) {
            throw new Transfer_Exception( 'invalid_page', 'totalSelected is larger than the scan.' );
        }

        $this->lock( $run_id );
        try {
            return $this->stage_locked( $run_id, $transfer_id, $page, $total_selected, $final_page, $selection, $user_id, $index );
        } finally {
            $this->unlock( $run_id );
        }
    }

    private function stage_locked(
        string $run_id,
        string $transfer_id,
        int $page,
        int $total_selected,
        bool $final_page,
        array $selection,
        int $user_id,
        array $index
    ): array {
        $record = $this->transfer( $run_id );

        if ( $record !== null && $record['transfer_id'] !== $transfer_id ) {
            if ( $record['status'] === 'complete' ) {
                throw new Transfer_Exception( 'scan_complete', 'This scan has already been sent to your site. Run a new search to migrate again.' );
            }
            // The popup was reopened and confirmed again: the earlier,
            // unfinished transfer is discarded, never mixed with this one.
            self::log( "[$run_id] discarding incomplete transfer {$record['transfer_id']} in favour of {$transfer_id}" );
            $this->discard_pages( $run_id, $record );
            $record = null;
        }

        if ( $record === null ) {
            if ( $page !== 0 ) {
                throw new Transfer_Exception( 'page_out_of_order', 'The first page of a transfer must be page 0.' );
            }
            $record = [
                'transfer_id'    => $transfer_id,
                'total_selected' => $total_selected,
                'pages_received' => 0,
                'status'         => 'staging',
                'scheduled'      => false,
                'user_id'        => $user_id,
                'started_at'     => gmdate( 'c' ),
            ];
        }

        if ( (int) $record['total_selected'] !== $total_selected ) {
            throw new Transfer_Exception( 'invalid_page', 'totalSelected changed during the transfer.' );
        }

        $hash = self::page_hash( $selection, $total_selected, $final_page );

        // A page already stored under this number: acknowledge an exact
        // repeat (a lost receipt), refuse anything else.
        if ( $page < (int) $record['pages_received'] ) {
            $stored = get_option( self::page_key( $run_id, $transfer_id, $page ), null );
            if ( is_array( $stored ) && hash_equals( (string) ( $stored['hash'] ?? '' ), $hash ) ) {
                return [
                    'status'         => 'replayed',
                    'page'           => $page,
                    'pages_received' => (int) $record['pages_received'],
                    'complete'       => $record['status'] === 'complete',
                ];
            }
            throw new Transfer_Exception( 'page_conflict', "Page {$page} was already received with different content." );
        }
        if ( $page > (int) $record['pages_received'] ) {
            throw new Transfer_Exception( 'page_out_of_order', sprintf( 'Expected page %d, got page %d.', (int) $record['pages_received'], $page ) );
        }
        if ( $record['status'] === 'complete' ) {
            throw new Transfer_Exception( 'scan_complete', 'This transfer is already complete.' );
        }

        // Validate every mapping before anything is written.
        $refs  = get_option( self::refs_key( $run_id, $transfer_id ), [] );
        $refs  = is_array( $refs ) ? $refs : [];
        $items = [];
        $seen  = [];
        foreach ( $selection as $i => $item ) {
            if ( ! is_array( $item ) || ! isset( $item['externalRef'] ) || ! is_string( $item['externalRef'] ) || $item['externalRef'] === '' ) {
                throw new Transfer_Exception( 'invalid_item', "Mapping {$i} has no externalRef." );
            }
            $ref = $item['externalRef'];
            try {
                $payload = $this->manifest_builder->decode_external_ref( $ref );
            } catch ( \Throwable $e ) {
                throw new Transfer_Exception( 'unknown_ref', "Mapping {$i} does not belong to this site." );
            }
            $embed_id = (string) $payload['embed_id'];
            if ( ! isset( $index[ $embed_id ] ) ) {
                throw new Transfer_Exception( 'unknown_ref', "Mapping {$i} does not belong to this scan." );
            }
            if ( isset( $seen[ $embed_id ] ) || isset( $refs[ $embed_id ] ) ) {
                throw new Transfer_Exception( 'duplicate_ref', "Mapping {$i} was already received in this transfer." );
            }
            try {
                $this->url_validator->validate_pair( $item['lividUrl'] ?? null, $item['lividPlayerUrl'] ?? null );
            } catch ( \Throwable $e ) {
                throw new Transfer_Exception( 'invalid_item', "Mapping {$i}: " . $e->getMessage() );
            }
            $seen[ $embed_id ] = true;
            $items[]           = [
                'embed_id'         => $embed_id,
                'livid_url'        => (string) $item['lividUrl'],
                'livid_player_url' => (string) $item['lividPlayerUrl'],
            ];
        }

        $unique_total = count( $refs ) + count( $items );
        if ( $unique_total > $total_selected ) {
            throw new Transfer_Exception( 'count_mismatch', 'More mappings were received than totalSelected.' );
        }
        if ( $final_page && $unique_total !== $total_selected ) {
            throw new Transfer_Exception( 'count_mismatch', sprintf( 'The final page arrived with %d of %d mappings.', $unique_total, $total_selected ) );
        }
        if ( ! $final_page && $unique_total === $total_selected ) {
            throw new Transfer_Exception( 'invalid_page', 'Every mapping has been received but the page is not marked final.' );
        }

        // Persist the page. add_option is atomic; if a concurrent duplicate
        // request won the race, accept it only if it stored the same content.
        $page_key = self::page_key( $run_id, $transfer_id, $page );
        $stored   = [ 'hash' => $hash, 'items' => $items, 'final' => $final_page ];
        if ( ! add_option( $page_key, $stored, '', false ) ) {
            $existing = get_option( $page_key, null );
            if ( ! is_array( $existing ) || ! hash_equals( (string) ( $existing['hash'] ?? '' ), $hash ) ) {
                throw new Transfer_Exception( 'storage_failed', 'The page could not be saved. Please try again.', true );
            }
        }
        if ( get_option( $page_key, null ) === null ) {
            throw new Transfer_Exception( 'storage_failed', 'The page could not be saved. Please try again.', true );
        }

        foreach ( $items as $item ) {
            $refs[ $item['embed_id'] ] = $page;
        }
        update_option( self::refs_key( $run_id, $transfer_id ), $refs, false );

        $record['pages_received'] = $page + 1;
        if ( $final_page ) {
            // Completion and the intent to schedule are one write, so a crash
            // after this point can only leave "complete but not scheduled",
            // which reconcile() and the scheduling action repair.
            $record['status']       = 'complete';
            $record['completed_at'] = gmdate( 'c' );
        }
        update_option( self::record_key( $run_id ), $record, false );

        if ( $final_page ) {
            // The run is now the site's to finish. Marking it migrating here,
            // before the scheduling action runs, means a reload of the admin
            // page resumes into progress polling rather than offering the
            // choose button again; the pending action keeps the progress
            // endpoint from reporting completion until jobs exist.
            update_option( "livid_run_{$run_id}_status", 'migrating' );
            $this->enqueue_schedule_action( $run_id, $transfer_id );
        }

        return [
            'status'         => $final_page ? 'complete' : 'staged',
            'page'           => $page,
            'pages_received' => (int) $record['pages_received'],
            'complete'       => $final_page,
        ];
    }

    /**
     * Action Scheduler handler: turn the staged transfer into replacement
     * jobs. Idempotent: a second run finds the jobs already scheduled.
     */
    public function schedule( string $run_id, string $transfer_id ): void {
        $record = $this->transfer( $run_id );
        if ( $record === null || $record['transfer_id'] !== $transfer_id || $record['status'] !== 'complete' ) {
            self::log( "[$run_id] schedule: no complete transfer {$transfer_id} to schedule" );
            return;
        }
        if ( ! empty( $record['scheduled'] ) ) {
            return;
        }
        if ( ( $this->job_probe )( $run_id ) ) {
            // Enqueued but the flag was never saved (crash after enqueue).
            $this->mark_scheduled( $run_id, $record );
            return;
        }

        $index    = self::scan_index( $run_id );
        $matches  = [];
        $contexts = [];
        for ( $p = 0; $p < (int) $record['pages_received']; $p++ ) {
            $stored = get_option( self::page_key( $run_id, $transfer_id, $p ), null );
            if ( ! is_array( $stored ) || ! isset( $stored['items'] ) ) {
                throw new \RuntimeException( esc_html( "Staged page {$p} of transfer {$transfer_id} is missing" ) );
            }
            foreach ( $stored['items'] as $item ) {
                $match_data = $index[ $item['embed_id'] ] ?? null;
                if ( $match_data === null ) {
                    continue;
                }
                $matches[]  = Embed_Match::from_array( $match_data );
                $contexts[] = new Rewrite_Context(
                    $item['livid_url'],
                    $item['livid_player_url'],
                    $run_id,
                    (int) ( $record['user_id'] ?? 0 )
                );
            }
        }

        if ( ! empty( $matches ) ) {
            $this->migrate_job->schedule_batch( $matches, $contexts, $run_id );
        } else {
            update_option( "livid_run_{$run_id}_status", 'migrating' );
        }
        update_option( 'livid_active_run_id', $run_id );
        $this->mark_scheduled( $run_id, $record );
        self::log( "[$run_id] scheduled " . count( $matches ) . " replacements from transfer {$transfer_id}" );
    }

    /**
     * Repair a crash between recording completion and scheduling: called from
     * the admin page and its progress polling.
     */
    public function reconcile( string $run_id ): void {
        $record = $this->transfer( $run_id );
        if ( $record === null || $record['status'] !== 'complete' || ! empty( $record['scheduled'] ) ) {
            return;
        }
        if ( ( $this->job_probe )( $run_id ) ) {
            $this->mark_scheduled( $run_id, $record );
            return;
        }
        if ( ! self::schedule_action_pending( $run_id, $record['transfer_id'] ) ) {
            self::log( "[$run_id] reconcile: re-enqueueing schedule action for transfer {$record['transfer_id']}" );
            $this->enqueue_schedule_action( $run_id, $record['transfer_id'] );
        }
    }

    /** The transfer record for a run, or null when none has started. */
    public function transfer( string $run_id ): ?array {
        $record = get_option( self::record_key( $run_id ), null );
        return is_array( $record ) && isset( $record['transfer_id'] ) ? $record : null;
    }

    /** Drop all staging for a run, complete or not. Used on cancel and rescan. */
    public function discard( string $run_id ): void {
        $record = $this->transfer( $run_id );
        if ( $record !== null ) {
            $this->discard_pages( $run_id, $record );
        }
        delete_option( self::record_key( $run_id ) );
    }

    // ── Internals ───────────────────────────────────────────────────

    private function discard_pages( string $run_id, array $record ): void {
        $transfer_id = (string) $record['transfer_id'];
        for ( $p = 0; $p < (int) ( $record['pages_received'] ?? 0 ); $p++ ) {
            delete_option( self::page_key( $run_id, $transfer_id, $p ) );
        }
        delete_option( self::refs_key( $run_id, $transfer_id ) );
        delete_option( self::record_key( $run_id ) );
    }

    private function mark_scheduled( string $run_id, array $record ): void {
        $record['scheduled']    = true;
        $record['scheduled_at'] = gmdate( 'c' );
        update_option( self::record_key( $run_id ), $record, false );
    }

    private function enqueue_schedule_action( string $run_id, string $transfer_id ): void {
        \as_enqueue_async_action(
            self::SCHEDULE_HOOK,
            [ 'run_id' => $run_id, 'transfer_id' => $transfer_id ],
            "livid-migration-{$run_id}"
        );
    }

    private static function schedule_action_pending( string $run_id, string $transfer_id ): bool {
        if ( ! function_exists( 'as_has_scheduled_action' ) ) {
            return false;
        }
        return (bool) \as_has_scheduled_action(
            self::SCHEDULE_HOOK,
            [ 'run_id' => $run_id, 'transfer_id' => $transfer_id ],
            "livid-migration-{$run_id}"
        );
    }

    /** Default job probe: any replacement action, in any state, for this run. */
    public static function run_has_replacement_jobs( string $run_id ): bool {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return false;
        }
        $ids = \as_get_scheduled_actions( [
            'hook'     => Migrate_Job::HOOK,
            'group'    => "livid-migration-{$run_id}",
            'per_page' => 1,
        ], 'ids' );
        return ! empty( $ids );
    }

    /**
     * @return array<string, array> Scan matches keyed by embed id.
     */
    private static function scan_index( string $run_id ): array {
        $index = [];
        foreach ( Scan_Results::all( $run_id ) as $match ) {
            if ( isset( $match['embed_id'] ) ) {
                $index[ (string) $match['embed_id'] ] = $match;
            }
        }
        return $index;
    }

    private static function page_hash( array $selection, int $total_selected, bool $final_page ): string {
        $canonical = [];
        foreach ( $selection as $item ) {
            $canonical[] = [
                (string) ( $item['externalRef'] ?? '' ),
                (string) ( $item['lividUrl'] ?? '' ),
                (string) ( $item['lividPlayerUrl'] ?? '' ),
            ];
        }
        return hash( 'sha256', wp_json_encode( [ $total_selected, $final_page, $canonical ] ) );
    }

    private function lock( string $run_id ): void {
        $key = "livid_transfer_lock_{$run_id}";
        $now = time();
        if ( add_option( $key, $now, '', false ) ) {
            return;
        }
        $held = (int) get_option( $key, 0 );
        if ( $held > 0 && $now - $held > self::LOCK_TTL ) {
            update_option( $key, $now, false );
            return;
        }
        throw new Transfer_Exception( 'busy', 'Another page is being saved. Please try again in a moment.', true );
    }

    private function unlock( string $run_id ): void {
        delete_option( "livid_transfer_lock_{$run_id}" );
    }

    private static function is_uuid( string $value ): bool {
        return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value ) === 1;
    }

    private static function record_key( string $run_id ): string {
        return "livid_transfer_{$run_id}";
    }

    private static function page_key( string $run_id, string $transfer_id, int $page ): string {
        return "livid_transfer_{$run_id}_{$transfer_id}_p{$page}";
    }

    private static function refs_key( string $run_id, string $transfer_id ): string {
        return "livid_transfer_{$run_id}_{$transfer_id}_refs";
    }

    private static function log( string $message ): void {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( '[Livid Migration] ' . $message );
        }
    }
}
