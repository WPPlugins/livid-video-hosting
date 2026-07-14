<?php

namespace Livid\RevSlider;

defined( 'ABSPATH' ) || exit;

use Livid\Config;

/**
 * Hooks Livid into Slider Revolution 7 as a video-layer type.
 *
 * Instantiated unconditionally from the main plugin bootstrap; every hook
 * short-circuits unless Slider Revolution is active, so on other sites this
 * is inert.
 *
 * SR7 renders video layers entirely client-side: the slider (including each
 * layer's `bg.video` object) is serialized to `SR7.JSON` and the frontend
 * engine's `SR7.videoPlayer` factory switches on `bg.video.type`. No PHP
 * whitelist touches that value, so the integration has two halves:
 *
 *  - editor: override the `sr_elements_video` panel template (via SR's own
 *    `revslider_modify_panel_map` filter, the same mechanism ThemePunch
 *    addons use) to add a "Livid" tab, plus an editor script providing the
 *    input validator and a poster-capture guard.
 *  - both surfaces: a shim script that wraps `SR7.videoPlayer` with a
 *    `livid` case rendering our embed iframe. The same engine runs the
 *    editor stage and the published page, so one shim covers both.
 */
final class Bootstrap {

    public function __construct() {
        add_filter( 'revslider_modify_panel_map', [ $this, 'override_video_panel' ], 10, 2 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_editor_assets' ], 100 );
        add_action( 'wp_enqueue_scripts', [ $this, 'register_frontend_script' ] );
        add_filter( 'revslider_add_slider_base', [ $this, 'enqueue_frontend_script' ] );
    }

    /**
     * Serve our wrapper around SR's video-layer settings template. The
     * wrapper includes the original and injects the Livid tab, so SR's own
     * controls stay untouched.
     */
    public function override_video_panel( $config, $handle ) {
        if ( 'sr_elements_video' !== $handle || ! is_array( $config ) ) {
            return $config;
        }
        $config['path']                       = LIVID_PLUGIN_DIR . 'includes/revslider/';
        $config['map']['sr_elements_video']   = 'video-panel.php';
        return $config;
    }

    /**
     * Inject the Livid tab and settings into SR's video panel markup.
     *
     * String-transforms rather than forking the template so SR's controls
     * survive their updates. If SR restructures the tab block the injection
     * quietly no-ops and the panel is served unmodified.
     */
    public static function inject_livid_controls( string $html ): string {
        if ( ! preg_match( '#<sr-tabs-wrap r="bg\.video\.type".*?</sr-tabs-wrap>#s', $html, $m, PREG_OFFSET_CAPTURE ) ) {
            return $html;
        }
        $block  = $m[0][0];
        $offset = $m[0][1];

        $new = str_replace( 'onethird', 'onefourth', $block );
        // The last SR tab (Vimeo) carries the rounded right edge; ours takes it.
        $new = str_replace( '<sr-tab right onefourth', '<sr-tab none onefourth', $new );
        // Every existing tab must also hide the Livid settings group.
        $new = preg_replace( '/data-hide="([^"]*)"/', 'data-hide="$1,.sr_media_settings_livid"', $new );

        $tab = '<sr-tab right onefourth data-v="livid" data-sh=".sr_media_settings_livid, .sr_media_settings_nothtml5" data-hide=".sr_media_settings_html5,.sr_media_settings_youtube,.sr_media_settings_vimeo,.sr_media_settings_nothtml5" onchange="editor.elements.video.resetsrc" data-undoredo="editor.elements.video.resetsrc">' . esc_html__( 'Livid', 'livid' ) . '</sr-tab>';
        $new = str_replace( '</sr-tabs-wrap>', $tab . '</sr-tabs-wrap>', $new );

        $settings = '<sr-wrap basic class="sr_media_settings_livid">'
            . '<sr-input wide><input name="Livid URL" style="padding-right:80px" r="bg.video.src" replace data-onupdate="editor.elements.video.updateSrc" data-undoredo="editor.elements.video.updateSrc" viewchild="layer_basics" type="text" validate validatecall="isValidLividUrl">'
            . '<span noicon="" class="sr--form--otitle">' . esc_html__( 'Livid URL', 'livid' ) . '</span></sr-input>'
            . '</sr-wrap>';

        return substr( $html, 0, $offset ) . $new . $settings . substr( $html, $offset + strlen( $block ) );
    }

    /**
     * Load the player shim plus editor helpers inside the SR7 editor.
     * SR enqueues its editor bundle at priority 98/99; we go in after with
     * hard dependencies so `SR7` and `_tpt` exist before our scripts run.
     */
    public function enqueue_editor_assets(): void {
        if ( ! $this->is_revslider_editor() ) {
            return;
        }

        wp_enqueue_script(
            'livid-revslider',
            LIVID_PLUGIN_URL . 'assets/js/livid-revslider.js',
            [ 'sr7' ],
            LIVID_VERSION,
            false
        );
        $this->add_config( 'livid-revslider' );

        wp_enqueue_script(
            'livid-revslider-editor',
            LIVID_PLUGIN_URL . 'assets/js/livid-revslider-editor.js',
            [ 'livid-revslider', 'revbuilder-backend', 'revbuilder-editor' ],
            LIVID_VERSION,
            false
        );
    }

    public function register_frontend_script(): void {
        if ( ! defined( 'RS_PLUGIN_PATH' ) ) {
            return;
        }
        wp_register_script(
            'livid-revslider',
            LIVID_PLUGIN_URL . 'assets/js/livid-revslider.js',
            [],
            LIVID_VERSION,
            true
        );
        $this->add_config( 'livid-revslider' );
    }

    /**
     * Fires once per slider as SR prepares its output (the same filter SR
     * addons use for script delivery); the shim lands in the footer, ahead
     * of the engine constructing any player.
     */
    public function enqueue_frontend_script( $slider ) {
        if ( wp_script_is( 'livid-revslider', 'registered' ) ) {
            wp_enqueue_script( 'livid-revslider' );
        }
        return $slider;
    }

    private function add_config( string $handle ): void {
        $hosts = array_values( array_unique( [ Config::web_host(), 'livid.com' ] ) );
        wp_add_inline_script(
            $handle,
            'window.lividRevSlider = ' . wp_json_encode(
                [
                    'embedBase' => Config::web_url(),
                    'hosts'     => $hosts,
                    'iconUrl'   => LIVID_PLUGIN_URL . 'blocks/video/icon.svg',
                    // Layer added from the editor's Add menu starts on this
                    // video, mirroring SR's own demo-video defaults for the
                    // YouTube/Vimeo entries (SR7.layer.add drops src-less
                    // video configs, so it can't start empty).
                    'demoVideo' => Config::web_url() . '/watch/DRDgWERkvNRq',
                ]
            ) . ';',
            'before'
        );
    }

    private function is_revslider_editor(): bool {
        if ( ! defined( 'RS_PLUGIN_PATH' ) ) {
            return false;
        }
        // Nonce-protected SR admin page; the GET params only pick the view.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
        $view = isset( $_GET['view'] ) ? sanitize_text_field( wp_unslash( $_GET['view'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return in_array( $page, [ 'revslider', 'revslider6' ], true )
            && in_array( $view, [ 'editor', 'slide' ], true );
    }
}
