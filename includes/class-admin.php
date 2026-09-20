<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Livid_Client;
use Livid\Migration\Manifest_Builder;
use Livid\Migration\Pickup_Exception;
use Livid\Migration\Scanner;
use Livid\Migration\Selection_Processor;
use Livid\Migration\Jobs\Scan_Job;

final class Admin {

    /** @var Scanner */
    private $scanner;

    /** @var Scan_Job */
    private $scan_job;

    /** @var Manifest_Builder */
    private $manifest_builder;

    /** @var Livid_Client */
    private $livid_client;

    /** @var Selection_Processor */
    private $selection_processor;

    public function __construct(
        Scanner $scanner,
        Manifest_Builder $manifest_builder,
        Livid_Client $livid_client,
        Selection_Processor $selection_processor
    ) {
        $this->scanner             = $scanner;
        $this->scan_job            = new Scan_Job( $scanner );
        $this->manifest_builder    = $manifest_builder;
        $this->livid_client        = $livid_client;
        $this->selection_processor = $selection_processor;

        add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );

        $this->register_ajax_handlers();
    }

    public function add_admin_menu(): void {
        add_options_page(
            'Livid Settings',
            'Livid',
            'manage_options',
            'livid',
            [ $this, 'admin_page' ]
        );
    }

    public function enqueue_scripts( string $hook ): void {
        if ( $hook !== 'settings_page_livid' ) {
            return;
        }

        wp_enqueue_script(
            'livid-admin',
            LIVID_PLUGIN_URL . 'assets/js/livid-admin.js',
            [ 'jquery' ],
            LIVID_VERSION,
            true
        );

        wp_enqueue_style(
            'livid-admin',
            LIVID_PLUGIN_URL . 'assets/css/livid-admin.css',
            [],
            LIVID_VERSION
        );

        wp_localize_script( 'livid-admin', 'livid_admin', [
            'ajax_url'      => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'livid_admin_nonce' ),
            'livid_web_url' => Config::web_url(),
            'popup_url'     => Config::popup_url(),
        ] );
    }

    public function admin_page(): void {
        $active_run = $this->get_active_run();
        $run_id     = (string) ( ( $active_run ?? [] )['run_id'] ?? '' );
        $run_status = (string) ( ( $active_run ?? [] )['status'] ?? '' );
        $show_progress = $active_run && in_array( $run_status, [ 'scanning', 'migrating' ], true );
        $has_pending_resume = $this->has_pending_resume();
        ?>
        <div class="wrap">
            <h1>Livid</h1>

            <div class="livid-header">
                <div class="livid-logo">
                    <h2>Livid</h2>
                </div>
                <div class="livid-oembed-status">
                    <p class="description">
                        Paste a livid.com link in the editor and the video appears automatically.
                    </p>
                </div>
            </div>

            <div class="livid-migration-section">
                <h2>Move from Vimeo</h2>

                <div class="livid-scope-notice">
                    <p><strong>What we check:</strong> We look for Vimeo in post and page content, supported Elementor/WPBakery/Bricks data, and LearnDash lesson/topic video progression. We don&rsquo;t look in sidebars, footers, options, or other custom fields—if you use those, you may need to update them yourself.</p>
                </div>

                <div
                    class="livid-progress-section"
                    data-run-id="<?php echo esc_attr( $run_id ); ?>"
                    data-run-status="<?php echo esc_attr( $run_status ); ?>"
                    style="<?php echo $show_progress ? '' : 'display: none;'; ?>"
                >
                    <div class="livid-progress-bar-container">
                        <div class="livid-progress-bar" style="width: 0%"></div>
                    </div>
                    <p class="livid-progress-text">Checking progress&hellip;</p>
                    <button type="button" class="button livid-cancel-btn" id="livid-cancel-btn">Stop</button>
                </div>

                <div class="livid-pre-migration" <?php echo $active_run ? 'style="display:none"' : ''; ?>>
                    <p>We&rsquo;ll look for Vimeo across supported content and integrations. Then you can pick which videos to use from Livid.</p>

                    <?php if ( function_exists( 'acf_get_field_groups' ) ) : ?>
                    <div class="livid-acf-optin">
                        <label>
                            <input type="checkbox" id="livid-acf-fields" />
                            Also check ACF custom fields (advanced)
                        </label>

                        <div id="livid-acf-warning" class="notice notice-warning inline" style="display:none;">
                            <p><strong>Read this first.</strong> This changes the value stored in your ACF fields from a Vimeo reference to the Livid equivalent. It does <strong>not</strong> control how your theme or plugins display those fields &mdash; a Livid URL or ID may not behave the way the Vimeo one did. Try it on a staging copy first and check your pages afterwards. Every change is backed up and can be rolled back.</p>
                            <p class="description">We match Vimeo links in text, textarea, URL, oEmbed, and number fields. Nested fields (repeater, flexible content, groups) and options pages aren&rsquo;t covered yet.</p>
                            <p>
                                <label>
                                    <input type="checkbox" id="livid-acf-bare-ids" />
                                    Also match bare video IDs (plain numbers like <code>123456789</code>)
                                </label>
                                <br />
                                <span class="description">Turn this on only if you store raw Vimeo IDs in fields. Numbers that don&rsquo;t match a video in your Livid library are ignored.</span>
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="livid-action-buttons">
                        <button type="button" class="button button-primary" id="livid-scan-btn">
                            Find Vimeo videos
                        </button>
                        <?php if ( $has_pending_resume ) : ?>
                            <button type="button" class="button" id="livid-resume-btn">
                                Continue where I left off
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="livid-scan-results" class="livid-results" style="display: none;">
                    <div class="livid-results-toolbar" id="livid-scan-results-toolbar" style="display: none;">
                        <button type="button" class="button" id="livid-results-rescan-btn">Search again</button>
                    </div>
                    <div id="livid-scan-summary"></div>
                    <div id="livid-advisory"></div>
                    <div id="livid-scan-warnings"></div>
                    <div id="livid-migrate-actions" style="display: none;">
                        <button type="button" class="button button-primary" id="livid-migrate-btn">
                            Choose videos in Livid
                        </button>
                    </div>
                </div>

                <div class="livid-migration-complete" id="livid-migration-complete" style="display: none;">
                    <h3>All set</h3>
                    <p id="livid-migration-stats"></p>
                    <p id="livid-migration-notice" class="description"></p>
                    <button type="button" class="button" id="livid-rescan-btn">Scan again</button>
                </div>

                <div id="livid-loading" class="livid-loading" style="display: none;">
                    <div class="spinner is-active"></div>
                    <span id="livid-loading-text">Working&hellip;</span>
                </div>

                <div id="livid-error" class="notice notice-error inline" style="display: none;">
                    <p id="livid-error-text"></p>
                </div>
            </div>

            <div class="livid-diagnostics-section">
                <h2>Need help? Send us a diagnostics report</h2>
                <p class="description">
                    If some of your Vimeo videos aren&rsquo;t being found, click below to download a report
                    that shows us where every Vimeo reference lives on your site (including page builders,
                    widgets, custom fields, and other plugins&rsquo; data). Email the downloaded file to
                    support and we&rsquo;ll take a look.
                </p>
                <p class="description">
                    <strong>What&rsquo;s in it:</strong> your WordPress/PHP versions, the list of active
                    plugins, and the names of database tables that mention &ldquo;vimeo&rdquo; &mdash; with
                    short excerpts around each match, plus a few longer excerpts of the embed code itself so
                    we can build the fix. It does <strong>not</strong> include full post content, passwords,
                    or customer data, it only reads your database (no changes are made), and nothing is sent
                    anywhere until you choose to email the file.
                </p>
                <p>
                    <a class="button" href="<?php echo esc_url( Diagnostics::download_url() ); ?>">
                        Download diagnostics report
                    </a>
                </p>
            </div>
        </div>
        <?php
    }

    // ── AJAX handlers ─────────────────────────────────────────────────────

    private function register_ajax_handlers(): void {
        add_action( 'wp_ajax_livid_start_scan', [ $this, 'ajax_start_scan' ] );
        add_action( 'wp_ajax_livid_scan_progress', [ $this, 'ajax_scan_progress' ] );
        add_action( 'wp_ajax_livid_scan_results', [ $this, 'ajax_scan_results' ] );
        add_action( 'wp_ajax_livid_get_manifest', [ $this, 'ajax_get_manifest' ] );
        add_action( 'wp_ajax_livid_pickup_selection', [ $this, 'ajax_pickup_selection' ] );
        add_action( 'wp_ajax_livid_migration_progress', [ $this, 'ajax_migration_progress' ] );
        add_action( 'wp_ajax_livid_cancel_migration', [ $this, 'ajax_cancel_migration' ] );
    }

    public function ajax_start_scan(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        if ( $this->get_active_run() ) {
            wp_send_json_error( [ 'message' => 'A move is already in progress. Wait for it to finish, or stop it first.' ], 409 );
        }

        // ACF is an opt-in add-on to the main scan, ticked in the UI.
        $acf_fields = self::read_request_string( 'acf_fields' ) === '1'
            && function_exists( 'acf_get_field_groups' );
        $bare_ids   = self::read_request_string( 'bare_ids' ) === '1';
        update_option( \Livid\Migration\Strategies\Acf_Field_Strategy::OPTION_ACF_ENABLED, $acf_fields ? 1 : 0 );
        update_option( \Livid\Migration\Strategies\Acf_Field_Strategy::OPTION_BARE_IDS, ( $acf_fields && $bare_ids ) ? 1 : 0 );

        $run_id = wp_generate_uuid4();
        update_option( 'livid_active_run_id', $run_id );
        $this->scan_job->schedule( $run_id );
        $this->dispatch_queue();

        wp_send_json_success( [ 'run_id' => $run_id ] );
    }

    public function ajax_scan_progress(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $status = get_option( "livid_run_{$run_id}_status", 'unknown' );
        $group  = "livid-migration-{$run_id}";

        $this->dispatch_queue();

        $pending  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 0 ], 'ids' );
        $complete = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_COMPLETE, 'per_page' => 0 ], 'ids' );
        $failed   = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_FAILED, 'per_page' => 0 ], 'ids' );
        $running  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_RUNNING, 'per_page' => 0 ], 'ids' );

        wp_send_json_success( [
            'status'   => $status,
            'pending'  => count( $pending ),
            'complete' => count( $complete ),
            'failed'   => count( $failed ),
            'running'  => count( $running ),
            'total'    => count( $pending ) + count( $complete ) + count( $failed ) + count( $running ),
        ] );
    }

    public function ajax_scan_results(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $results  = get_option( "livid_scan_{$run_id}", [] );
        $warnings = get_option( "livid_scan_{$run_id}_warnings", [] );

        wp_send_json_success( [
            'matches'  => $results,
            'warnings' => $warnings,
        ] );
    }

    /**
     * Build the manifest from stored scan results. Called by JS before opening the popup.
     */
    public function ajax_get_manifest(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $results = get_option( "livid_scan_{$run_id}", [] );
        if ( empty( $results ) ) {
            wp_send_json_error( [ 'message' => 'We couldn\'t find the scan. Run a new search and try again.' ], 404 );
        }

        $target_env = $this->target_env_for_migration();

        $site_context = [
            'displayName'    => get_bloginfo( 'name' ) . ' (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
            'siteIdentifier' => wp_parse_url( home_url(), PHP_URL_HOST ),
        ];

        $manifest = $this->manifest_builder->build( $results, $site_context );
        $manifest['targetEnv'] = $target_env;

        wp_send_json_success( [ 'manifest' => $manifest ] );
    }

    /**
     * Receive {sessionId, pickupToken} from the popup, call Livid's /pickup,
     * validate external_refs, and enqueue migration jobs.
     */
    public function ajax_pickup_selection(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $session_id   = self::read_request_string( 'session_id' );
        $pickup_token = self::read_request_string( 'pickup_token' );

        if ( empty( $session_id ) || empty( $pickup_token ) ) {
            wp_send_json_error( [ 'message' => 'Something didn\'t come through. Close the Livid window and try again from this page.' ], 400 );
        }

        try {
            $pickup_response = $this->livid_client->pickup_selection( $session_id, $pickup_token );
        } catch ( Pickup_Exception $e ) {
            $code = $e->get_status_code();
            if ( $code === 401 ) {
                wp_send_json_error( [
                    'message' => 'That step timed out. Open the Livid window again from the button on this page.',
                    'code'    => 'token_expired',
                ], 401 );
            }
            if ( $code === 410 ) {
                wp_send_json_error( [
                    'message' => 'This no longer works. Start a new search on this page.',
                    'code'    => 'session_expired',
                ], 410 );
            }
            wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
        }

        $result = $this->selection_processor->process(
            $pickup_response,
            get_current_user_id()
        );

        if ( $result['queued_count'] === 0 ) {
            wp_send_json_error( [
                'message' => 'None of the selected videos could be safely queued. No WordPress content was changed; run a new search and try again.',
                'dropped' => $result['dropped'],
            ], 422 );
        }

        update_option( 'livid_active_run_id', $result['run_id'] );
        $this->dispatch_queue();

        wp_send_json_success( $result );
    }

    public function ajax_migration_progress(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $status = get_option( "livid_run_{$run_id}_status", 'unknown' );
        $group  = "livid-migration-{$run_id}";

        $this->dispatch_queue();

        $jobs_pending  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 0 ], 'ids' );
        $jobs_running  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_RUNNING, 'per_page' => 0 ], 'ids' );

        if ( count( $jobs_pending ) === 0 && count( $jobs_running ) === 0 && $status === 'migrating' ) {
            update_option( "livid_run_{$run_id}_status", 'complete' );
            delete_option( 'livid_active_run_id' );
            $status = 'complete';
        }

        $embed_total = (int) get_option( "livid_run_{$run_id}_embed_total", 0 );
        $embed_done  = (int) get_option( "livid_run_{$run_id}_embed_done", 0 );
        $embed_fail  = (int) get_option( "livid_run_{$run_id}_embed_failed", 0 );
        $dropped     = (int) get_option( "livid_run_{$run_id}_dropped", 0 );

        wp_send_json_success( [
            'status'   => $status,
            'complete' => $embed_done,
            'failed'   => $embed_fail + $dropped,
            'dropped'  => $dropped,
            'total'    => $embed_total + $dropped,
        ] );
    }

    public function ajax_cancel_migration(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        update_option( "livid_run_{$run_id}_status", 'cancelled' );
        update_option( "livid_run_{$run_id}_cancelled", true );
        delete_option( 'livid_active_run_id' );

        wp_send_json_success( [ 'cancelled' => true ] );
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    /**
     * Which Livid host URLs to use in the manifest (affects stub/pickup URL choice).
     * Set via update_option( 'livid_target_env', 'production' | 'staging' ), default production.
     */
    private function target_env_for_migration(): string {
        return Config::migration_target_env();
    }

    private function dispatch_queue(): void {
        if ( class_exists( \ActionScheduler_QueueRunner::class ) ) {
            \ActionScheduler_QueueRunner::instance()->run();
        }
    }

    private function get_active_run(): ?array {
        $run_id = get_option( 'livid_active_run_id' );
        if ( empty( $run_id ) ) {
            return null;
        }

        $status = get_option( "livid_run_{$run_id}_status", 'unknown' );

        if ( in_array( $status, [ 'complete', 'cancelled', 'unknown' ], true ) ) {
            delete_option( 'livid_active_run_id' );
            return null;
        }

        return [
            'run_id' => $run_id,
            'status' => $status,
        ];
    }

    /**
     * Check whether the user might have a confirmed-but-unpicked-up session on Livid.
     * This is a hint for the UI — the actual check happens in the popup.
     */
    private function has_pending_resume(): bool {
        return (bool) get_option( 'livid_has_pending_session', false );
    }

    /**
     * Read a sanitized, unslashed string from $_POST then $_GET.
     *
     * Callers MUST call check_ajax_referer() and a capability check before invoking this.
     */
    private static function read_request_string( string $key ): string {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
        if ( isset( $_POST[ $key ] ) ) {
            return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
        }
        if ( isset( $_GET[ $key ] ) ) {
            return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
        }
        // phpcs:enable
        return '';
    }
}
