<?php

namespace Livid\Avada;

use Livid\Config;
use Livid\Iframe_Renderer;

defined( 'ABSPATH' ) || exit;

/** Avada's editable Livid element and the target for migrated fusion_vimeo elements. */
final class Element_Video {

    public const SHORTCODE = 'fusion_livid_video';

    public static function get_element_defaults(): array {
        return [
            'url' => '', 'width' => '', 'height' => '', 'alignment' => '', 'center' => 'no',
            'autoplay' => '', 'mute' => '', 'loop' => '', 'start' => '', 'start_time' => '',
            'video_facade' => '',
            'api_params' => '', 'title_attribute' => '', 'title' => '', 'iframe_title' => '',
            'margin_top' => '', 'margin_right' => '', 'margin_bottom' => '', 'margin_left' => '',
            'hide_on_mobile' => 'small-visibility,medium-visibility,large-visibility',
            'class' => '', 'css_id' => '', 'dynamic_params' => '', 'disable_idd' => '',
        ];
    }

    public static function get_element_extras(): array {
        return [];
    }

    public static function settings_to_params(): array {
        return [];
    }

    public static function settings_to_extras(): array {
        return [];
    }

    public static function map(): void {
        if ( ! function_exists( 'fusion_builder_map' ) ) {
            return;
        }

        $params = [
            self::text_param( 'url', 'Livid Video URL', 'Paste a Livid watch, video, or embed URL.' ),
            self::text_param( 'width', 'Width', 'Maximum width in pixels. Leave both dimensions empty for 600 × 360.' ),
            self::text_param( 'height', 'Height', 'Height in pixels, used with width to preserve the aspect ratio.' ),
            [
                'type' => 'select', 'heading' => esc_html__( 'Alignment', 'livid' ), 'param_name' => 'alignment',
                'default' => '',
                'value' => [ '' => esc_html__( 'Default', 'livid' ), 'left' => esc_html__( 'Left', 'livid' ), 'center' => esc_html__( 'Center', 'livid' ), 'right' => esc_html__( 'Right', 'livid' ) ],
            ],
            self::text_param( 'start_time', 'Start Time', 'Start playback at this offset in seconds.' ),
            self::text_param( 'title_attribute', 'Title Attribute', 'Accessible title for the video iframe.' ),
            [
                'type' => 'radio_button_set', 'heading' => esc_html__( 'Video Facade', 'livid' ), 'param_name' => 'video_facade',
                'default' => '', 'value' => [ '' => esc_html__( 'Default', 'livid' ), 'on' => esc_html__( 'On', 'livid' ), 'off' => esc_html__( 'Off', 'livid' ) ],
                'description' => esc_html__( 'Load the player after clicking its preview. Default follows Avada’s Video Facade setting.', 'livid' ),
            ],
        ];
        foreach ( [ 'autoplay' => 'Autoplay', 'mute' => 'Mute', 'loop' => 'Loop' ] as $key => $label ) {
            $params[] = [
                'type' => 'radio_button_set', 'heading' => esc_html__( $label, 'livid' ), 'param_name' => $key,
                'default' => '', 'value' => [ '' => esc_html__( 'Default', 'livid' ), 'true' => esc_html__( 'Yes', 'livid' ), 'false' => esc_html__( 'No', 'livid' ) ],
            ];
        }
        $params[] = self::text_param( 'api_params', 'Player Parameters', 'Supported: autoplay, muted, loop, transparent, playsinline, dnt, and start. Vimeo-only parameters are ignored.' );
        foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
            $params[] = self::text_param( 'margin_' . $side, 'Margin ' . ucfirst( $side ), 'Enter a number in pixels or a CSS length, such as 2rem or 5%.' );
        }
        $params[] = [
            'type' => 'checkbox_button_set', 'heading' => esc_html__( 'Element Visibility', 'livid' ), 'param_name' => 'hide_on_mobile',
            'default' => [ 'small-visibility', 'medium-visibility', 'large-visibility' ],
            'value' => [ 'small-visibility' => esc_html__( 'Small Screen', 'livid' ), 'medium-visibility' => esc_html__( 'Medium Screen', 'livid' ), 'large-visibility' => esc_html__( 'Large Screen', 'livid' ) ],
        ];
        $params[] = self::text_param( 'class', 'CSS Class' );
        $params[] = self::text_param( 'css_id', 'CSS ID' );

