<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

use Livid\Migration\Strategies\Candidate_Post_Types_Interface;
use Livid\Essential_Grid\Grid_Repository;

final class Migrator {

    /** Conflicts listed per run; the counter keeps counting past this. */
    public const MAX_RECORDED_CONFLICTS = 500;

    /** @var Strategy_Registry */
    private $strategies;

    /** @var Migration_Backup */
    private $backup;

    private $grids;

    public function __construct( Strategy_Registry $strategies, ?Migration_Backup $backup = null, ?Grid_Repository $grids = null ) {
        $this->strategies = $strategies;
        $this->backup     = $backup ?? new Migration_Backup();
        $this->grids      = $grids;
    }

    /**
     * Rewrite a single embed in its post's content.
     *
     * Version 2 locators (see Unit_Locator) are handed straight to the
     * strategy, which verifies the embed at the saved position before
     * touching it and throws Locator_Conflict_Exception when it cannot.
     * Locators from older plugin versions carry no fingerprint, so they are
     * relocated by re-scanning for the Vimeo ID, exactly as before.
     *
     * @throws \RuntimeException If the post no longer exists.
     */
    public function migrate( Embed_Match $match, Rewrite_Context $context ): void {
        $embed_id = $match->get_embed_id();
        $post_id  = $match->get_post_id();
        $type     = $match->get_type();
        $vimeo_id = $match->get_vimeo_id();
        $run_id   = $context->get_migration_run_id();

        self::log( "[$run_id] Starting migration of embed {$embed_id} (type={$type}, vimeo={$vimeo_id}) in post {$post_id}" );

        $strategy = $this->strategies->get( $type );
        $source   = $strategy->get_source();
        if ( $source === 'essential_grid' ) {
            $this->migrate_grid( $match, $context, $strategy );
            return;
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            self::log( "[$run_id] FAIL: Post {$post_id} not found" );
            throw new \RuntimeException( esc_html( sprintf( 'Post %d not found', $post_id ) ) );
        }

        if (
            $strategy instanceof Candidate_Post_Types_Interface
            && ! in_array( $post->post_type, $strategy->get_candidate_post_types(), true )
        ) {
            throw new \RuntimeException( esc_html( "Post {$post_id} is no longer a supported {$type} post" ) );
        }
        if ( ! Scanner::source_is_available( $source ) ) {
            throw new \RuntimeException( esc_html( "The integration required by source {$source} is unavailable" ) );
        }

        // ACF fields are addressed per-match (the meta key lives in the
        // locator), not by one fixed source string, so they take a dedicated
        // targeted-writeback path.
        if ( $source === 'acf' ) {
            $this->migrate_acf( $match, $context, $strategy, $post, $run_id );
            return;
        }

        $content  = Scanner::read_source( $post, $source );

        // A LearnDash step has one dedicated video setting whose scan-time
        // hash the strategy verifies itself. Legacy locators (no fingerprint)
        // are relocated by re-scanning for the Vimeo ID.
        $verified = Unit_Locator::is_v2( $match->get_locator() ) || strpos( $source, 'learndash_setting:' ) === 0;

        $fresh_match = $verified
            ? $match
            : $this->relocate( $strategy, $post_id, $content, $vimeo_id );
        if ( $fresh_match === null ) {
            self::log( "[$run_id] SKIP: Vimeo ID {$vimeo_id} no longer found by {$type} in post {$post_id} (already migrated?)" );
            self::increment_counter( $run_id, 'embed_done' );
            return;
        }

        try {
            $new_content = $strategy->rewrite( $content, $fresh_match, $context );
        } catch ( Locator_Conflict_Exception $e ) {
            self::record_conflict( $run_id, $match, $e->getMessage() );
            return;
        }

        if ( $new_content === $content ) {
            self::log( "[$run_id] SKIP: Content unchanged after rewrite (embed {$embed_id})" );
            self::increment_counter( $run_id, 'embed_done' );
            return;
        }

        self::log( "[$run_id] Content changed (" . strlen( $content ) . " -> " . strlen( $new_content ) . " bytes)" );

        wp_set_current_user( $context->get_initiating_user_id() );

        $write_ok = $this->write_back( $post, $source, $content, $new_content, $context, $run_id );

        if ( $write_ok ) {
            self::log( "[$run_id] OK: Post {$post_id} updated (embed {$embed_id})" );
            self::increment_counter( $run_id, 'embed_done' );
        } else {
            self::increment_counter( $run_id, 'embed_failed' );
        }
    }

