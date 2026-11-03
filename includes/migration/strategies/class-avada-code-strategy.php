<?php

namespace Livid\Migration\Strategies;

use Livid\Avada\Dynamic_Sources;
use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;

/** Encoded fusion_code payloads that native Avada decodes and do_shortcodes. */
final class Avada_Code_Strategy implements Strategy_Interface {
    private const IDENTITY_PREFIX = '<!-- livid-avada-code:';

    public function get_type(): string { return 'avada_code'; }
    public function get_source(): string { return 'post_content'; }

    private static function strategies(): array {
        return [ new Iframe_Strategy(), new Anchor_Strategy(), new Avada_Strategy(), new Avada_Attribute_Strategy() ];
    }

    public function scan( int $post_id, string $content ): array {
        $blocks = self::blocks( $content );
        $matches = [];
        foreach ( $blocks as $index => $block ) {
            if ( $block['html'] === null ) { continue; }
            $identity = self::identity( $block['html'] );
            $identity = is_string( $identity ) && $identity !== '' ? $identity : wp_generate_uuid4();
            foreach ( self::strategies() as $strategy ) {
                foreach ( $strategy->scan( $post_id, $block['html'] ) as $match ) {
                    $matches[] = new Embed_Match( $match->get_embed_id(), $post_id, $this->get_type(), $match->get_vimeo_id(),
                        [ 'block_index' => $index, 'block_total' => count( $blocks ), 'block_opening' => $block['opening'],
                            'block_hash' => hash( 'sha256', $block['html'] ), 'block_identity' => $identity,
                            'inner_type' => $strategy->get_type(), 'inner_locator' => $match->get_locator() ]
                            + Unit_Locator::fields( $match->get_locator()['fingerprint'], [ $match->get_locator()['fingerprint'] ] ),
                        [ 'label' => 'Avada Code Block: ' . ( $match->get_display()['label'] ?? 'video' ) ] );
                }
            }
        }
        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator = $match->get_locator();
        $blocks = self::blocks( $content );
        $index = $locator['block_index'] ?? -1;
        if ( ! isset( $blocks[ $index ] ) || count( $blocks ) !== (int) ( $locator['block_total'] ?? 0 )
            || $blocks[ $index ]['opening'] !== ( $locator['block_opening'] ?? null ) || $blocks[ $index ]['html'] === null ) {
            throw new Locator_Conflict_Exception( 'The Avada Code Block changed or moved. Run a new search.' );
        }
        $block = $blocks[ $index ];
        $identity = $locator['block_identity'] ?? '';
        $hash = $locator['block_hash'] ?? '';
        if ( ! is_string( $identity ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $identity )
            || ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) {
            throw new Locator_Conflict_Exception( 'This Code Block selection predates identity checks. Run a new search.' );
        }
        $current_identity = self::identity( $block['html'] );
        $copies = 0;
        foreach ( $blocks as $candidate ) {
            if ( $candidate['html'] !== null ) { $copies += substr_count( $candidate['html'], self::IDENTITY_PREFIX . $identity ); }
        }
        // The first write verifies the entire payload. Its inert comment then
        // identifies this exact block across sibling rewrites and retries.
        // A source-neutral hash cannot distinguish reordered blocks whose
        // only differences are other video URLs.
        if ( $current_identity === false || $copies > 1 ) {
            throw new Locator_Conflict_Exception( 'The Avada Code Block has a damaged or duplicated migration marker. Restore the original block. Run a new search after repairing it.' );
        }
        if ( ( $current_identity === '' && ( $copies !== 0 || ! hash_equals( $hash, hash( 'sha256', $block['html'] ) ) ) )
            || ( $current_identity !== '' && ( $current_identity !== $identity || $copies !== 1 ) ) ) {
            throw new Locator_Conflict_Exception( 'The Avada Code Block changed, moved or was copied. Run a new search.' );
        }
        foreach ( self::strategies() as $strategy ) {
            if ( $strategy->get_type() !== ( $locator['inner_type'] ?? '' ) ) { continue; }
            $inner = new Embed_Match( $match->get_embed_id(), $match->get_post_id(), $strategy->get_type(), $match->get_vimeo_id(), $locator['inner_locator'] ?? [], $match->get_display() );
            $updated = $strategy->rewrite( $block['html'], $inner, $context );
            if ( $updated === $block['html'] ) { return $content; }
            if ( $current_identity === '' ) { $updated = self::IDENTITY_PREFIX . $identity . " -->\n" . $updated; }
            // Native render performs one html_entity_decode after base64.
            // Protect the normalized markup's ampersands so that subsequent
            // rendering does not decode authored literal entities twice.
            $payload = base64_encode( str_replace( '&', '&amp;', $updated ) );
            return substr_replace( $content, $payload, $block['payload_offset'], $block['payload_length'] );
        }
        throw new Locator_Conflict_Exception( 'The Avada Code Block selection has an unknown inner source. Run a new search.' );
    }

    /** Empty means unmarked; false means a damaged or ambiguous marker. */
    private static function identity( string $html ) {
        if ( strpos( $html, self::IDENTITY_PREFIX ) === false ) { return ''; }
        if ( substr_count( $html, self::IDENTITY_PREFIX ) !== 1
            || ! preg_match( '/\A<!-- livid-avada-code:([a-f0-9-]{36}) -->\n/', $html, $match ) ) { return false; }
        return $match[1];
    }

    /** Base64 is Avada's native storage, without WPBakery's URL-encoding layer. */
    public static function decode_payload( string $payload ): ?string {
        $decoded = base64_decode( $payload, true );
        if ( $payload === '' || $decoded === false || base64_encode( $decoded ) !== $payload || ! preg_match( '//u', $decoded ) ) {
            return null;
        }
        return html_entity_decode( $decoded, ENT_QUOTES, 'UTF-8' );
    }

    /** Include inactive/raw blocks in ordinals; ordinary strategies own raw HTML. */
    private static function blocks( string $content ): array {
        $blocks = [];
        self::walk( $content, 0, $blocks, 0 );
        return $blocks;
    }

    private static function walk( string $content, int $offset, array &$blocks, int $depth ): void {
        if ( $depth > 64 || ! preg_match_all( '/\[\[?(fusion_[a-zA-Z0-9_-]+)/', $content, $names ) ) { return; }
        if ( ! preg_match_all( '/' . get_shortcode_regex( array_values( array_unique( $names[1] ) ) ) . '/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) { return; }
        foreach ( $matches as $match ) {
            if ( $match[1][0] === '[' && ( $match[6][0] ?? '' ) === ']' ) { continue; }
            $inner = $match[5][0] ?? '';
            $inner_offset = $match[5][1] ?? -1;
            $atts = shortcode_parse_atts( $match[3][0] );
            $atts = is_array( $atts ) ? $atts : [];
            if ( $match[2][0] === 'fusion_code' ) {
                $blocks[] = [
                    'opening' => substr( $match[0][0], 0, strpos( $match[0][0], ']' ) + 1 ),
                    'payload_offset' => $offset + $inner_offset,
                    'payload_length' => strlen( $inner ),
                    'html' => Dynamic_Sources::is_bound( $atts, 'element_content' ) ? null : self::decode_payload( $inner ),
                ];
            } elseif ( $inner !== '' && $inner_offset >= 0 && ! Dynamic_Sources::is_bound( $atts, 'element_content' ) ) {
                self::walk( $inner, $offset + $inner_offset, $blocks, $depth + 1 );
            }
        }
    }
}
