<?php

namespace Livid\Migration;

/**
 * Validates the paired URLs returned by the Livid migration pickup API.
 *
 * The expected migration-target origin is injected by the caller. Requiring
 * an exact origin prevents a malformed or compromised pickup response from
 * writing an arbitrary URL into WordPress content.
 */
final class Livid_Url_Validator {

    /** @var string */
    private $scheme;

    /** @var string */
    private $host;

    /** @var int */
    private $port;

    public function __construct( string $expected_base_url ) {
        $parts = wp_parse_url( $expected_base_url );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
            throw new \InvalidArgumentException( 'Invalid expected Livid origin' );
        }

        $this->scheme = strtolower( (string) $parts['scheme'] );
        $this->host   = strtolower( (string) $parts['host'] );
        $this->port   = self::effective_port( $this->scheme, $parts['port'] ?? null );

        if ( ! in_array( $this->scheme, [ 'http', 'https' ], true ) ) {
            throw new \InvalidArgumentException( 'Invalid expected Livid scheme' );
        }
    }

    /**
     * Require a public /watch URL and player /embed URL for the same Livid ID.
     *
     * @throws \RuntimeException When either URL violates the pickup contract.
     */
    public function validate_pair( $livid_url, $livid_player_url ): void {
        $watch_id  = $this->validate_url( $livid_url, 'watch' );
        $player_id = $this->validate_url( $livid_player_url, 'embed' );

        if ( $watch_id !== $player_id ) {
            throw new \RuntimeException( 'Livid URL video IDs do not match' );
        }
    }

    /**
     * @param mixed  $url           Candidate URL.
     * @param string $expected_path Either watch or embed.
     * @return string Video ID from the URL.
     */
    private function validate_url( $url, string $expected_path ): string {
        if ( ! is_string( $url ) || trim( $url ) === '' || $url !== trim( $url ) ) {
            throw new \RuntimeException( 'Missing or invalid Livid URL' );
        }

        $parts = wp_parse_url( $url );
        if (
            ! is_array( $parts )
            || empty( $parts['scheme'] )
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            || isset( $parts['query'] )
            || isset( $parts['fragment'] )
        ) {
            throw new \RuntimeException( 'Malformed Livid URL' );
        }

        $scheme = strtolower( (string) $parts['scheme'] );
        $host   = strtolower( (string) $parts['host'] );
        $port   = self::effective_port( $scheme, $parts['port'] ?? null );

        if ( $scheme !== $this->scheme || $host !== $this->host || $port !== $this->port ) {
            throw new \RuntimeException( 'Livid URL origin does not match this migration' );
        }

        $path = (string) ( $parts['path'] ?? '' );
        if ( preg_match( '#^/' . preg_quote( $expected_path, '#' ) . '/([A-Za-z0-9_-]+)/?$#', $path, $matches ) !== 1 ) {
            throw new \RuntimeException( 'Livid URL has an invalid path' );
        }

        return $matches[1];
    }

    /**
     * Normalize omitted default ports so https://host and https://host:443
     * compare as the same origin.
     *
     * @param mixed $port Parsed port, if present.
     */
    private static function effective_port( string $scheme, $port ): int {
        if ( is_int( $port ) ) {
            return $port;
        }
        return $scheme === 'https' ? 443 : 80;
    }
}
