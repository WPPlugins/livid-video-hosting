<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Essential Grid custom-source rows, supplied by the dedicated row repository.
 * The envelope and layers/items retain their native nested JSON string format.
 * Native Vimeo fields hold Livid watch URLs through the Essential Grid runtime.
 */
final class Essential_Grid_Strategy implements Strategy_Interface {

    private const FIELD = 'custom-vimeo';

    public function get_type(): string { return 'essential_grid'; }

    public function get_source(): string { return 'essential_grid'; }

    public function scan( int $grid_id, string $content ): array {
        $document = self::decode( $content );
        if ( $grid_id < 1 || $document === null || $document['grid_id'] !== $grid_id ) {
            return [];
        }
        $units   = self::units( $document );
        $matches = [];
        foreach ( $units as $index => $unit ) {
            $id = self::vimeo_id( $unit['source'] );
            if ( $id === null ) { continue; }
            $identity = $unit['identity'];
            $fingerprints = array_map( static function ( array $candidate ) use ( $identity ) {
                return $candidate['identity'] === $identity ? $candidate['source'] : null;
            }, $units );
            $matches[] = new Embed_Match(
                'essential_grid:' . $grid_id . ':' . $index . ':' . self::FIELD,
                0, $this->get_type(), $id,
                [
                    'grid_id'          => $grid_id,
                    'item_index'       => $index,
                    'field'            => self::FIELD,
                    'item_fingerprint' => $identity,
                ] + Unit_Locator::fields( $unit['source'], $fingerprints ),
                [
                    'grid_name'   => self::display_text( $document['row']->name ?? '' ),
                    'grid_handle' => self::display_text( $document['row']->handle ?? '' ),
                    'label'       => self::display_text( $unit['item']->title ?? '' ) ?: 'Essential Grid item ' . ( $index + 1 ),
                ]
            );
        }
        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $locator = $match->get_locator();
        if ( ! Unit_Locator::is_v2( $locator ) || $match->get_type() !== $this->get_type()
            || $match->get_post_id() !== 0 || ( $locator['field'] ?? '' ) !== self::FIELD
            || ! isset( $locator['item_index'] ) || ! is_int( $locator['item_index'] ) || $locator['item_index'] < 0
            || ! is_string( $locator['item_fingerprint'] ?? null )
            || ! preg_match( '/^[a-f0-9]{64}$/D', $locator['item_fingerprint'] )
            || self::positive_id( $locator['grid_id'] ?? null ) === null
            || $context->get_livid_url() === '' ) {
            throw new Rewrite_Exception( 'This Essential Grid selection is invalid; run a new search before migrating it' );
        }
        $document = self::decode( $content );
        if ( $document === null || $document['grid_id'] !== self::positive_id( $locator['grid_id'] ) ) {
            throw new Locator_Conflict_Exception( 'The Essential Grid source or grid identity has changed since the site was searched' );
        }
        if ( self::vimeo_id( $locator['fingerprint'] ) !== $match->get_vimeo_id() ) {
            throw new Rewrite_Exception( 'The Essential Grid video identity does not match its saved selection' );
        }

        $identity    = $locator['item_fingerprint'];
        $replacement = Playback_Url_Options::transfer( $locator['fingerprint'], $context->get_livid_url() );
        $units       = self::units( $document );
        $target = Unit_Locator::resolve(
            $locator, $locator['item_index'], $units,
            static function ( array $unit ) use ( $identity ) {
                return $unit['identity'] === $identity ? $unit['source'] : null;
            },
            static function ( array $unit ) use ( $identity, $replacement ) {
                return $unit['identity'] === $identity && $unit['source'] === $replacement;
            }
        );
        if ( $target === null ) { return $content; }

        // Replace the chosen string token at each encoding level. Other item
        // strings and row properties are never decoded and reserialized.
        $unit = $units[ $target ];
        $item = self::replace_token( $unit['raw'], $unit['source_span'], $replacement );
        $layers = self::replace_token( $document['row']->layers, $document['layer_spans'][ $target ], $item );
        return self::replace_token( $content, $document['row_spans']['layers'], $layers );
    }

    private static function decode( string $content ): ?array {
        $row = json_decode( $content );
        if ( ! $row instanceof \stdClass || self::positive_id( $row->id ?? null ) === null
            || ! is_string( $row->postparams ?? null ) || ! is_string( $row->layers ?? null ) ) {
            return null;
        }
        $postparams = json_decode( $row->postparams );
        $layers = json_decode( $row->layers );
        if ( ! $postparams instanceof \stdClass || ( $postparams->{'source-type'} ?? '' ) !== 'custom'
            || ! is_array( $layers ) ) {
            return null;
        }
        $row_spans   = self::value_spans( $content );
        $layer_spans = self::value_spans( $row->layers );
        if ( $row_spans === null || $layer_spans === null || self::value_spans( $row->postparams ) === null ) {
            return null;
        }
        return compact( 'row', 'layers', 'row_spans', 'layer_spans' ) + [ 'grid_id' => self::positive_id( $row->id ) ];
    }

