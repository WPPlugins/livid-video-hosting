<?php

namespace Livid\Migration;

final class Manifest_Builder {

    private const SECRET_OPTION = 'livid_external_ref_secret';

    /**
     * Build a platform-agnostic manifest from stored scan results.
     *
     * @param array[] $embed_match_arrays Raw match arrays as stored in wp_options.
     * @param array   $site_context       {displayName, siteIdentifier}.
     */
    public function build( array $embed_match_arrays, array $site_context ): array {
        $items = [];
        foreach ( $embed_match_arrays as $match_data ) {
            $items[] = $this->to_manifest_item( $match_data );
        }

        return [
            'sourcePlatform' => 'wordpress',
            'sourceContext'  => $site_context,
            'items'          => $items,
        ];
    }

    /**
     * Encode match data into a signed, base64-encoded external_ref string.
     */
    public function encode_external_ref( array $match_data ): string {
        $payload = wp_json_encode( [
            'embed_id'   => $match_data['embed_id'],
            'post_id'    => $match_data['post_id'],
            'embed_type' => $match_data['type'],
            'vimeo_id'   => $match_data['vimeo_id'],
            'locator'    => $match_data['locator'],
        ] );

        $signature = hash_hmac( 'sha256', $payload, $this->get_signing_secret() );

        return base64_encode( wp_json_encode( [ 'p' => $payload, 's' => $signature ] ) );
    }

    /**
     * Decode and verify a signed external_ref.
     *
     * @throws \RuntimeException On tampered or invalid ref.
     */
    public function decode_external_ref( string $ref ): array {
        $wrapper = json_decode( base64_decode( $ref, true ) ?: '', true );

        if ( ! is_array( $wrapper ) || ! isset( $wrapper['p'], $wrapper['s'] ) ) {
            throw new \RuntimeException( 'Malformed external_ref' );
        }

        $expected = hash_hmac( 'sha256', $wrapper['p'], $this->get_signing_secret() );

        if ( ! hash_equals( $expected, $wrapper['s'] ) ) {
            throw new \RuntimeException( 'Invalid external_ref signature' );
        }

        $payload = json_decode( $wrapper['p'], true );

        if (
            ! is_array( $payload )
            || ! isset( $payload['embed_id'], $payload['post_id'], $payload['embed_type'], $payload['vimeo_id'], $payload['locator'] )
            || ! is_string( $payload['embed_id'] )
            || $payload['embed_id'] === ''
            || ! is_numeric( $payload['post_id'] )
            || (int) $payload['post_id'] <= 0
            || ! is_string( $payload['embed_type'] )
            || $payload['embed_type'] === ''
            || ! is_string( $payload['vimeo_id'] )
            || preg_match( '/^\d+$/', $payload['vimeo_id'] ) !== 1
            || ! is_array( $payload['locator'] )
        ) {
            throw new \RuntimeException( 'Malformed external_ref payload' );
        }

        return $payload;
    }

    /**
     * Ensure the HMAC signing secret exists, creating it on first call.
     */
    public static function ensure_signing_secret(): void {
        if ( ! get_option( self::SECRET_OPTION ) ) {
            update_option( self::SECRET_OPTION, wp_generate_password( 64, true, true ), false );
        }
    }

    private function to_manifest_item( array $match_data ): array {
        $post_id  = (int) $match_data['post_id'];
        $post     = get_post( $post_id );
        $title    = $post ? $post->post_title : "(post {$post_id})";
        $vimeo_id = $match_data['vimeo_id'];

        $groups = [
            [
                'key'   => 'post',
                'label' => $title,
                'url'   => $post ? get_permalink( $post ) : null,
            ],
        ];

        // Cluster ACF matches under the field they came from so they read
        // distinctly from render-controlled embeds in the selection UI.
        if ( ( $match_data['type'] ?? '' ) === 'acf' ) {
            $field_label = $match_data['display']['field'] ?? 'Custom field';
            $groups[]    = [
                'key'   => 'acf',
                'label' => sprintf( 'Custom field: %s', $field_label ),
            ];
        }

        return [
            'externalRef'    => $this->encode_external_ref( $match_data ),
            'videoRef'       => "vimeo:{$vimeo_id}",
            'label'          => $title,
            'groups'         => $groups,
            'contextSnippet' => $match_data['display']['label'] ?? null,
            'thumbnailUrl'  => "https://i.vimeocdn.com/video/{$vimeo_id}.jpg",
        ];
    }

    private function get_signing_secret(): string {
        $secret = get_option( self::SECRET_OPTION );

        if ( empty( $secret ) ) {
            self::ensure_signing_secret();
            $secret = get_option( self::SECRET_OPTION );
        }

        return $secret;
    }
}
