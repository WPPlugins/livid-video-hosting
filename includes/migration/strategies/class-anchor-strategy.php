<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/** Plain links and Elementor video lightboxes become links to the watch page. */
final class Anchor_Strategy implements Strategy_Interface {
    public function get_type(): string { return 'anchor'; }
    public function get_source(): string { return 'post_content'; }

    private static function url( \WP_HTML_Tag_Processor $tags ): ?string {
        $lightbox = $tags->get_attribute( 'data-elementor-lightbox-video' );
        if ( is_string( $lightbox ) && Vimeo_Url_Parser::is_vimeo_url( $lightbox ) ) {
            return $lightbox;
        }
        foreach ( [ 'data-e-action-hash', 'href' ] as $attribute ) {
            $value = $tags->get_attribute( $attribute );
            if ( ! is_string( $value ) ) { continue; }
            if ( Vimeo_Url_Parser::is_vimeo_url( $value ) ) { return $value; }
            if ( stripos( $value, '#elementor-action%3A' ) === 0 ) { $value = rawurldecode( $value ); }
            if ( strpos( $value, '#elementor-action:' ) !== 0 ) { continue; }
            parse_str( str_replace( '+', '%2B', substr( $value, strlen( '#elementor-action:' ) ) ), $action );
            if ( ( $action['action'] ?? '' ) !== 'lightbox' || ! is_string( $action['settings'] ?? null ) ) { continue; }
            $decoded = base64_decode( $action['settings'], true );
            $settings = $decoded === false ? null : json_decode( $decoded, true );
            $url = is_array( $settings ) ? ( $settings['url'] ?? null ) : null;
            if ( is_string( $url ) && Vimeo_Url_Parser::is_vimeo_url( $url ) ) { return $url; }
        }
        $href = $tags->get_attribute( 'href' );
        return is_string( $href ) ? $href : null;
    }

    private static function urls( string $html ): array {
        $tags = new \WP_HTML_Tag_Processor( $html );
        $urls = [];
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_html_indexes( $html, 'a' );
        while ( $tags->next_tag( 'a' ) ) { $urls[] = isset( $inactive[ count( $urls ) ] ) ? null : self::url( $tags ); }
        return $urls;
    }

    public function scan( int $post_id, string $post_content ): array {
        $urls = self::urls( $post_content );
        $matches = [];
        foreach ( $urls as $index => $url ) {
            $id = is_string( $url ) ? Vimeo_Url_Parser::extract_id( $url ) : null;
            if ( $id === null ) { continue; }
            $matches[] = new Embed_Match( wp_generate_uuid4(), $post_id, $this->get_type(), $id,
                [ 'anchor_index' => $index ] + Unit_Locator::fields( $url, $urls ),
                [ 'label' => sprintf( 'Video link (video %s)', $id ) ] );
        }
        return $matches;
    }

    public function rewrite( string $post_content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator = $match->get_locator();
        $target = Unit_Locator::resolve( $locator, (int) ( $locator['anchor_index'] ?? -1 ), self::urls( $post_content ),
            static function ( $url ) { return $url; },
            static function ( $url ) use ( $context ) { return Unit_Locator::is_watch_replacement( $url, $context ); } );
        if ( $target === null ) { return $post_content; }
        $tags = new \WP_HTML_Tag_Processor( $post_content );
        $index = 0;
        while ( $tags->next_tag( 'a' ) ) {
            if ( $index++ !== $target ) { continue; }
            // Elementor's Vimeo lightbox cannot render a Livid watch URL.
            $is_lightbox = $tags->get_attribute( 'data-elementor-lightbox-video' ) !== null
                || $tags->get_attribute( 'data-e-action-hash' ) !== null
                || strpos( (string) $tags->get_attribute( 'href' ), '#elementor-action' ) === 0;
            $tags->remove_attribute( 'data-elementor-lightbox-video' );
            $tags->remove_attribute( 'data-e-action-hash' );
            $tags->set_attribute( 'href', $context->get_livid_url() );
            if ( $is_lightbox ) { $tags->set_attribute( 'data-elementor-open-lightbox', 'no' ); }
            return $tags->get_updated_html();
        }
        return $post_content;
    }
}
