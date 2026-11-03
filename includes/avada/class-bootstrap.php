<?php

namespace Livid\Avada;

defined( 'ABSPATH' ) || exit;

/** Register before Avada's builder initialization, not from WordPress init. */
final class Bootstrap {

    public function __construct() {
        // Keep migrated pages renderable even after changing themes.
        add_shortcode( Element_Video::SHORTCODE, [ Element_Video::class, 'render' ] );
        // Avada snapshots its saved enabled-element list after this hook.
        add_action( 'fusion_builder_shortcodes_init', [ self::class, 'enable_element_once' ] );
        add_action( 'fusion_builder_before_init', [ Element_Video::class, 'map' ] );
        add_action( 'wp_enqueue_scripts', [ self::class, 'maybe_enqueue' ] );
        add_action( 'rest_api_init', [ Thumbnail::class, 'register_route' ] );
        add_filter( 'pre_do_shortcode_tag', [ Dynamic_Sources::class, 'render_native' ], 10, 3 );
        new Native_Surfaces();
        new Slider();
    }

    public static function enable_element_once(): void {
        if ( ! function_exists( 'fusion_builder_auto_activate_element' ) || get_option( 'livid_avada_video_element_registered', false ) ) {
            return;
        }
        // Existing sites have an explicit allowlist that cannot contain this new
        // element. Use Avada's addon API once, respecting later user disabling.
        fusion_builder_auto_activate_element( Element_Video::SHORTCODE );
        update_option( 'livid_avada_video_element_registered', true, false );
    }

    public static function maybe_enqueue(): void {
        if ( defined( 'FUSION_BUILDER_VERSION' ) || function_exists( 'fusion_builder_map' ) ) {
            self::enqueue();
        }
    }

    /** Also called during rendering so migrated elements work after a theme change. */
    public static function enqueue(): void {
        $enqueued = function_exists( 'wp_script_is' ) && wp_script_is( 'livid-avada-player', 'enqueued' );
        wp_enqueue_script( 'livid-avada-player', LIVID_PLUGIN_URL . 'assets/js/livid-avada-player.js', [], \Livid\Assets::version( 'assets/js/livid-avada-player.js' ), true );
        if ( ! $enqueued ) {
            wp_add_inline_script( 'livid-avada-player', 'window.lividAvada = ' . wp_json_encode( [ 'hosts' => Element_Video::allowed_hosts() ] + Thumbnail::editor_config() ) . ';', 'before' );
        }
    }
}
