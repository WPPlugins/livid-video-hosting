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
 */
final class Bootstrap {

    public function __construct() {
        add_shortcode( Element_Video::SHORTCODE, [ Element_Video::class, 'render' ] );
        add_action( 'vc_before_init', [ Element_Video::class, 'map' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_editor_icon' ] );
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
