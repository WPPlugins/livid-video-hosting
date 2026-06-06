<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates Vimeo embeds inside Elementor's _elementor_data JSON tree.
 *
 * Handles three widget shapes:
 *
 *   - video        — Elementor's built-in Video widget set to Vimeo.
 *                    Rewrite: convert the widget to livid-video and remap settings.
 *
 *   - html         — Raw HTML widget containing one or more Vimeo iframes.
 *                    Rewrite: swap the iframe src(s) in place. Widget type unchanged.
 *
 *   - text-editor  — TinyMCE-style widget containing one or more Vimeo iframes.
 *                    Rewrite: swap the iframe src(s) in place. Widget type unchanged.
 *
 * Already-migrated widgets are widgetType=livid-video and not matched by scan,
 * so re-running rewrite is a no-op.
 */
final class Elementor_Strategy implements Strategy_Interface {

    public const LIVID_WIDGET_TYPE = 'livid-video';

    private const UNIVERSAL_IFRAME_PARAMS = [ 'autoplay', 'loop', 'muted' ];

    /**
     * Elementor ships the Video widget with this Vimeo URL as the default
     * placeholder. It sits, untouched, in the vimeo_url field of every widget
     * actually showing YouTube/Dailymotion, so a bare match on it is not a real
     * embed and must not be migrated.
     */
    private const ELEMENTOR_DEFAULT_VIMEO_ID = '235215203';

    public function get_type(): string {
        return 'elementor';
    }

    public function get_source(): string {
        return 'meta:_elementor_data';
    }

    public function scan( int $post_id, string $content ): array {
        $tree = self::decode( $content );
        if ( $tree === null ) {
            return [];
        }

        $matches = [];
        self::walk( $tree, function ( array $node ) use ( $post_id, &$matches ) {
            if ( ( $node['elType'] ?? '' ) !== 'widget' ) {
                return;
            }
            $widget_type = $node['widgetType'] ?? '';
            $widget_id   = $node['id'] ?? '';
            $settings    = $node['settings'] ?? [];
            if ( ! is_string( $widget_id ) || $widget_id === '' || ! is_array( $settings ) ) {
                return;
            }

            if ( $widget_type === 'video' ) {
                $found = self::scan_video_widget( $settings );
                if ( $found !== null ) {
                    $matches[] = new Embed_Match(
                        wp_generate_uuid4(),
                        $post_id,
                        'elementor',
                        $found['vimeo_id'],
                        [
                            'widget_id'   => $widget_id,
                            'widget_type' => 'video',
                        ],
                        [ 'label' => sprintf( 'Elementor Video widget (video %s)', $found['vimeo_id'] ) ]
                    );
                }
                return;
            }

            if ( $widget_type === 'html' || $widget_type === 'text-editor' ) {
                $html = $widget_type === 'html'
                    ? (string) ( $settings['html'] ?? '' )
                    : (string) ( $settings['editor'] ?? '' );
                if ( $html === '' ) {
                    return;
                }
                foreach ( self::scan_iframes_in_html( $html ) as $idx => $vimeo_id ) {
                    $matches[] = new Embed_Match(
                        wp_generate_uuid4(),
                        $post_id,
                        'elementor',
                        $vimeo_id,
                        [
                            'widget_id'    => $widget_id,
                            'widget_type'  => $widget_type,
                            'iframe_index' => $idx,
                        ],
                        [ 'label' => sprintf( 'Elementor %s widget iframe (video %s)', $widget_type, $vimeo_id ) ]
                    );
                }
            }
        } );

        return $matches;
    }

