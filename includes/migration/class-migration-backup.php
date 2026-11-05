<?php

namespace Livid\Migration;

/**
 * Immutable snapshots independent of WordPress revision settings and retention.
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

    /** Native entities have their own identity; they are never fake WP posts. */
    public function snapshot_entity(
        string $entity_type,
        int $entity_id,
        string $source,
        string $original_value,
        string $replacement_value,
        Rewrite_Context $context
    ): bool {
        if ( ! preg_match( '/^[a-z][a-z0-9_]*$/D', $entity_type ) || $entity_id <= 0 || $source === '' ) { return false; }
        $name = self::entity_option_name( $context->get_migration_run_id(), $entity_type, $entity_id, $source );
        $valid = static function ( $value ) use ( $entity_type, $entity_id, $source, $context ): bool {
            return is_array( $value ) && ( $value['version'] ?? null ) === 2
                && ( $value['run_id'] ?? '' ) === $context->get_migration_run_id()
                && ( $value['entity_type'] ?? '' ) === $entity_type && ( $value['entity_id'] ?? null ) === $entity_id
                && ( $value['source'] ?? '' ) === $source
                && isset( $value['original_value'], $value['replacement_value'] )
                && is_string( $value['original_value'] ) && is_string( $value['replacement_value'] );
        };
        $existing = get_option( $name, null );
        if ( $existing !== null ) { return $valid( $existing ); }
        $snapshot = [
            'version' => 2, 'run_id' => $context->get_migration_run_id(),
            'entity_type' => $entity_type, 'entity_id' => $entity_id, 'source' => $source,
            'original_value' => $original_value, 'replacement_value' => $replacement_value,
            'initiating_user_id' => $context->get_initiating_user_id(), 'created_at' => gmdate( 'c' ),
        ];
        if ( add_option( $name, $snapshot, '', false ) ) { return true; }
        return $valid( get_option( $name, null ) );
    }

    public static function entity_option_name( string $run_id, string $entity_type, int $entity_id, string $source ): string {
        $identity = $entity_type . '|' . $entity_id . '|' . $source;
        return self::OPTION_PREFIX . preg_replace( '/[^a-zA-Z0-9_-]/', '', $run_id )
            . '_entity_' . substr( hash( 'sha256', $identity ), 0, 32 );
    }
}
