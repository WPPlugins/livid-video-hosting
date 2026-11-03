<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates Vimeo URLs that stand alone so WordPress auto-embeds them: a URL
 * on its own line, the sole content of a <p>, or a paragraph block holding
 * nothing but the URL.
 *
 * Units are every standalone URL of any host, in document order, plus (in
 * classic content) every [vimeo] shortcode. Rewriting a URL swaps it for
 * another and keeps the line or paragraph, and the shortcode strategy turns
 * a migrated [vimeo] shortcode into a standalone URL line, so counting both
 * kinds keeps every index stable no matter which strategy runs first.
 */
final class Bare_Url_Strategy implements Strategy_Interface {

    /** A URL that is the only thing on its line. */
    private const URL_LINE_PATTERN = '{^\s*((?:https?:)?//[^\s<>"\']+)\s*$}m';

    /** <p>URL</p> where the URL is the sole content. */
    private const URL_IN_P_PATTERN = '{<p[^>]*>\s*((?:https?:)?//[^\s<>"\']+)\s*</p>}i';

    /** A whole string that is nothing but a URL. */
    private const URL_ONLY_PATTERN = '{^(?:https?:)?//[^\s<>"\']+$}';

    public function get_type(): string {
        return 'bare_url';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        $units   = self::units( $post_content );
        $urls    = array_column( $units, 'url' );
        $matches = [];

        foreach ( $units as $index => $unit ) {
            if ( $unit['kind'] !== 'url' ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['url'] );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'url_index' => $index ] + Unit_Locator::fields( $unit['url'], $urls ),
                [ 'label' => sprintf( '%s (video %s)', $unit['label'], $vimeo_id ) ]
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
            (int) ( $locator['url_index'] ?? -1 ),
            $units,
            static function ( array $unit ) {
                return $unit['kind'] === 'url' ? $unit['url'] : null;
            },
            static function ( array $unit ) use ( $context ) {
                return $unit['kind'] === 'url' && Unit_Locator::is_watch_replacement( $unit['url'], $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $unit        = $units[ $target ];
        $new_content = substr_replace(
            $post_content,
            $context->get_livid_url(),
            $unit['offset'],
            strlen( $unit['url'] )
        );

        $this->clear_oembed_cache( $match->get_post_id(), $unit['url'] );

        return $new_content;
    }

    /**
     * Every standalone URL in the content, in document order. Classic
     * content also lists [vimeo] shortcodes, which the shortcode strategy
     * rewrites into standalone URL lines.
     *
     * @return array<int, array{kind: string, offset: int, url: string, label: string}>
     */
    private static function units( string $post_content ): array {
        if ( has_blocks( $post_content ) ) {
            $found = self::units_in_block_content( $post_content );
        } else {
            $found = self::units_in_fragment( $post_content, 0, $post_content, false );
            if ( preg_match_all( Vimeo_Shortcode_Strategy::PATTERN, $post_content, $shortcodes, PREG_OFFSET_CAPTURE ) ) {
                foreach ( $shortcodes[0] as $m ) {
                    $found[] = [ 'kind' => 'shortcode', 'offset' => $m[1], 'url' => '', 'label' => '[vimeo] shortcode' ];
                }
            }
        }

        $by_offset = [];
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $post_content );
        foreach ( $found as $unit ) {
            $unit['kind']                = \Livid\Avada\Dynamic_Sources::offset_is_inactive( $unit['offset'], $inactive ) ? 'inactive' : ( $unit['kind'] ?? 'url' );
            $by_offset[ $unit['offset'] ] = $unit;
        }
        ksort( $by_offset );
        return array_values( $by_offset );
    }

    /**
     * Block content: paragraph blocks whose only content is a URL, plus
     * freeform (classic) chunks between blocks. URLs inside other blocks,
     * such as the wrapper of a core/embed block, are not standalone.
     */
    private static function units_in_block_content( string $post_content ): array {
        $units       = [];
        $search_from = 0;

        foreach ( parse_blocks( $post_content ) as $block ) {
            $name       = $block['blockName'];
            $inner_html = (string) ( $block['innerHTML'] ?? '' );
            if ( $inner_html === '' ) {
                continue;
            }

            $block_pos = strpos( $post_content, $inner_html, $search_from );
            if ( $block_pos === false ) {
                continue;
            }
            $search_from = $block_pos + strlen( $inner_html );

            if ( $name === null ) {
                $units = array_merge( $units, self::units_in_fragment( $inner_html, $block_pos, $post_content, true ) );
                continue;
            }
            if ( $name !== 'core/paragraph' ) {
                continue;
            }

            // A linked URL belongs to Anchor_Strategy, not to auto-embed.
            $tags = new \WP_HTML_Tag_Processor( $inner_html );
            if ( $tags->next_tag( 'a' ) ) {
                continue;
            }
            $inner = trim( wp_strip_all_tags( $inner_html ) );
            if ( $inner === '' || ! preg_match( self::URL_ONLY_PATTERN, $inner ) ) {
                continue;
            }
            $url_pos = strpos( $inner_html, $inner );
            if ( $url_pos === false ) {
                continue;
            }

            $units[] = [
                'offset' => $block_pos + $url_pos,
                'url'    => $inner,
                'label'  => 'Bare URL in paragraph block',
            ];
        }

        return $units;
    }

    /**
     * Classic HTML: URLs on their own line, and (for freeform chunks inside
     * block content) URLs that are the sole content of a <p>.
     */
    private static function units_in_fragment( string $html, int $base, string $post_content, bool $include_p ): array {
        $units = [];

        if ( preg_match_all( self::URL_LINE_PATTERN, $html, $line_matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $line_matches[1] as $m ) {
                $offset = $base + $m[1];
                if ( self::is_inside_tag( $post_content, $offset ) ) {
                    continue;
                }
                $units[] = [ 'offset' => $offset, 'url' => $m[0], 'label' => 'Bare URL' ];
            }
        }

        if ( $include_p && preg_match_all( self::URL_IN_P_PATTERN, $html, $p_matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $p_matches[1] as $m ) {
                $units[] = [ 'offset' => $base + $m[1], 'url' => $m[0], 'label' => 'Bare URL in paragraph' ];
            }
        }

        return $units;
    }

    /**
     * Rough check: is the given offset inside an HTML tag (e.g. <a href="...">),
     * <pre>, <code>, or an HTML comment?
     */
    private static function is_inside_tag( string $content, int $offset ): bool {
        $before = substr( $content, 0, $offset );

        // Inside an HTML comment?
        $last_comment_open  = strrpos( $before, '<!--' );
        $last_comment_close = strrpos( $before, '-->' );
        if ( $last_comment_open !== false && ( $last_comment_close === false || $last_comment_close < $last_comment_open ) ) {
            return true;
        }

        // Inside <pre> or <code>?
        foreach ( [ 'pre', 'code' ] as $tag ) {
            $last_open  = strripos( $before, "<{$tag}" );
            $last_close = strripos( $before, "</{$tag}>" );
            if ( $last_open !== false && ( $last_close === false || $last_close < $last_open ) ) {
                return true;
            }
        }

        // Inside an HTML tag attribute (e.g. <a href="...">)?
        $last_lt = strrpos( $before, '<' );
        $last_gt = strrpos( $before, '>' );
        if ( $last_lt !== false && ( $last_gt === false || $last_gt < $last_lt ) ) {
            return true;
        }

        return false;
    }

    private function clear_oembed_cache( int $post_id, string $old_url ): void {
        $meta = get_post_meta( $post_id );
        if ( ! is_array( $meta ) ) {
            return;
        }

        foreach ( $meta as $key => $values ) {
            if ( strpos( $key, '_oembed_' ) !== 0 || strpos( $key, '_oembed_time_' ) === 0 ) {
                continue;
            }
            $hash = substr( $key, strlen( '_oembed_' ) );
            delete_post_meta( $post_id, $key );
            delete_post_meta( $post_id, '_oembed_time_' . $hash );
        }
    }
}
