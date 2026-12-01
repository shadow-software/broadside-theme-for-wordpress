/**
 * Digest media polish — hide broken featured images and failed episode video.
 *
 * Progressive enhancement only: without this script, native broken-image icons
 * and empty <video> shells still appear. With it, failed media collapses so the
 * hero / snip / podcast card keep a clean editorial layout.
 */
( function () {
	'use strict';

	function hideBrokenImage( img ) {
		if ( ! img || img.dataset.digestBrokenHandled === '1' ) {
			return;
		}
		img.dataset.digestBrokenHandled = '1';
		img.classList.add( 'digest-media--broken' );
		img.setAttribute( 'aria-hidden', 'true' );
		img.alt = '';

		var figure = img.closest(
			'.wp-block-post-featured-image, .digest-snip__media, figure.digest-podcast'
		);
		if ( figure ) {
			figure.classList.add( 'digest-media-host--empty' );
		}

		var header = img.closest( '.digest-article__header, .digest-lead__hero' );
		if ( header ) {
			header.classList.add( 'digest-hero--no-image' );
		}
	}

	function bindImage( img ) {
		if ( ! img || img.dataset.digestBrokenBound === '1' ) {
			return;
		}
		img.dataset.digestBrokenBound = '1';

		if ( img.complete ) {
			// naturalWidth === 0 means the resource failed (or was empty).
			if ( img.naturalWidth === 0 ) {
				hideBrokenImage( img );
			}
			return;
		}

		img.addEventListener(
			'error',
			function () {
				hideBrokenImage( img );
			},
			{ once: true }
		);
	}

	function bindVideoBlock( block ) {
		var video = block.querySelector( 'video.digest-podcast__video' );
		if ( ! video || video.dataset.digestVideoBound === '1' ) {
			return;
		}
		video.dataset.digestVideoBound = '1';
		video.addEventListener(
			'error',
			function () {
				block.hidden = true;
				block.classList.add( 'digest-media-host--empty' );
			},
			{ once: true }
		);
	}

	function scan( root ) {
		var scope = root && root.querySelectorAll ? root : document;
		scope
			.querySelectorAll(
				'.wp-block-post-featured-image img, .digest-snip__img, .digest-snip__media img'
			)
			.forEach( bindImage );
		scope.querySelectorAll( '[data-digest-podcast-video]' ).forEach( bindVideoBlock );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			scan( document );
		} );
	} else {
		scan( document );
	}
} )();
