<?php

namespace Livid\Essential_Grid;

defined( 'ABSPATH' ) || exit;

use Livid\Config;

/** Add a player provider to Essential Grid without replacing its gallery. */
final class Bootstrap {
    public function __construct() {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 30 );
    }

    public function enqueue(): void {
        if ( ! class_exists( 'Essential_Grid' ) && ! defined( 'EG_PLUGIN_PATH' ) ) {
            return;
        }
        \Livid\Divi\Bootstrap::enqueue_runtime();
        wp_enqueue_script( 'livid-essential-grid', LIVID_PLUGIN_URL . 'assets/js/livid-essential-grid.js', [ 'jquery', 'livid-divi' ], LIVID_VERSION, true );
        wp_add_inline_script(
            'livid-essential-grid',
            'window.lividEssentialGrid=' . wp_json_encode( [
                'origins' => array_values( array_unique( [ Config::web_url(), Config::migration_target_web_url() ] ) ),
                'title' => __( 'Livid video', 'livid' ),
            ] ) . ';',
            'before'
        );
    }
}
