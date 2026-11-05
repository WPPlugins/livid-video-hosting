<?php

namespace Livid\Divi;

defined( 'ABSPATH' ) || exit;

use Livid\Config;
use Livid\Iframe_Renderer;

/** Keep Divi's native Video, Video Slider and Slide modules after migration. */
final class Bootstrap {
    private static $enqueued = false;
    private $metadata = [];

    public function __construct() {
        // Divi 4.5.2+ uses this for desktop and responsive/computed video
        // content, including cached oEmbed failures. It leaves module layout,
        // image overlays, CSS selectors and slider thumbnails untouched.
        add_filter( 'et_builder_get_oembed', [ $this, 'render_video' ], 10, 4 );
        // Observe the original object before Divi's image-group filter turns
        // the HTML into a thumbnail URL. This does not make another request.
        add_filter( 'oembed_dataparse', [ $this, 'capture_metadata' ], 9, 3 );
        add_filter( 'et_module_shortcode_output', [ $this, 'render_machine_video' ], 10, 3 );
        add_filter( 'et_module_shortcode_output', [ $this, 'render_text_video' ], 20, 3 );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 20 );
    }

    public function enqueue(): void {
        if ( defined( 'ET_BUILDER_VERSION' ) || class_exists( 'ET_Builder_Element' ) ) {
            self::enqueue_runtime();
        }
    }

    public function capture_metadata( $html, $data, $url ) {
        $video = is_string( $url ) ? self::parse_video( $url ) : null;
        if ( $video !== null && is_object( $data ) ) {
            $meta = [];
            if ( isset( $data->width, $data->height ) && is_numeric( $data->width ) && is_numeric( $data->height )
                && (int) $data->width > 0 && (int) $data->height > 0 ) {
                $meta['width'] = (int) $data->width;
                $meta['height'] = (int) $data->height;
            }
            if ( isset( $data->title ) && is_string( $data->title ) ) {
                $meta['title'] = trim( wp_strip_all_tags( $data->title ) );
            }
            $meta['thumbnail'] = self::image_url( $data->thumbnail_url ?? null );
            $this->metadata[ $video['origin'] . '/' . $video['id'] ] = $meta;
            set_transient( self::metadata_key( $video ), $meta, HOUR_IN_SECONDS );
        }
        return $html;
    }

    /** Native dynamic Text embeds retain their layout and authored permissions. */
    public function render_text_video( $html, $slug, $module ) {
        if ( $slug !== 'et_pb_text' || ! is_string( $html ) ) { return $html; }
        $tags = new \WP_HTML_Tag_Processor( $html );
        $found = false;
        while ( $tags->next_tag( 'iframe' ) ) {
            $src = $tags->get_attribute( 'src' );
            if ( ! is_string( $src ) || self::parse_video( $src ) === null
                || $tags->get_attribute( 'srcdoc' ) !== null ) { continue; }
            self::fill_missing_iframe_attributes( $tags );
            $found = true;
        }
        if ( $found ) { self::enqueue_runtime(); }
        return $tags->get_updated_html();
    }

    private static function fill_missing_iframe_attributes( \WP_HTML_Tag_Processor $frame ): void {
        $defaults = new \WP_HTML_Tag_Processor( '<iframe ' . Iframe_Renderer::iframe_attributes() . '></iframe>' );
        $has_allow = $frame->get_attribute( 'allow' ) !== null;
        if ( ! $defaults->next_tag( 'iframe' ) ) { return; }
        foreach ( $defaults->get_attribute_names_with_prefix( '' ) as $name ) {
            // The legacy boolean can widen an authored allow policy,
            // even an empty one. Fill it only alongside our defaults.
            if ( $name === 'allowfullscreen' && $has_allow ) { continue; }
            if ( $frame->get_attribute( $name ) === null ) {
                $frame->set_attribute( $name, $defaults->get_attribute( $name ) );
            }
        }
    }

    /** Adapt trusted Livid video output while preserving native ACF formatting. */
    public function render_machine_video( $html, $slug, $module ) {
        if ( $slug !== 'et_pb_de_mach_acf_item' || ! is_string( $html ) || ! is_object( $module )
            || ! isset( $module->props ) || ! is_array( $module->props ) || ! function_exists( 'get_field_object' ) ) { return $html; }
        $props = $module->props;
        if ( ( $props['is_oembed_video'] ?? '' ) !== 'on' || ! in_array( $props['defer_video'] ?? '', [ 'on', 'off', '' ], true ) ) { return $html; }
        $deferred = ( $props['defer_video'] ?? '' ) === 'on';
        if ( ! $deferred && stripos( $html, '<iframe' ) === false ) { return $html; }
        // These native modes can read users, terms, options or nested loops.
        // Never guess their ownership from an identically named post field.
        foreach ( [ 'is_options_page', 'is_repeater_loop_layout', 'is_author_acf_field' ] as $mode ) {
            if ( ! in_array( $props[ $mode ] ?? 'off', [ 'off', '' ], true ) ) { return $html; }
        }
        global $post;
        $post_id = function_exists( 'dmach_resolve_acf_item_context_post_id' )
            ? (int) dmach_resolve_acf_item_context_post_id() : (int) ( $post->ID ?? 0 );
        $name = $props['acf_name'] ?? '';
        if ( $name === 'custom_acf_name_de' ) { $name = $props['acf_name_custom'] ?? ''; }
        if ( $post_id <= 0 || ! is_string( $name ) || $name === '' ) { return $html; }
        $field = get_field_object( $name, $post_id, false );
        if ( ! is_array( $field ) || ! in_array( $field['type'] ?? '', [ 'text', 'textarea', 'url', 'oembed' ], true )
            || ! is_string( $field['value'] ?? null ) || self::parse_video( $field['value'] ) === null ) { return $html; }
        $source = trim( html_entity_decode( $field['value'], ENT_QUOTES, 'UTF-8' ) );
        $video = self::parse_video( $source );
        if ( ! $deferred ) { return $this->normalize_machine_embed( $html, $video ); }

        $tags = new \WP_HTML_Tag_Processor( $html );
        if ( ! $tags->next_tag( [ 'tag_name' => 'DIV', 'class_name' => 'de_dmach_defer_video' ] ) ) { return $html; }
        if ( $tags->get_attribute( 'data-livid-machine-src' ) !== null ) { return $html; }
        $url = add_query_arg( [ 'autoplay' => '1', 'muted' => ( $props['defer_video_unmuted'] ?? '' ) === 'on' ? '0' : '1' ], $source );
        $frame = new \WP_HTML_Tag_Processor( $this->render_video( false, $url ) );
        if ( ! $frame->next_tag( 'iframe' ) ) { return $html; }
        $tags->set_attribute( 'data-livid-machine-src', $frame->get_attribute( 'src' ) );
        $tags->set_attribute( 'data-livid-machine-title', $frame->get_attribute( 'title' ) );
        $tags->add_class( 'livid-machine-deferred' );
        // ACF oEmbed has already fetched these metadata. Reuse its poster
        // only when the module has none; never add a thumbnail HTTP request.
        $meta = $this->metadata[ $video['origin'] . '/' . $video['id'] ] ?? get_transient( self::metadata_key( $video ) );
        $thumbnail = self::image_url( is_array( $meta ) ? ( $meta['thumbnail'] ?? null ) : null );
        if ( ! $tags->get_attribute( 'data-thumb' ) && $thumbnail !== null ) {
            $tags->set_attribute( 'data-thumb', $thumbnail );
            $css_thumbnail = str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $thumbnail );
            $tags->set_attribute( 'style', (string) $tags->get_attribute( 'style' ) . ';background-image:url("' . $css_thumbnail . '");' );
        }
        $button = '<button type="button" class="livid-machine-play et_pb_video_play" aria-label="' . esc_attr__( 'Play video', 'livid' )
            . '" style="position:absolute;inset:0;width:100%;height:100%;margin:0;border:0;transform:none;background:transparent;cursor:pointer;"></button>';
        $result = preg_replace_callback( '~(<div\b[^>]*\bdata-livid-machine-src=(["\x27]).*?\2[^>]*>)\s*</div>~s',
            static function ( $match ) use ( $button ) { return $match[1] . $button . '</div>'; }, $tags->get_updated_html(), 1, $count );
        return is_string( $result ) && $count === 1 ? $result : $html;
    }

    private function normalize_machine_embed( string $html, array $video ): string {
        // The public oEmbed's div-in-p closes ACFItem's value paragraph in the
        // browser, splitting its label and player into separate flex items.
        // Tokenizer spans let us remove only the known wrapper, retaining all
        // surrounding native markup and iframe attributes byte-for-byte.
        $tags = new class( $html ) extends \WP_HTML_Tag_Processor {
            public function span(): array {
                $this->set_bookmark( 'livid-machine-token' );
                $span = $this->bookmarks['livid-machine-token'];
                return [ $span->start, $span->length ];
            }
            public function next_content_token(): bool {
                while ( $this->next_token() ) {
                    if ( $this->get_token_type() !== '#text' || trim( $this->get_modifiable_text() ) !== '' ) { return true; }
                }
                return false;
            }
        };
        $in_value = false;
        while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
            if ( $tags->get_tag() === 'P' ) {
                $in_value = ! $tags->is_tag_closer() && $tags->has_class( 'dmach-acf-value' );
            }
            if ( ! $in_value || $tags->is_tag_closer() || $tags->get_tag() !== 'DIV'
                || $tags->get_attribute_names_with_prefix( '' ) !== [ 'style' ] ) { continue; }
            $styles = [];
            foreach ( explode( ';', (string) $tags->get_attribute( 'style' ) ) as $declaration ) {
                $pair = explode( ':', $declaration, 2 );
                if ( count( $pair ) === 2 ) { $styles[ strtolower( trim( $pair[0] ) ) ] = strtolower( trim( $pair[1] ) ); }
            }
            $padding = $styles['padding'] ?? $styles['padding-top'] ?? '';
            if ( count( $styles ) !== 3 || array_diff( array_keys( $styles ), [ 'position', 'width', 'padding', 'padding-top' ] )
                || ( $styles['position'] ?? '' ) !== 'relative' || ( $styles['width'] ?? '' ) !== '100%'
                || ! preg_match( isset( $styles['padding'] ) ? '/^\d+(?:\.\d+)?%\s+0\s+0\s+0$/D' : '/^\d+(?:\.\d+)?%$/D', $padding ) ) { continue; }
            [ $start ] = $tags->span();
            if ( ! $tags->next_content_token() || $tags->get_tag() !== 'IFRAME' || $tags->is_tag_closer() ) { return $html; }
            $src = $tags->get_attribute( 'src' );
            $embedded = is_string( $src ) ? self::parse_video( $src ) : null;
            if ( $embedded === null || $embedded['origin'] !== $video['origin'] || $embedded['id'] !== $video['id']
                || $tags->get_attribute( 'srcdoc' ) !== null ) { return $html; }
            [ $frame_start, $frame_length ] = $tags->span();
            $frame_html = substr( $html, $frame_start, $frame_length );
            if ( ! $tags->next_content_token() || $tags->get_tag() !== 'DIV' || ! $tags->is_tag_closer() ) { return $html; }
            [ $end, $end_length ] = $tags->span();
            // WP 6.5 excludes the closing tag's final > from this bookmark;
            // newer tokenizers include it. Never consume a literal > which
            // follows an already complete closing tag.
            if ( substr( $html, $end + $end_length - 1, 1 ) !== '>' ) {
                if ( substr( $html, $end + $end_length, 1 ) !== '>' ) { return $html; }
                ++$end_length;
            }
            $frame = new \WP_HTML_Tag_Processor( $frame_html );
            if ( ! $frame->next_tag( 'iframe' ) ) { return $html; }
            $width = (int) $frame->get_attribute( 'width' );
            $height = (int) $frame->get_attribute( 'height' );
            if ( $width <= 0 || $height <= 0 ) {
                $meta = $this->metadata[ $video['origin'] . '/' . $video['id'] ] ?? get_transient( self::metadata_key( $video ) );
                $width = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 16;
                $height = is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 9;
            }
            $frame->set_attribute( 'style', "display:block;width:100%;height:auto;aspect-ratio:{$width}/{$height};border:0;" );
            $frame->set_attribute( 'data-livid-divi', '1' );
            self::fill_missing_iframe_attributes( $frame );
            self::enqueue_runtime();
            return substr_replace( $html, $frame->get_updated_html(), $start, $end + $end_length - $start );
        }
        return $html;
    }

    /** @param string|false $html Divi's existing oEmbed response. */
    public function render_video( $html, $url, $group = 'video', $is_cache = true ) {
        if ( ! in_array( $group, [ 'video', 'image' ], true ) || ! is_string( $url ) ) {
            return $html;
        }
        $video = self::parse_video( $url );
        if ( $video === null ) {
            return $html;
        }

        $meta = $this->metadata[ $video['origin'] . '/' . $video['id'] ] ?? get_transient( self::metadata_key( $video ) );
        $meta = is_array( $meta ) ? $meta : [];
        if ( $group === 'image' ) {
            // Video Slider uses this value directly as a CSS image URL, not
            // iframe HTML. Authored image overlays bypass this native hook.
            return self::image_url( $html ) ?? $meta['thumbnail'] ?? Iframe_Renderer::thumbnail( $video['id'], $video['origin'] ) ?? '';
        }

        self::enqueue_runtime();
        $title = '';
        $width = 16;
        $height = 9;
        // Reuse available oEmbed metadata without a second network request.
        if ( is_string( $html ) ) {
            $existing = new \WP_HTML_Tag_Processor( $html );
            if ( $existing->next_tag( 'iframe' ) ) {
                $title = (string) $existing->get_attribute( 'title' );
                $w = (int) $existing->get_attribute( 'width' );
                $h = (int) $existing->get_attribute( 'height' );
                if ( $w > 0 && $h > 0 ) {
                    $width = $w;
                    $height = $h;
                }
            }
        }
        if ( isset( $meta['width'], $meta['height'] ) ) {
            $width = $meta['width'];
            $height = $meta['height'];
        }
        if ( ! empty( $meta['title'] ) ) {
            $title = $meta['title'];
        }

        $iframe = new \WP_HTML_Tag_Processor( Iframe_Renderer::iframe( $video['id'], $video['attributes'], $video['origin'], $title ) );
        $iframe->next_tag( 'iframe' );
        // The shared renderer omits false options for editor defaults. Saved
        // provider URLs can explicitly disable defaults such as playsinline
        // or transparency, so retain those values for native Divi sources.
        $disabled = [];
        foreach ( $video['attributes'] as $name => $value ) {
            if ( $value === false ) {
                $disabled[ $name ] = '0';
            }
        }
        if ( $disabled ) {
            $iframe->set_attribute( 'src', add_query_arg( $disabled, $iframe->get_attribute( 'src' ) ) );
        }
        $iframe->set_attribute( 'data-livid-divi', '1' );
        // Divi's FitVids provider selector excludes Livid. A bare responsive
        // iframe avoids nesting the oEmbed endpoint's own absolute wrapper.
        $iframe->set_attribute( 'style', "display:block;width:100%;height:auto;aspect-ratio:{$width}/{$height};border:0;" );
        return $iframe->get_updated_html();
    }

    private static function origins(): array {
        return array_values( array_unique( [ Config::web_url(), Config::migration_target_web_url() ] ) );
    }

    private static function metadata_key( array $video ): string {
        return 'livid_divi_meta_' . md5( $video['origin'] . '|' . $video['id'] );
    }

    private static function image_url( $value ): ?string {
        if ( ! is_string( $value ) ) {
            return null;
        }
        $value = trim( $value );
        $parts = wp_parse_url( $value );
        return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] )
            && in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true )
            && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && ! preg_match( '/[\x00-\x20<>"\']/', $value ) ? $value : null;
    }

    private static function parse_video( string $value ): ?array {
        $url = trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
        if ( preg_match( '/[\x00-\x20]/', $url ) ) {
            return null;
        }
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'], $parts['path'] )
            || isset( $parts['user'] ) || isset( $parts['pass'] )
            || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true )
            || ! preg_match( '#^/(?:watch|video|embed)/([A-Za-z0-9_-]+)/?$#', $parts['path'], $match )
        ) {
            return null;
        }
        $scheme = strtolower( $parts['scheme'] );
        $origin = $scheme . '://' . strtolower( $parts['host'] );
        if ( isset( $parts['port'] ) && $parts['port'] !== ( $scheme === 'https' ? 443 : 80 ) ) {
            $origin .= ':' . $parts['port'];
        }
        if ( ! in_array( $origin, self::origins(), true ) ) {
            return null;
        }
        parse_str( $parts['query'] ?? '', $query );
        $attributes = [ 'playsinline' => true ];
        foreach ( [ 'autoplay', 'muted', 'loop', 'dnt', 'transparent', 'playsinline' ] as $name ) {
            if ( isset( $query[ $name ] ) && is_string( $query[ $name ] ) ) {
                $flag = strtolower( trim( $query[ $name ] ) );
                if ( in_array( $flag, [ '1', 'true', 'on', 'yes', '0', 'false', 'off', 'no' ], true ) ) {
                    $attributes[ $name ] = in_array( $flag, [ '1', 'true', 'on', 'yes' ], true );
                }
            }
        }
        if ( preg_match( '/^t=(\d+(?:\.\d+)?)$/', $parts['fragment'] ?? '', $time ) ) {
            $attributes['startAt'] = $time[1];
        }
        return [ 'id' => $match[1], 'origin' => $origin, 'attributes' => $attributes ];
    }

    public static function enqueue_runtime(): void {
        if ( self::$enqueued ) {
            return;
        }
        self::$enqueued = true;
        wp_enqueue_script( 'livid-divi', LIVID_PLUGIN_URL . 'assets/js/livid-divi.js', [ 'jquery' ], LIVID_VERSION, true );
        wp_add_inline_script(
            'livid-divi',
            'window.lividDivi=' . wp_json_encode( [ 'origins' => self::origins(), 'title' => __( 'Livid video', 'livid' ) ] ) . ';',
            'before'
        );
    }
}
