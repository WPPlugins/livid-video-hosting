<?php

namespace Livid\Sensei;

defined( 'ABSPATH' ) || exit;

use Livid\Config;

/** Livid playback integration for Sensei's course video progression. */
final class Bootstrap {
    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 20 );
    }

    public function enqueue(): void {
        // Sensei registers this handle and localizes the course settings at
        // priority 10. Enqueue it even for raw HTML / Livid blocks.
        if ( ! is_singular( 'lesson' ) || ! wp_script_is( 'sensei-course-video-blocks-extension', 'registered' ) ) {
            return;
        }
        wp_enqueue_script(
            'livid-sensei',
            LIVID_PLUGIN_URL . 'assets/js/livid-sensei.js',
            [ 'wp-hooks', 'sensei-course-video-blocks-extension' ],
            LIVID_VERSION,
            true
        );
        wp_add_inline_script(
            'livid-sensei',
            'window.lividSensei=' . wp_json_encode( [ 'hosts' => array_values( array_unique( [ Config::web_host(), 'livid.com', 'staging.livid.com' ] ) ) ] ) . ';',
            'before'
        );
    }
}
