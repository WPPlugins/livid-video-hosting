<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

final class Wp_Embed_Shortcode_Strategy implements Strategy_Interface {

    /**
     * Matches [embed ...] URL [/embed] shortcodes containing a Vimeo URL.
     * Captures the full shortcode and the URL separately.
     */
    private const PATTERN = '/
        (\[embed[^\]]*\])     # (1) opening tag
        \s*
        (https?:\/\/           # (2) the URL
            (?:www\.)?
            (?:player\.)?
            vimeo\.com
            [^\s\[]*
        )
        \s*
        (\[\/embed\])          # (3) closing tag
    /xi';

    public function get_type(): string {
        return 'wp_embed_shortcode';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        $matches = [];

        if ( ! preg_match_all( self::PATTERN, $post_content, $all_matches, PREG_OFFSET_CAPTURE ) ) {
            return [];
        }

        foreach ( $all_matches[2] as $m ) {
            $url    = $m[0];
            $offset = $m[1];

            $vimeo_id = Vimeo_Url_Parser::extract_id( $url );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'shortcode_offset' => $offset, 'shortcode_length' => strlen( $url ) ],
                [ 'label' => sprintf( '[embed] shortcode (video %s)', $vimeo_id ) ]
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
        $offset  = $locator['shortcode_offset'] ?? null;
        $length  = $locator['shortcode_length'] ?? null;

        if ( ! is_int( $offset ) || ! is_int( $length ) ) {
            throw new Rewrite_Exception( 'Missing shortcode_offset/shortcode_length in locator' );
        }

        $existing = substr( $post_content, $offset, $length );

        if ( Vimeo_Url_Parser::extract_id( $existing ) === null ) {
            return $post_content;
        }

        return substr_replace(
            $post_content,
            $context->get_livid_url(),
            $offset,
            $length
        );
    }
}
