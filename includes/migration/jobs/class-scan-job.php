<?php

namespace Livid\Migration\Jobs;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Scan_Results;
use Livid\Migration\Scanner;
use Livid\Essential_Grid\Grid_Repository;
use Livid\Migration\Strategies\Acf_Field_Strategy;
use Livid\Migration\Strategies\Wpbakery_Strategy;

final class Scan_Job {

    private const BATCH_SIZE = 500;
    private const HOOK       = 'livid_scan_batch';
    private const GRID_HOOK  = 'livid_scan_grid_batch';
    private const GRID_BATCH_SIZE = 50;

    /** @var Scanner */
    private $scanner;

    /** @var Grid_Repository|null */
    private $grids;

    public function __construct( Scanner $scanner, ?Grid_Repository $grids = null ) {
        $this->scanner = $scanner;
        $this->grids   = $grids;
    }

    public function register(): void {
        add_action( self::HOOK, [ $this, 'handle' ], 10, 2 );
        add_action( self::GRID_HOOK, [ $this, 'handle_grids' ], 10, 2 );
    }

    /**
     * Schedule the first batch of a scan run.
     */
    public function schedule( string $run_id ): void {
        update_option( "livid_run_{$run_id}_status", 'scanning' );
        Scan_Results::reset( $run_id );
        $warnings = [ 'coverage' => 'Albums, showcases, plugin gallery tables, and unregistered post types require manual review. Download diagnostics before retiring your Vimeo account.' ];
        $plugins = (array) get_option( 'active_plugins', [] );
        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            $plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
        }
        if ( stripos( implode( ' ', $plugins ), 'vimeography' ) !== false ) {
            $warnings['vimeography'] = 'Vimeography galleries store Vimeo sources in separate tables and are not migrated. Rebuild these galleries before closing your Vimeo account.';
        }
        if ( stripos( implode( ' ', $plugins ), 'essential-grid/' ) !== false ) {
            $warnings['essential_grid'] = 'Essential Grid custom Vimeo items are scanned separately and grouped by grid. A selected grid change affects every page using that shared grid. Post-based grids, alternate source types and custom hooks require separate review in database_sweep and strategy_inputs. Clear Essential Grid and page caches after migration.';
        }
        if ( in_array( strtolower( (string) get_option( 'template', '' ) ), [ 'divi', 'extra' ], true )
            || stripos( implode( ' ', $plugins ), 'divi-builder/' ) !== false ) {
            $warnings['divi'] = 'Divi migration covers static shortcode Video, Video Slider and Slide URLs, including saved Library and Theme Builder layouts. Dynamic source fields, selectively unsynced global-module overrides, background video fields, third-party galleries and Divi 5 native block data need separate review in diagnostics.';
        }
        if ( stripos( implode( ' ', $plugins ), 'fusion-builder/' ) !== false || stripos( implode( ' ', $plugins ), 'fusion-core/' ) !== false ) {
            $warnings['avada'] = 'Avada dynamic source fields, global settings and legacy fields potentially suppressed by content layouts are audited separately and are not automatically rewritten. Review global_option_audit, avada_dynamic_sources and avada_legacy_layout_sources in diagnostics before retiring Vimeo; runtime playback support does not establish source migration.';
        }
        if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
            $warnings['cron'] = 'WP-Cron is disabled. Migration needs a working external cron or Action Scheduler runner; check Tools > Scheduled Actions if progress stops.';
        }
        update_option( "livid_scan_{$run_id}_warnings", $warnings );

        \as_enqueue_async_action(
            self::HOOK,
            [ 'run_id' => $run_id, 'offset' => 0 ],
            "livid-migration-{$run_id}"
        );
    }

    /**
     * Process one batch of posts.
     */
    public function handle( string $run_id, int $offset ): void {
        $status = get_option( "livid_run_{$run_id}_status" );
        if ( $status === 'cancelled' ) {
            return;
        }

        global $wpdb;

        $include_types = Scanner::content_post_types();

        if ( empty( $include_types ) ) {
            $this->finish_posts( $run_id );
            return;
        }

        $placeholders = implode( ', ', array_fill( 0, count( $include_types ), '%s' ) );

        // The post_content branch matches the literal "vimeo" (plain URLs, [vc_video]
        // links) plus the phase-aligned base64 markers, so WPBakery raw-HTML blocks —
        // whose base64 payload never contains the literal "vimeo" — become candidates.
        $content_like  = array_merge(
            // Avada container backgrounds accept bare numeric Vimeo IDs;
            // encoded Code Blocks carry no searchable plain provider name.
            [ '%vimeo%', '%elementor-action%', '%[fusion_builder_container%', '%[fusion_code%' ],
            array_map(
                static function ( $marker ) {
                    return '%' . $marker . '%';
                },
                Wpbakery_Strategy::VIMEO_BASE64_MARKERS
            )
        );
        $content_where = implode( ' OR ', array_fill( 0, count( $content_like ), 'post_content LIKE %s' ) );

        // Meta keys read by meta-based strategies (Elementor JSON, Bricks
        // serialized elements): posts matching '%vimeo%' in those blobs are
        // candidates even when their post_content is empty.
        $meta_keys = $this->scanner->meta_source_keys();
        if ( empty( $meta_keys ) ) {
            $meta_keys = [ '' ]; // IN ('') matches nothing when no strategy reads meta.
        }
        $meta_placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );

        // Bare numeric video IDs (opt-in ACF matching) carry no "vimeo" marker,
        // so they get a targeted numeric-REGEXP sweep over just those meta keys
        // — far cheaper than scanning every post of the relevant post types.
        $numeric_keys  = $this->scanner->numeric_meta_source_keys();
        $numeric_union = '';
        $numeric_args  = [];
        if ( ! empty( $numeric_keys ) ) {
            $numeric_placeholders = implode( ', ', array_fill( 0, count( $numeric_keys ), '%s' ) );
            $numeric_union        = "
                    UNION
                    SELECT p.ID FROM {$wpdb->posts} p
                    INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
                    WHERE pm.meta_key IN ({$numeric_placeholders})
                      AND pm.meta_value REGEXP %s
                      AND p.post_type IN ({$placeholders})
                      AND p.post_status IN ('publish','future','draft','pending','private')";
            $numeric_args = array_merge(
                $numeric_keys,
                [ '^' . Acf_Field_Strategy::NUMERIC_ID_PATTERN . '$' ],
                array_values( $include_types )
            );
        }

        // API-backed sources such as LearnDash settings cannot be located by
        // searching a known database column. Their strategies opt into a
        // broad, post-type-scoped candidate branch instead.
        $candidate_types = array_values(
            array_intersect( $this->scanner->candidate_post_types(), $include_types )
        );
        $candidate_union = '';
        if ( ! empty( $candidate_types ) ) {
            $candidate_placeholders = implode( ', ', array_fill( 0, count( $candidate_types ), '%s' ) );
            $candidate_union = "
                    UNION
                    SELECT ID FROM {$wpdb->posts}
                    WHERE post_type IN ({$candidate_placeholders})
                      AND post_status IN ('publish','future','draft','pending','private')";
        }

        // The IN(…) is repeated in each UNION branch, so $include_types appears twice
        // alongside the LIKE patterns per branch (plus the meta keys).
        $prepare_args = array_merge(
            $content_like,
            array_values( $include_types ),
            $meta_keys,
            [ '%vimeo%', '%elementor-action%' ],
            array_values( $include_types ),
            $numeric_args,
            $candidate_types,
            [ self::BATCH_SIZE, $offset ]
        );

        // Justified suppressions:
        //  - DirectQuery / NoCaching: one-off scan over post_content / specific
        //    meta keys for a specific run; wp_cache_get/set is not a useful fit.
        //  - InterpolatedNotPrepared: {$placeholders} is "%s, %s, ..." built from
        //    array_fill, so the IN() clause IS prepared — PHPCS just can't see it.
        //  - ReplacementsWrongNumber: ...$prepare_args is a runtime spread; PHPCS
        //    counts it as a single argument and can't reconcile with the SQL.
        //  - $include_types is derived from get_post_types() minus a hardcoded
        //    blocklist, so there's no user-controlled SQL surface here.
        //
        // We union candidate sets for matching post_content, matching builder
        // meta (Elementor, Bricks, …), and any API-backed strategy post types.
        // The strategies themselves filter on their own source and post type.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $post_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM (
                    SELECT ID FROM {$wpdb->posts}
                    WHERE ( {$content_where} )
                      AND post_type IN ({$placeholders})
                      AND post_status IN ('publish','future','draft','pending','private')
                    UNION
                    SELECT p.ID FROM {$wpdb->posts} p
                    INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
                    WHERE pm.meta_key IN ({$meta_placeholders})
                      AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s )
                      AND p.post_type IN ({$placeholders})
                      AND p.post_status IN ('publish','future','draft','pending','private')
                    {$numeric_union}
                    {$candidate_union}
                ) AS candidates
                ORDER BY ID
                LIMIT %d OFFSET %d",
                ...$prepare_args
            )
        );
        // phpcs:enable

        $batch_matches = [];
        $warnings      = get_option( "livid_scan_{$run_id}_warnings", [] );

        foreach ( $post_ids as $post_id ) {
            $post_id = (int) $post_id;
            $matches = $this->scanner->scan_post( $post_id );

            $has_revisioned_match = false;

            foreach ( $matches as $match ) {
                $batch_matches[] = $match->to_array();
                if ( $this->scanner->source_for_type( $match->get_type() ) === 'post_content' ) {
                    $has_revisioned_match = true;
                }
                if ( $match->get_type() === 'anchor' || ( $match->get_locator()['kind'] ?? '' ) === 'anchor' ) {
                    $warnings['links'] = 'Video links will open Livid watch pages. Elementor video lightboxes on these links will be disabled.';
                }
                if ( $match->get_type() === 'learndash_video' ) {
                    $warnings['learndash_resume'] = 'LearnDash playback positions are tied to the video URL and will reset for videos you replace. Existing lesson and course completion records are not changed.';
                }
            }

            $post_type = get_post_type( $post_id );
            if ( $has_revisioned_match && $post_type && ! wp_revisions_enabled( get_post( $post_id ) ) ) {
                $warnings[ $post_type ] = sprintf(
                    'Revisions are disabled for post type "%s". Main-content migration edits cannot be rolled back via revisions.',
                    $post_type
                );
            }
        }

        Scan_Results::append( $run_id, $batch_matches );
        update_option( "livid_scan_{$run_id}_warnings", $warnings, false );

        if ( count( $post_ids ) === self::BATCH_SIZE ) {
            \as_enqueue_async_action(
                self::HOOK,
                [ 'run_id' => $run_id, 'offset' => $offset + self::BATCH_SIZE ],
                "livid-migration-{$run_id}"
            );
        } else {
            $this->finish_posts( $run_id );
        }
    }

    private function finish_posts( string $run_id ): void {
        if ( ! $this->scanner->has_grid_source() ) {
            update_option( "livid_run_{$run_id}_status", 'awaiting_selection' );
            return;
        }
        \as_enqueue_async_action( self::GRID_HOOK, [ 'run_id' => $run_id, 'after_id' => 0 ], "livid-migration-{$run_id}" );
    }

    /** Custom-table rows have a separate keyset cursor and never become posts. */
    public function handle_grids( string $run_id, int $after_id ): void {
        if ( get_option( "livid_run_{$run_id}_status" ) === 'cancelled'
            || get_option( "livid_run_{$run_id}_cancelled" ) ) {
            return;
        }
        $repository = $this->grids ?? new Grid_Repository();
        $warnings   = (array) get_option( "livid_scan_{$run_id}_warnings", [] );
        try {
            if ( ! $repository->is_available() ) {
                if ( isset( $warnings['essential_grid'] ) ) {
                    $warnings['essential_grid_unavailable'] = 'Essential Grid custom storage could not be read with the supported schema. No grid sources were scanned; inspect diagnostics before migrating galleries.';
                }
                update_option( "livid_scan_{$run_id}_warnings", $warnings, false );
                update_option( "livid_run_{$run_id}_status", 'awaiting_selection' );
                return;
            }
            $rows    = $repository->fetch_page( $after_id, self::GRID_BATCH_SIZE );
            $matches = [];
            $cursor  = $after_id;
            foreach ( $rows as $row ) {
                if ( (int) $row['id'] <= $cursor ) {
                    throw new \RuntimeException( 'Essential Grid scan cursor did not advance.' );
                }
                $cursor = (int) $row['id'];
                foreach ( $this->scanner->scan_grid( $row ) as $match ) {
                    $matches[] = $match->to_array();
                }
            }
            Scan_Results::append( $run_id, $matches );
            if ( count( $rows ) === self::GRID_BATCH_SIZE ) {
                \as_enqueue_async_action( self::GRID_HOOK, [ 'run_id' => $run_id, 'after_id' => $cursor ], "livid-migration-{$run_id}" );
            } else {
                // Reuse the existing bounded, read-only diagnostics audit once,
                // then present its safe grid/item identities with scan results.
                update_option( "livid_scan_{$run_id}_source_review", \Livid\Essential_Grid\Source_Audit::build( $GLOBALS['wpdb'] ?? null, $repository ), false );
                update_option( "livid_run_{$run_id}_status", 'awaiting_selection' );
            }
        } catch ( \Throwable $error ) {
            $warnings['essential_grid_scan_failed'] = 'Essential Grid scanning failed. Resolve the failed livid_scan_grid_batch action and run a new scan; these results are incomplete.';
            update_option( "livid_scan_{$run_id}_warnings", $warnings, false );
            throw $error;
        }
    }
}
