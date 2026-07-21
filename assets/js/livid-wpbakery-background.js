/**
 * Renders Livid row/section/column background videos in WPBakery.
 *
 * WPBakery only builds a background player when the URL is a YouTube link
 * (vc_extract_youtube_id gates it server-side, and vc_initVideoBackgrounds
 * removes every .vc_video-bg it doesn't recognise client-side). So the PHP
 * side emits its own container — .livid-vc-video-bg carrying a
 * data-livid-video-bg URL, names WPBakery's own script leaves untouched — and
 * this script fills each one with a chromeless cover-fit embed iframe, using
 * the same 16:9 cover maths WPBakery uses for its YouTube backgrounds.
 */
( function () {
	'use strict';

	const hosts = ( window.lividWpbakeryBackground || {} ).hosts || [];

	function parseLividVideo( link ) {
		let url;
		try {
			url = new URL( link, window.location.href );
		} catch ( e ) {
			return null;
		}
		if ( ! hosts.includes( url.hostname.replace( /^www\./, '' ) ) ) {
			return null;
		}
		const match = url.pathname.match( /\/(?:watch|video|embed)\/([A-Za-z0-9_-]+)/ );
		return match ? { id: match[ 1 ], origin: url.origin } : null;
	}

	function mount( container ) {
		if ( container.querySelector( 'iframe.livid-background-video' ) ) {
			return;
		}

		const video = parseLividVideo( container.getAttribute( 'data-livid-video-bg' ) || '' );
		if ( ! video ) {
			return;
		}

		const src = new URL( video.origin + '/embed/' + encodeURIComponent( video.id ) );
		// background=1 implies autoplay/muted/loop and disables all player
		// chrome; the explicit params guard against that default changing.
		src.searchParams.set( 'background', '1' );
		src.searchParams.set( 'autoplay', '1' );
		src.searchParams.set( 'muted', '1' );
		src.searchParams.set( 'playsinline', '1' );
		src.searchParams.set( 'keyboard', '0' );
		src.searchParams.set( 'loop', '1' );

		const iframe = document.createElement( 'iframe' );
		iframe.src = src.toString();
		iframe.className = 'livid-background-video';
		iframe.setAttribute( 'allow', 'autoplay; encrypted-media' );
		iframe.setAttribute( 'aria-hidden', 'true' );
		iframe.setAttribute( 'tabindex', '-1' );
		Object.assign( iframe.style, {
			position: 'absolute',
			top: '50%',
			left: '50%',
			transform: 'translate(-50%, -50%)',
			border: '0',
			maxWidth: 'none',
			pointerEvents: 'none',
		} );

		container.appendChild( iframe );

		const resize = function () {
			const width = container.clientWidth;
			const height = container.clientHeight;
			if ( ! width || ! height ) {
				return;
			}
			const aspectRatio = 16 / 9;
			const isWidthFixed = width / height > aspectRatio;
			iframe.style.width = ( isWidthFixed ? width : height * aspectRatio ) + 'px';
			iframe.style.height = ( isWidthFixed ? width / aspectRatio : height ) + 'px';
		};

		resize();
		if ( window.ResizeObserver ) {
			new ResizeObserver( resize ).observe( container );
		} else {
			window.addEventListener( 'resize', resize );
		}
	}

	function processAll() {
		document.querySelectorAll( '[data-livid-video-bg]' ).forEach( mount );
	}

	processAll();
	document.addEventListener( 'DOMContentLoaded', processAll );

	// The frontend editor re-renders rows, and AJAX-loaded content inserts
	// background containers after the initial pass.
	new MutationObserver( function ( mutations ) {
		for ( const mutation of mutations ) {
			if ( mutation.addedNodes.length ) {
				processAll();
				return;
			}
		}
	} ).observe( document.documentElement, { childList: true, subtree: true } );
} )();
