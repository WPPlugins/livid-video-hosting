<?php

namespace Livid;

defined( 'ABSPATH' ) || exit;

final class Block {

    public function __construct() {
        $type = register_block_type(
            LIVID_PLUGIN_DIR . 'blocks/video',
            [ 'render_callback' => [ $this, 'render' ] ]
        );

        if ( $type instanceof \WP_Block_Type ) {
            $handles = (array) $type->editor_script_handles;
            if ( ! empty( $handles ) ) {
                wp_add_inline_script(
                    $handles[0],
                    'window.lividBlock = window.lividBlock || {}; window.lividBlock.pluginUrl = ' . wp_json_encode( LIVID_PLUGIN_URL ) . ';',
                    'before'
                );
            }
        }
    }

    /**
     * Server-render the Livid video block.
     *
     * @param array $attributes Block attributes.
     */
    public function render( $attributes ): string {
        $url = isset( $attributes['url'] ) ? trim( (string) $attributes['url'] ) : '';

        if ( $url === '' ) {
            if ( current_user_can( 'edit_posts' ) ) {
                return sprintf(
                    '<div %1$s><p>%2$s</p></div>',
                    get_block_wrapper_attributes(),
                    esc_html__( 'This Livid video block has no URL set — edit the block and paste a Livid video URL. (This notice is only shown to logged-in editors.)', 'livid' )
                );
            }
            return '';
        }

        $video_id = Iframe_Renderer::parse_video_id( $url );
        if ( ! $video_id ) {
            return sprintf(
                '<div %1$s><p>%2$s</p></div>',
                get_block_wrapper_attributes(),
                esc_html__( 'That doesn\'t look like a Livid video URL.', 'livid' )
            );
        }

        $ratio       = Iframe_Renderer::aspect_ratio( $video_id );
        $inner_style = $ratio !== null ? '--livid-aspect-ratio: ' . $ratio . ';' : '';

        return Iframe_Renderer::render( $video_id, $attributes, get_block_wrapper_attributes(), $inner_style );
    }
}
