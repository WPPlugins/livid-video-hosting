<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

final class Wp_Embed_Shortcode_Strategy implements Strategy_Interface {

    /**
     * Matches [embed ...] URL [/embed] shortcodes holding any URL. Units are
     * every [embed] shortcode, so a migrated one (now holding a Livid URL)
     * still counts and later indexes do not move.
     */
    private const PATTERN = '/
        (\[embed[^\]]*\])     # (1) opening tag
        \s*
        (https?:\/\/[^\s\[]*)  # (2) the URL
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
        $units   = self::units( $post_content );
        $urls    = array_column( $units, 'url' );
        $matches = [];

        foreach ( $units as $index => $unit ) {
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['url'] );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'shortcode_index' => $index ] + Unit_Locator::fields( $unit['url'], $urls ),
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
        $units   = self::units( $post_content );

        $target = Unit_Locator::resolve(
            $locator,
            (int) ( $locator['shortcode_index'] ?? -1 ),
            $units,
            static function ( array $unit ) {
                return $unit['url'];
            },
            static function ( array $unit ) use ( $context ) {
                return Unit_Locator::is_watch_replacement( $unit['url'], $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $unit = $units[ $target ];
        return substr_replace(
            $post_content,
            $context->get_livid_url(),
            $unit['offset'],
            strlen( $unit['url'] )
        );
    }

    /**
     * @return array<int, array{offset: int, url: string}> every [embed] shortcode, in document order.
     */
    private static function units( string $post_content ): array {
        if ( ! preg_match_all( self::PATTERN, $post_content, $all, PREG_OFFSET_CAPTURE ) ) {
            return [];
        }
        $units = [];
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $post_content );
        foreach ( $all[2] as $m ) {
            $units[] = [ 'offset' => $m[1], 'url' => \Livid\Avada\Dynamic_Sources::offset_is_inactive( $m[1], $inactive ) ? '' : $m[0] ];
        }
        return $units;
    }
}
