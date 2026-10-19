<?php

namespace Livid\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the Livid Video widget into Elementor.
 *
 * Instantiated unconditionally from the main plugin bootstrap; the
 * `elementor/widgets/register` action only fires when Elementor itself
 * is loaded, so on sites without Elementor this is inert.
 */
final class Bootstrap {

    public function __construct() {
        add_action( 'elementor/widget/before_render_content', [ $this, 'prepare_dynamic_video' ] );
        add_action( 'elementor/widgets/register', [ $this, 'register_widgets' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'register_styles' ] );
        add_action( 'elementor/editor/after_enqueue_styles', [ $this, 'enqueue_editor_styles' ] );
        add_action( 'elementor/preview/enqueue_styles', [ $this, 'enqueue_preview_styles' ] );
        add_action( 'elementor/frontend/after_enqueue_scripts', [ $this, 'enqueue_background_script' ] );
        add_action( 'elementor/preview/enqueue_scripts', [ $this, 'enqueue_background_script' ] );

        // Background controls live in section_background on sections and
        // containers, but in section_style on columns.
        add_action( 'elementor/element/section/section_background/before_section_end', [ $this, 'extend_background_video_control' ] );
        add_action( 'elementor/element/container/section_background/before_section_end', [ $this, 'extend_background_video_control' ] );
        add_action( 'elementor/element/column/section_style/before_section_end', [ $this, 'extend_background_video_control' ] );
    }

    /**
     * Select a runtime skin before Elementor calls the Vimeo renderer. Recent
     * Elementor versions return before render_content filters on empty output.
     * No template data is saved: the dynamic binding remains on the widget.
     */
    public function prepare_dynamic_video( $widget ): void {
        if ( $widget->get_name() !== 'video' ) {
            return;
        }
        if ( $this->render_dynamic_video( '', $widget ) === '' ) {
            if ( $widget->get_current_skin_id() === 'livid-dynamic-video' ) {
                $widget->set_settings( '_skin', '' );
            }
            return;
        }
        require_once __DIR__ . '/class-dynamic-video-skin.php';
        $widget->add_skin( new Dynamic_Video_Skin( $widget ) );
        $widget->set_settings( '_skin', 'livid-dynamic-video' );
    }

