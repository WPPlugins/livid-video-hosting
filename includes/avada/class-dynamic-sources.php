<?php

namespace Livid\Avada;

/** Preserve Avada's resolver and the authored source binding. */
final class Dynamic_Sources {
    public static function params( $value ): ?array {
        if ( $value === '' || $value === null ) { return []; }
        if ( is_array( $value ) ) { return $value; }
        if ( ! is_string( $value ) ) { return null; }
        $decoded = base64_decode( $value, true );
        $json = $decoded !== false && base64_encode( $decoded ) === $value ? $decoded : html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
        $params = json_decode( $json, true );
        return is_array( $params ) ? $params : null;
    }

    /** Malformed metadata is intentionally treated as bound, not as static. */
    public static function is_bound( array $atts, string $attribute ): bool {
        $params = self::params( $atts['dynamic_params'] ?? '' );
        return $params === null || array_key_exists( $attribute, $params );
    }

    /**
     * Read native single-brace inline expressions without running a resolver.
     * Only the known custom-field arguments are interpreted as source owners;
     * other expressions remain visible as unresolved bindings in diagnostics.
     */
    public static function inline_bindings( string $value ): array {
        $value = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
        $value = str_replace( [ '‘', '’', '“', '”' ], [ "'", "'", '"', '"' ], $value );
        if ( ! preg_match_all( '/\{((?:[^{}]|(?R))*)\}/', $value, $expressions ) ) { return []; }
        $bindings = [];
        foreach ( $expressions[1] as $expression ) {
            if ( ! preg_match( '/^\s*([a-zA-Z0-9_]+)\s*(?:,(.*))?$/s', $expression, $parts ) ) {
                $bindings[] = [];
                continue;
            }
            $binding = [ 'data' => $parts[1] ];
            if ( $parts[1] === 'post_custom_field' && isset( $parts[2] ) ) {
                // This is Avada's native key:value separator, including its
                // shorthand {post_custom_field, field_name} form.
                foreach ( preg_split( '/,(?=\s*[A-Za-z0-9_]+:)/', $parts[2] ) as $argument ) {
                    $pair = explode( ':', trim( $argument ), 2 );
                    $name = str_replace( 'post_custom_field__', '', trim( $pair[0] ) );
                    $argument_value = count( $pair ) === 2 ? trim( $pair[1] ) : $name;
                    $name = count( $pair ) === 2 ? $name : 'key';
                    if ( ! in_array( $name, [ 'key', 'post_id', 'fallback' ], true ) ) { continue; }
                    if ( preg_match( '/^([\'\"])(.*)\1$/s', $argument_value, $quoted ) ) {
                        $argument_value = str_replace( [ "\\'", '\\"' ], [ "'", '"' ], $quoted[2] );
                    }
                    $binding[ $name ] = $argument_value;
                }
                // Nested expressions may resolve to a different field or
                // owner. Do not pretend the literal text is a fixed source.
                if ( strpos( (string) ( $binding['key'] ?? '' ), '{' ) !== false
                    || strpos( (string) ( $binding['post_id'] ?? '' ), '{' ) !== false ) {
                    unset( $binding['key'], $binding['post_id'] );
                }
            }
            $bindings[] = $binding;
        }
        return $bindings;
    }

    /** Byte ranges whose authored children are replaced by dynamic content. */
    public static function inactive_content_ranges( string $content, int $base = 0, int $depth = 0 ): array {
        if ( strpos( $content, '[fusion_' ) === false && strpos( $content, '[[fusion_' ) === false ) { return []; }
        if ( $depth > 64 ) { return [ [ $base, $base + strlen( $content ) ] ]; }
        if ( ! preg_match_all( '/\[\[?(fusion_[a-zA-Z0-9_-]+)/', $content, $names ) ) { return []; }
        preg_match_all( '/' . get_shortcode_regex( array_values( array_unique( $names[1] ) ) ) . '/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
        $ranges = [];
        foreach ( $matches as $match ) {
            if ( $match[1][0] === '[' && ( $match[6][0] ?? '' ) === ']' ) { continue; }
            if ( ! isset( $match[5] ) || $match[5][1] < 0 || $match[5][0] === '' ) { continue; }
            $atts = shortcode_parse_atts( $match[3][0] );
            $atts = is_array( $atts ) ? $atts : [];
            $offset = $base + $match[5][1];
            if ( self::is_bound( $atts, 'element_content' ) ) {
                $ranges[] = [ $offset, $offset + strlen( $match[5][0] ) ];
            } else {
                $ranges = array_merge( $ranges, self::inactive_content_ranges( $match[5][0], $offset, $depth + 1 ) );
            }
        }
        return $ranges;
    }

    public static function offset_is_inactive( int $offset, array $ranges ): bool {
        foreach ( $ranges as $range ) {
            if ( $offset >= $range[0] && $offset < $range[1] ) { return true; }
        }
        return false;
    }

    /**
     * Keep HTML strategy ordinals over all tags, including inactive fallbacks.
     * The native HTML parser owns tag boundaries (including script/comment
     * handling); a reusable bookmark relates them to shortcode byte ranges.
     */
    public static function inactive_html_indexes( string $content, string $tag ): array {
        $ranges = self::inactive_content_ranges( $content );
        if ( ! $ranges ) { return []; }
        $tags = new class( $content ) extends \WP_HTML_Tag_Processor {
            public function current_offset(): int {
                $this->set_bookmark( 'avada-source' );
                return $this->bookmarks['avada-source']->start;
            }
        };
        $inactive = [];
        $index = 0;
        while ( $tags->next_tag( $tag ) ) {
            if ( self::offset_is_inactive( $tags->current_offset(), $ranges ) ) { $inactive[ $index ] = true; }
            ++$index;
        }
        return $inactive;
    }

    /** Core's block tokenizer provides original offsets without reserializing. */
    public static function inactive_block_indexes( string $content, string $name ): array {
        $ranges = self::inactive_content_ranges( $content );
        if ( ! $ranges ) { return []; }
        $parser = new \WP_Block_Parser();
        $parser->document = $content;
        $parser->offset = 0;
        $inactive = [];
        $index = 0;
        while ( true ) {
            [ $type, $block_name, , $offset, $length ] = $parser->next_token();
            if ( $type === 'no-more-tokens' ) { break; }
            if ( $block_name === $name && in_array( $type, [ 'block-opener', 'void-block' ], true ) ) {
                if ( self::offset_is_inactive( $offset, $ranges ) ) { $inactive[ $index ] = true; }
                ++$index;
            }
            $parser->offset = $offset + $length;
        }
        return $inactive;
    }

    /**
     * WordPress's short-circuit runs before the native Vimeo renderer. Resolve
     * with Avada's own filter first; only a validated Livid result is claimed.
     * The saved shortcode and source field remain untouched.
     */
    public static function render_native( $return, string $tag, $atts ) {
        if ( $return !== false || $tag !== 'fusion_vimeo' || ! is_array( $atts ) ) {
            return $return;
        }
        $resolved = apply_filters( 'awb_pre_shortcode_atts', $atts, [], $tag );
        if ( ! is_array( $resolved ) || ! is_string( $resolved['id'] ?? null ) || ! Native_Surfaces::is_livid_url( $resolved['id'] ) ) {
            return $return;
        }
        $resolved['url'] = $resolved['id'];
        unset( $resolved['id'], $resolved['dynamic_params'] );
        $resolved['disable_idd'] = 'yes';
        return Element_Video::render( $resolved );
    }
}
