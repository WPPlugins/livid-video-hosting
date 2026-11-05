<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Livid_Client;
use Livid\Migration\Manifest_Builder;
use Livid\Migration\Manifest_Page_Server;
use Livid\Migration\Manifest_Pager;
use Livid\Migration\Pickup_Exception;
use Livid\Migration\Scan_Results;
use Livid\Migration\Scanner;
use Livid\Migration\Selection_Processor;
use Livid\Migration\Transfer_Exception;
use Livid\Migration\Transfer_Receiver;
use Livid\Migration\Jobs\Scan_Job;

final class Admin {

    /** @var Scanner */
    private $scanner;

    /** @var Scan_Job */
    private $scan_job;

    /** @var Manifest_Builder */
    private $manifest_builder;

    /** @var Manifest_Pager */
    private $pager;

    /** @var Livid_Client */
    private $livid_client;

    /** @var Selection_Processor */
    private $selection_processor;

    /** @var Manifest_Page_Server */
    private $page_server;

    /** @var Transfer_Receiver */
    private $transfer_receiver;

    public function __construct(
        Scanner $scanner,
        Manifest_Builder $manifest_builder,
        Livid_Client $livid_client,
        Selection_Processor $selection_processor,
        Transfer_Receiver $transfer_receiver
    ) {
        $this->scanner             = $scanner;
        $this->scan_job            = new Scan_Job( $scanner );
        $this->manifest_builder    = $manifest_builder;
        $this->pager               = new Manifest_Pager( $manifest_builder );
        $this->page_server         = new Manifest_Page_Server( $manifest_builder );
        $this->livid_client        = $livid_client;
        $this->selection_processor = $selection_processor;
        $this->transfer_receiver   = $transfer_receiver;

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
            Assets::version( 'assets/js/livid-admin.js' ),
            true
        );

        wp_enqueue_style(
            'livid-admin',
            LIVID_PLUGIN_URL . 'assets/css/livid-admin.css',
            [],
            Assets::version( 'assets/css/livid-admin.css' )
        );

