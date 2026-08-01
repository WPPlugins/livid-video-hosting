<?php

namespace Livid\Elementor;

defined( 'ABSPATH' ) || exit;

use Livid\Iframe_Renderer;
use Livid\Migration\Strategies\Elementor_Strategy;

/**
 * First-class Livid video widget for the Elementor editor.
 *
 * The widget name is the same string Elementor_Strategy writes into
 * widgetType when migrating, so a freshly-migrated page and a
 * hand-placed widget look identical in the data tree.
 */
final class Widget_Video extends \Elementor\Widget_Base {

    /**
     * Mapping from a ratio key (used in the control) to its CSS aspect-ratio.
     * Values mirror Elementor's own Video widget aspect_ratio control.
     */
    private const ASPECT_RATIOS = [
        '169' => '16 / 9',
        '219' => '21 / 9',
        '43'  => '4 / 3',
        '32'  => '3 / 2',
        '11'  => '1 / 1',
        '916' => '9 / 16',
    ];

    public function get_name(): string {
        return Elementor_Strategy::LIVID_WIDGET_TYPE;
    }

    public function get_title(): string {
        return esc_html__( 'Livid Video', 'livid' );
    }

    public function get_icon(): string {
        return 'livid-widget-icon';
    }

    public function get_categories(): array {
        return [ 'general' ];
    }

    public function get_keywords(): array {
        return [ 'video', 'livid', 'embed', 'player' ];
    }

    public function get_style_depends(): array {
        return [ 'livid-video' ];
    }

    protected function register_controls(): void {
        $this->start_controls_section(
            'section_video',
            [ 'label' => esc_html__( 'Video', 'livid' ) ]
        );

        $this->add_control(
            'url',
            [
                'label'       => esc_html__( 'Video URL', 'livid' ),
                'type'        => \Elementor\Controls_Manager::TEXT,
                'placeholder' => 'https://livid.com/watch/…',
                'description' => esc_html__( 'Paste any Livid video URL (watch, video, or embed).', 'livid' ),
                'label_block' => true,
            ]
        );

        $this->add_control(
            'start',
            [
                'label'       => esc_html__( 'Start Time (seconds)', 'livid' ),
                'type'        => \Elementor\Controls_Manager::NUMBER,
                'min'         => 0,
                'step'        => 1,
                'description' => esc_html__( 'Optional. Start playback at this offset.', 'livid' ),
            ]
        );

        $this->add_control(
            'aspect_ratio',
            [
                'label'   => esc_html__( 'Aspect Ratio', 'livid' ),
                'type'    => \Elementor\Controls_Manager::SELECT,
                'options' => [
                    'auto' => esc_html__( 'Auto (from video)', 'livid' ),
                    '169'  => '16:9',
                    '219'  => '21:9',
                    '43'   => '4:3',
                    '32'   => '3:2',
                    '11'   => '1:1',
                    '916'  => '9:16',
                ],
                'default' => 'auto',
            ]
        );

        $this->end_controls_section();

        $this->start_controls_section(
            'section_player_options',
            [ 'label' => esc_html__( 'Player Options', 'livid' ) ]
        );

        foreach ( self::switcher_controls() as $name => $label ) {
            $this->add_control(
                $name,
                [
                    'label'        => $label,
                    'type'         => \Elementor\Controls_Manager::SWITCHER,
                    'label_on'     => esc_html__( 'On', 'livid' ),
                    'label_off'    => esc_html__( 'Off', 'livid' ),
                    'return_value' => 'yes',
                    'default'      => '',
                ]
            );
        }

        $this->end_controls_section();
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

    protected function render(): void {
        $settings = $this->get_settings_for_display();
        $url      = isset( $settings['url'] ) ? trim( (string) $settings['url'] ) : '';

        if ( $url === '' ) {
            if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
                printf(
                    '<p>%s</p>',
                    esc_html__( 'Add a Livid video URL to preview the embed.', 'livid' )
                );
            }
            return;
        }

        $video_id = Iframe_Renderer::parse_video_id( $url );
        if ( ! $video_id ) {
            printf(
                '<p>%s</p>',
                esc_html__( 'That doesn\'t look like a Livid video URL.', 'livid' )
            );
            return;
        }

        $attrs = [
            'autoplay'    => ( $settings['autoplay']    ?? '' ) === 'yes',
            'muted'       => ( $settings['muted']       ?? '' ) === 'yes',
            'loop'        => ( $settings['loop']        ?? '' ) === 'yes',
            'transparent' => ( $settings['transparent'] ?? '' ) === 'yes',
            'playsinline' => ( $settings['playsinline'] ?? '' ) === 'yes',
            'dnt'         => ( $settings['dnt']         ?? '' ) === 'yes',
        ];
        if ( isset( $settings['start'] ) && is_numeric( $settings['start'] ) && (float) $settings['start'] > 0 ) {
            $attrs['startAt'] = (float) $settings['start'];
        }

        $ratio_key   = (string) ( $settings['aspect_ratio'] ?? 'auto' );
        $ratio       = $ratio_key === 'auto'
            ? Iframe_Renderer::aspect_ratio( $video_id )
            : ( self::ASPECT_RATIOS[ $ratio_key ] ?? self::ASPECT_RATIOS['169'] );
        $inner_style = $ratio !== null ? '--livid-aspect-ratio: ' . $ratio . ';' : '';

        // Iframe_Renderer::render() does its own escaping on url + title and
        // returns a complete <figure>; safe to emit unescaped here.
        echo Iframe_Renderer::render( $video_id, $attrs, '', $inner_style ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
}
