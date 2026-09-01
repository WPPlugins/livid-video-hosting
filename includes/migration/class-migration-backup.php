<?php

namespace Livid\Migration;

/**
 * Immutable snapshots for migration sources WordPress revisions do not cover.
 *
 * Each run/post/source gets its own non-autoloaded option. add_option() makes
 * creation atomic, and retries accept the existing record without replacing
 * the original value.
 */
final class Migration_Backup {

    private const OPTION_PREFIX = 'livid_backup_';

    public function snapshot(
        \WP_Post $post,
        string $source,
        string $original_value,
        string $replacement_value,
        Rewrite_Context $context
    ): bool {
        $option_name = self::option_name(
            $context->get_migration_run_id(),
            $post->ID,
            $source
        );

        $existing = get_option( $option_name, null );
        if ( is_array( $existing ) ) {
            return (
                ( $existing['run_id'] ?? '' ) === $context->get_migration_run_id()
                && (int) ( $existing['post_id'] ?? 0 ) === (int) $post->ID
                && ( $existing['source'] ?? '' ) === $source
                && array_key_exists( 'original_value', $existing )
                && array_key_exists( 'replacement_value', $existing )
            );
        }
        if ( $existing !== null ) {
            return false;
        }

        $snapshot = [
            'version'            => 1,
            'run_id'             => $context->get_migration_run_id(),
            'post_id'            => (int) $post->ID,
            'source'             => $source,
            'original_value'     => $original_value,
            'replacement_value'  => $replacement_value,
            'initiating_user_id' => $context->get_initiating_user_id(),
            'created_at'         => gmdate( 'c' ),
        ];

        if ( add_option( $option_name, $snapshot, '', false ) ) {
            return true;
        }

        // Another worker may have atomically created the same immutable
        // snapshot. Accept it only if it identifies this exact source.
        $existing = get_option( $option_name, null );
        return (
            is_array( $existing )
            && ( $existing['run_id'] ?? '' ) === $context->get_migration_run_id()
            && (int) ( $existing['post_id'] ?? 0 ) === (int) $post->ID
            && ( $existing['source'] ?? '' ) === $source
            && array_key_exists( 'original_value', $existing )
            && array_key_exists( 'replacement_value', $existing )
        );
    }

    public static function option_name( string $run_id, int $post_id, string $source ): string {
        $safe_run = preg_replace( '/[^a-zA-Z0-9_-]/', '', $run_id );
        return self::OPTION_PREFIX
            . $safe_run
            . '_'
            . $post_id
            . '_'
            . substr( hash( 'sha256', $source ), 0, 20 );
    }
}
