<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

final class Vimeo_Shortcode_Strategy implements Strategy_Interface {

    /**
     * Matches common [vimeo ...] shortcode variants:
     *   [vimeo 123456789]
     *   [vimeo id="123456789"]
     *   [vimeo id='123456789']
     *   [vimeo https://vimeo.com/123456789]
     *   [vimeo url="https://vimeo.com/123456789"]
     *   [vimeo clip_id="123456789"]
     */
    private const PATTERN = '/
        \[vimeo
        \s+
        (?:
            (?:id|clip_id)\s*=\s*["\']?(\d+)["\']?   # (1) id="123" or clip_id="123"
            |
            (?:url)\s*=\s*["\']?                       # url="..."
                (https?:\/\/[^\s\]"\']+)               # (2) full URL
            ["\']?
            |
            (https?:\/\/[^\s\]]+)                      # (3) bare URL as shortcode content
            |
            (\d+)                                      # (4) bare numeric ID
        )
        [^\]]*                                         # remaining attributes
        \]
    /xi';

    public function get_type(): string {
        return 'vimeo_shortcode';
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
        $locator = $match->get_locator();
        $offset  = $locator['shortcode_offset'] ?? null;
        $length  = $locator['shortcode_length'] ?? null;

        if ( ! is_int( $offset ) || ! is_int( $length ) ) {
            throw new Rewrite_Exception( 'Missing shortcode_offset/shortcode_length in locator' );
        }

        $existing = substr( $post_content, $offset, $length );

        if ( stripos( $existing, '[vimeo' ) !== 0 && stripos( $existing, '<!-- wp:shortcode' ) !== 0 ) {
            return $post_content;
        }

        $is_block  = ! empty( $locator['is_block'] );
        $livid_url = $context->get_livid_url();
        $dims      = self::extract_dimensions( $existing );

        if ( $is_block || has_blocks( $post_content ) ) {
            $replacement = self::build_embed_block( $livid_url, $dims );
        } else {
            $replacement = $livid_url;
        }

        return substr_replace( $post_content, $replacement, $offset, $length );
    }

    /**
     * Scan block content for [vimeo] shortcodes inside core/shortcode blocks
     * or freeform (null) blocks.
     */
    private function scan_block_content( int $post_id, string $post_content ): array {
        $blocks      = parse_blocks( $post_content );
        $matches     = [];
        $search_from = 0;

        foreach ( $blocks as $block ) {
            $block_name = $block['blockName'];
            $inner_html = $block['innerHTML'] ?? '';

            if ( $block_name !== 'core/shortcode' && $block_name !== null ) {
                if ( ! empty( $inner_html ) ) {
                    $pos = strpos( $post_content, $inner_html, $search_from );
                    if ( $pos !== false ) {
                        $search_from = $pos + strlen( $inner_html );
                    }
                }
                continue;
            }

            if ( ! preg_match( self::PATTERN, $inner_html, $m ) ) {
                if ( ! empty( $inner_html ) ) {
                    $pos = strpos( $post_content, $inner_html, $search_from );
                    if ( $pos !== false ) {
                        $search_from = $pos + strlen( $inner_html );
                    }
                }
                continue;
            }

            $vimeo_id = $this->extract_vimeo_id_from_match( $m );
            if ( $vimeo_id === null ) {
                continue;
            }

            if ( $block_name === 'core/shortcode' ) {
                $block_marker = '<!-- wp:shortcode -->';
                $block_pos    = strpos( $post_content, $block_marker, $search_from );
                if ( $block_pos === false ) {
                    continue;
                }
                $end_marker = '<!-- /wp:shortcode -->';
                $end_pos    = strpos( $post_content, $end_marker, $block_pos );
                if ( $end_pos === false ) {
                    continue;
                }
                $block_length = ( $end_pos + strlen( $end_marker ) ) - $block_pos;
                $search_from  = $end_pos + strlen( $end_marker );

                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $vimeo_id,
                    [
                        'shortcode_offset' => $block_pos,
                        'shortcode_length' => $block_length,
                        'is_block'         => true,
                    ],
                    [ 'label' => sprintf( '[vimeo] shortcode block (video %s)', $vimeo_id ) ]
                );
            } else {
                $sc_pos = strpos( $post_content, $m[0], $search_from );
                if ( $sc_pos === false ) {
                    continue;
                }
                $search_from = $sc_pos + strlen( $m[0] );

                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    $this->get_type(),
                    $vimeo_id,
                    [
                        'shortcode_offset' => $sc_pos,
                        'shortcode_length' => strlen( $m[0] ),
                        'is_block'         => false,
                    ],
                    [ 'label' => sprintf( '[vimeo] shortcode (video %s)', $vimeo_id ) ]
                );
            }
        }

        return $matches;
    }

