<?php

namespace Livid\Migration;

final class Livid_Client {

    /** @var string */
    private $base_url;

    public function __construct( string $base_url ) {
        $this->base_url = rtrim( $base_url, '/' );
    }

    /**
     * Server-to-server: retrieve a confirmed selection using the pickup token.
     *
     * @throws Pickup_Exception On 401/410/network failure/malformed response.
     */
    public function pickup_selection( string $session_id, string $pickup_token ): array {
        $url = $this->base_url . '/external-migrations/' . rawurlencode( $session_id ) . '/pickup';

        $response = wp_remote_post( $url, [
            'headers' => [
                'X-Livid-Pickup-Token' => $pickup_token,
                'Accept'               => 'application/json',
            ],
            'timeout' => 30,
        ] );

        if ( is_wp_error( $response ) ) {
            $this->record_health( 0, 'network_error' );
            throw new Pickup_Exception(
                esc_html( 'Network error: ' . $response->get_error_message() )
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );

        $this->record_health( $code, 'http_response' );

        if ( $code === 401 ) {
            throw new Pickup_Exception( 'Pickup token invalid or expired', 401 );
        }
        if ( $code === 410 ) {
            throw new Pickup_Exception( 'Migration session expired', 410 );
        }
        if ( $code < 200 || $code >= 300 ) {
            throw new Pickup_Exception( esc_html( "Unexpected response: HTTP {$code}" ), (int) $code );
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if (
            ! is_array( $body )
            || ! isset( $body['selection'] )
            || ! is_array( $body['selection'] )
            || ( $body['sessionId'] ?? '' ) !== $session_id
            || ( $body['sourcePlatform'] ?? '' ) !== 'wordpress'
        ) {
            $this->record_health( $code, 'invalid_response' );
            throw new Pickup_Exception( 'Malformed pickup response (HTTP ' . $code . ')' );
        }

        $this->record_health( $code, 'selection_received' );
        return $body;
    }

    private function record_health( int $status, string $outcome ): void {
        update_option( 'livid_last_pickup_health', [
            'checked_at_gmt' => gmdate( 'c' ), 'http_status' => $status, 'outcome' => $outcome,
        ], false );
    }
}
