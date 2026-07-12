/**
 * Lets Elementor's native background video accept Livid URLs.
 *
 * Elementor's own BackgroundVideo handler only recognises YouTube/Vimeo and
 * treats every other URL as a direct video file, so a pasted Livid watch URL
 * ends up as a <video> src that can never play. This handler detects Livid
 * links in `background_video_link`, removes that broken fallback, and mounts
 * the Livid embed iframe with the same cover-sizing maths Elementor uses.
 */
( function ( $ ) {
	'use strict';

	$( window ).on( 'elementor/frontend/init', function () {
		if ( ! window.elementorModules || ! elementorModules.frontend || ! elementorModules.frontend.handlers ) {
			return;
		}

		const hosts = ( window.lividElementorBackground || {} ).hosts || [];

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

		class LividBackgroundVideo extends elementorModules.frontend.handlers.Base {
			getDefaultSettings() {
				return {
					selectors: {
						container: '.elementor-background-video-container',
					},
				};
			}

			getDefaultElements() {
				return {
					$container: this.$element.find( this.getSettings( 'selectors.container' ) ),
				};
			}

			run() {
				this.deactivate();

				const settings = this.getElementSettings();
				if ( 'video' !== settings.background_background || ! settings.background_video_link ) {
					return;
				}
				if ( ! settings.background_play_on_mobile && 'mobile' === elementorFrontend.getCurrentDeviceMode() ) {
					return;
				}
				const video = parseLividVideo( settings.background_video_link );
				if ( ! video ) {
					return;
				}
				this.activate( video, settings );
			}

			activate( video, settings ) {
				const $container = this.elements.$container;
				if ( ! $container.length ) {
					return;
				}

				$container.children( '.elementor-background-video-hosted' ).remove();

				const src = new URL( video.origin + '/embed/' + encodeURIComponent( video.id ) );
				// background=1 implies autoplay/muted/loop and disables all player
				// chrome; the explicit params guard against that default changing.
				src.searchParams.set( 'background', '1' );
				src.searchParams.set( 'autoplay', '1' );
				src.searchParams.set( 'muted', '1' );
				src.searchParams.set( 'playsinline', '1' );
				src.searchParams.set( 'keyboard', '0' );
				src.searchParams.set( 'loop', settings.background_play_once ? '0' : '1' );
				if ( settings.background_privacy_mode ) {
					src.searchParams.set( 'dnt', '1' );
				}
				if ( settings.background_video_start > 0 ) {
					src.hash = 't=' + settings.background_video_start;
				}

				this.$iframe = $( '<iframe>', {
					src: src.toString(),
					class: 'livid-background-video',
					allow: 'autoplay; encrypted-media',
					'aria-hidden': 'true',
					tabindex: '-1',
				} ).css( {
					position: 'absolute',
					top: '50%',
					left: '50%',
					transform: 'translate(-50%, -50%)',
					border: 0,
					maxWidth: 'none',
					pointerEvents: 'none',
				} );

				$container.append( this.$iframe );
				this.changeVideoSize();
				elementorFrontend.elements.$window.on( 'resize elementor/bg-video/recalc', this.changeVideoSize );
			}

			changeVideoSize() {
				if ( ! this.$iframe ) {
					return;
				}
				const $container = this.elements.$container,
					containerWidth = $container.outerWidth(),
					containerHeight = $container.outerHeight(),
					aspectRatio = 16 / 9,
					isWidthFixed = containerWidth / containerHeight > aspectRatio;

				this.$iframe
					.width( isWidthFixed ? containerWidth : containerHeight * aspectRatio )
					.height( isWidthFixed ? containerWidth / aspectRatio : containerHeight );
			}

			deactivate() {
				if ( this.$iframe ) {
					this.$iframe.remove();
					this.$iframe = null;
					elementorFrontend.elements.$window.off( 'resize elementor/bg-video/recalc', this.changeVideoSize );
				}
			}

			onInit( ...args ) {
				super.onInit( ...args );
				this.changeVideoSize = this.changeVideoSize.bind( this );
				this.run();
			}

			onElementChange( propertyName ) {
				if ( 0 === propertyName.indexOf( 'background_' ) ) {
					this.run();
				}
			}

			onDestroy( ...args ) {
				this.deactivate();
				super.onDestroy( ...args );
			}
		}

		[ 'section', 'column', 'container' ].forEach( function ( elementType ) {
			elementorFrontend.hooks.addAction( 'frontend/element_ready/' + elementType, function ( $element ) {
				elementorFrontend.elementsHandler.addHandler( LividBackgroundVideo, { $element } );
			} );
		} );
	} );
} )( jQuery );
