<?php

namespace Livid\WPBakery;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the Livid video element into WPBakery Page Builder.
 *
 * Instantiated unconditionally from the main plugin bootstrap. The
 * [livid_video] shortcode is always registered (so it works outside
 * WPBakery too); the vc_map() call is deferred to `vc_before_init`,
 * which only fires when WPBakery is active.
 *
 * Also makes the native row/section/column "Video background" control accept
 * Livid URLs: a frontend script (enqueued only when WPBakery is active) mounts
 * a chromeless cover-fit embed into WPBakery's background container, which
 * WPBakery itself leaves empty for anything that isn't a YouTube URL.
 */
final class Bootstrap {

    /**
     * Row/section/column shortcodes that carry a native video background.
     */
    private const BACKGROUND_TAGS = [ 'vc_row', 'vc_row_inner', 'vc_section', 'vc_column', 'vc_column_inner' ];

    public function __construct() {
        add_shortcode( Element_Video::SHORTCODE, [ Element_Video::class, 'render' ] );
        add_action( 'vc_before_init', [ Element_Video::class, 'map' ] );
        add_action( 'vc_after_init', [ $this, 'extend_background_video_control' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_editor_icon' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_background_assets' ] );
        add_filter( 'do_shortcode_tag', [ $this, 'inject_background_container' ], 10, 3 );
    }

    /**
     * Frontend handler that mounts Livid embeds as row/section background
     * videos. WPBakery's own handler only knows YouTube. Enqueued only when
     * WPBakery is active; on other sites this is inert.
     */
    public function enqueue_background_assets(): void {
        if ( ! defined( 'WPB_VC_VERSION' ) ) {
            return;
        }

        wp_enqueue_script(
            'livid-wpbakery-background',
            LIVID_PLUGIN_URL . 'assets/js/livid-wpbakery-background.js',
            [],
            LIVID_VERSION,
            true
        );

        // Detection accepts the configured environment host plus production,
        // so a livid.com URL works even on sites pointed at staging/dev.
        $hosts = array_values( array_unique( [ \Livid\Config::web_host(), 'livid.com' ] ) );
        wp_add_inline_script(
            'livid-wpbakery-background',
            'window.lividWpbakeryBackground = ' . wp_json_encode( [ 'hosts' => $hosts ] ) . ';',
            'before'
        );

        // Cover positioning for the container we inject server-side. Self-
        // contained so it never depends on WPBakery's own video-bg CSS, which
        // WPBakery only loads for its (YouTube) backgrounds.
        wp_register_style( 'livid-wpbakery-background', false, [], LIVID_VERSION );
        wp_enqueue_style( 'livid-wpbakery-background' );
        wp_add_inline_style(
            'livid-wpbakery-background',
            '.livid-vc-video-bg-container{position:relative}'
            . '.livid-vc-video-bg{position:absolute;top:0;left:0;width:100%;height:100%;overflow:hidden;pointer-events:none;z-index:0}'
            . '.livid-vc-video-bg-container>:not(.livid-vc-video-bg){position:relative;z-index:1}'
        );
    }

    /**
     * Give a row/section/column with a Livid video background the cover
     * container WPBakery declines to render for non-YouTube URLs.
     *
     * WPBakery gates its background markup on vc_extract_youtube_id(), so a
     * Livid URL in the native "Video background URL" field produces nothing.
     * This filter prepends a Livid-owned container (class + data attribute
     * that WPBakery's own script ignores) into the rendered wrapper; the
     * frontend script fills it with a cover-fit embed.
     *
     * @param string       $output The shortcode's rendered HTML.
     * @param string       $tag    The shortcode tag.
     * @param array|string $attr   The shortcode attributes.
     */
    public function inject_background_container( string $output, string $tag, $attr ): string {
        if ( ! in_array( $tag, self::BACKGROUND_TAGS, true ) || $output === '' || ! is_array( $attr ) ) {
            return $output;
        }

        $video_bg_url = trim( (string) ( $attr['video_bg_url'] ?? '' ) );
        if ( ( $attr['video_bg'] ?? '' ) !== 'yes' || $video_bg_url === '' || ! $this->is_livid_url( $video_bg_url ) ) {
            return $output;
        }

        // A data-vc-video-bg here would mean WPBakery already rendered its own
        // (YouTube) container; nothing to add.
        if ( strpos( $output, 'data-vc-video-bg' ) !== false || strpos( $output, 'data-livid-video-bg' ) !== false ) {
            return $output;
        }

        $processor = new \WP_HTML_Tag_Processor( $output );
        if ( ! $processor->next_tag() ) {
            return $output;
        }
        $processor->add_class( 'livid-vc-video-bg-container' );
        $html = $processor->get_updated_html();

        // Attributes are esc_attr'd (no literal '>'), so the first '>' closes
        // the wrapper's opening tag; the container becomes its first child.
        $tag_end = strpos( $html, '>' );
        if ( $tag_end === false ) {
            return $output;
        }

        $container = sprintf(
            '<div class="livid-vc-video-bg" data-livid-video-bg="%s"></div>',
            esc_url( $video_bg_url )
        );

        return substr( $html, 0, $tag_end + 1 ) . $container . substr( $html, $tag_end + 1 );
    }

    /**
     * Whether $url points at Livid (host allow-list + parseable video ID).
     */
    private function is_livid_url( string $url ): bool {
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! is_string( $host ) ) {
            return false;
        }
        $host  = preg_replace( '/^www\./', '', $host );
        $hosts = array_map(
            static function ( $h ) {
                return preg_replace( '/^www\./', '', (string) $h );
            },
            [ \Livid\Config::web_host(), 'livid.com' ]
        );
        return in_array( $host, $hosts, true )
            && \Livid\Iframe_Renderer::parse_video_id( $url ) !== null;
    }

    /**
     * Rename the native "Video background URL" control to mention Livid (both
     * its heading and help text) so users know they can paste a Livid URL
     * directly. Merges into each existing param, leaving its type and other
     * attributes intact; quietly skips any tag whose param WPBakery didn't
     * register.
     */
    public function extend_background_video_control(): void {
        if ( ! function_exists( 'vc_update_shortcode_param' ) || ! class_exists( '\WPBMap' ) ) {
            return;
        }

        $heading     = esc_html__( 'YouTube/Livid link', 'livid' );
        $description = esc_html__( 'Add a YouTube or Livid video link. It plays muted and looped as the background.', 'livid' );

        foreach ( self::BACKGROUND_TAGS as $tag ) {
            $param = \WPBMap::getParam( $tag, 'video_bg_url' );
            if ( ! is_array( $param ) ) {
                continue;
            }
            $param['heading']     = $heading;
            $param['description'] = $description;
            vc_update_shortcode_param( $tag, $param );
        }
    }

    /**
     * Draw the Livid logo as the element icon in the WPBakery elements panel.
     */
    public function enqueue_editor_icon(): void {
        wp_register_style( 'livid-wpbakery-editor', false, [], LIVID_VERSION );
        wp_enqueue_style( 'livid-wpbakery-editor' );
        wp_add_inline_style(
            'livid-wpbakery-editor',
            sprintf(
                '.vc_element-icon.livid-vc-video-icon{background-image:url(%s);background-size:contain;background-repeat:no-repeat;background-position:center}',
                esc_url( LIVID_PLUGIN_URL . 'blocks/video/icon.svg' )
            )
        );
    }
}
