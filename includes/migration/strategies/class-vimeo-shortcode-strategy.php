<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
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
    public const PATTERN = '/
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

    /**
     * Units are every [vimeo] shortcode plus every form a migrated one takes:
     * a core/embed block in block content, a standalone URL line in classic
     * content. Counting the replacement forms keeps indexes stable after a
     * sibling is migrated.
     */
    public function scan( int $post_id, string $post_content ): array {
        $units        = self::units( $post_content );
        $fingerprints = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches      = [];

        foreach ( $units as $index => $unit ) {
            if ( empty( $unit['vimeo_id'] ) ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $unit['vimeo_id'],
                [
                    'unit_index' => $index,
                    'is_block'   => $unit['kind'] === 'shortcode_block',
                ] + Unit_Locator::fields( $unit['text'], $fingerprints ),
                [ 'label' => sprintf( '%s (video %s)', $unit['label'], $unit['vimeo_id'] ) ]
            );
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $locator   = $match->get_locator();
        $units     = self::units( $post_content );
        $livid_url = $context->get_livid_url();

        $target = Unit_Locator::resolve(
            $locator,
            (int) ( $locator['unit_index'] ?? -1 ),
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $livid_url ) {
                return ( $unit['kind'] === 'embed_block' || $unit['kind'] === 'url' ) && $unit['url'] === $livid_url;
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $unit     = $units[ $target ];
        $existing = $unit['text'];
        $dims     = self::extract_dimensions( $existing );

        if ( $unit['kind'] === 'shortcode_block' || has_blocks( $post_content ) ) {
            $replacement = self::build_embed_block( $livid_url, $dims );
        } else {
            $replacement = $livid_url;
        }

        return substr_replace( $post_content, $replacement, $unit['offset'], strlen( $existing ) );
    }

    public static function unit_fingerprint( array $unit ): ?string {
        return ( $unit['kind'] === 'shortcode' || $unit['kind'] === 'shortcode_block' ) ? $unit['text'] : null;
    }

    /**
     * @return array<int, array{kind: string, offset: int, text: string, url: string, vimeo_id: string, label: string}>
     */
    private static function units( string $post_content ): array {
        $units = has_blocks( $post_content )
            ? self::units_in_block_content( $post_content )
            : self::units_in_classic_content( $post_content );

        usort( $units, static function ( array $a, array $b ) {
            return $a['offset'] <=> $b['offset'];
        } );
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_content_ranges( $post_content );
        foreach ( $units as &$unit ) {
            if ( \Livid\Avada\Dynamic_Sources::offset_is_inactive( $unit['offset'], $inactive ) ) {
                $unit['kind'] = 'inactive';
                $unit['vimeo_id'] = '';
            }
        }
        unset( $unit );
        return array_values( $units );
    }

    private static function units_in_block_content( string $post_content ): array {
        $units       = [];
        $search_from = 0;

        foreach ( parse_blocks( $post_content ) as $block ) {
            $block_name = $block['blockName'];
            $inner_html = (string) ( $block['innerHTML'] ?? '' );

            if ( $block_name === 'core/shortcode' || $block_name === 'core/embed' ) {
                $open  = $block_name === 'core/shortcode' ? '<!-- wp:shortcode' : '<!-- wp:embed';
                $close = $block_name === 'core/shortcode' ? '<!-- /wp:shortcode -->' : '<!-- /wp:embed -->';

                $block_pos = strpos( $post_content, $open, $search_from );
                if ( $block_pos === false ) {
                    continue;
                }
                $end_pos = strpos( $post_content, $close, $block_pos );
                if ( $end_pos === false ) {
                    continue;
                }
                $block_end   = $end_pos + strlen( $close );
                $text        = substr( $post_content, $block_pos, $block_end - $block_pos );
                $search_from = $block_end;

                if ( $block_name === 'core/embed' ) {
                    $units[] = [
                        'kind'     => 'embed_block',
                        'offset'   => $block_pos,
                        'text'     => $text,
                        'url'      => (string) ( $block['attrs']['url'] ?? '' ),
                        'vimeo_id' => '',
                        'label'    => 'Embed block',
                    ];
                    continue;
                }

                if ( ! preg_match( self::PATTERN, $inner_html, $m ) ) {
                    continue;
                }
                $vimeo_id = self::extract_vimeo_id_from_match( $m );
                if ( $vimeo_id === null ) {
                    continue;
                }
                $units[] = [
                    'kind'     => 'shortcode_block',
                    'offset'   => $block_pos,
                    'text'     => $text,
                    'url'      => '',
                    'vimeo_id' => $vimeo_id,
                    'label'    => '[vimeo] shortcode block',
                ];
                continue;
            }

            if ( $inner_html === '' ) {
                continue;
            }
            $pos = strpos( $post_content, $inner_html, $search_from );
            if ( $pos === false ) {
                continue;
            }
            $search_from = $pos + strlen( $inner_html );

            if ( $block_name !== null ) {
                continue;
            }

            // Freeform (classic) chunk between blocks.
            foreach ( self::shortcode_units( $inner_html, $pos ) as $unit ) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    private static function units_in_classic_content( string $post_content ): array {
        $units = self::shortcode_units( $post_content, 0 );

        if ( preg_match_all( '{^\s*(https?://[^\s<>"\']+)\s*$}m', $post_content, $line_matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $line_matches[1] as $m ) {
                $units[] = [
                    'kind'     => 'url',
                    'offset'   => $m[1],
                    'text'     => $m[0],
                    'url'      => $m[0],
                    'vimeo_id' => '',
                    'label'    => 'Standalone URL',
                ];
            }
        }

        return $units;
    }

    /**
     * Every [vimeo] shortcode in an HTML fragment, with absolute offsets.
     */
    private static function shortcode_units( string $html, int $base ): array {
        $units = [];
        if ( ! preg_match_all( self::PATTERN, $html, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return $units;
        }
        foreach ( $all as $m ) {
            $vimeo_id = self::extract_vimeo_id_from_offset_match( $m );
            if ( $vimeo_id === null ) {
                continue;
            }
            $units[] = [
                'kind'     => 'shortcode',
                'offset'   => $base + $m[0][1],
                'text'     => $m[0][0],
                'url'      => '',
                'vimeo_id' => $vimeo_id,
                'label'    => '[vimeo] shortcode',
            ];
        }
        return $units;
    }

    private static function extract_vimeo_id_from_match( array $m ): ?string {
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
    private static function extract_vimeo_id_from_offset_match( array $m ): ?string {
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
