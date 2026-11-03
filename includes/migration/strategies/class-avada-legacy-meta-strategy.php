<?php

namespace Livid\Migration\Strategies;

use Livid\Migration\Embed_Match;
use Livid\Migration\Locator_Conflict_Exception;
use Livid\Migration\Rewrite_Context;

/**
 * The three video fields that Fusion_Deprecate_Pyre_PO maps unchanged after
 * removing pyre_. Read them directly: invoking Avada's accessor during a scan
 * would itself create _fusion metadata.
 */
final class Avada_Legacy_Meta_Strategy implements Strategy_Interface, Meta_Keys_Provider {

    private $field;

    public function __construct( string $field ) {
        if ( ! in_array( $field, [ 'video_url', 'video', 'vimeo_id' ], true ) ) {
            throw new \InvalidArgumentException( 'Unsupported legacy Avada video field' );
        }
        $this->field = $field;
    }

    public function get_type(): string {
        return 'avada_legacy_' . $this->field;
    }

    public function get_source(): string {
        return 'meta:pyre_' . $this->field;
    }

    public function get_meta_source_keys(): array {
        return [ 'pyre_' . $this->field ];
    }

    public function get_numeric_meta_source_keys(): array {
        return $this->field === 'vimeo_id' ? [ 'pyre_vimeo_id' ] : [];
    }

    public function scan( int $post_id, string $content ): array {
        if ( ! $this->legacy_active( $post_id ) ) {
            return [];
        }
        $matches = [];
        foreach ( $this->adapter()->scan( $post_id, serialize( $this->data( $post_id, $content ) ) ) as $match ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
            $matches[] = new Embed_Match(
                $match->get_embed_id(), $post_id, $this->get_type(), $match->get_vimeo_id(),
                $match->get_locator(),
                [ 'label' => sprintf( 'Avada legacy %s (video %s)', 'pyre_' . $this->field, $match->get_vimeo_id() ) ]
            );
        }
        return $matches;
    }

    public function rewrite( string $content, Embed_Match $match, Rewrite_Context $context ): string {
        if ( ( $match->get_locator()['field'] ?? '' ) !== $this->field ) {
            throw new Locator_Conflict_Exception( 'The legacy Avada video field does not match this selection. Run a new search.' );
        }
        $post_id = $match->get_post_id();
        if ( ! $this->legacy_active( $post_id ) ) {
            // Avada lazily copies pyre_* into _fusion on the first read. A
            // replay after that promotion is done only if the active modern
            // field already contains this exact selected replacement.
            $modern = get_post_meta( $post_id, '_fusion', true );
            if ( is_array( $modern ) && ( $this->field !== 'vimeo_id' || get_post_type( $post_id ) === 'slide' ) ) {
                $serialized = serialize( $modern ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
                if ( $this->adapter()->rewrite( $serialized, $match, $context ) === $serialized ) {
                    return $content;
                }
            }
            throw new Locator_Conflict_Exception( 'Avada no longer reads this legacy video field. Run a new search.' );
        }
        $original = serialize( $this->data( $post_id, $content ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
        $replacement = $this->adapter()->rewrite( $original, $match, $context );
        if ( $replacement === $original ) {
            return $content;
        }
        $data = unserialize( $replacement, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
        return (string) $data[ $this->field ];
    }

    private function legacy_active( int $post_id ): bool {
        // An existing empty _fusion array still wins over every pyre field.
        if ( get_post_meta( $post_id, '_fusion', true ) !== '' || ! empty( get_post_meta( $post_id, 'pyre_dynamic_params', true ) ) ) {
            return false;
        }
        if ( ! \Livid\Avada\Legacy_Layout_Guard::inspect()['eligible'] ) {
            return false;
        }
        return $this->field !== 'vimeo_id'
            || ( get_post_type( $post_id ) === 'slide' && get_post_meta( $post_id, 'pyre_type', true ) === 'vimeo' );
    }

    private function data( int $post_id, string $content ): array {
        $data = [ $this->field => $content ];
        if ( $this->field === 'vimeo_id' ) {
            $data['type'] = get_post_meta( $post_id, 'pyre_type', true );
        }
        return $data;
    }

    private function adapter(): Strategy_Interface {
        return $this->field === 'vimeo_id' ? new Avada_Slider_Strategy() : new Avada_Post_Meta_Strategy();
    }
}