    public function rewrite(
        string $content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        $tree = self::decode( $content );
        if ( $tree === null ) {
            return $content;
        }

        $locator    = $match->get_locator();
        $widget_id  = $locator['widget_id']   ?? null;
        $widget_typ = $locator['widget_type'] ?? null;
        if ( ! is_string( $widget_id ) || ! is_string( $widget_typ ) ) {
            throw new Rewrite_Exception( 'Missing widget_id/widget_type in locator' );
        }

        $changed = false;
        self::walk_mutable( $tree, function ( array &$node ) use ( $widget_id, $widget_typ, $locator, $context, &$changed ) {
            if ( ( $node['id'] ?? '' ) !== $widget_id ) {
                return;
            }
            if ( ( $node['elType'] ?? '' ) !== 'widget' ) {
                return;
            }
            if ( ( $node['widgetType'] ?? '' ) !== $widget_typ ) {
                return;
            }

            if ( $widget_typ === 'video' ) {
                $node    = self::rewrite_video_widget( $node, $context );
                $changed = true;
                return;
            }

            if ( $widget_typ === 'html' || $widget_typ === 'text-editor' ) {
                $key  = $widget_typ === 'html' ? 'html' : 'editor';
                $html = (string) ( $node['settings'][ $key ] ?? '' );
                if ( $html === '' ) {
                    return;
                }
                $target_idx = isset( $locator['iframe_index'] ) ? (int) $locator['iframe_index'] : 0;
                $new_html   = self::rewrite_iframe_in_html( $html, $target_idx, $context );
                if ( $new_html !== $html ) {
                    $node['settings'][ $key ] = $new_html;
                    $changed                  = true;
                }
            }
        } );

        if ( ! $changed ) {
            return $content;
        }

        return self::encode( $tree );
    }

    // ---------------------------------------------------------------
    // Video widget scan/rewrite
    // ---------------------------------------------------------------

    /**
     * Detect a Vimeo video behind an Elementor Video widget.
     *
     * Real-world content stores it three ways, all handled here:
     *   1. A full <iframe> embed pasted into the vimeo_url OR youtube_url field
     *      (people paste Vimeo's embed code instead of the share URL; Elementor
     *      greps the ID out of it and renders it, so we must too). An explicit
     *      player.vimeo.com iframe is unambiguous regardless of video_type.
     *   2. video_type=vimeo with a clean vimeo_url (the standard case).
     *   3. The untouched default placeholder — ignored, so YouTube/Dailymotion
     *      widgets carrying the stock vimeo_url aren't migrated by mistake.
     *
     * @return array{vimeo_id:string}|null
     */
    private static function scan_video_widget( array $settings ): ?array {
        $video_type = (string) ( $settings['video_type'] ?? '' );
        $vimeo_url  = (string) ( $settings['vimeo_url'] ?? '' );
        $youtube_url = (string) ( $settings['youtube_url'] ?? '' );

        // 1. An explicit Vimeo <iframe> in either URL field is authoritative.
        foreach ( [ $vimeo_url, $youtube_url ] as $value ) {
            if ( stripos( $value, '<iframe' ) === false ) {
                continue;
            }
            $id = Vimeo_Url_Parser::find_id_in_text( $value );
            if ( $id !== null ) {
                return [ 'vimeo_id' => $id ];
            }
        }

        // 2. A Vimeo-typed widget: read vimeo_url, skipping the stock default.
        if ( $video_type === 'vimeo' && $vimeo_url !== '' ) {
            $id = Vimeo_Url_Parser::find_id_in_text( $vimeo_url );
            if ( $id !== null && $id !== self::ELEMENTOR_DEFAULT_VIMEO_ID ) {
                return [ 'vimeo_id' => $id ];
            }
        }

        return null;
    }

    /**
     * Convert an Elementor video widget node to a livid-video widget node,
     * carrying over autoplay/mute/loop/start when set.
     */
    private static function rewrite_video_widget( array $node, Rewrite_Context $context ): array {
        $old = is_array( $node['settings'] ?? null ) ? $node['settings'] : [];

        $new_settings = [
            'url' => $context->get_livid_url(),
        ];
        foreach ( [ 'autoplay', 'loop' ] as $key ) {
            if ( ( $old[ $key ] ?? '' ) === 'yes' ) {
                $new_settings[ $key ] = 'yes';
            }
        }
        // Elementor's Video widget calls it "mute"; the Livid widget calls it "muted"
        // for consistency with the Gutenberg block.
        if ( ( $old['mute'] ?? '' ) === 'yes' ) {
            $new_settings['muted'] = 'yes';
        }
        if ( isset( $old['start'] ) && is_numeric( $old['start'] ) && (float) $old['start'] > 0 ) {
            // Preserve integer-ness so JSON round-tripping doesn't flip the type.
            $start                 = $old['start'] + 0;
            $new_settings['start'] = is_int( $start ) ? $start : (float) $start;
        }

        $node['widgetType'] = self::LIVID_WIDGET_TYPE;
        $node['settings']   = $new_settings;
        return $node;
    }

