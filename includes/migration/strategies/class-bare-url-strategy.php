<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

final class Bare_Url_Strategy implements Strategy_Interface {

    private const VIMEO_URL_LINE_PATTERN = '{
        ^                                   # start of line
        (\s*)                               # (1) optional leading whitespace
        (https?://                          # (2) the URL
            (?:www\.)?
            (?:player\.)?
            vimeo\.com
            /[^\s<>"\']+                    # path + query
        )
        (\s*)                               # (3) optional trailing whitespace
        $                                   # end of line
    }xm';

    /** Matches <p>VIMEO_URL</p> where the URL is the sole content. */
    private const VIMEO_URL_IN_P_PATTERN = '{
        <p[^>]*>                            # opening <p> (with optional attributes)
        \s*
        (https?://                          # (1) the URL
            (?:www\.)?
            (?:player\.)?
            vimeo\.com
            /[^\s<>"\']+
        )
        \s*
        </p>                                # closing </p>
    }xi';

    public function get_type(): string {
        return 'bare_url';
    }

    public function get_source(): string {
        return 'post_content';
    }

    public function scan( int $post_id, string $post_content ): array {
        if ( has_blocks( $post_content ) ) {
            return $this->scan_block_content( $post_id, $post_content );
        }
        return $this->scan_classic_content( $post_id, $post_content );
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator    = $match->get_locator();
        $url_offset = $locator['url_offset'] ?? null;
        $url_length = $locator['url_length'] ?? null;

        if ( ! is_int( $url_offset ) || ! is_int( $url_length ) ) {
            throw new Rewrite_Exception( 'Missing url_offset/url_length in locator' );
        }

        $existing_url = substr( $post_content, $url_offset, $url_length );

        if ( Vimeo_Url_Parser::extract_id( $existing_url ) === null ) {
            // Already migrated or content shifted — no-op.
            return $post_content;
        }

        $new_content = substr_replace(
            $post_content,
            $context->get_livid_url(),
            $url_offset,
            $url_length
        );

        $this->clear_oembed_cache( $match->get_post_id(), $existing_url );

        return $new_content;
    }

