<?php

namespace Livid\Bricks;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the Livid Video element into Bricks Builder.
 *
 * Instantiated unconditionally from the main plugin bootstrap; every hook
 * short-circuits unless the Bricks theme is active, so on other sites this
 * is inert. Bricks loads custom elements by file path, so the element can
 * live in the plugin — no child theme required.
 */
final class Bootstrap {

    public function __construct() {
        // Bricks registers its built-in elements on init@10; ours goes in
        // right after so \Bricks\Elements is guaranteed to exist.
        add_action( 'init', [ $this, 'register_element' ], 11 );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_filter( 'bricks/builder/i18n', [ $this, 'extend_builder_i18n' ] );
    }

    public function register_element(): void {
        if ( ! class_exists( '\Bricks\Elements' ) ) {
            return;
        }

        \Bricks\Elements::register_element(
            LIVID_PLUGIN_DIR . 'includes/bricks/class-element-video.php',
            'livid-video',
            Element_Video::class
        );
    }

    public function enqueue_assets(): void {
        if ( ! defined( 'BRICKS_VERSION' ) ) {
            return;
        }

        // Shared handle; the Elementor bootstrap may have registered it already.
        if ( ! wp_style_is( 'livid-video', 'registered' ) ) {
            wp_register_style(
                'livid-video',
                LIVID_PLUGIN_URL . 'assets/css/livid-video.css',
                [],
                LIVID_VERSION
            );
        }

        $this->enqueue_frontend_script();

        if ( function_exists( 'bricks_is_builder' ) && bricks_is_builder() ) {
            $this->enqueue_builder_icon();
        }
    }

    /**
     * Frontend handler that mounts Livid embeds as background and lightbox
     * videos. Bricks' own handlers only know YouTube/Vimeo and direct video
     * files. Depends on bricks-scripts so the lightbox global exists when
     * this script wraps it.
     */
    private function enqueue_frontend_script(): void {
        wp_enqueue_script(
            'livid-bricks-frontend',
            LIVID_PLUGIN_URL . 'assets/js/livid-bricks-frontend.js',
            [ 'bricks-scripts' ],
            LIVID_VERSION,
            true
        );

        // Detection accepts the configured environment host plus production,
        // so a livid.com URL works even on sites pointed at staging/dev.
        $hosts = array_values( array_unique( [ \Livid\Config::web_host(), 'livid.com' ] ) );
        wp_add_inline_script(
            'livid-bricks-frontend',
            'window.lividBricksFrontend = ' . wp_json_encode( [ 'hosts' => $hosts ] ) . ';',
            'before'
        );
    }

    /**
     * Mention Livid in the builder's video URL helper texts (background
     * video control and the link control's lightbox video field) so users
     * know they can paste a Livid URL directly.
     */
    public function extend_builder_i18n( array $i18n ): array {
        $i18n['descriptionLightboxVideo']   = esc_html__( 'YouTube, Vimeo, Livid or file URL.', 'livid' );
        $i18n['backgroundVideoDescription'] = esc_html__( 'File URL, YouTube/Vimeo URL/ID, or Livid URL.', 'livid' );
        return $i18n;
    }

    /**
     * Draw the Livid logo as the element icon in the builder panel.
     */
    private function enqueue_builder_icon(): void {
        wp_register_style( 'livid-bricks-editor', false, [], LIVID_VERSION );
        wp_enqueue_style( 'livid-bricks-editor' );
        wp_add_inline_style(
            'livid-bricks-editor',
            sprintf(
                '.livid-bricks-icon{display:inline-block;width:1em;height:1em;background-image:url(%s);background-size:contain;background-repeat:no-repeat;background-position:center}',
                esc_url( LIVID_PLUGIN_URL . 'blocks/video/icon.svg' )
            )
        );
    }
}
