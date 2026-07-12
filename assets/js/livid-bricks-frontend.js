/**
 * Lets Bricks' native video surfaces accept Livid URLs.
 *
 * Bricks only recognises YouTube/Vimeo and treats every other URL as a
 * direct video file, so a pasted Livid watch URL ends up as a <video> src
 * that can never play. Two surfaces are handled:
 *
 * - Background videos: Bricks skips wrappers carrying the `loaded` class,
 *   so this script claims Livid wrappers first (it runs synchronously in
 *   the footer, before Bricks' DOMContentLoaded init) and mounts the Livid
 *   embed iframe with the same cover-sizing maths Bricks uses.
 * - Lightbox videos (link control → lightbox video): Bricks builds the
 *   PhotoSwipe node through the global bricksGetLightboxVideoNode(), which
 *   is wrapped here to return a Livid embed iframe for Livid URLs.
 */
( function () {
	'use strict';

	const hosts = ( window.lividBricksFrontend || {} ).hosts || [];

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

	function mount( wrapper ) {
		if ( wrapper.querySelector( 'iframe.livid-background-video' ) ) {
			return;
		}

		const video = parseLividVideo( wrapper.getAttribute( 'data-background-video-url' ) || '' );
		if ( ! video ) {
			return;
		}

		// Mirror Bricks' own breakpoint check; it also returns early without
		// marking the wrapper loaded, so neither handler mounts anything.
		const breakpoint = parseInt( wrapper.getAttribute( 'data-background-video-show-at-breakpoint' ), 10 );
		if ( breakpoint && window.innerWidth < breakpoint ) {
			return;
		}

		wrapper.classList.add( 'loaded' );
		wrapper.classList.remove( 'bricks-lazy-video' );

		// Remove the <video> fallback Bricks rendered server-side; if Bricks
		// got here first (deferred scripts) it holds a broken Livid src.
		wrapper.querySelectorAll( 'video' ).forEach( function ( el ) {
			el.remove();
		} );

		const src = new URL( video.origin + '/embed/' + encodeURIComponent( video.id ) );
		// background=1 implies autoplay/muted/loop and disables all player
		// chrome; the explicit params guard against that default changing.
		src.searchParams.set( 'background', '1' );
		src.searchParams.set( 'autoplay', '1' );
		src.searchParams.set( 'muted', '1' );
		src.searchParams.set( 'playsinline', '1' );
		src.searchParams.set( 'keyboard', '0' );
		src.searchParams.set( 'loop', wrapper.getAttribute( 'data-background-video-loop' ) === '1' ? '1' : '0' );

		const start = parseInt( wrapper.getAttribute( 'data-background-video-start' ), 10 );
		if ( start > 0 ) {
			src.hash = 't=' + start;
		}

		const iframe = document.createElement( 'iframe' );
		iframe.src = src.toString();
		iframe.className = 'livid-background-video';
		iframe.setAttribute( 'allow', 'autoplay; encrypted-media' );
		iframe.setAttribute( 'aria-hidden', 'true' );
		iframe.setAttribute( 'tabindex', '-1' );

		const scale = wrapper.getAttribute( 'data-background-video-scale' );
		if ( scale ) {
			iframe.style.transform = 'translate(-50%, -50%) scale(' + scale + ')';
		}

		wrapper.appendChild( iframe );

		// Bricks' wrapper CSS centres the iframe; replicate its
		// ResizeObserver cover-sizing for the actual dimensions.
		const ratio = ( wrapper.getAttribute( 'data-background-video-ratio' ) || '16:9' ).split( ':' );
		const ratioX = parseInt( ratio[ 0 ], 10 ) || 16;
		const ratioY = parseInt( ratio[ 1 ], 10 ) || 9;

		new ResizeObserver( function () {
			let width = wrapper.clientWidth;
			let height = ( width * ratioY ) / ratioX;
			if ( height < wrapper.clientHeight ) {
				height = wrapper.clientHeight;
				width = ( height * ratioX ) / ratioY;
			}
			iframe.style.width = width + 'px';
			iframe.style.height = height + 'px';
		} ).observe( wrapper );
	}

	function processAll() {
		document.querySelectorAll( '.bricks-background-video-wrapper' ).forEach( mount );
	}

	function wrapLightboxNodeBuilder() {
		const original = window.bricksGetLightboxVideoNode;
		if ( typeof original !== 'function' || original.lividWrapped ) {
			return;
		}
		const wrapper = function ( videoUrl, controls, muted ) {
			const video = parseLividVideo( videoUrl || '' );
			if ( ! video ) {
				return original.apply( this, arguments );
			}
			const src = new URL( video.origin + '/embed/' + encodeURIComponent( video.id ) );
			src.searchParams.set( 'autoplay', '1' );
			src.searchParams.set( 'playsinline', '1' );
			if ( muted ) {
				src.searchParams.set( 'muted', '1' );
			}
			if ( ! controls ) {
				src.searchParams.set( 'controls', '0' );
			}
			const iframe = document.createElement( 'iframe' );
			iframe.src = src.toString();
			iframe.setAttribute( 'allow', 'autoplay' );
			iframe.setAttribute( 'allowfullscreen', 1 );
			return iframe;
		};
		wrapper.lividWrapped = true;
		window.bricksGetLightboxVideoNode = wrapper;
	}

	processAll();
	wrapLightboxNodeBuilder();
	document.addEventListener( 'DOMContentLoaded', function () {
		processAll();
		wrapLightboxNodeBuilder();
	} );

	// Builder canvas re-renders and AJAX-loaded content (popups, query
	// loops) insert wrappers after the initial pass.
	new MutationObserver( function ( mutations ) {
		for ( const mutation of mutations ) {
			if ( mutation.addedNodes.length ) {
				processAll();
				return;
			}
		}
	} ).observe( document.documentElement, { childList: true, subtree: true } );
} )();
