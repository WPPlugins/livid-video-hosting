<?php
defined( 'ABSPATH' ) || exit;

$livid_avada_config = [
    'hosts' => \Livid\Avada\Element_Video::allowed_hosts(),
    'title' => __( 'Livid video', 'livid' ),
    'facade' => \Livid\Avada\Element_Video::facade_enabled(),
] + \Livid\Avada\Thumbnail::editor_config();
?>
<script type="text/html" id="tmpl-fusion_livid_video-shortcode">
    <# var video = FusionPageBuilder.lividVideoData( values, <?php echo wp_json_encode( $livid_avada_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?> ); #>
    <# if ( video ) { #>
        <div class="{{ video.className }}" id="{{ video.id }}" style="{{ video.style }}">
            <# if ( video.facade ) { #>
                <button type="button" data-livid-facade="1" data-livid-src="{{ video.src }}" data-livid-title="{{ video.title }}" data-livid-muted="{{ video.muted }}" data-livid-loop="{{ video.loop }}" data-livid-iframe-style="{{ video.iframeStyle }}" data-livid-thumbnail-endpoint="{{ video.thumbnailEndpoint }}" data-livid-thumbnail-nonce="{{ video.thumbnailNonce }}" aria-label="<?php echo esc_attr__( 'Play', 'livid' ); ?> {{ video.title }}" style="{{ video.facadeStyle }}"><span aria-hidden="true" style="position:relative;z-index:1;display:inline-block;font-size:48px;line-height:1;text-shadow:0 2px 8px #000">&#9654;</span></button>
            <# } else { #>
                <iframe src="{{ video.src }}" data-livid-avada-player="1" data-livid-autoplay="{{ video.autoplay }}" data-livid-muted="{{ video.muted }}" data-livid-loop="{{ video.loop }}" style="{{ video.iframeStyle }}" <?php echo str_replace( '__LIVID_AVADA_TITLE__', '{{ video.title }}', \Livid\Iframe_Renderer::iframe_attributes( '__LIVID_AVADA_TITLE__' ) ); ?>></iframe>
            <# } #>
        </div>
    <# } else { #>
        <div class="fusion-livid-video"><?php echo esc_html__( 'Enter a Livid video URL to preview the video.', 'livid' ); ?></div>
    <# } #>
</script>
