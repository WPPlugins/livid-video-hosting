<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;
use Livid\Migration\Unit_Locator;
use Livid\Migration\Vimeo_Url_Parser;

/** The active Vimeo source in Avada Slider's modern _fusion option map. */
final class Avada_Slider_Strategy implements Strategy_Interface, Candidate_Post_Types_Interface {

    public function get_type(): string {
        return 'avada_slider';
    }

    public function get_source(): string {
        return 'meta_serialized:_fusion';
    }

    public function get_candidate_post_types(): array {
        return [ 'slide' ];
    }

    public function scan( int $post_id, string $content ): array {
        $data = self::decode( $content );
        if ( get_post_type( $post_id ) !== 'slide' || ! self::active( $data ) ) {
            return [];
        }
        $source = (string) $data['vimeo_id'];
        $id = self::vimeo_id( $source );
        if ( $id === null ) {
            return [];
        }
        $fingerprint = self::fingerprint( $data );
        return [ new Embed_Match(
            wp_generate_uuid4(), $post_id, $this->get_type(), $id,
            [ 'field' => 'vimeo_id' ] + Unit_Locator::fields( $fingerprint, [ $fingerprint ] ),
            [ 'label' => sprintf( 'Avada Slider Vimeo video (video %s)', $id ) ]
        ) ];
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        $data = self::decode( $content );
        $locator = $match->get_locator();
        if ( get_post_type( $match->get_post_id() ) !== 'slide' || ! self::active( $data ) || ( $locator['field'] ?? '' ) !== 'vimeo_id' ) {
            throw new Locator_Conflict_Exception( 'The Avada slide no longer has the selected active Vimeo source. Run a new search.' );
        }
        $original_source = self::decode( (string) ( $locator['fingerprint'] ?? '' ) );
        $replacement = Avada_Url_Options::transfer( (string) ( $original_source['vimeo_id'] ?? '' ), $context->get_livid_url() );
        $target = Unit_Locator::resolve(
            $locator, 0, [ $data ],
            [ self::class, 'fingerprint' ],
            static function ( array $value ) use ( $replacement ) {
                return trim( (string) $value['vimeo_id'] ) === $replacement;
            }
        );
        if ( $target === null ) {
            return $content;
        }
        $original = (string) $data['vimeo_id'];
        $trimmed = trim( $original );
        $data['vimeo_id'] = substr_replace( $original, $replacement, strpos( $original, $trimmed ), strlen( $trimmed ) );
        return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
    }

    public static function fingerprint( array $data ): string {
        return serialize( [ 'type' => $data['type'], 'vimeo_id' => $data['vimeo_id'] ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
    }

    public static function vimeo_id( string $source ): ?string {
        $source = html_entity_decode( trim( $source ), ENT_QUOTES, 'UTF-8' );
        return preg_match( '/^[1-9][0-9]*$/D', $source ) ? $source : Vimeo_Url_Parser::extract_id( $source );
    }

    private static function active( ?array $data ): bool {
        return $data !== null && ( $data['type'] ?? '' ) === 'vimeo'
            && isset( $data['vimeo_id'] ) && ( is_string( $data['vimeo_id'] ) || is_int( $data['vimeo_id'] ) )
            && ! empty( trim( (string) $data['vimeo_id'] ) ) && empty( $data['dynamic_params'] );
    }

    private static function decode( string $content ): ?array {
        $data = @unserialize( $content, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
        return is_array( $data ) ? $data : null;
    }
}