    /** A native custom grid row is an entity, never a WordPress post. */
    private function migrate_grid( Embed_Match $match, Rewrite_Context $context, Strategies\Strategy_Interface $strategy ): void {
        $run_id = $context->get_migration_run_id();
        $locator = $match->get_locator();
        $grid_id = $locator['grid_id'] ?? null;
        if ( $match->get_type() !== 'essential_grid' || $match->get_post_id() !== 0
            || ( ! is_int( $grid_id ) && ! is_string( $grid_id ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $grid_id )
            || (int) $grid_id <= 0 || (string) (int) $grid_id !== (string) $grid_id || ! Unit_Locator::is_v2( $locator ) ) {
            self::record_conflict( $run_id, $match, 'The Essential Grid selection has an invalid source identity. Run a new search.' );
            return;
        }
        $grid_id = (int) $grid_id;
        $grids = $this->grids ?? new Grid_Repository();
        try {
            $row = $grids->fetch( $grid_id );
            if ( $row === null ) {
                self::record_conflict( $run_id, $match, 'The selected Essential Grid no longer exists. Run a new search.' );
                return;
            }
            $original = Grid_Repository::encode( $row );
            $rewritten = $strategy->rewrite( $original, $match, $context );
            if ( $rewritten === $original ) {
                self::increment_counter( $run_id, 'embed_done' );
                return;
            }
            $replacement = json_decode( $rewritten, true );
            if ( ! is_array( $replacement ) || array_keys( $replacement ) !== array_keys( $row ) ) {
                throw new \RuntimeException( 'Essential Grid rewrite returned an invalid row.' );
            }
            foreach ( $row as $field => $value ) {
                if ( $field !== 'layers' && $replacement[ $field ] !== $value ) {
                    throw new \RuntimeException( 'Essential Grid rewrite changed an unselected field.' );
                }
            }
            if ( ! is_string( $replacement['layers'] ) ) { throw new \RuntimeException( 'Essential Grid rewrite returned invalid layers.' ); }
            if ( ! $this->backup->snapshot_entity( 'essential_grid', $grid_id, 'essential_grid', $original, $rewritten, $context ) ) {
                throw new \RuntimeException( 'Essential Grid immutable backup could not be saved.' );
            }
            if ( ! $grids->compare_and_swap_layers( $row, $replacement ) ) {
                self::record_conflict( $run_id, $match, 'The Essential Grid changed before writeback. Run a new search.' );
                return;
            }
            self::increment_counter( $run_id, 'embed_done' );
        } catch ( Locator_Conflict_Exception $e ) {
            self::record_conflict( $run_id, $match, $e->getMessage() );
        } catch ( \Throwable $e ) {
            // A failed entity write must not fall through to any post API.
            self::log( "[$run_id] FAIL: Essential Grid {$grid_id} could not be migrated" );
            self::increment_counter( $run_id, 'embed_failed' );
        }
    }

    /**
     * Write the rewritten content back to its source field and run any
     * side-effects (revisions for post_content; cache invalidation for
     * Elementor meta).
     */
    private function write_back(
        \WP_Post $post,
        string $source,
        string $original_content,
        string $new_content,
        Rewrite_Context $context,
        string $run_id
    ): bool {
        if ( $source === 'post_content' ) {
            // Revisions may be disabled, pruned, or only capture the new value.
            // Keep the first source value for this run independently of them.
            if ( ! $this->backup->snapshot( $post, $source, $original_content, $new_content, $context ) ) {
                self::log( "[$run_id] FAIL: could not persist an immutable post_content backup on post {$post->ID}" );
                return false;
            }
            $revision_hook = function ( $revision_id, $parent_id ) use ( $context, $post ) {
                if ( (int) $parent_id !== (int) $post->ID ) {
                    return;
                }
                update_metadata(
                    'post',
                    $revision_id,
                    '_livid_migration_run_id',
                    $context->get_migration_run_id()
                );
            };
            // A content-only update must not HTML-encode an imported GUID or
            // re-unique its existing slug. Preserve the selected post's identity.
            $preserve_identity = static function ( $data, $postarr ) use ( $post ) {
                if ( (int) ( $postarr['ID'] ?? 0 ) === (int) $post->ID ) {
                    if ( isset( $post->guid ) ) {
                        $data['guid'] = wp_slash( $post->guid );
                    }
                    if ( isset( $post->post_name ) ) {
                        $data['post_name'] = wp_slash( $post->post_name );
                    }
                }
                return $data;
            };
            add_action( '_wp_put_post_revision', $revision_hook, 10, 2 );
            add_filter( 'wp_insert_post_data', $preserve_identity, PHP_INT_MAX, 2 );
            try {
                $result = wp_update_post( [
                    'ID'           => $post->ID,
                    'post_content' => wp_slash( $new_content ),
                    // Prevent core from resetting floating draft dates to now.
                    'edit_date'    => true,
                ], true );
            } finally {
                remove_action( '_wp_put_post_revision', $revision_hook );
                remove_filter( 'wp_insert_post_data', $preserve_identity, PHP_INT_MAX );
            }

            if ( is_wp_error( $result ) || ! $result ) {
                self::log( "[$run_id] FAIL: wp_update_post did not save post {$post->ID}" );
                return false;
            }
            self::invalidate_divi_cache( (int) $post->ID );
            return true;
        }

        if (
            strpos( $source, 'meta:' ) === 0
            || strpos( $source, 'meta_serialized:' ) === 0
            || strpos( $source, 'learndash_setting:' ) === 0
        ) {
            if ( Scanner::read_source( $post, $source ) !== $original_content ) {
                self::log( "[$run_id] FAIL: {$source} changed before writeback on post {$post->ID}" );
                return false;
            }

            $snapshotted = $this->backup->snapshot(
                $post,
                $source,
                $original_content,
                $new_content,
                $context
            );
            if ( ! $snapshotted ) {
                self::log( "[$run_id] FAIL: could not persist an immutable backup for {$source} on post {$post->ID}" );
                return false;
            }
        }

        if ( strpos( $source, 'meta:' ) === 0 ) {
            $meta_key = substr( $source, 5 );
            $updated  = update_post_meta( $post->ID, $meta_key, wp_slash( $new_content ) );
            if ( $updated === false ) {
                self::log( "[$run_id] FAIL: update_post_meta returned false for {$meta_key} on post {$post->ID}" );
                return false;
            }
            self::invalidate_elementor_cache( $post->ID, $meta_key );
            return true;
        }

        if ( strpos( $source, 'meta_serialized:' ) === 0 ) {
            $meta_key = substr( $source, 16 );
            $value    = @unserialize( $new_content, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
            if ( ! is_array( $value ) ) {
                self::log( "[$run_id] FAIL: rewritten content for {$meta_key} does not unserialize to an array (post {$post->ID})" );
                return false;
            }
            $updated = update_post_meta( $post->ID, $meta_key, wp_slash( $value ) );
            if ( $updated === false ) {
                self::log( "[$run_id] FAIL: update_post_meta returned false for {$meta_key} on post {$post->ID}" );
                return false;
            }
            return true;
        }

        if ( strpos( $source, 'learndash_setting:' ) === 0 ) {
            if ( ! function_exists( 'learndash_update_setting' ) ) {
                self::log( "[$run_id] FAIL: LearnDash settings API is unavailable" );
                return false;
            }

            $setting = substr( $source, strlen( 'learndash_setting:' ) );
            $updated = learndash_update_setting( $post->ID, $setting, $new_content );
            if ( $updated !== true ) {
                self::log( "[$run_id] FAIL: learndash_update_setting returned false for {$setting} on post {$post->ID}" );
                return false;
            }

            self::invalidate_oembed_cache( $post->ID );
            return true;
        }

        self::log( "[$run_id] FAIL: Unknown source '{$source}'" );
        return false;
    }

    /**
     * Migrate a single Vimeo reference stored in an ACF field.
     *
     * The field is read fresh and rewritten in place; the strategy's rewrite is
     * a no-op unless the exact scan-time substring is still present, so a
     * concurrent edit is never clobbered and re-runs are idempotent.
     */
    private function migrate_acf(
        Embed_Match $match,
        Rewrite_Context $context,
        Strategies\Strategy_Interface $strategy,
        \WP_Post $post,
        string $run_id
    ): void {
        $locator   = $match->get_locator();
        $meta_key  = (string) ( $locator['meta_key'] ?? '' );
        $field_key = (string) ( $locator['field_key'] ?? '' );

        if ( $meta_key === '' ) {
            self::log( "[$run_id] FAIL: ACF match missing meta_key (embed {$match->get_embed_id()})" );
            self::increment_counter( $run_id, 'embed_failed' );
            return;
        }

        $reference = (string) get_post_meta( $post->ID, '_' . $meta_key, true );
        if ( ( ! empty( $locator['field_reference'] ) && $reference !== $locator['field_reference'] )
            || ( $reference !== '' && $reference !== $field_key ) ) {
            self::record_conflict( $run_id, $match, 'The ACF field definition changed or does not match this post. Run a new search.' );
            return;
        }

        $current = get_post_meta( $post->ID, $meta_key, true );
        $current = is_string( $current ) ? $current : '';

        try {
            $new_value = $strategy->rewrite( $current, $match, $context );
        } catch ( Locator_Conflict_Exception $e ) {
            self::record_conflict( $run_id, $match, $e->getMessage() );
            return;
        }

        if ( $new_value === $current ) {
            self::log( "[$run_id] SKIP: ACF field {$meta_key} unchanged on post {$post->ID} (already migrated?)" );
            self::increment_counter( $run_id, 'embed_done' );
            return;
        }

        wp_set_current_user( $context->get_initiating_user_id() );

        $backup_source = 'acf:' . $meta_key;
        if ( ! $this->backup->snapshot( $post, $backup_source, $current, $new_value, $context ) ) {
            self::log( "[$run_id] FAIL: could not persist an immutable backup for {$backup_source} on post {$post->ID}" );
            self::increment_counter( $run_id, 'embed_failed' );
            return;
        }

        if ( get_post_meta( $post->ID, $meta_key, true ) !== $current
            || (string) get_post_meta( $post->ID, '_' . $meta_key, true ) !== $reference ) {
            self::record_conflict( $run_id, $match, 'The ACF field changed before writeback. Run a new search.' );
            return;
        }

        // Prefer ACF's own updater (keeps the field-key companion meta and any
        // field-type side effects correct); fall back to raw meta if unavailable.
        if ( $field_key !== '' && function_exists( 'update_field' ) ) {
            // ACF eventually calls update_metadata(), which unslashes values.
            // Protect JSON/HTML quotes just as in the raw-meta writeback path.
            update_field( $field_key, wp_slash( $new_value ), $post->ID );
            $ok = ( (string) get_post_meta( $post->ID, $meta_key, true ) === $new_value );
        } else {
            $ok = ( update_post_meta( $post->ID, $meta_key, wp_slash( $new_value ) ) !== false );
        }

        if ( $ok ) {
            // Dynamic Elementor widgets can render ACF values on this post.
            self::invalidate_elementor_cache( (int) $post->ID, '_elementor_data' );
            self::invalidate_oembed_cache( (int) $post->ID );
            self::invalidate_divi_cache( (int) $post->ID );
            self::log( "[$run_id] OK: ACF field {$meta_key} on post {$post->ID} migrated (embed {$match->get_embed_id()})" );
            self::increment_counter( $run_id, 'embed_done' );
        } else {
            self::log( "[$run_id] FAIL: ACF writeback failed for {$meta_key} on post {$post->ID}" );
            self::increment_counter( $run_id, 'embed_failed' );
        }
    }

    /**
     * Divi caches rendered excerpts, including embeds from dynamic ACF fields.
     * Its editor-only et_save_post hook is not fired by a migration worker.
     * Invalidate only derived metadata on the source post after a saved change;
     * never rewrite cached HTML as if it were an independently owned embed.
     */
    private static function invalidate_divi_cache( int $post_id ): void {
        foreach ( [ '_et_pb_truncate_post', '_et_pb_truncate_post_date', '_et_pb_first_image' ] as $key ) {
            delete_post_meta( $post_id, $key );
        }
    }

    /**
     * Clear Elementor's per-post CSS/asset cache so the rewritten widget tree
     * is re-rendered on next pageview. Safe no-op when Elementor isn't loaded.
     */
    private static function invalidate_elementor_cache( int $post_id, string $meta_key ): void {
        if ( $meta_key !== '_elementor_data' ) {
            return;
        }

        delete_post_meta( $post_id, '_elementor_css' );
        delete_post_meta( $post_id, '_elementor_page_assets' );
        delete_post_meta( $post_id, '_elementor_element_cache' );

        if ( class_exists( '\Elementor\Plugin' ) ) {
            $elementor = \Elementor\Plugin::$instance ?? null;
            if ( $elementor && isset( $elementor->files_manager ) && method_exists( $elementor->files_manager, 'clear_cache' ) ) {
                $elementor->files_manager->clear_cache();
            }
        }
    }

    /**
     * Delete generated WordPress oEmbed metadata after changing an embed source.
     */
    private static function invalidate_oembed_cache( int $post_id ): void {
        global $wp_embed;

        if ( isset( $wp_embed ) && method_exists( $wp_embed, 'delete_oembed_caches' ) ) {
            $wp_embed->delete_oembed_caches( $post_id );
        }
    }

    /**
     * Re-scan the current content with the given strategy and return the
     * first match for the specified Vimeo ID, or null if no longer present.
     */
    private function relocate(
        Strategies\Strategy_Interface $strategy,
        int $post_id,
        string $content,
        string $vimeo_id
    ): ?Embed_Match {
        $fresh_matches = $strategy->scan( $post_id, $content );

        foreach ( $fresh_matches as $m ) {
            if ( $m->get_vimeo_id() === $vimeo_id ) {
                return $m;
            }
        }

        return null;
    }

    /**
     * A conflict is an embed the strategy would not touch because it could
     * not be identified safely. It is counted separately from failures and
     * listed for the admin with the post to check, and nothing is written.
     */
    private static function record_conflict( string $run_id, Embed_Match $match, string $reason ): void {
        self::log( "[$run_id] CONFLICT: embed {$match->get_embed_id()} in post {$match->get_post_id()}: {$reason}" );
        self::increment_counter( $run_id, 'embed_conflict' );

        $option    = "livid_run_{$run_id}_conflicts";
        $conflicts = get_option( $option, [] );
        $conflicts = is_array( $conflicts ) ? $conflicts : [];
        if ( count( $conflicts ) < self::MAX_RECORDED_CONFLICTS ) {
            $record = [
                'embed_id' => $match->get_embed_id(),
                'post_id'  => $match->get_post_id(),
                'type'     => $match->get_type(),
                'vimeo_id' => $match->get_vimeo_id(),
                'reason'   => $reason,
            ];
            if ( $match->get_type() === 'essential_grid' ) {
                $record['source'] = 'essential_grid';
                $record['grid_id'] = (int) ( $match->get_locator()['grid_id'] ?? 0 );
            }
            $conflicts[] = $record;
            update_option( $option, $conflicts, false );
        }
    }

    private static function increment_counter( string $run_id, string $key ): void {
        $option = "livid_run_{$run_id}_{$key}";
        $value  = (int) get_option( $option, 0 );
        update_option( $option, $value + 1, false );
    }

    private static function log( string $message ): void {
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( '[Livid Migration] ' . $message );
        }
    }
}
