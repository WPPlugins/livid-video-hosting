<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Migrates Vimeo embeds inside Elementor's _elementor_data JSON tree.
 *
 * Handles video widgets, backgrounds, and links/iframes in HTML or text widgets.
 *
 * Widget shapes:
 *
 *   - video        — Elementor's built-in Video widget with a non-default Vimeo URL.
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

    /**
     * Units are keyed by widget id: the Video widget itself, and every
     * iframe (Vimeo or not) inside an HTML or text-editor widget by absolute
     * index. Migrated widgets (livid-video) stay in the unit set so a replay
     * can recognise them.
     */
    public function scan( int $post_id, string $content ): array {
        $tree = self::decode( $content );
        if ( $tree === null ) {
            return [];
        }

        $units        = self::units( $tree );
        $fingerprints = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches      = [];

        foreach ( $units as $unit ) {
            if ( $unit['kind'] === 'video' ) {
                if ( $unit['vimeo_id'] === null ) {
                    continue;
                }
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(),
                    $post_id,
                    'elementor',
                    $unit['vimeo_id'],
                    [
                        'widget_id'   => $unit['widget_id'],
                        'widget_type' => 'video',
                        'field'       => $unit['field'],
                    ] + Unit_Locator::fields( $unit['text'], $fingerprints ),
                    [ 'label' => sprintf( 'Elementor Video widget (video %s)', $unit['vimeo_id'] ) ]
                );
                continue;
            }

            if ( ! is_string( $unit['src'] ) ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['src'] );
            if ( $vimeo_id === null ) {
                continue;
            }
            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                'elementor',
                $vimeo_id,
                [
                    'widget_id'    => $unit['widget_id'],
                    'widget_type'  => $unit['widget_type'],
                    'iframe_index' => $unit['iframe_index'] ?? 0,
                    'kind'         => $unit['kind'],
                    'nested_match' => $unit['nested_match'] ?? null,
                ] + Unit_Locator::fields( $unit['src'], $fingerprints ),
                [ 'label' => sprintf( 'Elementor %s (video %s)', $unit['kind'], $vimeo_id ) ]
            );
        }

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

        if ( ( $locator['kind'] ?? '' ) === 'anchor' && is_array( $locator['nested_match'] ?? null ) ) {
            $found = false;
            self::walk_mutable( $tree, function ( array &$node ) use ( $widget_id, $widget_typ, $locator, $context, &$found ) {
                if ( ( $node['id'] ?? '' ) !== $widget_id || ( $node['widgetType'] ?? '' ) !== $widget_typ ) { return; }
                $setting = $widget_typ === 'html' ? 'html' : 'editor';
                $node['settings'][ $setting ] = ( new Anchor_Strategy() )->rewrite(
                    (string) ( $node['settings'][ $setting ] ?? '' ), Embed_Match::from_array( $locator['nested_match'] ), $context );
                $found = true;
            } );
            if ( ! $found ) { throw new Rewrite_Exception( 'The Elementor link widget no longer exists. Run a new search.' ); }
            return self::encode( $tree );
        }

        $units = self::units( $tree );
        $kind = $locator['kind'] ?? 'iframe';
        if ( $kind === 'background' ) {
            $key = $widget_id . ':background';
        } else {
            $key = $widget_typ === 'video' ? $widget_id : $widget_id . ':' . (int) ( $locator['iframe_index'] ?? 0 );
        }

        $target = Unit_Locator::resolve(
            $locator,
            $key,
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $context ) {
                if ( $unit['kind'] === 'video' ) {
                    return $unit['widget_type'] === self::LIVID_WIDGET_TYPE
                        && Unit_Locator::is_watch_replacement( $unit['livid_url'], $context );
                }
                return $unit['kind'] === 'iframe'
                    ? Unit_Locator::is_player_replacement( $unit['src'], $context )
                    : Unit_Locator::is_watch_replacement( $unit['src'], $context );
            }
        );
        if ( $target === null ) {
            return $content;
        }

        $unit    = $units[ $target ];
        $changed = false;
        self::walk_mutable( $tree, function ( array &$node ) use ( $unit, $context, &$changed ) {
            if ( $changed || ( $node['id'] ?? '' ) !== $unit['widget_id'] ) {
                return;
            }

            if ( $unit['kind'] === 'video' ) {
                $node    = self::rewrite_video_widget( $node, $context );
                $changed = true;
                return;
            }

            if ( $unit['kind'] === 'background' ) {
                $node['settings']['background_video_link'] = $context->get_livid_url();
                $changed = true;
                return;
            }

            $setting  = $unit['widget_type'] === 'html' ? 'html' : 'editor';
            $html     = (string) ( $node['settings'][ $setting ] ?? '' );
            $new_html = self::rewrite_iframe_at( $html, $unit['iframe_index'], $context );
            if ( $new_html !== $html ) {
                $node['settings'][ $setting ] = $new_html;
                $changed                      = true;
            }
        } );

        if ( ! $changed ) {
            return $content;
        }

        return self::encode( $tree );
    }

    public static function unit_fingerprint( array $unit ): ?string {
        return $unit['kind'] === 'video' ? $unit['text'] : $unit['src'];
    }

    /**
     * @return array<string, array> Units keyed by widget id (Video widgets) or "id:index" (iframes).
     */
    private static function units( array $tree ): array {
        $units = [];
        self::walk( $tree, function ( array $node ) use ( &$units ) {
            $widget_type = (string) ( $node['widgetType'] ?? '' );
            $widget_id   = $node['id'] ?? '';
            $settings    = $node['settings'] ?? [];
            if ( ! is_string( $widget_id ) || $widget_id === '' || ! is_array( $settings ) ) {
                return;
            }

            if ( ( $settings['background_background'] ?? '' ) === 'video' && is_string( $settings['background_video_link'] ?? null ) ) {
                $units[ $widget_id . ':background' ] = [
                    'kind' => 'background', 'widget_id' => $widget_id, 'widget_type' => $widget_type,
                    'src' => $settings['background_video_link'], 'text' => null,
                ];
            }
            if ( ( $node['elType'] ?? '' ) !== 'widget' ) { return; }

            if ( $widget_type === 'video' || $widget_type === self::LIVID_WIDGET_TYPE ) {
                $found = $widget_type === 'video' ? self::scan_video_widget( $settings ) : null;

                $units[ $widget_id ] = [
                    'kind'        => 'video',
                    'widget_id'   => $widget_id,
                    'widget_type' => $widget_type,
                    'vimeo_id'    => $found['vimeo_id'] ?? null,
                    'field'       => $found['field'] ?? null,
                    'text'        => $found['text'] ?? null,
                    'livid_url'   => $widget_type === self::LIVID_WIDGET_TYPE ? (string) ( $settings['url'] ?? '' ) : '',
                    'src'         => null,
                ];
                return;
            }

            if ( $widget_type === 'html' || $widget_type === 'text-editor' ) {
                $html = $widget_type === 'html'
                    ? (string) ( $settings['html'] ?? '' )
                    : (string) ( $settings['editor'] ?? '' );
                if ( $html === '' ) {
                    return;
                }
                foreach ( ( new Anchor_Strategy() )->scan( 0, $html ) as $link ) {
                    $link_locator = $link->get_locator();
                    $idx = $link_locator['anchor_index'];
                    $units[ $widget_id . ':anchor:' . $idx ] = [
                        'kind' => 'anchor', 'widget_id' => $widget_id, 'widget_type' => $widget_type,
                        'iframe_index' => $idx, 'src' => $link_locator['fingerprint'], 'text' => null,
                        'nested_match' => $link->to_array(),
                    ];
                }
                $processor = new \WP_HTML_Tag_Processor( $html );
                $idx       = 0;
                while ( $processor->next_tag( 'iframe' ) ) {
                    $src = $processor->get_attribute( 'src' );

                    $units[ $widget_id . ':' . $idx ] = [
                        'kind'         => 'iframe',
                        'widget_id'    => $widget_id,
                        'widget_type'  => $widget_type,
                        'iframe_index' => $idx,
                        'src'          => is_string( $src ) ? $src : null,
                        'text'         => null,
                    ];
                    $idx++;
                }
            }
        } );
        return $units;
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
     *   2. A non-default vimeo_url, including legacy missing/mislabelled video_type.
     *   3. The untouched default placeholder — ignored, so YouTube/Dailymotion
     *      widgets carrying the stock vimeo_url aren't migrated by mistake.
     *
     * @return array{vimeo_id:string, field:string, text:string}|null
     */
    private static function scan_video_widget( array $settings ): ?array {
        // The static value is only a fallback when a dynamic tag owns the URL.
        // Migrate the ACF value on its post, never freeze a shared template.
        if ( ! empty( $settings['__dynamic__']['vimeo_url'] ) ) {
            return null;
        }

        $vimeo_url  = (string) ( $settings['vimeo_url'] ?? '' );
        $youtube_url = (string) ( $settings['youtube_url'] ?? '' );

        // 1. An explicit Vimeo <iframe> in either URL field is authoritative.
        foreach ( [ 'vimeo_url' => $vimeo_url, 'youtube_url' => $youtube_url ] as $field => $value ) {
            if ( stripos( $value, '<iframe' ) === false ) {
                continue;
            }
            $id = Vimeo_Url_Parser::find_id_in_text( $value );
            if ( $id !== null ) {
                return [ 'vimeo_id' => $id, 'field' => $field, 'text' => $value ];
            }
        }

        // 2. Legacy widgets may omit or mislabel video_type. Skip the stock default.
        if ( $vimeo_url !== '' ) {
            $id = Vimeo_Url_Parser::find_id_in_text( $vimeo_url );
            if ( $id !== null && $id !== self::ELEMENTOR_DEFAULT_VIMEO_ID ) {
                return [ 'vimeo_id' => $id, 'field' => 'vimeo_url', 'text' => $vimeo_url ];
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
     * Replace the src of the iframe at absolute position $target_index with
     * the Livid player URL, carrying over universal params. The position has
     * already been verified by Unit_Locator::resolve().
     */
    private static function rewrite_iframe_at( string $html, int $target_index, Rewrite_Context $context ): string {
        $processor = new \WP_HTML_Tag_Processor( $html );
        $index     = 0;
        while ( $processor->next_tag( 'iframe' ) ) {
            if ( $index === $target_index ) {
                $src = (string) $processor->get_attribute( 'src' );
                $processor->set_attribute( 'src', self::transfer_universal_params( $src, $context->get_livid_player_url() ) );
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
