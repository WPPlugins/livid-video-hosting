<?php

namespace Livid\Bricks;

defined( 'ABSPATH' ) || exit;

use Livid\Iframe_Renderer;

/**
 * First-class Livid video element for the Bricks builder.
 *
 * Loaded on demand by \Bricks\Elements::register_element() via file path;
 * it must never be loaded while Bricks is inactive because the class
 * extends \Bricks\Element.
 */
class Element_Video extends \Bricks\Element {

    /**
     * Mapping from a ratio key (used in the control) to its CSS aspect-ratio.
     * Keys and values mirror the Elementor widget's aspect_ratio control.
     */
    private const ASPECT_RATIOS = [
        '169' => '16 / 9',
        '219' => '21 / 9',
        '43'  => '4 / 3',
        '32'  => '3 / 2',
        '11'  => '1 / 1',
        '916' => '9 / 16',
    ];

    public $category = 'general';
    public $name     = 'livid-video';
    public $icon     = 'livid-bricks-icon';

    public function get_label() {
        return esc_html__( 'Livid Video', 'livid' );
    }

    public function get_keywords() {
        return [ 'video', 'livid', 'embed', 'player' ];
    }

    public function enqueue_scripts() {
        if ( ! wp_style_is( 'livid-video', 'registered' ) ) {
            wp_register_style(
                'livid-video',
                LIVID_PLUGIN_URL . 'assets/css/livid-video.css',
                [],
                LIVID_VERSION
            );
        }
        wp_enqueue_style( 'livid-video' );
    }

    public function set_control_groups() {
        $this->control_groups['video'] = [
            'title' => esc_html__( 'Video', 'livid' ),
            'tab'   => 'content',
        ];
        $this->control_groups['player'] = [
            'title' => esc_html__( 'Player Options', 'livid' ),
            'tab'   => 'content',
        ];
    }

    public function set_controls() {
        $this->controls['url'] = [
            'tab'         => 'content',
            'group'       => 'video',
            'label'       => esc_html__( 'Video URL', 'livid' ),
            'type'        => 'text',
            'placeholder' => 'https://livid.com/watch/…',
            'description' => esc_html__( 'Paste any Livid video URL (watch, video, or embed).', 'livid' ),
        ];

        $this->controls['start'] = [
            'tab'         => 'content',
            'group'       => 'video',
            'label'       => esc_html__( 'Start Time (seconds)', 'livid' ),
            'type'        => 'number',
            'min'         => 0,
            'description' => esc_html__( 'Optional. Start playback at this offset.', 'livid' ),
        ];

        $this->controls['aspectRatio'] = [
            'tab'         => 'content',
            'group'       => 'video',
            'label'       => esc_html__( 'Aspect Ratio', 'livid' ),
            'type'        => 'select',
            'options'     => [
                'auto' => esc_html__( 'Auto (from video)', 'livid' ),
                '169'  => '16:9',
                '219'  => '21:9',
                '43'   => '4:3',
                '32'   => '3:2',
                '11'   => '1:1',
                '916'  => '9:16',
            ],
            'inline'      => true,
            'default'     => 'auto',
        ];

        foreach ( self::switcher_controls() as $name => $label ) {
            $this->controls[ $name ] = [
                'tab'   => 'content',
                'group' => 'player',
                'label' => $label,
                'type'  => 'checkbox',
            ];
        }
    }

    /**
     * @return array<string,string> name → label
     */
    private static function switcher_controls(): array {
        return [
            'autoplay'    => esc_html__( 'Autoplay', 'livid' ),
            'muted'       => esc_html__( 'Mute', 'livid' ),
            'loop'        => esc_html__( 'Loop', 'livid' ),
            'transparent' => esc_html__( 'Transparent Background', 'livid' ),
            'playsinline' => esc_html__( 'Play Inline (mobile)', 'livid' ),
            'dnt'         => esc_html__( 'Do Not Track', 'livid' ),
        ];
    }

    public function render() {
        $settings = $this->settings;
        $url      = isset( $settings['url'] ) ? trim( (string) $settings['url'] ) : '';

        if ( strpos( $url, '{' ) !== false ) {
            $url = trim( (string) $this->render_dynamic_data( $url ) );
        }

        if ( $url === '' ) {
            return $this->render_element_placeholder(
                [ 'title' => esc_html__( 'Add a Livid video URL to preview the embed.', 'livid' ) ]
            );
        }

        $video_id = Iframe_Renderer::parse_video_id( $url );
        if ( ! $video_id ) {
            return $this->render_element_placeholder(
                [ 'title' => esc_html__( 'That doesn\'t look like a Livid video URL.', 'livid' ) ],
                'warning'
            );
        }

        // Bricks checkbox settings are stored as true when on, absent when off.
        $attrs = [
            'autoplay'    => isset( $settings['autoplay'] ),
            'muted'       => isset( $settings['muted'] ),
            'loop'        => isset( $settings['loop'] ),
            'transparent' => isset( $settings['transparent'] ),
            'playsinline' => isset( $settings['playsinline'] ),
            'dnt'         => isset( $settings['dnt'] ),
        ];
        if ( isset( $settings['start'] ) && is_numeric( $settings['start'] ) && (float) $settings['start'] > 0 ) {
            $attrs['startAt'] = (float) $settings['start'];
        }

        $ratio_key = (string) ( $settings['aspectRatio'] ?? 'auto' );
        $ratio     = $ratio_key === 'auto'
            ? Iframe_Renderer::aspect_ratio( $video_id )
            : ( self::ASPECT_RATIOS[ $ratio_key ] ?? self::ASPECT_RATIOS['169'] );
        $inner_style = $ratio !== null ? '--livid-aspect-ratio: ' . $ratio . ';' : '';

        // Iframe_Renderer::render() does its own escaping on url + title; the
        // <figure> it returns becomes the element root, carrying _root attributes.
        echo Iframe_Renderer::render( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            $video_id,
            $attrs,
            $this->render_attributes( '_root' ),
            $inner_style
        );
    }
}