    /**
     * Scan Gutenberg content for paragraph or freeform blocks whose only
     * content is a Vimeo URL. Freeform blocks (blockName === null) hold
     * classic content that appears between block delimiters.
     */
    private function scan_block_content( int $post_id, string $post_content ): array {
        $blocks      = parse_blocks( $post_content );
        $matches     = [];
        $search_from = 0;

        foreach ( $blocks as $block ) {
            $inner_html = $block['innerHTML'] ?? '';

            if ( $block['blockName'] !== 'core/paragraph' && $block['blockName'] !== null ) {
                if ( ! empty( $inner_html ) ) {
                    $pos = strpos( $post_content, $inner_html, $search_from );
                    if ( $pos !== false ) {
                        $search_from = $pos + strlen( $inner_html );
                    }
                }
                continue;
            }

            if ( $block['blockName'] === null ) {
                $line_matches = $this->extract_urls_from_classic( $post_id, $inner_html, $post_content, $search_from );
                $matches      = array_merge( $matches, $line_matches );
                if ( ! empty( $inner_html ) ) {
                    $pos = strpos( $post_content, $inner_html, $search_from );
                    if ( $pos !== false ) {
                        $search_from = $pos + strlen( $inner_html );
                    }
                }
                continue;
            }

            $inner = trim( wp_strip_all_tags( $inner_html ) );
            if ( empty( $inner ) ) {
                continue;
            }

            $vimeo_id = Vimeo_Url_Parser::extract_id( $inner );
            if ( $vimeo_id === null ) {
                if ( ! empty( $inner_html ) ) {
                    $pos = strpos( $post_content, $inner_html, $search_from );
                    if ( $pos !== false ) {
                        $search_from = $pos + strlen( $inner_html );
                    }
                }
                continue;
            }

            $block_pos = strpos( $post_content, $inner_html, $search_from );
            if ( $block_pos === false ) {
                continue;
            }
            $url_pos_in_block = strpos( $inner_html, $inner );
            if ( $url_pos_in_block === false ) {
                continue;
            }
            $offset = $block_pos + $url_pos_in_block;
            $search_from = $block_pos + strlen( $inner_html );

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'url_offset' => $offset, 'url_length' => strlen( $inner ) ],
                [ 'label' => sprintf( 'Bare URL (video %s)', $vimeo_id ) ]
            );
        }

        return $matches;
    }

    /**
     * Extract Vimeo URLs from a classic/freeform HTML fragment. Matches both
     * own-line bare URLs and URLs that are the sole content of a <p> tag
     * (which WordPress auto-embeds at render time).
     */
    private function extract_urls_from_classic( int $post_id, string $html, string $post_content, int $search_from = 0 ): array {
        $matches  = [];
        $seen_ids = [];

        // Own-line bare URLs (not inside any tag).
        if ( preg_match_all( self::VIMEO_URL_LINE_PATTERN, $html, $all_matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $all_matches[2] as $m ) {
                $url = $m[0];

                $vimeo_id = Vimeo_Url_Parser::extract_id( $url );
                if ( $vimeo_id === null ) {
                    continue;
                }

                $offset = strpos( $post_content, $url, $search_from );
                if ( $offset === false ) {
                    continue;
                }

                if ( $this->is_inside_tag( $post_content, $offset ) ) {
                    continue;
                }

                $seen_ids[ $vimeo_id . '@' . $offset ] = true;

                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $vimeo_id,
                    [ 'url_offset' => $offset, 'url_length' => strlen( $url ) ],
                    [ 'label' => sprintf( 'Bare URL (video %s)', $vimeo_id ) ]
                );
            }
        }

        // URLs as sole content of a <p> tag (auto-embedded by WordPress).
        if ( preg_match_all( self::VIMEO_URL_IN_P_PATTERN, $html, $p_matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $p_matches[1] as $m ) {
                $url = $m[0];

                $vimeo_id = Vimeo_Url_Parser::extract_id( $url );
                if ( $vimeo_id === null ) {
                    continue;
                }

                $p_tag    = $p_matches[0][ array_search( $m, $p_matches[1], true ) ][0];
                $p_offset = strpos( $post_content, $p_tag, $search_from );
                if ( $p_offset === false ) {
                    continue;
                }

                $url_in_p = strpos( $p_tag, $url );
                $offset   = $p_offset + $url_in_p;

                $key = $vimeo_id . '@' . $offset;
                if ( isset( $seen_ids[ $key ] ) ) {
                    continue;
                }

                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $vimeo_id,
                    [ 'url_offset' => $offset, 'url_length' => strlen( $url ) ],
                    [ 'label' => sprintf( 'Bare URL in paragraph (video %s)', $vimeo_id ) ]
                );
            }
        }

        return $matches;
    }

    /**
     * Scan classic (non-block) content for own-line Vimeo URLs.
     */
    private function scan_classic_content( int $post_id, string $post_content ): array {
        $matches = [];

        if ( ! preg_match_all( self::VIMEO_URL_LINE_PATTERN, $post_content, $all_matches, PREG_OFFSET_CAPTURE ) ) {
            return [];
        }

        foreach ( $all_matches[2] as $m ) {
            $url    = $m[0];
            $offset = $m[1];

            $vimeo_id = Vimeo_Url_Parser::extract_id( $url );
            if ( $vimeo_id === null ) {
                continue;
            }

            if ( $this->is_inside_tag( $post_content, $offset ) ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'url_offset' => $offset, 'url_length' => strlen( $url ) ],
                [ 'label' => sprintf( 'Bare URL (video %s)', $vimeo_id ) ]
            );
        }

        return $matches;
    }

    /**
     * Rough check: is the given offset inside an HTML tag (e.g. <a href="...">),
     * <pre>, <code>, or an HTML comment?
     */
    private function is_inside_tag( string $content, int $offset ): bool {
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
            // Check if this cached oEmbed corresponds to the old URL
            $hash = substr( $key, strlen( '_oembed_' ) );
            delete_post_meta( $post_id, $key );
            delete_post_meta( $post_id, '_oembed_time_' . $hash );
        }
    }
}
