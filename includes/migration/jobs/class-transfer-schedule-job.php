<?php

namespace Livid\Migration\Jobs;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Transfer_Receiver;

/**
 * Action Scheduler hook that turns a completed V2 transfer into replacement
 * jobs. Enqueued by Transfer_Receiver when the final page is staged; re-run
 * by reconcile() if it never executed.
 */
final class Transfer_Schedule_Job {

    /** @var Transfer_Receiver */
    private $receiver;

    public function __construct( Transfer_Receiver $receiver ) {
        $this->receiver = $receiver;
    }

    public function register(): void {
        add_action( Transfer_Receiver::SCHEDULE_HOOK, [ $this, 'handle' ], 10, 2 );
    }

    public function handle( $run_id, $transfer_id = null ): void {
        // Action Scheduler passes named args positionally in registration order.
        if ( is_array( $run_id ) ) {
            $transfer_id = $run_id['transfer_id'] ?? null;
            $run_id      = $run_id['run_id'] ?? null;
        }
        if ( ! is_string( $run_id ) || ! is_string( $transfer_id ) ) {
            return;
        }
        $this->receiver->schedule( $run_id, $transfer_id );
    }
}
