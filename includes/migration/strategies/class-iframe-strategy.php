<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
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

    public function scan( int $post_id, string $post_content ): array {
        $matches   = [];
        $processor = new \WP_HTML_Tag_Processor( $post_content );
        $index     = 0;

        while ( $processor->next_tag( 'iframe' ) ) {
            $src = $processor->get_attribute( 'src' );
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
                [ 'iframe_index' => $index ],
                [ 'label' => sprintf( 'Iframe embed (video %s)', $vimeo_id ) ]
            );
            $index++;
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator = $match->get_locator();
        $target  = $locator['iframe_index'] ?? null;
        if ( ! is_int( $target ) ) {
            throw new Rewrite_Exception( 'Missing iframe_index in locator' );
        }

        $processor = new \WP_HTML_Tag_Processor( $post_content );
        $index     = 0;

        while ( $processor->next_tag( 'iframe' ) ) {
            $src = $processor->get_attribute( 'src' );
            if ( ! is_string( $src ) || Vimeo_Url_Parser::extract_id( $src ) === null ) {
                continue;
            }
            if ( $index === $target ) {
                $new_src = self::transfer_universal_params( $src, $context->get_livid_player_url() );
                $processor->set_attribute( 'src', $new_src );
                $html = $processor->get_updated_html();
                return self::strip_vimeo_player_script( $html );
            }
            $index++;
        }

        return $post_content;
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
