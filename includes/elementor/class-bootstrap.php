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
