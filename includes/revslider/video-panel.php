<?php
/**
 * Replacement for Slider Revolution's `sr_elements_video` panel template.
 *
 * Served via the `revslider_modify_panel_map` filter. Includes SR's own
 * template and injects the Livid tab + settings, so their controls are
 * never forked.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'RS_PLUGIN_PATH' ) ) {
    return;
}

ob_start();
include RS_PLUGIN_PATH . 'admin/includes/modals/elements/video.php';
echo \Livid\RevSlider\Bootstrap::inject_livid_controls( ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