    /** Units retain absolute array indexes across non-Vimeo and malformed items. */
    private static function units( array $document ): array {
        $units = [];
        foreach ( $document['layers'] as $index => $raw ) {
            if ( ! is_string( $raw ) ) { continue; }
            $item = json_decode( $raw );
            if ( ! $item instanceof \stdClass || ( $item->{'custom-type'} ?? '' ) !== 'vimeo'
                || ! is_string( $item->{self::FIELD} ?? null ) ) {
                continue;
            }
            $spans = self::value_spans( $raw );
            if ( $spans === null || ! isset( $spans[ self::FIELD ] ) ) { continue; }
            $identity = clone $item;
            unset( $identity->{self::FIELD} );
            $identity_json = wp_json_encode( self::canonical( $identity ) );
            if ( ! is_string( $identity_json ) ) { continue; }
            $units[ $index ] = [
                'raw'         => $raw,
                'item'        => $item,
                'source'      => $item->{self::FIELD},
                'source_span' => $spans[ self::FIELD ],
                'identity'    => hash( 'sha256', $identity_json ),
            ];
        }
        return $units;
    }

    private static function vimeo_id( string $source ): ?string {
        $source = trim( html_entity_decode( $source, ENT_QUOTES, 'UTF-8' ) );
        if ( preg_match( '/^[1-9][0-9]*$/D', $source ) ) { return $source; }
        return Vimeo_Url_Parser::extract_id( $source );
    }

    private static function positive_id( $value ): ?int {
        if ( ! is_int( $value ) && ! is_string( $value ) ) { return null; }
        if ( ! preg_match( '/^[1-9][0-9]*$/D', (string) $value ) ) { return null; }
        $id = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
        return $id === false ? null : $id;
    }

    private static function canonical( $value ) {
        if ( $value instanceof \stdClass ) {
            $properties = get_object_vars( $value );
            ksort( $properties, SORT_STRING );
            $out = new \stdClass();
            foreach ( $properties as $key => $property ) { $out->{$key} = self::canonical( $property ); }
            return $out;
        }
        if ( is_array( $value ) ) { return array_map( [ self::class, 'canonical' ], $value ); }
        return $value;
    }

    /** Display author labels, never source URLs or embedded markup. */
    private static function display_text( $value ): string {
        if ( ! is_string( $value ) ) { return ''; }
        $value = strip_tags( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
        $value = preg_replace( '~(?:https?://|//|(?:www\.)?(?:player\.)?vimeo\.com/)\S+~i', '', $value );
        return trim( preg_replace( '/\s+/', ' ', $value ) );
    }

    /** Top-level member/element byte spans in validated JSON; duplicate keys are unsafe. */
    private static function value_spans( string $json ): ?array {
        if ( json_decode( $json ) === null || json_last_error() !== JSON_ERROR_NONE ) { return null; }
        // A nested layers string can contain thousands of escaped quotes.
        // Regex tokenizers can hit PCRE/JIT limits and return partial captures;
        // scan validated JSON directly so every span is bounded by actual bytes.
        $tokens = [];
        $offset = 0;
        $length = strlen( $json );
        while ( $offset < $length ) {
            $offset += strspn( $json, " \r\n\t", $offset );
            if ( $offset >= $length ) { break; }
            $start = $offset;
            if ( $json[ $offset ] === '"' ) {
                ++$offset;
                while ( $offset < $length ) {
                    $offset += strcspn( $json, '"\\', $offset );
                    if ( $offset >= $length ) { return null; }
                    if ( $json[ $offset ] === '"' ) { ++$offset; break; }
                    $offset += 2; // Skip a complete JSON escape.
                }
            } elseif ( strpos( '{}[]:,', $json[ $offset ] ) !== false ) {
                ++$offset;
            } else {
                $offset += strcspn( $json, " \r\n\t,]}", $offset );
            }
            if ( $offset <= $start || $offset > $length ) { return null; }
            $tokens[] = [ substr( $json, $start, $offset - $start ), $start ];
        }
        $object = ( $tokens[0][0] ?? '' ) === '{';
        if ( ! $object && ( $tokens[0][0] ?? '' ) !== '[' ) { return null; }
        $spans = [];
        $cursor = 1;
        $ordinal = 0;
        $close = $object ? '}' : ']';
        while ( isset( $tokens[ $cursor ] ) && $tokens[ $cursor ][0] !== $close ) {
            $key = $ordinal++;
            if ( $object ) {
                $key = json_decode( $tokens[ $cursor ][0] );
                if ( ! is_string( $key ) || array_key_exists( $key, $spans ) || ( $tokens[ $cursor + 1 ][0] ?? '' ) !== ':' ) { return null; }
                $cursor += 2; // Property name and colon.
            }
            if ( ! isset( $tokens[ $cursor ] ) ) { return null; }
            $start = $tokens[ $cursor ][1];
            $depth = 0;
            do {
                $token = $tokens[ $cursor ];
                if ( $token[0] === '{' || $token[0] === '[' ) { ++$depth; }
                if ( $token[0] === '}' || $token[0] === ']' ) { --$depth; }
                ++$cursor;
            } while ( $depth > 0 && isset( $tokens[ $cursor ] ) );
            $spans[ $key ] = [ $start, $token[1] + strlen( $token[0] ) - $start ];
            if ( ( $tokens[ $cursor ][0] ?? '' ) === ',' ) { ++$cursor; }
        }
        return ( $tokens[ $cursor ][0] ?? '' ) === $close ? $spans : null;
    }

    private static function replace_token( string $json, array $span, string $value ): string {
        return substr_replace( $json, wp_json_encode( $value ), $span[0], $span[1] );
    }
}
