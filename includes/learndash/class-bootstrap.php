<?php

namespace Livid\LearnDash;

defined( 'ABSPATH' ) || exit;

use Livid\Config;

/**
 * Lets LearnDash's native Vimeo progression path control a Livid embed.
 */
final class Bootstrap {

    private const SCRIPT_HANDLE = 'livid-learndash';

    /** @var bool */
    private $adapter_enqueued = false;

    public function __construct() {
        add_filter( 'ld_video_provider', [ $this, 'filter_video_provider' ], 10, 2 );
        add_filter( 'learndash_lesson_video_data', [ $this, 'filter_video_data' ], 10, 2 );
        add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_resume_adapter' ] );
    }

    /**
     * Video Resume for LearnDash scans every iframe after the normal enqueue
     * phase. Load our facade first when that add-on is configured for Vimeo so
     * Livid body embeds and page-builder embeds use the same resume contract.
     */
    public function maybe_enqueue_resume_adapter(): void {
        global $post;

        if ( ! defined( 'LD_VIDEO_RESUME_VERSION' ) || ! is_object( $post ) || empty( $post->ID ) ) {
            return;
        }
        if ( ! in_array( get_post_type( $post ), self::learndash_post_types(), true ) ) {
            return;
        }
        if ( 'vimeo' !== strtolower( (string) get_post_meta( $post->ID, 'video_resume_provider', true ) ) ) {
            return;
        }

        $this->enqueue_adapter();
    }

    /**
     * LearnDash only renders and tracks providers it knows. Its Vimeo path
     * supplies the exact Promise/event contract implemented by our adapter.
     *
     * @param string $provider Detected LearnDash provider.
     * @param array  $settings Video progression settings.
     * @return string
     */
    public function filter_video_provider( $provider, $settings ) {
        if ( ! is_array( $settings ) || ! self::settings_use_livid( $settings ) ) {
            return $provider;
        }

        $this->enqueue_adapter();

        // LearnDash's Vimeo branch provides the Promise/event contract used by
        // the adapter. Override naive substring detection for this exact URL.
        return 'vimeo';
    }

    /**
     * The data filter is a second supported LearnDash entry point. It catches
     * custom rendering flows that bypass the provider filter.
     *
     * @param array $video_data LearnDash's localized progression data.
     * @param array $settings   Video progression settings.
     * @return array
     */
    public function filter_video_data( $video_data, $settings ) {
        if ( is_array( $settings ) && self::settings_use_livid( $settings ) ) {
            $this->enqueue_adapter();
        }
        return $video_data;
    }

    /**
     * @param array $settings LearnDash video progression settings.
     */
    private static function settings_use_livid( array $settings ): bool {
        $value = $settings['lesson_video_url'] ?? '';
        return is_string( $value ) && self::is_livid_url( $value );
    }

    private static function is_livid_url( string $value ): bool {
        $url = trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );

        if ( preg_match( '#^\[embed(?:\s[^\]]*)?\]\s*(https?://[^\s<]+)\s*\[/embed\]$#i', $url, $matches ) === 1 ) {
            $url = $matches[1];
        }

        if ( stripos( $url, '<iframe' ) !== false ) {
            $processor = new \WP_HTML_Tag_Processor( $url );
            if ( ! $processor->next_tag( 'iframe' ) ) {
                return false;
            }
            $src = $processor->get_attribute( 'src' );
            if ( ! is_string( $src ) ) {
                return false;
            }
            $url = html_entity_decode( $src, ENT_QUOTES, 'UTF-8' );
        }

        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
            return false;
        }
        if ( ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
            return false;
        }

        $hosts = self::allowed_hosts();
        if ( ! in_array( strtolower( $parts['host'] ), $hosts, true ) ) {
            return false;
        }

        return preg_match( '#^/(?:watch|video|embed)/[A-Za-z0-9_-]+/?$#', $parts['path'] ) === 1;
    }

    /** @return string[] */
    private static function allowed_hosts(): array {
        $hosts = [ Config::web_host(), 'livid.com', 'staging.livid.com' ];
        $hosts = array_filter( array_map( 'strtolower', $hosts ) );
        return array_values( array_unique( $hosts ) );
    }

    /** @return string[] */
    private static function learndash_post_types(): array {
        if ( function_exists( 'learndash_get_post_type_slug' ) ) {
            return array_values( array_filter( [
                learndash_get_post_type_slug( 'lesson' ),
                learndash_get_post_type_slug( 'topic' ),
            ] ) );
        }

        return [ 'sfwd-lessons', 'sfwd-topic' ];
    }

    private function enqueue_adapter(): void {
        if ( $this->adapter_enqueued ) {
            return;
        }
        $this->adapter_enqueued = true;

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            LIVID_PLUGIN_URL . 'assets/js/livid-learndash.js',
            [ 'vimeo_iframe_api' ],
            LIVID_VERSION,
            true
        );

        wp_add_inline_script(
            self::SCRIPT_HANDLE,
            'window.lividLearnDash=' . wp_json_encode( [ 'hosts' => self::allowed_hosts() ] ) . ';',
            'before'
        );
    }
}
