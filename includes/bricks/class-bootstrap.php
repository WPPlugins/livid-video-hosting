<?php

namespace Livid\Bricks;

defined( 'ABSPATH' ) || exit;

use Livid\Iframe_Renderer;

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
        add_filter( 'bricks/frontend/render_element', [ $this, 'render_file_video' ], 10, 2 );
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

        wp_add_inline_script(
            'livid-bricks-frontend',
            'window.lividBricksFrontend = ' . wp_json_encode( [ 'hosts' => self::livid_hosts() ] ) . ';',
            'before'
        );
    }

    /**
     * Hosts recognised as Livid: the configured environment plus production,
     * so a livid.com URL works even on sites pointed at staging/dev.
     *
     * @return string[]
     */
    private static function livid_hosts(): array {
        return array_values( array_unique( [ \Livid\Config::web_host(), 'livid.com' ] ) );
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
     * Let Bricks' native Video element play a Livid URL given as "File URL".
     *
     * Bricks treats any non-YouTube/Vimeo URL as a direct media file and
     * renders <video src="https://livid.com/watch/…">, which the browser
     * rejects ("media resource … was not suitable"). That is the natural
     * setup when the URL comes from dynamic data (an ACF field holding the
     * migrated link) inside a template or popup, where the first-class
     * Livid element isn't in the picture. The <video> is swapped for the
     * Livid embed after Bricks has resolved dynamic data, mirroring what
     * Bricks does for YouTube/Vimeo:
     *
     * - The iframe is emitted bare, as a direct child of the element,
     *   exactly where Bricks puts its own provider iframes. Bricks' CSS
     *   positions any child iframe to fill the element's aspect-ratio box,
     *   and the element is a centred flex container, so an extra wrapper
     *   would collapse and push the iframe off-centre.
     * - With a poster set, a click-to-load preview is rendered instead of
     *   the iframe, using Bricks' own preview-image markup so its click
     *   handler creates the iframe (and starts playback) on demand.
     * - The iframe title comes from the element's "Iframe title" setting,
     *   else the video's title via Livid's oEmbed endpoint.
     * - The overlay, play icon and wrapper are left intact so Bricks'
     *   overlay click handler and the element's sizing settings keep working.
     *
     * Also runs in the builder canvas so the editor previews the video
     * like it does for YouTube/Vimeo; the element root is untouched, which
     * is all the builder relies on.
     *
     * @param string $html    Rendered element HTML.
     * @param object $element Bricks element instance.
     */
    public function render_file_video( $html, $element ) {
        if ( ! is_string( $html ) || ! is_object( $element ) || ( $element->name ?? '' ) !== 'video' ) {
            return $html;
        }
        if ( ! preg_match( '#<video\b[^>]*>.*?</video>#is', $html, $m, PREG_OFFSET_CAPTURE ) ) {
            return $html;
        }

        $processor = new \WP_HTML_Tag_Processor( $m[0][0] );
        if ( ! $processor->next_tag( 'video' ) ) {
            return $html;
        }
        $video = self::parse_livid_video( (string) $processor->get_attribute( 'src' ) );
        if ( $video === null ) {
            return $html;
        }

        // Carry over the playback flags Bricks resolved from its File URL
        // settings. playsinline is always on: Vimeo embeds default to inline
        // playback, so migrated links keep behaving the same on iOS, and it
        // guarantees a query string — Bricks' overlay/preview click handler
        // appends "&autoplay=1" to the iframe src verbatim.
        $attrs = [
            'autoplay'    => $processor->get_attribute( 'autoplay' ) !== null,
            'loop'        => $processor->get_attribute( 'loop' ) !== null,
            'muted'       => $processor->get_attribute( 'muted' ) !== null,
            'playsinline' => true,
        ];

        $title  = self::iframe_title( $element, $video );
        $poster = trim( (string) $processor->get_attribute( 'poster' ) );

        if ( $poster !== '' ) {
            // Bricks' preview element: absolutely positioned cover image whose
            // attributes (all but class/style) are copied onto the iframe it
            // is replaced with, data-iframe-src becoming src. tabindex lets
            // Bricks' keydown handler (Enter/Space) load it; Bricks strips
            // tabindex from the created iframe.
            $replacement = sprintf(
                '<div class="bricks-video-preview-image" style="%1$s" data-iframe-src="%2$s" %3$s tabindex="0"></div>',
                esc_attr( 'background-image:url(' . esc_url( $poster ) . ')' ),
                esc_url( Iframe_Renderer::build_embed_url( $video['id'], $attrs, $video['origin'] ) ),
                Iframe_Renderer::iframe_attributes( $title )
            );
        } else {
            $replacement = Iframe_Renderer::iframe( $video['id'], $attrs, $video['origin'], $title );
        }

        return substr_replace( $html, $replacement, $m[0][1], strlen( $m[0][0] ) );
    }

    /**
     * Accessible title for the embed: the element's own "Iframe title"
     * setting when present (it is a YouTube/Vimeo control in the builder,
     * but survives a source switch), else the video's title from Livid.
     *
     * @param object                            $element
     * @param array{id:string,origin:string}    $video
     */
    private static function iframe_title( $element, array $video ): string {
        $settings = isset( $element->settings ) && is_array( $element->settings ) ? $element->settings : [];
        $title    = trim( (string) ( $settings['iframeTitle'] ?? '' ) );
        if ( $title !== '' && strpos( $title, '{' ) !== false && method_exists( $element, 'render_dynamic_data' ) ) {
            $title = trim( (string) $element->render_dynamic_data( $title ) );
        }
        if ( $title !== '' ) {
            return $title;
        }
        return (string) Iframe_Renderer::title( $video['id'], $video['origin'] );
    }

    /**
     * Parse a Livid watch/video/embed URL into its video ID and origin.
     * Accepts the configured environment host plus production, mirroring
     * the frontend script.
     *
     * @return array{id:string,origin:string}|null
     */
    private static function parse_livid_video( string $url ): ?array {
        $parts = wp_parse_url( trim( $url ) );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
            return null;
        }
        $host  = strtolower( preg_replace( '/^www\./', '', $parts['host'] ) );
        if ( ! in_array( $host, self::livid_hosts(), true ) ) {
            return null;
        }
        if ( ! preg_match( '#/(?:watch|video|embed)/([A-Za-z0-9_-]+)#', $parts['path'], $m ) ) {
            return null;
        }
        $scheme = ( $parts['scheme'] ?? 'https' ) === 'http' ? 'http' : 'https';
        $origin = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
        return [ 'id' => $m[1], 'origin' => $origin ];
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