    private function scan_classic_content( int $post_id, string $post_content ): array {
        $matches = [];

        if ( ! preg_match_all( self::PATTERN, $post_content, $all_matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return [];
        }

        foreach ( $all_matches as $m ) {
            $full_match = $m[0][0];
            $offset     = $m[0][1];

            $vimeo_id = $this->extract_vimeo_id_from_offset_match( $m );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'shortcode_offset' => $offset, 'shortcode_length' => strlen( $full_match ) ],
                [ 'label' => sprintf( '[vimeo] shortcode (video %s)', $vimeo_id ) ]
            );
        }

        return $matches;
    }

    private function extract_vimeo_id_from_match( array $m ): ?string {
        if ( ! empty( $m[1] ) ) {
            return $m[1];
        } elseif ( ! empty( $m[2] ) ) {
            return Vimeo_Url_Parser::extract_id( $m[2] );
        } elseif ( ! empty( $m[3] ) ) {
            return Vimeo_Url_Parser::extract_id( $m[3] );
        } elseif ( ! empty( $m[4] ) ) {
            return $m[4];
        }
        return null;
    }

    /**
     * Same as extract_vimeo_id_from_match but for PREG_OFFSET_CAPTURE results
     * where each group is [value, offset].
     */
    private function extract_vimeo_id_from_offset_match( array $m ): ?string {
        if ( ! empty( $m[1][0] ) ) {
            return $m[1][0];
        } elseif ( ! empty( $m[2][0] ) ) {
            return Vimeo_Url_Parser::extract_id( $m[2][0] );
        } elseif ( ! empty( $m[3][0] ) ) {
            return Vimeo_Url_Parser::extract_id( $m[3][0] );
        } elseif ( ! empty( $m[4][0] ) ) {
            return $m[4][0];
        }
        return null;
    }

    /**
     * Extract w/width and h/height from a [vimeo] shortcode string.
     * Handles both space-separated (w=500 h=280) and &-separated (w=500&h=280).
     *
     * @return array{width?: int, height?: int}
     */
    private static function extract_dimensions( string $shortcode_text ): array {
        $dims = [];

        if ( preg_match( '/\b(?:w|width)\s*=\s*["\']?(\d+)/i', $shortcode_text, $wm ) ) {
            $dims['width'] = (int) $wm[1];
        }
        if ( preg_match( '/\b(?:h|height)\s*=\s*["\']?(\d+)/i', $shortcode_text, $hm ) ) {
            $dims['height'] = (int) $hm[1];
        }

        return $dims;
    }

    /**
     * Build a core/embed block, optionally with width/height attributes.
     */
    private static function build_embed_block( string $livid_url, array $dims ): string {
        $attrs = [
            'url'              => $livid_url,
            'type'             => 'video',
            'providerNameSlug' => 'livid',
        ];

        $style_parts = [];
        if ( ! empty( $dims['width'] ) ) {
            $style_parts[] = 'max-width:' . $dims['width'] . 'px';
        }

        $attrs_json = wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES );

        $figure_style = '';
        if ( ! empty( $style_parts ) ) {
            $figure_style = ' style="' . implode( ';', $style_parts ) . '"';
        }

        $wrapper_attrs = '';
        if ( ! empty( $dims['width'] ) ) {
            $wrapper_attrs .= ' width="' . $dims['width'] . '"';
        }
        if ( ! empty( $dims['height'] ) ) {
            $wrapper_attrs .= ' height="' . $dims['height'] . '"';
        }

        return '<!-- wp:embed ' . $attrs_json . ' -->' . "\n"
            . '<figure class="wp-block-embed is-type-video is-provider-livid wp-block-embed-livid"' . $figure_style . '>'
            . '<div class="wp-block-embed__wrapper"' . $wrapper_attrs . '>' . "\n"
            . $livid_url . "\n"
            . '</div></figure>' . "\n"
            . '<!-- /wp:embed -->';
    }
}
