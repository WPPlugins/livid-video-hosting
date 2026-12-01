<?php
/**
 * Replacement for Slider Revolution's `sr_elements_video` panel template.
 *
 * Served via the `revslider_modify_panel_map` filter. Includes SR's own
 * template and injects the Livid tab + settings, so their controls are
 * never forked.
 */

defined( 'ABSPATH' ) || exit;

ob_start();
try {
    // Keep the vendor loader's scope available to the original template.
    require \Livid\RevSlider\Bootstrap::video_panel_template();
} finally {
    $livid_video_panel_html = ob_get_clean();
}
echo \Livid\RevSlider\Bootstrap::inject_livid_controls( $livid_video_panel_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
