<?php
/**
 * Plugin Name: Livid - Video Hosting
 * Description: Embed Livid videos and migrate from Vimeo to Livid
 * Version: 1.0.12
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Livid
 * License: MIT
 * Text Domain: livid
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'LIVID_PLUGIN_FILE', __FILE__ );
define( 'LIVID_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LIVID_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LIVID_VERSION', '1.0.12' );

require_once LIVID_PLUGIN_DIR . 'vendor/autoload.php';
require_once LIVID_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

add_action( 'plugins_loaded', function () {
    new \Livid\Plugin();
} );
