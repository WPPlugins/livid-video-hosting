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

    private static $video_panel_template = '';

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
        if ( 'sr_elements_video' !== $handle || ! is_array( $config ) || ! is_array( $config['map'] ?? null )
            || ! is_string( $config['map'][ $handle ] ?? null ) || ! is_string( $config['path'] ?? null ) ) {
            return $config;
        }

        // SR moved its modals under core/admin in 7.2.15. Use the same
        // mapping SR itself would require, including an earlier add-on's override.
        $template = realpath( $config['path'] . $config['map'][ $handle ] );
        if ( false === $template || __DIR__ . '/video-panel.php' === $template || ! is_file( $template ) || ! is_readable( $template ) ) {
            return $config;
        }

        self::$video_panel_template = $template;
        $config['path']             = __DIR__ . '/';
        $config['map'][ $handle ]   = 'video-panel.php';
        return $config;
    }

    public static function video_panel_template(): string {
        return self::$video_panel_template;
    }

    /**
     * Inject the Livid tab and settings into SR's video panel markup.
     *
     * The older panel ends with Vimeo. The newer panel adds TikTok and uses
     * a different change-event attribute. Borrowing the last native tab
     * preserves the installed editor's events and shared video controls.
     */
    public static function inject_livid_controls( string $html ): string {
        if ( ! preg_match( '#<sr-tabs-wrap\b[^>]*\sr=(["\'])bg\.video\.type\1[^>]*>.*?</sr-tabs-wrap>#s', $html, $m, PREG_OFFSET_CAPTURE ) ) {
            return $html;
        }
        $block  = $m[0][0];
        $offset = $m[0][1];

        $count = preg_match_all( '#<sr-tab\s[^>]*>#', $block, $tabs );
        if ( 3 !== $count && 4 !== $count ) {
            return $html;
        }
        $providers = [ 'html5', 'youtube', 'vimeo', 'tiktok' ];
        $width     = 3 === $count ? 'onethird' : 'onefourth';
        $new_width = 3 === $count ? 'onefourth' : 'onefifth';
        $changes   = [];
        $livid_tab = '';
        foreach ( $tabs[0] as $i => $opening_tag ) {
            $native = new \WP_HTML_Tag_Processor( $opening_tag );
            $native->next_tag();
            $provider = $providers[ $i ];
            $group    = '.sr_media_settings_' . $provider;
            $show     = $native->get_attribute( 'data-sh' );
            $hide     = $native->get_attribute( 'data-hide' );
            if ( $provider !== $native->get_attribute( 'data-v' ) || null === $native->get_attribute( $width )
                || ! is_string( $show ) || false === strpos( $show, $group ) || ! is_string( $hide ) ) {
                return $html;
            }
            $native->remove_attribute( $width );
            $native->set_attribute( $new_width, true );
            if ( $i === $count - 1 ) {
                if ( null === $native->get_attribute( 'right' ) ) {
                    return $html;
                }
                $livid = new \WP_HTML_Tag_Processor( $native->get_updated_html() );
                $livid->next_tag();
                $livid->set_attribute( 'data-v', 'livid' );
                $livid->set_attribute( 'data-sh', str_replace( $group, '.sr_media_settings_livid', $show ) );
                $livid->set_attribute( 'data-hide', $hide . ',' . $group );
                $livid_tab = $livid->get_updated_html() . esc_html__( 'Livid', 'livid' ) . '</sr-tab>';
                $native->remove_attribute( 'right' );
                $native->set_attribute( 'none', true );
            }
            $native->set_attribute( 'data-hide', $hide . ',.sr_media_settings_livid' );
            $changes[ $opening_tag ] = $native->get_updated_html();
        }
        $changes['</sr-tabs-wrap>'] = $livid_tab . '</sr-tabs-wrap>';
        $new = strtr( $block, $changes );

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
