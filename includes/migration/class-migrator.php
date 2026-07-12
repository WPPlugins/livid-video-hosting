<?php

namespace Livid\Migration;

defined( 'ABSPATH' ) || exit;

final class Migrator {

    /** @var Strategy_Registry */
    private $strategies;

    public function __construct( Strategy_Registry $strategies ) {
        $this->strategies = $strategies;
    }

    /**
     * Rewrite a single embed in its post's content.
     *
     * Locators computed at scan time may be stale if earlier migrations
     * have already modified the same post. We re-scan the current content
     * to obtain a fresh locator for the target Vimeo ID before rewriting.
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

        $post = get_post( $post_id );
        if ( ! $post ) {
            self::log( "[$run_id] FAIL: Post {$post_id} not found" );
            throw new \RuntimeException( esc_html( sprintf( 'Post %d not found', $post_id ) ) );
        }

        $strategy = $this->strategies->get( $type );
        $source   = $strategy->get_source();
        $content  = Scanner::read_source( $post, $source );

        $fresh_match = $this->relocate( $strategy, $post_id, $content, $vimeo_id );
        if ( $fresh_match === null ) {
            self::log( "[$run_id] SKIP: Vimeo ID {$vimeo_id} no longer found by {$type} in post {$post_id} (already migrated?)" );
            self::increment_counter( $run_id, 'embed_done' );
            return;
        }

        $new_content = $strategy->rewrite( $content, $fresh_match, $context );

        if ( $new_content === $content ) {
            self::log( "[$run_id] SKIP: Content unchanged after rewrite (embed {$embed_id})" );
            self::increment_counter( $run_id, 'embed_done' );
            return;
        }

        self::log( "[$run_id] Content changed (" . strlen( $content ) . " -> " . strlen( $new_content ) . " bytes)" );

        wp_set_current_user( $context->get_initiating_user_id() );

        $write_ok = $this->write_back( $post, $source, $new_content, $context, $run_id );

        if ( $write_ok ) {
            self::log( "[$run_id] OK: Post {$post_id} updated (embed {$embed_id})" );
            self::increment_counter( $run_id, 'embed_done' );
        } else {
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
        string $new_content,
        Rewrite_Context $context,
        string $run_id
    ): bool {
        if ( $source === 'post_content' ) {
            $revision_hook = function ( $revision_id ) use ( $context ) {
                update_metadata(
                    'post',
                    $revision_id,
                    '_livid_migration_run_id',
                    $context->get_migration_run_id()
                );
            };
            add_action( '_wp_put_post_revision', $revision_hook );

            $result = wp_update_post( [
                'ID'           => $post->ID,
                'post_content' => wp_slash( $new_content ),
            ], true );

            remove_action( '_wp_put_post_revision', $revision_hook );

            if ( is_wp_error( $result ) ) {
                self::log( "[$run_id] FAIL: wp_update_post error: " . $result->get_error_message() );
                return false;
            }
            return true;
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

        self::log( "[$run_id] FAIL: Unknown source '{$source}'" );
        return false;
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
