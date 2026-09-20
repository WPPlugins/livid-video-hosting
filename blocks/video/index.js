( function ( wp ) {
    var el                = wp.element.createElement;
    var useState          = wp.element.useState;
    var __                = wp.i18n.__;
    var registerBlockType = wp.blocks.registerBlockType;
    var useBlockProps     = wp.blockEditor.useBlockProps;
    var InspectorControls = wp.blockEditor.InspectorControls;
    var BlockControls     = wp.blockEditor.BlockControls;
    var Placeholder       = wp.components.Placeholder;
    var Button            = wp.components.Button;
    var PanelBody         = wp.components.PanelBody;
    var TextControl       = wp.components.TextControl;
    var ToolbarGroup      = wp.components.ToolbarGroup;
    var ToolbarButton     = wp.components.ToolbarButton;
    var ToggleControl     = wp.components.ToggleControl;
    var Notice            = wp.components.Notice;
    var ServerSideRender  = wp.serverSideRender;

    // WordPress.com's editor oEmbed proxy doesn't treat Livid as a trusted
    // provider, so core's wp_filter_oembed_result() rewrites the response into
    // a class="wp-embedded-content" iframe. Gutenberg's isFromWordPress() then
    // renders that as a static WordPress-post card (an image) instead of the
    // video. Undo it in the browser: restore the provider's clean responsive
    // iframe so the editor preview matches the front end. A no-op on hosts
    // (self-hosted WP) where the provider is trusted and the response is clean.
    function isLividOembed( r ) {
        if ( ! r || typeof r !== 'object' || ! r.html ) { return false; }
        if ( r.provider_name === 'Livid' ) { return true; }
        var m = r.html.match( /src=["']([^"']+)["']/ );
        if ( ! m ) { return false; }
        try {
            var host = new URL( m[1], 'https://livid.com' ).hostname;
            return host === 'livid.com' || host.slice( -10 ) === '.livid.com';
        } catch ( e ) { return false; }
    }

    function restoreLividEmbed( r ) {
        var m = r.html.match( /src=(["'])(.*?)\1/ );
        if ( ! m ) { return r.html; }
        var src   = m[2].replace( /#.*$/, '' );
        var w     = parseInt( r.width, 10 ) || 16;
        var h     = parseInt( r.height, 10 ) || 9;
        // Livid derives the responsive padding from the thumbnail aspect;
        // fall back to the iframe dimensions when the thumbnail is absent.
        var padW  = parseInt( r.thumbnail_width, 10 ) || w;
        var padH  = parseInt( r.thumbnail_height, 10 ) || h;
        var pad   = ( padH / padW * 100 ).toFixed( 3 );
        var title = String( r.title || '' ).replace( /&/g, '&amp;' ).replace( /"/g, '&quot;' );
        return '<div style="padding:' + pad + '% 0 0 0;position:relative;width:100%;">' +
            '<iframe title="' + title + '" ' +
            'style="position:absolute;top:0;left:0;width:100%;height:100%;" ' +
            'width="' + w + '" height="' + h + '" ' +
            'allow="autoplay; clipboard-write; encrypted-media; fullscreen; picture-in-picture; web-share" ' +
            'allowfullscreen frameborder="0" referrerpolicy="strict-origin-when-cross-origin" ' +
            'src="' + src + '"></iframe></div>';
    }

    if ( wp.apiFetch && wp.apiFetch.use ) {
        wp.apiFetch.use( function ( options, next ) {
            var target = options.path || options.url || '';
            if ( target.indexOf( '/oembed/1.0/proxy' ) === -1 ) {
                return next( options );
            }
            return Promise.resolve( next( options ) ).then( function ( response ) {
                if (
                    response &&
                    response.html &&
                    response.html.indexOf( 'wp-embedded-content' ) !== -1 &&
                    isLividOembed( response )
                ) {
                    response.html = restoreLividEmbed( response );
                }
                return response;
            } );
        } );
    }

    var pluginUrl = ( window.lividBlock && window.lividBlock.pluginUrl ) || '';
    var icon = el( 'img', {
        src: pluginUrl + 'blocks/video/icon.svg',
        alt: '',
        width: 24,
        height: 24,
        style: { display: 'block' }
    } );

    registerBlockType( 'livid/video', {
        icon: icon,
        edit: function ( props ) {
            var attributes    = props.attributes;
            var setAttributes = props.setAttributes;
            var blockProps    = useBlockProps();

            // `editing` controls whether the entry form or the preview shows.
            // The URL itself is committed to the attribute on every keystroke,
            // so there is never any uncommitted state to lose if the user
            // navigates away before pressing "Embed".
            var editingState = useState( ! attributes.url );
            var editing      = editingState[0];
            var setEditing   = editingState[1];

            function done( e ) {
                if ( e && e.preventDefault ) { e.preventDefault(); }
                var trimmed = ( attributes.url || '' ).trim();
                if ( trimmed !== attributes.url ) { setAttributes( { url: trimmed } ); }
                if ( trimmed !== '' ) { setEditing( false ); }
            }

            if ( editing ) {
                return el(
                    'div',
                    blockProps,
                    el(
                        Placeholder,
                        {
                            icon: icon,
                            label: __( 'Livid Video', 'livid' ),
                            instructions: __( 'Paste a Livid video URL to embed it.', 'livid' )
                        },
                        el(
                            'form',
                            {
                                onSubmit: done,
                                style: { display: 'flex', gap: '8px', width: '100%' }
                            },
                            el( 'input', {
                                type: 'url',
                                value: attributes.url || '',
                                onChange: function ( ev ) { setAttributes( { url: ev.target.value } ); },
                                onBlur: done,
                                placeholder: 'https://livid.com/watch/...',
                                className: 'components-placeholder__input',
                                style: { flex: 1 }
                            } ),
                            el(
                                Button,
                                { variant: 'primary', type: 'submit' },
                                __( 'Embed', 'livid' )
                            )
                        )
                    )
                );
            }

            var isSelected = props.isSelected;

            return el(
                'div',
                blockProps,
                el(
                    BlockControls,
                    null,
                    el(
                        ToolbarGroup,
                        null,
                        el( ToolbarButton, {
                            icon: 'edit',
                            label: __( 'Replace URL', 'livid' ),
                            onClick: function () { setEditing( true ); }
                        } )
                    )
                ),
                el(
                    InspectorControls,
                    null,
                    el(
                        PanelBody,
                        { title: __( 'Video', 'livid' ), initialOpen: true },
                        el( TextControl, {
                            label: __( 'URL', 'livid' ),
                            value: attributes.url,
                            onChange: function ( v ) { setAttributes( { url: v } ); }
                        } )
                    ),
                    el(
                        PanelBody,
                        { title: __( 'Playback', 'livid' ), initialOpen: true },
                        el( ToggleControl, {
                            label: __( 'Autoplay', 'livid' ),
                            checked: !! attributes.autoplay,
                            onChange: function ( v ) {
                                var next = { autoplay: v };
                                if ( v && ! attributes.muted ) { next.muted = true; }
                                setAttributes( next );
                            }
                        } ),
                        attributes.autoplay && ! attributes.muted ? el(
                            Notice,
                            { status: 'warning', isDismissible: false },
                            __( 'Most browsers block autoplay unless the video is muted.', 'livid' )
                        ) : null,
                        el( ToggleControl, {
                            label: __( 'Mute', 'livid' ),
                            checked: !! attributes.muted,
                            onChange: function ( v ) { setAttributes( { muted: v } ); }
                        } ),
                        el( ToggleControl, {
                            label: __( 'Loop', 'livid' ),
                            checked: !! attributes.loop,
                            onChange: function ( v ) { setAttributes( { loop: v } ); }
                        } ),
                        el( TextControl, {
                            label: __( 'Start at (seconds)', 'livid' ),
                            type: 'number',
                            min: 0,
                            value: attributes.startAt != null ? String( attributes.startAt ) : '',
                            onChange: function ( v ) {
                                var n = v === '' ? undefined : Number( v );
                                setAttributes( { startAt: ( isNaN( n ) ? undefined : n ) } );
                            }
                        } )
                    ),
                    el(
                        PanelBody,
                        { title: __( 'More options', 'livid' ), initialOpen: false },
                        el( ToggleControl, {
                            label: __( 'Transparent background', 'livid' ),
                            checked: !! attributes.transparent,
                            onChange: function ( v ) { setAttributes( { transparent: v } ); }
                        } ),
                        el( ToggleControl, {
                            label: __( 'Play inline on mobile', 'livid' ),
                            checked: !! attributes.playsinline,
                            onChange: function ( v ) { setAttributes( { playsinline: v } ); }
                        } ),
                        el( ToggleControl, {
                            label: __( 'Privacy: don\u2019t track', 'livid' ),
                            checked: !! attributes.dnt,
                            onChange: function ( v ) { setAttributes( { dnt: v } ); }
                        } )
                    )
                ),
                el(
                    'div',
                    { style: { position: 'relative' } },
                    el( ServerSideRender, {
                        block: 'livid/video',
                        attributes: attributes
                    } ),
                    // Transparent overlay above the iframe. Always rendered
                    // so it sits in the DOM continuously; pointer-events
                    // toggles based on selection. While unselected, the
                    // overlay catches the click and the block becomes
                    // selected; once selected, pointer-events: none lets
                    // the user interact with the iframe directly.
                    //
                    // Keeping the element mounted (rather than `!isSelected
                    // && <div/>`) avoids a race where React unmounts the
                    // overlay between mousedown and mouseup, letting the
                    // first click slip through to the iframe.
                    el( 'div', {
                        style: {
                            position: 'absolute',
                            inset: 0,
                            zIndex: 1,
                            pointerEvents: isSelected ? 'none' : 'auto',
                            cursor: 'pointer'
                        }
                    } )
                )
            );
        },
        save: function () {
            return null;
        }
    } );
} )( window.wp );