        wp_localize_script( 'livid-admin', 'livid_admin', [
            'ajax_url'      => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'livid_admin_nonce' ),
            'livid_web_url' => Config::web_url(),
            'popup_url'     => Config::popup_url(),
            'popup_v2_url'  => Config::popup_v2_url(),
            'plugin_version' => LIVID_VERSION,
        ] );
    }

    public function admin_page(): void {
        $active_run = $this->get_active_run();
        $run_id     = (string) ( ( $active_run ?? [] )['run_id'] ?? '' );
        $run_status = (string) ( ( $active_run ?? [] )['status'] ?? '' );
        $show_progress = $active_run && in_array( $run_status, [ 'scanning', 'migrating' ], true );
        $has_pending_resume = $this->has_pending_resume();
        $last_run = (string) get_option( 'livid_last_completed_run_id', '' );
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

                <?php if ( $last_run !== '' && get_option( "livid_run_{$last_run}_status" ) === 'complete' ) : ?>
                    <details class="livid-last-migration">
                        <summary>Previous migration result</summary>
                        <p><?php echo esc_html( sprintf( '%d video placements updated; %d need attention.',
                            (int) get_option( "livid_run_{$last_run}_embed_done", 0 ),
                            (int) get_option( "livid_run_{$last_run}_embed_failed", 0 )
                                + (int) get_option( "livid_run_{$last_run}_embed_conflict", 0 )
                                + (int) get_option( "livid_run_{$last_run}_dropped", 0 )
                        ) ); ?></p>
                        <ul><?php foreach ( $this->conflict_items( $last_run ) as $item ) : ?>
                            <li><?php echo esc_html( $item['title'] . ': ' . $item['reason'] ); ?></li>
                        <?php endforeach; ?></ul>
                    </details>
                <?php endif; ?>

                <div class="livid-scope-notice">
                    <p><strong>What we check:</strong> We look for Vimeo in post and page content, supported Elementor/WPBakery/Divi/Avada/Bricks data, and LearnDash lesson/topic video progression. Divi coverage includes native shortcode Video, Video Slider and Slide fields plus saved Library and Theme Builder layouts; Essential Grid custom Vimeo items are scanned separately; changing a shared grid affects every page using it. Post-based and alternate grid sources require separate review. Avada coverage includes saved templates, elements, layout sections, Off Canvas content, Code Blocks, and supported video metadata and Slider fields. Diagnostics also audit Avada dynamic sources and global settings; those sources and unrelated custom fields may need manual updates.</p>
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
                    <div id="livid-continue-actions" class="livid-continue-actions" style="display: none;">
                        <p id="livid-continue-text"></p>
                        <button type="button" class="button button-primary" id="livid-continue-btn">Choose the next batch in Livid</button>
                        <button type="button" class="button" id="livid-skip-page-btn">Skip this batch</button>
                    </div>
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
                            <p class="description">We match Vimeo links in text, textarea, URL, oEmbed, and WYSIWYG fields, including [embed] URLs in rich text. Numeric controls are excluded because Livid IDs can contain letters. Nested fields (repeater, flexible content, groups) and options pages aren&rsquo;t covered yet.</p>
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
                        <button type="button" class="button" id="livid-v1-fallback-btn" style="display: none;">
                            Use the classic flow instead
                        </button>
                    </div>
                </div>

                <div class="livid-migration-complete" id="livid-migration-complete" style="display: none;">
                    <h3>All set</h3>
                    <p id="livid-migration-stats"></p>
                    <p id="livid-migration-notice" class="description"></p>
                    <div id="livid-migration-conflicts"></div>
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

            <div class="livid-diagnostics-section" id="livid-diagnostics">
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
        add_action( 'wp_ajax_livid_skip_page', [ $this, 'ajax_skip_page' ] );
        add_action( 'wp_ajax_livid_v2_scan_info', [ $this, 'ajax_v2_scan_info' ] );
        add_action( 'wp_ajax_livid_v2_manifest_page', [ $this, 'ajax_v2_manifest_page' ] );
        add_action( 'wp_ajax_livid_v2_stage_page', [ $this, 'ajax_v2_stage_page' ] );
    }

    // ── V2: popup-owned review, plugin-owned staging ──────────────────────

    /**
     * What the admin JS needs to open the V2 popup and send the start message.
     */
    public function ajax_v2_scan_info(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        if ( empty( $run_id ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $total = Scan_Results::count( $run_id );
        if ( $total === 0 ) {
            wp_send_json_error( [ 'message' => 'We couldn\'t find the scan. Run a new search and try again.' ], 404 );
        }

        $this->transfer_receiver->reconcile( $run_id );
        $transfer = $this->transfer_receiver->transfer( $run_id );
        if ( $transfer !== null && $transfer['status'] === 'complete' ) {
            wp_send_json_error( [
                'message' => 'This scan has already been sent to your site. Run a new search to migrate more videos.',
                'code'    => 'scan_complete',
            ], 409 );
        }

        wp_send_json_success( [
            'scan_id'         => $run_id,
            'total_items'     => $total,
            'site_identifier' => Config::site_identifier(),
            'display_name'    => get_bloginfo( 'name' ) . ' (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
            'plugin_version'  => LIVID_VERSION,
            'popup_v2_url'    => Config::popup_v2_url(),
            'popup_url'       => Config::popup_url(),
        ] );
    }

    /**
     * One manifest page for the popup, within its item and byte caps.
     */
    public function ajax_v2_manifest_page(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id    = self::read_request_string( 'run_id' );
        $page      = self::read_request_string( 'page' );
        $max_items = self::read_request_string( 'max_items' );
        $max_bytes = self::read_request_string( 'max_bytes' );
        if ( empty( $run_id ) || ! is_numeric( $page ) || ! is_numeric( $max_items ) || ! is_numeric( $max_bytes ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $site_context = [
            'displayName'    => get_bloginfo( 'name' ) . ' (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
            'siteIdentifier' => Config::site_identifier(),
        ];

        try {
            $result = $this->page_server->page( $run_id, (int) $page, (int) $max_items, (int) $max_bytes, $site_context );
        } catch ( \OutOfRangeException $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage(), 'code' => 'page_out_of_order' ], 409 );
        } catch ( \RuntimeException $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage(), 'code' => 'scan_not_found' ], 404 );
        }

        wp_send_json_success( [
            'page'   => $result['page'],
            'items'  => $result['items'],
            'offset' => $result['offset'],
            'total'  => $result['total'],
        ] );
    }

    /**
     * Durably stage one selection page from the popup. The JS acknowledges
     * the page to Livid only after this returns success.
     */
    public function ajax_v2_stage_page(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id         = self::read_request_string( 'run_id' );
        $transfer_id    = self::read_request_string( 'transfer_id' );
        $page           = self::read_request_string( 'page' );
        $total_selected = self::read_request_string( 'total_selected' );
        $final_page     = self::read_request_string( 'final_page' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $selection_json = isset( $_POST['selection'] ) ? wp_unslash( $_POST['selection'] ) : '';

        if ( empty( $run_id ) || empty( $transfer_id ) || ! is_numeric( $page ) || ! is_numeric( $total_selected ) || ! is_string( $selection_json ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.', 'code' => 'invalid_request' ], 400 );
        }

        $selection = json_decode( $selection_json, true );
        if ( ! is_array( $selection ) ) {
            wp_send_json_error( [ 'message' => 'The selection page could not be read.', 'code' => 'invalid_request' ], 400 );
        }

        try {
            $result = $this->transfer_receiver->stage(
                $run_id,
                $transfer_id,
                (int) $page,
                (int) $total_selected,
                in_array( $final_page, [ '1', 'true' ], true ),
                $selection,
                get_current_user_id()
            );
        } catch ( Transfer_Exception $e ) {
            wp_send_json_error( [
                'message'   => $e->getMessage(),
                'code'      => $e->get_error_code(),
                'retryable' => $e->is_retryable(),
            ], $e->is_retryable() ? 503 : 409 );
        }

        if ( ! empty( $result['complete'] ) ) {
            update_option( 'livid_active_run_id', $run_id );
            $this->dispatch_queue();
        }

        wp_send_json_success( $result );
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

        $total    = Scan_Results::count( $run_id );
        $warnings = (array) get_option( "livid_scan_{$run_id}_warnings", [] );
        $review   = get_option( "livid_scan_{$run_id}_source_review", [] );
        if ( is_array( $review ) ) {
            $warnings = array_merge( $warnings, self::grid_review_warnings( $review ) );
        }

        wp_send_json_success( [
            'total'      => $total,
            'unique_videos' => self::unique_video_count( $run_id ),
            'page_count' => $total > 0 ? $this->pager->page_count( $run_id ) : 0,
            'warnings'   => $warnings,
        ] );
    }

    /** Video identity is independent of its source, placement and manifest page. */
    private static function unique_video_count( string $run_id ): int {
        $ids = [];
        foreach ( Scan_Results::all( $run_id ) as $match ) {
            $id = $match['vimeo_id'] ?? null;
            if ( ( is_string( $id ) || is_int( $id ) ) && preg_match( '/^[0-9]+$/D', (string) $id ) ) {
                $ids[ (string) $id ] = true;
            }
        }
        return count( $ids );
    }

    /** Present the bounded diagnostic audit without exposing stored source values. */
    private static function grid_review_warnings( array $report ): array {
        $messages = [
            'post_source_metadata_requires_review' => 'uses posts as its source. Check the grid\'s source settings and those posts\' video fields; custom-item migration does not cover this source.',
            'unsupported_source_type' => 'uses an unsupported source type. Review its source settings and update its Vimeo sources manually.',
            'invalid_source_configuration' => 'has source settings that could not be read safely. Review and repair its source configuration before scanning again.',
            'invalid_custom_layers' => 'has custom-item data that could not be read safely. Review its custom items before scanning again.',
            'invalid_custom_item' => 'has custom-item data that could not be read safely. Review this item in Essential Grid before scanning again.',
            'invalid_custom_vimeo_value' => 'has a Vimeo field with an unsupported data format. Correct the field in Essential Grid before scanning again.',
            'custom_vimeo_value_not_supported' => 'has a nonempty Vimeo field that is not a supported Vimeo reference. Check the item\'s provider and video source; this field was not included for migration.',
            'custom_vimeo_in_inactive_item' => 'has a Vimeo value on an item using another media type. Review its media type and any retained video source manually.',
            'vimeo_item_source_empty' => 'is a Vimeo item with no video source. Set its intended source in Essential Grid if this item should play a video.',
            'row_inspection_size_limit_reached' => 'exceeded the diagnostic size limit. Review this grid manually; the source audit is incomplete.',
            'custom_item_limit_reached' => 'exceeded the diagnostic item limit. Review this grid manually; the source audit is incomplete.',
        ];
        $warnings = [];
        $findings = isset( $report['findings'] ) && is_array( $report['findings'] ) ? $report['findings'] : [];
        // A large set of post-source grids must not hide a specific malformed
        // custom item. Preserve audit order within each priority group.
        $specific = [];
        $general = [];
        foreach ( $findings as $finding ) {
            if ( is_array( $finding ) && in_array( $finding['reason'] ?? '', [ 'post_source_metadata_requires_review', 'unsupported_source_type' ], true ) ) {
                $general[] = $finding;
            } else {
                $specific[] = $finding;
            }
        }
        $findings = array_merge( $specific, $general );
        foreach ( $findings as $finding ) {
            if ( count( $warnings ) >= 20 ) { break; }
            if ( ! is_array( $finding ) || ! is_int( $finding['grid_id'] ?? null ) || $finding['grid_id'] <= 0 ) { continue; }
            $label = 'Essential Grid #' . $finding['grid_id'];
            if ( isset( $finding['item_index'] ) && is_int( $finding['item_index'] ) && $finding['item_index'] >= 0 ) {
                // Match the audit's zero-based locator explicitly, rather than
                // implying a stable item number in a reorderable editor.
                $label .= ', item index ' . $finding['item_index'] . ' (zero-based)';
            }
            $reason = is_string( $finding['reason'] ?? null ) ? $finding['reason'] : '';
            $warnings[] = $label . ' ' . ( $messages[ $reason ] ?? 'needs manual source review. Download diagnostics for its finding details.' );
        }
        if ( count( $findings ) > count( $warnings ) ) {
            $warnings[] = 'Additional Essential Grid findings are available in diagnostics. Review essential_grid_source_readiness for grid IDs, item indexes and reasons.';
        }
        if ( isset( $report['complete'] ) && ! $report['complete'] ) {
            $warnings[] = 'The Essential Grid source audit was incomplete. Found video counts describe matched placements only; download diagnostics to see the inspection limits and review the remaining sources.';
        }
        return $warnings;
    }

    /**
     * Build the manifest for one page of the stored scan results. Called by JS
     * before opening (or re-pointing) the popup. Without an explicit `page`
     * the next page not yet handed to Livid is used.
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

        if ( Scan_Results::count( $run_id ) === 0 ) {
            wp_send_json_error( [ 'message' => 'We couldn\'t find the scan. Run a new search and try again.' ], 404 );
        }

        $requested = self::read_request_string( 'page' );
        $page      = $requested === '' ? $this->pager->next_page( $run_id ) : (int) $requested;
        if ( $page === null ) {
            wp_send_json_error( [ 'message' => 'Every batch has already been sent to Livid.' ], 409 );
        }

        $results = $this->pager->page_matches( $run_id, $page );
        if ( empty( $results ) ) {
            wp_send_json_error( [ 'message' => 'That batch doesn\'t exist. Refresh the page and try again.' ], 404 );
        }

        $target_env = $this->target_env_for_migration();

        $site_context = [
            'displayName'    => get_bloginfo( 'name' ) . ' (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
            'siteIdentifier' => wp_parse_url( home_url(), PHP_URL_HOST ),
        ];

        $manifest = $this->manifest_builder->build( $results, $site_context );
        $manifest['targetEnv'] = $target_env;

        wp_send_json_success( array_merge(
            [
                'manifest'    => $manifest,
                'page'        => $page,
                'page_items'  => count( $results ),
                'total_items' => Scan_Results::count( $run_id ),
            ],
            $this->page_state( $run_id )
        ) );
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

        // Paged flow: the JS tells us which scan run and page this session
        // belongs to. A resume only knows the session id, so fall back to the
        // page remembered when that session was first picked up.
        $run_id = self::read_request_string( 'run_id' );
        $page   = self::read_request_string( 'page' );
        $page   = ( $run_id !== '' && $page !== '' && is_numeric( $page ) ) ? (int) $page : null;
        if ( $run_id !== '' && $page !== null ) {
            $this->pager->remember_session( $run_id, $session_id, $page );
        } elseif ( $run_id !== '' ) {
            $page = $this->pager->page_for_session( $run_id, $session_id );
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
            wp_send_json_error( [ 'message' => $e->getMessage(), 'code' => 'pickup_failed', 'upstream_status' => $code ], 502 );
        }

        $result = $this->selection_processor->process(
            $pickup_response,
            get_current_user_id(),
            $run_id !== '' ? $run_id : null
        );

        if ( $result['queued_count'] === 0 ) {
            wp_send_json_error( [
                'message' => 'None of the selected videos could be safely queued. No WordPress content was changed; run a new search and try again.',
                'dropped' => $result['dropped'],
            ], 422 );
        }

        if ( $run_id !== '' && $page !== null ) {
            $this->pager->mark_done( $run_id, $page );
        }

        update_option( 'livid_active_run_id', $result['run_id'] );
        $this->dispatch_queue();

        wp_send_json_success( array_merge( $result, $this->page_state( $result['run_id'] ) ) );
    }

    /**
     * Mark a manifest page as handled without migrating it. Needed when a page
     * contains no videos that exist in Livid yet: the popup can't confirm an
     * empty selection, and the run would otherwise never reach the next page.
     */
    public function ajax_skip_page(): void {
        check_ajax_referer( 'livid_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'You need to be an administrator to do that.' ], 403 );
        }

        $run_id = self::read_request_string( 'run_id' );
        $page   = self::read_request_string( 'page' );
        if ( empty( $run_id ) || $page === '' || ! is_numeric( $page ) ) {
            wp_send_json_error( [ 'message' => 'Something went wrong. Refresh the page and try again.' ], 400 );
        }

        $this->pager->mark_done( $run_id, (int) $page );

        wp_send_json_success( $this->page_state( $run_id ) );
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

        $this->transfer_receiver->reconcile( $run_id );

        $status = get_option( "livid_run_{$run_id}_status", 'unknown' );
        $group  = "livid-migration-{$run_id}";

        $this->dispatch_queue();

        $jobs_pending  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 0 ], 'ids' );
        $jobs_running  = \as_get_scheduled_actions( [ 'group' => $group, 'status' => \ActionScheduler_Store::STATUS_RUNNING, 'per_page' => 0 ], 'ids' );

        $page_state = $this->page_state( $run_id );

        if (
            count( $jobs_pending ) === 0
            && count( $jobs_running ) === 0
            && $status === 'migrating'
            && $page_state['next_page'] === null
        ) {
            update_option( "livid_run_{$run_id}_status", 'complete' );
            update_option( 'livid_last_completed_run_id', $run_id, false );
            delete_option( 'livid_active_run_id' );
            $status = 'complete';
        }

        $embed_total = (int) get_option( "livid_run_{$run_id}_embed_total", 0 );
        $embed_done  = (int) get_option( "livid_run_{$run_id}_embed_done", 0 );
        $embed_fail  = (int) get_option( "livid_run_{$run_id}_embed_failed", 0 );
        $conflicts   = (int) get_option( "livid_run_{$run_id}_embed_conflict", 0 );
        $dropped     = (int) get_option( "livid_run_{$run_id}_dropped", 0 );

        wp_send_json_success( array_merge( [
            'status'   => $status,
            'complete'       => $embed_done,
            'failed'         => $embed_fail + $dropped + $conflicts,
            'dropped'        => $dropped,
            'conflicts'      => $conflicts,
            'conflict_items' => $status === 'complete' ? $this->conflict_items( $run_id ) : [],
            'total'          => $embed_total + $dropped,
        ], $page_state ) );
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
        $this->transfer_receiver->discard( $run_id );
        $this->page_server->forget( $run_id );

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

    /**
     * Embeds a strategy refused to touch because it could not identify them
     * safely (see Unit_Locator), with the post to check. Nothing was changed
     * for these; the admin fixes them by hand or runs a new search.
     *
     * @return array<int, array{post_id:int,title:string,edit_link:string,reason:string,vimeo_id:string}>
     */
    private function conflict_items( string $run_id ): array {
        $conflicts = get_option( "livid_run_{$run_id}_conflicts", [] );
        if ( ! is_array( $conflicts ) ) {
            return [];
        }

        $items = [];
        foreach ( array_slice( $conflicts, 0, 100 ) as $conflict ) {
            $post_id = (int) ( $conflict['post_id'] ?? 0 );
            $post    = $post_id > 0 ? get_post( $post_id ) : null;
            $grid_id = (int) ( $conflict['grid_id'] ?? 0 );
            $items[] = [
                'post_id'   => $post_id,
                'title'     => $grid_id > 0 ? "Essential Grid #{$grid_id}" : ( $post && $post->post_title !== '' ? $post->post_title : "(post {$post_id})" ),
                'edit_link' => $post ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
                'reason'    => (string) ( $conflict['reason'] ?? '' ),
                'vimeo_id'  => (string) ( $conflict['vimeo_id'] ?? '' ),
            ];
        }
        return $items;
    }

    /**
     * Where the paged hand-off to Livid stands for a run. Runs that never had
     * scan results (legacy single-manifest runs) report no pages and no next page.
     *
     * @return array{page_count:int,pages_done:int,next_page:int|null}
     */
    private function page_state( string $run_id ): array {
        // A V2 transfer hands the whole scan over in one popup session, so
        // there are no outstanding V1 pages to continue.
        if ( $this->transfer_receiver->transfer( $run_id ) !== null ) {
            return [ 'page_count' => 0, 'pages_done' => 0, 'next_page' => null ];
        }
        return [
            'page_count' => $this->pager->page_count( $run_id ),
            'pages_done' => count( $this->pager->pages_done( $run_id ) ),
            'next_page'  => $this->pager->next_page( $run_id ),
        ];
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
