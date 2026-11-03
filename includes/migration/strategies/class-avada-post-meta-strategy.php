<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Rewrite_Exception;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/**
 * Avada post/portfolio video fields stored in the native _fusion option map.
 * The meta_serialized source makes Migrator snapshot the complete original
 * map before its targeted write. Slider IDs and unrelated options are inert.
 */
final class Avada_Post_Meta_Strategy implements Strategy_Interface {

    public function get_type(): string {
        return 'avada_post_meta';
    }

    public function get_source(): string {
        return 'meta_serialized:_fusion';
    }

    public function scan( int $post_id, string $content ): array {
        $data = self::decode( $content );
        if ( $data === null || ! empty( $data['dynamic_params'] ) ) {
            return [];
        }

        $matches = [];
        if ( isset( $data['video_url'] ) && is_string( $data['video_url'] ) ) {
            $id = Vimeo_Url_Parser::extract_id( html_entity_decode( $data['video_url'], ENT_QUOTES, 'UTF-8' ) );
            if ( $id !== null ) {
                $matches[] = new Embed_Match(
                    wp_generate_uuid4(), $post_id, $this->get_type(), $id,
                    [ 'field' => 'video_url' ] + Unit_Locator::fields( $data['video_url'], [ $data['video_url'] ] ),
                    [ 'label' => sprintf( 'Avada post/portfolio lightbox (video %s)', $id ) ]
                );
            }
        }

        // Avada outputs the video field as iframe HTML rather than running
        // do_shortcode, so only real iframe embeds are valid migration units.
        if ( isset( $data['video'] ) && is_string( $data['video'] ) ) {
            foreach ( ( new Iframe_Strategy() )->scan( $post_id, $data['video'] ) as $match ) {
                $matches[] = new Embed_Match(
                    $match->get_embed_id(), $post_id, $this->get_type(), $match->get_vimeo_id(),
                    [ 'field' => 'video' ] + $match->get_locator(),
                    [ 'label' => sprintf( 'Avada post/portfolio video embed (video %s)', $match->get_vimeo_id() ) ]
                );
            }
        }
        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $data    = self::decode( $content );
        $locator = $match->get_locator();
        $field   = $locator['field'] ?? '';
        if ( ! in_array( $field, [ 'video_url', 'video' ], true ) ) {
            throw new Rewrite_Exception( 'Invalid Avada post-option locator' );
        }
        if ( $data === null || ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) || ! empty( $data['dynamic_params'] ) ) {
            throw new Locator_Conflict_Exception( 'The Avada video option changed or is no longer a static value. Run a new search.' );
        }

        $original = $data[ $field ];
        if ( $field === 'video' ) {
            $replacement = ( new Iframe_Strategy() )->rewrite( $original, $match, $context );
        } else {
            $url = Avada_Url_Options::transfer( (string) ( $locator['fingerprint'] ?? '' ), $context->get_livid_url() );
            $target = Unit_Locator::resolve(
                $locator, 0, [ $original ],
                static function ( string $value ) { return $value; },
                static function ( string $value ) use ( $url ) {
                    return trim( $value ) === $url;
                }
            );
            if ( $target === null ) {
                return $content;
            }
            $trimmed     = trim( $original );
            $replacement = substr_replace( $original, $url, strpos( $original, $trimmed ), strlen( $trimmed ) );
        }
        if ( $replacement === $original ) {
            return $content;
        }
        $data[ $field ] = $replacement;
        return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
    }

    private static function decode( string $content ): ?array {
        $data = @unserialize( $content, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
        return is_array( $data ) ? $data : null;
    }
}
