/* Order page: shows the download as soon as a personal copy is ready. */
( function () {
	'use strict';
	document.querySelectorAll( '[data-earmark-status]' ).forEach( function ( box ) {
		var shown = box.innerHTML;
		var delay = 5000; // Grows to a minute for pages that stay open.
		function check() {
			window.fetch( box.dataset.earmarkStatus, { cache: 'no-store' } )
				.then( function ( response ) {
					return response.ok ? response.json() : { waiting: true };
				} )
				.catch( function () {
					return { waiting: true };
				} )
				.then( function ( state ) {
					if ( state.html && state.html !== shown ) {
						box.innerHTML = shown = state.html;
					}
					if ( state.waiting ) {
						delay = Math.min( 60000, delay * 1.15 );
						window.setTimeout( check, delay );
					}
				} );
		}
		window.setTimeout( check, 4000 );
	} );
} )();
