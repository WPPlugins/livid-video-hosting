<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

final class Iframe_Strategy implements Strategy_Interface {

    private const UNIVERSAL_PARAMS = [ 'autoplay', 'loop', 'muted' ];

    private const VIMEO_SCRIPT_PATTERN = '#\s*<script[^>]+player\.vimeo\.com/api/player\.js[^>]*></script>#i';

    public function get_type(): string {
        return 'iframe';
    }

    public function get_source(): string {
        return 'post_content';
    }

    /**
     * Units are every <iframe> in the content, Vimeo or not, so the index of
     * a Vimeo iframe does not move when a sibling is migrated or when a
     * YouTube iframe precedes it.
     */
    public function scan( int $post_id, string $post_content ): array {
        $srcs    = self::iframe_srcs( $post_content );
        $matches = [];

        foreach ( $srcs as $index => $src ) {
            if ( ! is_string( $src ) ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $src );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'iframe_index' => $index ] + Unit_Locator::fields( $src, $srcs ),
                [ 'label' => sprintf( 'Iframe embed (video %s)', $vimeo_id ) ]
            );
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator = $match->get_locator();
        $srcs    = self::iframe_srcs( $post_content );

        $target = Unit_Locator::resolve(
            $locator,
            (int) ( $locator['iframe_index'] ?? -1 ),
            $srcs,
            static function ( $src ) {
                return is_string( $src ) ? $src : null;
            },
            static function ( $src ) use ( $context ) {
                return Unit_Locator::is_player_replacement( $src, $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $processor = new \WP_HTML_Tag_Processor( $post_content );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            if ( $index === $target ) {
                $src     = (string) $processor->get_attribute( 'src' );
                $new_src = self::transfer_universal_params( $src, $context->get_livid_player_url() );
                $processor->set_attribute( 'src', $new_src );
                $updated = $processor->get_updated_html();
                // An unselected Vimeo player may still rely on its SDK. Only
                // remove the shared script after the final Vimeo iframe moves.
                foreach ( self::iframe_srcs( $updated, true ) as $remaining_src ) {
                    if ( is_string( $remaining_src ) && Vimeo_Url_Parser::extract_id( $remaining_src ) !== null ) {
                        return $updated;
                    }
                }
                return self::strip_vimeo_player_script( $updated );
            }
            $index++;
        }

        return $post_content;
    }

    /**
     * @return array<int, string|null> src of every iframe, in document order.
     */
    private static function iframe_srcs( string $html, bool $include_inactive = false ): array {
        $srcs      = [];
        $inactive  = $include_inactive ? [] : \Livid\Avada\Dynamic_Sources::inactive_html_indexes( $html, 'iframe' );
        $processor = new \WP_HTML_Tag_Processor( $html );
        while ( $processor->next_tag( 'iframe' ) ) {
            $src    = $processor->get_attribute( 'src' );
            $srcs[] = ! isset( $inactive[ count( $srcs ) ] ) && is_string( $src ) ? $src : null;
        }
        return $srcs;
    }

    /**
     * Carry only universal player params (autoplay, loop, muted) from the
     * Vimeo src to the Livid embed URL. Vimeo-specific params like badge,
     * autopause, player_id, and app_id are dropped.
     */
    private static function transfer_universal_params( string $vimeo_src, string $livid_url ): string {
        $vimeo_query = wp_parse_url( $vimeo_src, PHP_URL_QUERY );
        if ( empty( $vimeo_query ) ) {
            return $livid_url;
        }

        parse_str( $vimeo_query, $params );
        $keep = array_intersect_key( $params, array_flip( self::UNIVERSAL_PARAMS ) );

        if ( empty( $keep ) ) {
            return $livid_url;
        }

        $separator = ( strpos( $livid_url, '?' ) !== false ) ? '&' : '?';
        return $livid_url . $separator . http_build_query( $keep );
    }

    private static function strip_vimeo_player_script( string $html ): string {
        return preg_replace( self::VIMEO_SCRIPT_PATTERN, '', $html );
    }
}
