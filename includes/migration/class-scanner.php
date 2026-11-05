<?php

namespace Livid\Migration;

use Livid\Migration\Strategies\Candidate_Post_Types_Interface;
use Livid\Migration\Strategies\Meta_Keys_Provider;

final class Scanner {

    /** @var Strategy_Registry */
    private $strategies;

    public function __construct( Strategy_Registry $strategies ) {
        $this->strategies = $strategies;
    }

    /** Public content and registered builder layouts that render on public pages. */
    public static function content_post_types(): array {
        $builder_types = array_intersect(
            [
                'fusion_template', 'fusion_element', 'fusion_tb_section', 'awb_off_canvas',
                'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout',
                // Divi Overlays renders these saved native modules on public
                // pages, even when a site hides the CPT from public queries.
                'divi_overlay',
            ],
            get_post_types()
        );
        return array_values( array_diff(
            array_unique( array_merge( get_post_types( [ 'public' => true ] ), $builder_types ) ),
            [ 'revision', 'auto-draft', 'attachment', 'nav_menu_item' ]
        ) );
    }

    /**
     * Scan a single post for Vimeo embeds across all registered strategies.
     *
     * Each strategy declares its source via get_source(); 'post_content' reads
     * $post->post_content, 'meta:<key>' reads the named post meta value, and
     * API-backed descriptors use the owning integration's public getter.
     *
     * @return Embed_Match[]
     */
    public function scan_post( int $post_id ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return [];
        }

        $matches = [];
        foreach ( $this->strategies->all() as $strategy ) {
            if (
                $strategy instanceof Candidate_Post_Types_Interface
                && ! in_array( $post->post_type, $strategy->get_candidate_post_types(), true )
            ) {
                continue;
            }

            $source = $strategy->get_source();
            if ( $source === 'essential_grid' ) {
                continue;
            }
            if ( ! self::source_is_available( $source ) ) {
                continue;
            }

            // ACF reads its own dynamic set of fields rather than one fixed
            // source string, so it scans from the post id directly.
            if ( $source === 'acf' ) {
                $matches = array_merge( $matches, $strategy->scan( $post_id, '' ) );
                continue;
            }

            $content = self::read_source( $post, $source );
            if ( $content === '' ) {
                continue;
            }
            $matches = array_merge( $matches, $strategy->scan( $post_id, $content ) );
        }
        return $matches;
    }

    public function has_grid_source(): bool {
        foreach ( $this->strategies->all() as $strategy ) {
            if ( $strategy->get_source() === 'essential_grid' ) {
                return true;
            }
        }
        return false;
    }

    /** Read-only scanning of a custom-table row supplied by Grid_Repository. */
    public function scan_grid( array $row ): array {
        $matches = [];
        foreach ( $this->strategies->all() as $strategy ) {
            if ( $strategy->get_source() === 'essential_grid' ) {
                $matches = array_merge( $matches, $strategy->scan( (int) $row['id'], wp_json_encode( $row ) ) );
            }
        }
        return $matches;
    }

    /**
     * Meta keys any registered strategy reads via a meta-based source.
     * The scan job includes these in its candidate-post query so builder
     * pages with empty post_content still get scanned.
     *
     * @return string[]
     */
    public function meta_source_keys(): array {
        $keys = [];
        foreach ( $this->strategies->all() as $strategy ) {
            $source = $strategy->get_source();
            foreach ( [ 'meta:', 'meta_serialized:' ] as $prefix ) {
                if ( strpos( $source, $prefix ) === 0 ) {
                    $keys[] = substr( $source, strlen( $prefix ) );
                }
            }
            if ( $strategy instanceof Meta_Keys_Provider ) {
                $keys = array_merge( $keys, $strategy->get_meta_source_keys() );
            }
        }
        return array_values( array_unique( $keys ) );
    }

    /**
     * Meta keys to sweep for bare numeric video IDs, contributed by opt-in
     * strategies (empty unless a Meta_Keys_Provider has bare-ID matching on).
     * The scan job runs a numeric REGEXP over just these keys.
     *
     * @return string[]
     */
    public function numeric_meta_source_keys(): array {
        $keys = [];
        foreach ( $this->strategies->all() as $strategy ) {
            if ( $strategy instanceof Meta_Keys_Provider ) {
                $keys = array_merge( $keys, $strategy->get_numeric_meta_source_keys() );
            }
        }
        return array_values( array_unique( $keys ) );
    }

    /**
     * Post types that must be scanned even when neither content nor known meta
     * contains the word "vimeo".
     *
     * @return string[]
     */
    public function candidate_post_types(): array {
        $types = [];
        foreach ( $this->strategies->all() as $strategy ) {
            if ( $strategy instanceof Candidate_Post_Types_Interface ) {
                $types = array_merge( $types, $strategy->get_candidate_post_types() );
            }
        }
        return array_values( array_unique( array_filter( $types ) ) );
    }

    /**
     * Resolve a registered strategy type to its source descriptor.
     */
    public function source_for_type( string $type ): string {
        return $this->strategies->get( $type )->get_source();
    }

    /**
     * Whether the integration API needed by a source is currently available.
     */
    public static function source_is_available( string $source ): bool {
        if ( strpos( $source, 'learndash_setting:' ) === 0 ) {
            return function_exists( 'learndash_get_setting' )
                && function_exists( 'learndash_update_setting' );
        }
        if ( $source === 'acf' ) {
            return function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' );
        }
        return true;
    }

    /**
     * Read the source content for a given strategy source descriptor.
     */
    public static function read_source( \WP_Post $post, string $source ): string {
        if ( $source === 'post_content' ) {
            return (string) $post->post_content;
        }
        if ( strpos( $source, 'meta:' ) === 0 ) {
            $meta_key = substr( $source, 5 );
            $value    = get_post_meta( $post->ID, $meta_key, true );
            return is_string( $value ) ? $value : '';
        }
        if ( strpos( $source, 'meta_serialized:' ) === 0 ) {
            $meta_key = substr( $source, 16 );
            $value    = get_post_meta( $post->ID, $meta_key, true );
            return is_array( $value ) ? serialize( $value ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
        }
        if ( strpos( $source, 'learndash_setting:' ) === 0 ) {
            if ( ! function_exists( 'learndash_get_setting' ) ) {
                return '';
            }
            $setting = substr( $source, strlen( 'learndash_setting:' ) );
            $value   = learndash_get_setting( $post->ID, $setting );
            return is_string( $value ) ? $value : '';
        }
        return '';
    }
}
