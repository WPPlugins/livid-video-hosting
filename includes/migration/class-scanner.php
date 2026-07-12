<?php

namespace Livid\Migration;

final class Scanner {

    /** @var Strategy_Registry */
    private $strategies;

    public function __construct( Strategy_Registry $strategies ) {
        $this->strategies = $strategies;
    }

    /**
     * Scan a single post for Vimeo embeds across all registered strategies.
     *
     * Each strategy declares its source via get_source(); 'post_content' reads
     * $post->post_content, 'meta:<key>' reads the named post meta value.
     *
     * @return Embed_Match[]
     */
    public function scan_post( int $post_id ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return [];
        }

        $matches = [];
        foreach ( $this->strategies->all() as $strategy ) {
            $content = self::read_source( $post, $strategy->get_source() );
            if ( $content === '' ) {
                continue;
            }
            $matches = array_merge( $matches, $strategy->scan( $post_id, $content ) );
        }
        return $matches;
    }

    /**
     * Read the source content for a given strategy source descriptor.
     */
    public static function read_source( \WP_Post $post, string $source ): string {
        if ( $source === 'post_content' ) {
            return (string) $post->post_content;
        }
        if ( strpos( $source, 'meta:' ) === 0 ) {
            $meta_key = substr( $source, 5 );
            $value    = get_post_meta( $post->ID, $meta_key, true );
            return is_string( $value ) ? $value : '';
        }
        if ( strpos( $source, 'meta_serialized:' ) === 0 ) {
            $meta_key = substr( $source, 16 );
            $value    = get_post_meta( $post->ID, $meta_key, true );
            return is_array( $value ) ? serialize( $value ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
        }
        return '';
    }
}
