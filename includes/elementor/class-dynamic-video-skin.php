<?php

namespace Livid\Elementor;

defined( 'ABSPATH' ) || exit;

/** Runtime-only skin: retain Elementor's wrapper and render before its empty check. */
final class Dynamic_Video_Skin extends \Elementor\Skin_Base {
    public function get_id() {
        return 'livid-dynamic-video';
    }

    public function get_title() {
        return esc_html__( 'Livid dynamic video', 'livid' );
    }

    public function render() {
        // This generates a fresh iframe from the current widget's resolved
        // settings, never from cached template/post values or stored HTML.
        echo Bootstrap::render_dynamic_video( '', $this->parent ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
}
