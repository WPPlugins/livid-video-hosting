<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

final class Gutenberg_Embed_Strategy implements Strategy_Interface {

    public function get_type(): string {
        return 'gutenberg_embed';
    }

    public function get_source(): string {
        return 'post_content';
    }

    /**
     * Units are every core/embed block, any provider, keyed by block path.
     * Rewrites replace a block's attributes in place, so paths never shift.
     */
    public function scan( int $post_id, string $post_content ): array {
        if ( ! has_blocks( $post_content ) ) {
            return [];
        }

        $units   = self::active_embed_units( parse_blocks( $post_content ), $post_content );
        $urls    = array_map( [ self::class, 'unit_fingerprint' ], $units );
        $matches = [];

        foreach ( $units as $key => $unit ) {
            if ( $unit['provider'] !== 'vimeo' || $unit['url'] === '' ) {
                continue;
            }
            $vimeo_id = Vimeo_Url_Parser::extract_id( $unit['url'] );
            if ( $vimeo_id === null ) {
                continue;
            }

            $matches[] = new Embed_Match(
                wp_generate_uuid4(),
                $post_id,
                $this->get_type(),
                $vimeo_id,
                [ 'block_path' => $unit['path'] ] + Unit_Locator::fields( $unit['url'], $urls ),
                [ 'label' => sprintf( 'Gutenberg embed block (video %s)', $vimeo_id ) ]
            );
        }

        return $matches;
    }

    public function rewrite(
        string $post_content,
        Embed_Match $match,
        Rewrite_Context $context
    ): string {
        if ( ! has_blocks( $post_content ) ) {
            return $post_content;
        }

        $locator    = $match->get_locator();
        $block_path = $locator['block_path'] ?? null;
        if ( ! is_array( $block_path ) ) {
            throw new Rewrite_Exception( 'Missing block_path in locator' );
        }

        $blocks = parse_blocks( $post_content );
        $units  = self::active_embed_units( $blocks, $post_content );

        $target = Unit_Locator::resolve(
            $locator,
            self::path_key( $block_path ),
            $units,
            [ self::class, 'unit_fingerprint' ],
            static function ( array $unit ) use ( $context ) {
                return $unit['provider'] === 'livid' && Unit_Locator::is_watch_replacement( $unit['url'], $context );
            }
        );
        if ( $target === null ) {
            return $post_content;
        }

        $ref = &$this->resolve_block_ref( $blocks, $units[ $target ]['path'] );
        if ( $ref === null ) {
            return $post_content;
        }

        $old_url   = (string) ( $ref['attrs']['url'] ?? '' );
        $livid_url = $context->get_livid_url();

        $ref['attrs']['url']               = $livid_url;
        $ref['attrs']['providerNameSlug']   = 'livid';
        if ( isset( $ref['attrs']['className'] ) ) {
            $ref['attrs']['className'] = self::strip_stale_classes(
                str_replace( 'wp-block-embed-vimeo', 'wp-block-embed-livid', $ref['attrs']['className'] )
            );
        }

        $replace_inner = function ( string $html ) use ( $old_url, $livid_url ): string {
            $html = str_replace( $old_url, $livid_url, $html );
            $html = str_replace( htmlspecialchars( $old_url, ENT_QUOTES | ENT_HTML5 ), $livid_url, $html );
            $html = str_replace( 'wp-block-embed-vimeo', 'wp-block-embed-livid', $html );
            $html = str_replace( 'is-provider-vimeo', 'is-provider-livid', $html );
            return self::strip_stale_classes( $html );
        };

        $ref['innerHTML'] = $replace_inner( $ref['innerHTML'] );
        foreach ( $ref['innerContent'] as $i => $chunk ) {
            if ( is_string( $chunk ) ) {
                $ref['innerContent'][ $i ] = $replace_inner( $chunk );
            }
        }

        return serialize_blocks( $blocks );
    }

    /**
     * Every core/embed block in the tree, keyed by a stable string form of
     * its path, in document order.
     *
     * @return array<string, array{path: array, url: string, provider: string}>
     */
    private static function embed_units( array $blocks, array $path = [], array &$units = [] ): array {
        foreach ( $blocks as $index => $block ) {
            $current_path = array_merge( $path, [ $index ] );

            if ( ( $block['blockName'] ?? null ) === 'core/embed' ) {
                $units[ self::path_key( $current_path ) ] = [
                    'path'     => $current_path,
                    'url'      => (string) ( $block['attrs']['url'] ?? '' ),
                    'provider' => (string) ( $block['attrs']['providerNameSlug'] ?? '' ),
                ];
            }

            if ( ! empty( $block['innerBlocks'] ) ) {
                self::embed_units( $block['innerBlocks'], array_merge( $current_path, [ 'innerBlocks' ] ), $units );
            }
        }
        return $units;
    }

    private static function active_embed_units( array $blocks, string $content ): array {
        $units = self::embed_units( $blocks );
        $inactive = \Livid\Avada\Dynamic_Sources::inactive_block_indexes( $content, 'core/embed' );
        $index = 0;
        foreach ( $units as &$unit ) {
            if ( isset( $inactive[ $index++ ] ) ) { $unit['url'] = ''; }
        }
        unset( $unit );
        return $units;
    }

    public static function unit_fingerprint( array $unit ): ?string {
        return $unit['url'] !== '' ? $unit['url'] : null;
    }

    private static function path_key( array $path ): string {
        return implode( '/', array_map( 'strval', $path ) );
    }

    /**
     * Strip the responsive aspect-ratio classes Gutenberg bakes into the
     * embed block at save time. They were chosen based on Vimeo's oEmbed
     * dimensions and may not match the Livid replacement, and Livid's own
     * oEmbed response already wraps the iframe in a padding-top div that
     * enforces aspect ratio — without stripping these classes, both
     * mechanisms stack and the embed renders at ~2× the intended height.
     */
    private static function strip_stale_classes( string $html ): string {
        $html = preg_replace( '/\s*\bwp-embed-aspect-\d+-\d+\b/', '', $html );
        $html = preg_replace( '/\s*\bwp-has-aspect-ratio\b/', '', $html );
        return $html;
    }

    /**
     * Navigate to a block by path, returning a reference so callers can mutate
     * the block in-place before serialize_blocks() is called.
     *
     * @param array &$blocks    Top-level blocks array (passed by reference).
     * @param array  $block_path Path of indices, e.g. [0] or [1, 'innerBlocks', 0].
     * @return array|null Reference to the block, or null if not found.
     */
    private function &resolve_block_ref( array &$blocks, array $block_path ) {
        $null    = null;
        $current = &$blocks;

        foreach ( $block_path as $segment ) {
            if ( is_int( $segment ) || is_numeric( $segment ) ) {
                $segment = (int) $segment;
                if ( ! isset( $current[ $segment ] ) ) {
                    return $null;
                }
                $current = &$current[ $segment ];
            } elseif ( $segment === 'innerBlocks' ) {
                if ( ! isset( $current['innerBlocks'] ) ) {
                    return $null;
                }
                $current = &$current['innerBlocks'];
            } else {
                return $null;
            }
        }

        if ( ! is_array( $current ) || ! isset( $current['blockName'] ) ) {
            return $null;
        }

        return $current;
    }
}