    /**
     * Shared Elementor templates must keep their dynamic tag: resolving it at
     * migration time would pin every course to the same video. Let Elementor
     * resolve the current post's ACF value, then render migrated Livid URLs.
     *
     * @param \Elementor\Widget_Base $widget
     */
    public static function render_dynamic_video( string $content, $widget ): string {
        if ( $widget->get_name() !== 'video' ) {
            return $content;
        }
        $raw = $widget->get_settings();
        if ( empty( $raw['__dynamic__']['vimeo_url'] ) ) {
            return $content;
        }
        $settings = $widget->get_settings_for_display();
        if ( ( $settings['video_type'] ?? '' ) !== 'vimeo' || ! is_string( $settings['vimeo_url'] ?? null ) ) {
            return $content;
        }

        // Legacy ACF URL fields can contain http://<iframe src=\"...\">.
        // Extract only a validated URL; never emit the stored HTML itself.
        $value = html_entity_decode( stripslashes( $settings['vimeo_url'] ), ENT_QUOTES, 'UTF-8' );
        preg_match_all( '~https?://[^\s"\'<>\\\\]+~i', $value, $urls );
        $videos = [];
        foreach ( $urls[0] as $url ) {
            $parts = wp_parse_url( $url );
            if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
                continue;
            }
            $origin = strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) )
                . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
            if ( ! in_array( $origin, [ 'https://livid.com', 'https://www.livid.com', rtrim( \Livid\Config::web_url(), '/' ) ], true )
                || ! preg_match( '~^/(?:watch|video|embed)/([A-Za-z0-9_-]+)/?$~', $parts['path'] ?? '', $match ) ) {
                continue;
            }
            $videos[ $origin . '/' . $match[1] ] = [ $match[1], $origin ];
        }
        // A video widget has exactly one source. Ambiguous values stay intact.
        if ( count( $videos ) !== 1 ) {
            return $content;
        }
        [ $id, $origin ] = reset( $videos );
        $attrs = [
            'autoplay' => ( $settings['autoplay'] ?? '' ) === 'yes',
            'muted' => ( $settings['mute'] ?? '' ) === 'yes',
            'loop' => ( $settings['loop'] ?? '' ) === 'yes',
            'playsinline' => true,
        ];
        if ( isset( $settings['start'] ) && is_numeric( $settings['start'] ) ) {
            $attrs['startAt'] = $settings['start'];
        }
        $ratios = [ '169' => '16 / 9', '219' => '21 / 9', '43' => '4 / 3', '32' => '3 / 2', '11' => '1 / 1', '916' => '9 / 16' ];
        $ratio = $ratios[ $settings['aspect_ratio'] ?? '169' ] ?? '16 / 9';
        $iframe = new \WP_HTML_Tag_Processor( \Livid\Iframe_Renderer::iframe( $id, $attrs, $origin ) );
        $iframe->next_tag( 'iframe' );
        $iframe->set_attribute( 'style', 'position:absolute;inset:0;width:100%;height:100%;border:0;' );
        // Avoid Elementor's Vimeo-specific wrapper/overlay handlers. The outer
        // widget and its responsive layout, classes and dynamic settings survive.
        return '<div class="livid-elementor-dynamic-video" style="position:relative;aspect-ratio:'
            . esc_attr( $ratio ) . ';">' . $iframe->get_updated_html() . '</div>';
    }

    /**
     * @param \Elementor\Widgets_Manager $widgets_manager
     */
    public function register_widgets( $widgets_manager ): void {
        if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
            return;
        }
        $widgets_manager->register( new Widget_Video() );
    }

    /**
     * Register the shared frontend stylesheet so widgets can declare it via
     * get_style_depends() and Elementor enqueues it on demand.
     */
    public function register_styles(): void {
        wp_register_style(
            'livid-video',
            LIVID_PLUGIN_URL . 'assets/css/livid-video.css',
            [],
            LIVID_VERSION
        );
    }

    /**
     * Enqueue the editor-only stylesheet that draws the Livid logo as the
     * widget icon in the Elements panel. The icon URL is passed via a CSS
     * custom property so the SVG path is the only PHP-side concern.
     */
    public function enqueue_editor_styles(): void {
        wp_enqueue_style(
            'livid-elementor-editor',
            LIVID_PLUGIN_URL . 'assets/css/livid-elementor-editor.css',
            [],
            LIVID_VERSION
        );
        wp_add_inline_style(
            'livid-elementor-editor',
            sprintf(
                ':root { --livid-widget-icon-url: url(%s); }',
                esc_url( LIVID_PLUGIN_URL . 'blocks/video/icon.svg' )
            )
        );
    }

    /**
     * The preview iframe is a separate document — it needs the frontend
     * stylesheet enqueued so live edits render at the right aspect ratio.
     */
    public function enqueue_preview_styles(): void {
        $this->register_styles();
        wp_enqueue_style( 'livid-video' );
    }

    /**
     * Frontend handler that mounts Livid embeds as section/container
     * background videos. Elementor's own handler only knows YouTube/Vimeo.
     */
    public function enqueue_background_script(): void {
        wp_enqueue_script(
            'livid-elementor-background',
            LIVID_PLUGIN_URL . 'assets/js/livid-elementor-background.js',
            [ 'elementor-frontend' ],
            LIVID_VERSION,
            true
        );

        // Detection accepts the configured environment host plus production,
        // so a livid.com URL works even on sites pointed at staging/dev.
        $hosts = array_values( array_unique( [ \Livid\Config::web_host(), 'livid.com' ] ) );
        wp_add_inline_script(
            'livid-elementor-background',
            'window.lividElementorBackground = ' . wp_json_encode( [ 'hosts' => $hosts ] ) . ';',
            'before'
        );
    }

    /**
     * Mention Livid in the native background Video Link control so users know
     * they can paste a Livid URL directly.
     *
     * @param \Elementor\Controls_Stack $element
     */
    public function extend_background_video_control( $element ): void {
        $element->update_control(
            'background_video_link',
            [
                'description' => esc_html__( 'YouTube/Vimeo/Livid link, or link to video file (mp4 is recommended).', 'livid' ),
            ]
        );
    }
}