        $map = [
            'name' => esc_html__( 'Livid Video', 'livid' ), 'shortcode' => self::SHORTCODE,
            'icon' => 'fusiona-play', 'allow_generator' => true,
            'params' => $params,
            'front-end' => __DIR__ . '/video-preview.php',
            'front_end_custom_settings_view_js' => \Livid\Assets::url( 'includes/avada/video-view.js' ),
        ];
        // ThemeFusion's documented frontend-data + custom view/template API.
        if ( function_exists( 'fusion_builder_frontend_data' ) ) {
            $map = fusion_builder_frontend_data( self::class, $map );
        }
        fusion_builder_map( $map );
    }

    private static function text_param( string $key, string $label, string $description = '' ): array {
        return [ 'type' => 'textfield', 'heading' => esc_html__( $label, 'livid' ), 'param_name' => $key, 'value' => '', 'description' => esc_html__( $description, 'livid' ) ];
    }

    /** @param array|string $atts */
    public static function render( $atts ): string {
        $raw  = is_array( $atts ) ? $atts : [];
        $resolved = apply_filters( 'awb_pre_shortcode_atts', $raw, self::get_element_defaults(), self::SHORTCODE );
        $raw = is_array( $resolved ) ? $resolved : $raw;
        $atts = shortcode_atts( self::get_element_defaults(), $raw, self::SHORTCODE );
        // Avada stores textfield ampersands as entities in saved shortcodes.
        $url  = trim( html_entity_decode( (string) $atts['url'], ENT_QUOTES, 'UTF-8' ) );
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || ! isset( $parts['host'], $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
            return '';
        }
        $host = preg_replace( '/^www\./', '', strtolower( $parts['host'] ) );
        if ( ! in_array( $host, self::allowed_hosts(), true ) || ! preg_match( '~^/(?:watch|video|embed)/([A-Za-z0-9_-]+)/?$~', $parts['path'] ?? '', $id ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return '';
        }
        $origin = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
        $query = [];
        parse_str( (string) ( $parts['query'] ?? '' ), $query );
        $api = [];
        parse_str( ltrim( html_entity_decode( (string) $atts['api_params'], ENT_QUOTES, 'UTF-8' ), '?&' ), $api );
        $query = array_merge( $query, $api );
        $flags = [];
        $explicit_off = [];
        foreach ( [ 'autoplay', 'muted', 'loop', 'transparent', 'playsinline', 'dnt' ] as $flag ) {
            $attr = $flag === 'muted' ? 'mute' : $flag;
            $value = isset( $raw[ $attr ] ) && $raw[ $attr ] !== '' ? $raw[ $attr ] : ( $query[ $flag ] ?? '' );
            $flags[ $flag ] = self::is_on( $value );
            // For these player options, omission is different from explicit false.
            if ( in_array( $flag, [ 'transparent', 'playsinline' ], true ) && self::is_off( $value ) ) {
                $explicit_off[ $flag ] = '0';
            }
        }
        $start = $atts['start'] !== '' ? $atts['start'] : ( $atts['start_time'] !== '' ? $atts['start_time'] : ( $query['start'] ?? '' ) );
        if ( is_numeric( $start ) && is_finite( (float) $start ) && (float) $start > 0 ) {
            $flags['startAt'] = (float) $start;
        } elseif ( preg_match( '/^t=(\d+(?:\.\d+)?)s?$/', $parts['fragment'] ?? '', $time ) && is_finite( (float) $time[1] ) && (float) $time[1] > 0 ) {
            $flags['startAt'] = (float) $time[1];
        }
        [ $width, $height ] = self::dimensions( $atts['width'], $atts['height'] );
        $style = 'width:100%;max-width:' . $width . 'px;';
        $alignment = $atts['alignment'] === '' && $atts['center'] === 'yes' ? 'center' : $atts['alignment'];
        if ( $alignment === 'center' ) {
            $style .= 'margin-left:auto;margin-right:auto;';
        } elseif ( $alignment === 'right' ) {
            $style .= 'margin-left:auto;margin-right:0;';
        } elseif ( $alignment === 'left' ) {
            $style .= 'margin-left:0;margin-right:auto;';
        }
        foreach ( [ 'top', 'right', 'bottom', 'left' ] as $side ) {
            $margin = self::css_length( $atts[ 'margin_' . $side ] );
            if ( $margin !== '' ) {
                $style .= 'margin-' . $side . ':' . $margin . ';';
            }
        }
        $wrapper = [ 'class' => 'fusion-livid-video', 'style' => $style ];
        if ( $atts['center'] === 'yes' ) {
            $wrapper['class'] .= ' center-video';
        }
        if ( function_exists( 'fusion_builder_visibility_atts' ) ) {
            $wrapper = fusion_builder_visibility_atts( $atts['hide_on_mobile'], $wrapper );
        }
        if ( $atts['class'] !== '' ) {
            $wrapper['class'] .= ' ' . (string) $atts['class'];
        }
        if ( $atts['css_id'] !== '' ) {
            $wrapper['id'] = (string) $atts['css_id'];
        }
        $attributes = '';
        foreach ( $wrapper as $name => $value ) {
            $attributes .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
        }
        $title = (string) ( $atts['title_attribute'] !== '' ? $atts['title_attribute'] : ( $atts['title'] !== '' ? $atts['title'] : $atts['iframe_title'] ) );
        Bootstrap::enqueue();
        $iframe_style = 'display:block;width:100%;height:auto;border:0;aspect-ratio:' . $width . ' / ' . $height . ';';
        $autoplay = $flags['autoplay'];
        // The lifecycle starts autoplay only when the element is visible.
        $flags['autoplay'] = false;
        if ( self::facade_enabled( $atts['video_facade'] ) ) {
            $flags['autoplay'] = true;
            $poster = Thumbnail::resolve( $url );
            return '<div' . $attributes . '><button type="button" data-livid-facade="1" data-livid-src="' . esc_url( self::embed_url( $id[1], $flags, $origin, $explicit_off ) )
                . '" data-livid-poster="' . esc_url( $poster ?? '' )
                . '" data-livid-title="' . esc_attr( $title ?: __( 'Livid video', 'livid' ) )
                . '" data-livid-muted="' . ( $flags['muted'] ? '1' : '0' ) . '" data-livid-loop="' . ( $flags['loop'] ? '1' : '0' )
                . '" data-livid-iframe-style="' . esc_attr( $iframe_style ) . '" aria-label="' . esc_attr( sprintf( __( 'Play %s', 'livid' ), $title ?: __( 'Livid video', 'livid' ) ) )
                . '" style="display:block;position:relative;width:100%;aspect-ratio:' . $width . ' / ' . $height . ';border:0;padding:0;cursor:pointer;background:#161616;color:#fff;overflow:hidden">'
                . '<span aria-hidden="true" style="position:relative;z-index:1;display:inline-block;font-size:48px;line-height:1;text-shadow:0 2px 8px #000">&#9654;</span></button></div>';
        }
        $iframe = new \WP_HTML_Tag_Processor( Iframe_Renderer::iframe( $id[1], $flags, $origin, $title ) );
        $iframe->next_tag( 'iframe' );
        $iframe->set_attribute( 'src', self::embed_url( $id[1], $flags, $origin, $explicit_off ) );
        $iframe->set_attribute( 'style', $iframe_style );
        $iframe->set_attribute( 'data-livid-avada-player', '1' );
        $iframe->set_attribute( 'data-livid-autoplay', $autoplay ? '1' : '0' );
        $iframe->set_attribute( 'data-livid-muted', $flags['muted'] ? '1' : '0' );
        $iframe->set_attribute( 'data-livid-loop', $flags['loop'] ? '1' : '0' );
        return '<div' . $attributes . '>' . $iframe->get_updated_html() . '</div>';
    }

    public static function allowed_hosts(): array {
        return array_values( array_unique( [ preg_replace( '/^www\./', '', strtolower( Config::web_host() ) ), 'livid.com', 'staging.livid.com' ] ) );
    }

    public static function facade_enabled( $value = '' ): bool {
        if ( $value === '' && function_exists( 'awb_get_fusion_settings' ) ) {
            $value = awb_get_fusion_settings()->get( 'video_facade' );
        }
        return $value === 'on';
    }

    private static function is_on( $value ): bool {
        return is_scalar( $value ) && in_array( strtolower( (string) $value ), [ 'yes', '1', 'true', 'on' ], true );
    }

    private static function is_off( $value ): bool {
        return $value === false || ( is_scalar( $value ) && in_array( strtolower( (string) $value ), [ 'no', '0', 'false', 'off' ], true ) );
    }

    private static function embed_url( string $id, array $flags, string $origin, array $explicit_off ): string {
        $parts = explode( '#', Iframe_Renderer::build_embed_url( $id, $flags, $origin ), 2 );
        return ( $explicit_off ? add_query_arg( $explicit_off, $parts[0] ) : $parts[0] ) . ( isset( $parts[1] ) ? '#' . $parts[1] : '' );
    }

    private static function dimensions( $width, $height ): array {
        $w = is_numeric( $width ) && is_finite( (float) $width ) && (float) $width > 0 ? (float) $width : 0;
        $h = is_numeric( $height ) && is_finite( (float) $height ) && (float) $height > 0 ? (float) $height : 0;
        if ( ! $w && ! $h ) {
            return [ 600, 360 ];
        }
        return [ $w ?: $h * 16 / 9, $h ?: $w * 9 / 16 ];
    }

    /** Permit CSS lengths without allowing additional declarations or external URLs. */
    private static function css_length( $value ): string {
        $value = trim( (string) $value );
        if ( preg_match( '/^-?(?:\d+(?:\.\d+)?|\.\d+)$/', $value ) ) {
            return $value . 'px';
        }
        return preg_match( '/^(?:auto|-?(?:\d+(?:\.\d+)?|\.\d+)(?:px|em|rem|%|vw|vh|vmin|vmax|ch|ex|cm|mm|in|pt|pc))$/i', $value ) ? $value : '';
    }
}
