<?php

namespace Livid\Migration;

use Livid\Migration\Jobs\Migrate_Job;

final class Selection_Processor {

    /** @var Manifest_Builder */
    private $manifest_builder;

    /** @var Strategy_Registry */
    private $strategies;

    /** @var Migrate_Job */
    private $migrate_job;

    public function __construct(
        Manifest_Builder $manifest_builder,
        Strategy_Registry $strategies,
        Migrate_Job $migrate_job
    ) {
        $this->manifest_builder = $manifest_builder;
        $this->strategies       = $strategies;
        $this->migrate_job      = $migrate_job;
    }

    /**
     * Validate the pickup response, reconstruct matches, and enqueue AS jobs.
     *
     * @param array $pickup_response The decoded JSON from Livid's /pickup endpoint.
     * @param int   $user_id         The WP user who initiated the migration.
     * @return array{run_id: string, queued_count: int, dropped: array}
     */
    public function process( array $pickup_response, int $user_id ): array {
        $run_id  = wp_generate_uuid4();
        $queued  = 0;
        $dropped = [];

        $matches_to_enqueue  = [];
        $contexts_to_enqueue = [];

        foreach ( $pickup_response['selection'] as $item ) {
            try {
                $payload = $this->manifest_builder->decode_external_ref( $item['externalRef'] );

                $post = get_post( $payload['post_id'] );
                if ( ! $post ) {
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

                $matches_to_enqueue[]  = $match;
                $contexts_to_enqueue[] = $context;
                $queued++;
            } catch ( \Throwable $e ) {
                $dropped[] = [
                    'externalRef' => $item['externalRef'] ?? '(missing)',
                    'reason'      => $e->getMessage(),
                ];
            }
        }

        if ( ! empty( $matches_to_enqueue ) ) {
            $this->migrate_job->schedule_batch( $matches_to_enqueue, $contexts_to_enqueue, $run_id );
        }

        return [
            'run_id'       => $run_id,
            'queued_count' => $queued,
            'dropped'      => $dropped,
        ];
    }
}