    // ---------------------------------------------------------------
    // HTML / text-editor iframe scan/rewrite
    // ---------------------------------------------------------------

    /**
     * @return string[] Map of iframe index → vimeo ID, for iframes whose src
     *                  is a Vimeo URL.
     */
    private static function scan_iframes_in_html( string $html ): array {
        $out       = [];
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            $src = $processor->get_attribute( 'src' );
            if ( ! is_string( $src ) ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $src );
            if ( $vimeo_id !== null ) {
                $out[ $index ] = $vimeo_id;
            }
            $index++;
        }
        return $out;
    }

    /**
     * Replace the src of the Nth Vimeo iframe inside $html with the Livid
     * player URL, carrying over universal params. Other iframes left alone.
     */
    private static function rewrite_iframe_in_html( string $html, int $target_iframe_index, Rewrite_Context $context ): string {
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            $src = $processor->get_attribute( 'src' );
            if ( ! is_string( $src ) || Vimeo_Url_Parser::extract_id( $src ) === null ) {
                continue;
            }
            if ( $index === $target_iframe_index ) {
                $new_src = self::transfer_universal_params( $src, $context->get_livid_player_url() );
                $processor->set_attribute( 'src', $new_src );
                return $processor->get_updated_html();
            }
            $index++;
        }
        return $html;
    }

    private static function transfer_universal_params( string $vimeo_src, string $livid_url ): string {
        $vimeo_query = wp_parse_url( $vimeo_src, PHP_URL_QUERY );
        if ( empty( $vimeo_query ) ) {
            return $livid_url;
        }
        parse_str( $vimeo_query, $params );
        $keep = array_intersect_key( $params, array_flip( self::UNIVERSAL_IFRAME_PARAMS ) );
        if ( empty( $keep ) ) {
            return $livid_url;
        }
        $separator = ( strpos( $livid_url, '?' ) !== false ) ? '&' : '?';
        return $livid_url . $separator . http_build_query( $keep );
    }

    // ---------------------------------------------------------------
    // Tree traversal / (de)serialisation
    // ---------------------------------------------------------------

    /**
     * Decode the _elementor_data JSON blob. Returns null if it's not a JSON
     * array (e.g. empty meta, or a post that isn't an Elementor page).
     */
    private static function decode( string $json ): ?array {
        if ( $json === '' ) {
            return null;
        }
        $tree = json_decode( $json, true );
        return is_array( $tree ) ? $tree : null;
    }

    /**
     * Re-serialise the tree using the same flags Elementor itself uses, so
     * a round-trip on an untouched tree produces an identical string.
     */
    private static function encode( array $tree ): string {
        return wp_json_encode( $tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /**
     * Read-only walk: invoke $cb($node) for every node in the tree.
     */
    private static function walk( array $tree, callable $cb ): void {
        foreach ( $tree as $node ) {
            if ( ! is_array( $node ) ) {
                continue;
            }
            $cb( $node );
            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                self::walk( $node['elements'], $cb );
            }
        }
    }

    /**
     * Mutable walk: invoke $cb($node) by reference so the callee can mutate.
     * Replaces the node in the parent array on return.
     */
    private static function walk_mutable( array &$tree, callable $cb ): void {
        foreach ( $tree as $i => &$node ) {
            if ( ! is_array( $node ) ) {
                continue;
            }
            $cb( $node );
            if ( ! empty( $node['elements'] ) && is_array( $node['elements'] ) ) {
                self::walk_mutable( $node['elements'], $cb );
            }
        }
        unset( $node );
    }
}
