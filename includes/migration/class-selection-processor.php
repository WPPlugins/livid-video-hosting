<?php

namespace Livid\Migration;

use Livid\Config;
use Livid\Migration\Jobs\Migrate_Job;

final class Selection_Processor {

    /** @var Manifest_Builder */
    private $manifest_builder;

    /** @var Strategy_Registry */
    private $strategies;

    /** @var Migrate_Job */
    private $migrate_job;

    /** @var Livid_Url_Validator */
    private $url_validator;

    public function __construct(
        Manifest_Builder $manifest_builder,
        Strategy_Registry $strategies,
        Migrate_Job $migrate_job,
        ?Livid_Url_Validator $url_validator = null
    ) {
        $this->manifest_builder = $manifest_builder;
        $this->strategies       = $strategies;
        $this->migrate_job      = $migrate_job;
        $this->url_validator    = $url_validator ?? new Livid_Url_Validator( Config::migration_target_web_url() );
    }

    /**
     * Validate the pickup response, reconstruct matches, and enqueue AS jobs.
     *
     * When a run id is supplied (the scan run, when Livid hands selections back
     * one manifest page at a time) jobs and counters are added to that run so
     * every page reports into one progress bar. Without one, a fresh run id is
     * generated as before.
     *
     * @param array       $pickup_response The decoded JSON from Livid's /pickup endpoint.
     * @param int         $user_id         The WP user who initiated the migration.
     * @param string|null $run_id          Existing run to add this selection to.
     * @return array{run_id: string, queued_count: int, dropped: array}
     */
    public function process( array $pickup_response, int $user_id, ?string $run_id = null ): array {
        $run_id  = ( $run_id === null || $run_id === '' ) ? wp_generate_uuid4() : $run_id;
        $queued  = 0;
        $dropped = [];

        $matches_to_enqueue  = [];
        $contexts_to_enqueue = [];
        $refs_to_enqueue     = [];
        $enqueue_failures    = [];
        $seen_refs           = [];

        $selection = $pickup_response['selection'] ?? [];
        if ( ! is_array( $selection ) ) {
            $selection = [];
        }

        foreach ( $selection as $item ) {
            try {
                if ( ! is_array( $item ) ) {
                    throw new \RuntimeException( 'Malformed selection item' );
                }
                if ( ! isset( $item['externalRef'] ) || ! is_string( $item['externalRef'] ) || $item['externalRef'] === '' ) {
                    throw new \RuntimeException( 'Missing externalRef' );
                }
                if ( isset( $seen_refs[ $item['externalRef'] ] ) ) {
                    throw new \RuntimeException( 'Duplicate externalRef' );
                }

                $this->url_validator->validate_pair(
                    $item['lividUrl'] ?? null,
                    $item['lividPlayerUrl'] ?? null
                );

                $payload = $this->manifest_builder->decode_external_ref( $item['externalRef'] );
                self::validate_payload( $payload );

                // Custom-table sources are checked by their worker against the
                // current row. Never resolve a grid ID through WordPress posts.
                if ( $payload['embed_type'] !== 'essential_grid' && ! get_post( $payload['post_id'] ) ) {
                    throw new \RuntimeException( 'Post no longer exists' );
                }

                $this->strategies->get( $payload['embed_type'] );

                $match = new Embed_Match(
                    $payload['embed_id'],
                    (int) $payload['post_id'],
                    $payload['embed_type'],
                    $payload['vimeo_id'],
                    $payload['locator'],
                    []
                );

                $context = new Rewrite_Context(
                    $item['lividUrl'] ?? '',
                    $item['lividPlayerUrl'] ?? '',
                    $run_id,
                    $user_id
                );

                $seen_refs[ $item['externalRef'] ] = true;
                $matches_to_enqueue[]  = $match;
                $contexts_to_enqueue[] = $context;
                $refs_to_enqueue[]     = $item['externalRef'];
                $queued++;
            } catch ( \Throwable $e ) {
                $dropped[] = [
                    'externalRef' => is_array( $item ) && isset( $item['externalRef'] )
                        ? $item['externalRef']
                        : '(missing)',
                    'reason'      => $e->getMessage(),
                ];
            }
        }

        if ( ! empty( $matches_to_enqueue ) ) {
            $this->migrate_job->schedule_batch( $matches_to_enqueue, $contexts_to_enqueue, $run_id );
            foreach ( $this->migrate_job->get_enqueue_failures() as $index => $reason ) {
                --$queued;
                $enqueue_failures[] = [ 'externalRef' => $refs_to_enqueue[ $index ], 'reason' => $reason ];
            }

            $previous_items = get_option( "livid_run_{$run_id}_dropped_items", [] );
            $previous_items = is_array( $previous_items ) ? $previous_items : [];
            update_option(
                "livid_run_{$run_id}_dropped",
                (int) get_option( "livid_run_{$run_id}_dropped", 0 ) + count( $dropped ),
                false
            );
            update_option( "livid_run_{$run_id}_dropped_items", array_merge( $previous_items, $dropped ), false );
        }

        return [
            'run_id'       => $run_id,
            'queued_count' => $queued,
            'dropped'      => $dropped,
            // Already counted in embed_failed; do not double-count as dropped.
            'enqueue_failures' => $enqueue_failures,
        ];
    }

    /**
     * Validate every signed field before constructing typed migration DTOs.
     *
     * @throws \RuntimeException On malformed signed payload data.
     */
    private static function validate_payload( array $payload ): void {
        if ( ! isset( $payload['embed_id'] ) || ! is_string( $payload['embed_id'] ) || $payload['embed_id'] === '' ) {
            throw new \RuntimeException( 'Malformed embed ID' );
        }
        if ( ! isset( $payload['embed_type'] ) || ! is_string( $payload['embed_type'] ) || $payload['embed_type'] === '' ) {
            throw new \RuntimeException( 'Malformed embed type' );
        }
        if ( ! isset( $payload['vimeo_id'] ) || ! is_string( $payload['vimeo_id'] ) || preg_match( '/^\d+$/', $payload['vimeo_id'] ) !== 1 ) {
            throw new \RuntimeException( 'Malformed Vimeo ID' );
        }
        if ( ! isset( $payload['locator'] ) || ! is_array( $payload['locator'] ) ) {
            throw new \RuntimeException( 'Malformed embed locator' );
        }
        if ( ! isset( $payload['post_id'] ) || ! Embed_Match::valid_source_identity( $payload['post_id'], $payload['embed_type'], $payload['locator'] ) ) {
            throw new \RuntimeException( 'Malformed source identity' );
        }
    }
}
