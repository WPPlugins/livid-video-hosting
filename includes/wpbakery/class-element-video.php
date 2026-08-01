<?php

namespace Livid\WPBakery;

defined( 'ABSPATH' ) || exit;

use Livid\Iframe_Renderer;

/**
 * The Livid video element for WPBakery Page Builder.
 *
 * A WPBakery element is just a shortcode plus a vc_map() description of its
 * params for the editor. The [livid_video] shortcode is registered
 * unconditionally (usable in the classic editor, text widgets, etc.); the
 * vc_map() call only runs when WPBakery is active.
 */
final class Element_Video {

    public const SHORTCODE = 'livid_video';

    /**
     * Ratio key → CSS aspect-ratio, matching the Elementor widget so a
     * hand-placed element and a migrated one render identically.
     */
    private const ASPECT_RATIOS = [
        '169' => '16 / 9',
        '219' => '21 / 9',
        '43'  => '4 / 3',
        '32'  => '3 / 2',
        '11'  => '1 / 1',
        '916' => '9 / 16',
    ];

    /**
     * Human ratio → internal key, so the shortcode accepts both aspect_ratio="169"
     * (what the vc_map dropdown stores) and aspect_ratio="16:9".
     */
    private const RATIO_ALIASES = [
        '16:9' => '169',
        '21:9' => '219',
        '4:3'  => '43',
        '3:2'  => '32',
        '1:1'  => '11',
        '9:16' => '916',
    ];

    /**
     * Register the element with WPBakery. No-op when WPBakery is inactive.
     */
    public static function map(): void {
        if ( ! function_exists( 'vc_map' ) ) {
            return;
        }

        $options_group = esc_html__( 'Player Options', 'livid' );

        $params = [
            [
                'type'        => 'textfield',
                'heading'     => esc_html__( 'Video URL', 'livid' ),
                'param_name'  => 'url',
                'admin_label' => true,
                'description' => esc_html__( 'Paste any Livid video URL (watch, video, or embed).', 'livid' ),
            ],
            [
                'type'        => 'textfield',
                'heading'     => esc_html__( 'Start Time (seconds)', 'livid' ),
                'param_name'  => 'start',
                'description' => esc_html__( 'Optional. Start playback at this offset.', 'livid' ),
            ],
            [
                'type'       => 'dropdown',
                'heading'    => esc_html__( 'Aspect Ratio', 'livid' ),
                'param_name' => 'aspect_ratio',
                'std'        => 'auto',
                'value'      => [
                    esc_html__( 'Auto (from video)', 'livid' ) => 'auto',
                    '16:9' => '169',
                    '21:9' => '219',
                    '4:3'  => '43',
                    '3:2'  => '32',
                    '1:1'  => '11',
                    '9:16' => '916',
                ],
            ],
        ];

        foreach ( self::switcher_params() as $name => $label ) {
            $params[] = [
                'type'       => 'checkbox',
                'heading'    => $label,
                'param_name' => $name,
                'value'      => [ esc_html__( 'Yes', 'livid' ) => 'yes' ],
                'group'      => $options_group,
            ];
        }

        vc_map(
            [
                'name'        => esc_html__( 'Livid Video', 'livid' ),
                'base'        => self::SHORTCODE,
                'category'    => esc_html__( 'Content', 'js_composer' ),
                'icon'        => 'livid-vc-video-icon',
                'description' => esc_html__( 'Embed a Livid video', 'livid' ),
                'params'      => $params,
            ]
        );
    }

    /**
     * Shortcode callback. Returns the embed HTML (never echoes).
     *
     * @param array|string $atts
     */
    public static function render( $atts ): string {
        $atts = shortcode_atts(
            [
                'url'          => '',
                'start'        => '',
                'aspect_ratio' => 'auto',
                'autoplay'     => '',
                'muted'        => '',
                'loop'         => '',
                'transparent'  => '',
                'playsinline'  => '',
                'dnt'          => '',
            ],
            is_array( $atts ) ? $atts : [],
            self::SHORTCODE
        );

        $url = trim( (string) $atts['url'] );
        if ( $url === '' ) {
            return '';
        }

        $video_id = Iframe_Renderer::parse_video_id( $url );
        if ( ! $video_id ) {
            return '';
        }

        $flags = [
            'autoplay'    => self::is_on( $atts['autoplay'] ),
            'muted'       => self::is_on( $atts['muted'] ),
            'loop'        => self::is_on( $atts['loop'] ),
            'transparent' => self::is_on( $atts['transparent'] ),
            'playsinline' => self::is_on( $atts['playsinline'] ),
            'dnt'         => self::is_on( $atts['dnt'] ),
        ];
        if ( is_numeric( $atts['start'] ) && (float) $atts['start'] > 0 ) {
            $flags['startAt'] = (float) $atts['start'];
        }

        $ratio_raw   = (string) $atts['aspect_ratio'];
        $ratio       = $ratio_raw === 'auto'
            ? Iframe_Renderer::aspect_ratio( $video_id )
            : self::ASPECT_RATIOS[ self::normalise_ratio( $ratio_raw ) ];
        $inner_style = $ratio !== null ? '--livid-aspect-ratio: ' . $ratio . ';' : '';

        self::enqueue_style();

        return Iframe_Renderer::render( $video_id, $flags, '', $inner_style );
    }

    private static function normalise_ratio( string $value ): string {
        if ( isset( self::ASPECT_RATIOS[ $value ] ) ) {
            return $value;
        }
        return self::RATIO_ALIASES[ $value ] ?? '169';
    }

    private static function is_on( $value ): bool {
        return in_array( $value, [ 'yes', '1', 'true', 'on' ], true );
    }

    private static function enqueue_style(): void {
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

    /**
     * @return array<string,string> param name → label
     */
    private static function switcher_params(): array {
        return [
            'autoplay'    => esc_html__( 'Autoplay', 'livid' ),
            'muted'       => esc_html__( 'Mute', 'livid' ),
            'loop'        => esc_html__( 'Loop', 'livid' ),
            'transparent' => esc_html__( 'Transparent Background', 'livid' ),
            'playsinline' => esc_html__( 'Play Inline (mobile)', 'livid' ),
            'dnt'         => esc_html__( 'Do Not Track', 'livid' ),
        ];
    }
}
