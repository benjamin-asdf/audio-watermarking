/* Search and filters without loading the whole page: fetches the same address and swaps its parts. */
( function () {
	'use strict';
	var t = window.earmarkPlayer;
	var root = document.querySelector( '.earmark-catalogue' );
	var form = document.getElementById( 'earmark-search' );
	if ( ! root || ! root.querySelector( '[data-earmark-part="results"]' ) || ! window.URLSearchParams ) {
		return;
	}
	var say = document.createElement( 'p' );
	say.className = 'screen-reader-text';
	say.setAttribute( 'role', 'status' );
	root.append( say );
	root.classList.add( 'is-live' );
	var running = null;
	var typing = 0;

	function samePage( url ) {
		return url.origin === window.location.origin && url.pathname === window.location.pathname;
	}

	function load( address, push, focus ) {
		var url = new URL( address, window.location.href );
		var part = new URL( url );
		part.searchParams.set( 'em_part', '1' );
		if ( running ) {
			running.abort();
		}
		var mine = running = new window.AbortController();
		root.setAttribute( 'aria-busy', 'true' );
		window.fetch( part, { signal: mine.signal, credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'HTTP ' + response.status );
			}
			return response.text();
		} ).then( function ( html ) {
			var fresh = new window.DOMParser().parseFromString( html, 'text/html' ).querySelector( '.earmark-catalogue' );
			if ( ! fresh ) {
				throw new Error( 'No catalogue' );
			}
			if ( push ) {
				window.history.pushState( { earmark: true }, '', url );
			}
			swap( fresh, focus );
			root.removeAttribute( 'aria-busy' );
		} ).catch( function ( error ) {
			if ( 'AbortError' !== error.name ) {
				window.location.href = url; // The ordinary way still works.
			}
		} );
	}

	function swap( fresh, focus ) {
		var open = {};
		root.querySelectorAll( '[data-earmark-part="filters"] details' ).forEach( function ( details, i ) {
			open[ i ] = details.open;
		} );
		var active = document.activeElement && root.contains( document.activeElement ) ? document.activeElement : null;
		var key = active && active.dataset.earmarkFilter;
		var id = active && active.id;
		root.querySelectorAll( '[data-earmark-part]' ).forEach( function ( old ) {
			var part = fresh.querySelector( '[data-earmark-part="' + old.dataset.earmarkPart + '"]' );
			if ( part ) {
				old.replaceWith( document.adoptNode( part ) );
			}
		} );
		root.querySelectorAll( '[data-earmark-part="filters"] details' ).forEach( function ( details, i ) {
			if ( i in open ) {
				details.open = open[ i ];
			}
		} );
		window.earmarkStore.setUp( root.querySelector( '[data-earmark-part="results"]' ) );
		var total = root.querySelector( '[data-earmark-total]' );
		say.textContent = total ? t.found.replace( '%d', total.dataset.earmarkTotal ) : '';
		// Whoever works with the keyboard stays where they were, or goes on at the result.
		if ( active && ! root.contains( active ) ) {
			var again = id ? document.getElementById( id ) : key ? root.querySelector( '[data-earmark-filter="' + window.CSS.escape( key ) + '"]' ) : null;
			var target = again || root.querySelector( '.earmark-results h2' );
			if ( target ) {
				if ( ! again ) {
					target.setAttribute( 'tabindex', '-1' );
				}
				target.focus( { preventScroll: true } );
			}
		}
		if ( focus ) {
			root.querySelector( '.earmark-results' ).scrollIntoView( { block: 'start' } );
		}
	}

	root.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( 'a[data-earmark-filter]' );
		if ( ! link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		var url = new URL( link.href );
		if ( ! samePage( url ) ) {
			return;
		}
		event.preventDefault();
		var search = document.getElementById( 'earmark-q' );
		if ( search ) { // A cleared search must not come back with the next submit.
			search.value = url.searchParams.get( 'em_q' ) || '';
		}
		load( url, true, 0 === ( link.dataset.earmarkFilter || '' ).indexOf( 'page/' ) || !! link.closest( '.earmark-tags' ) );
	} );

	function submit() {
		var url = new URL( form.action );
		new window.FormData( form ).forEach( function ( value, name ) {
			if ( '' !== value && '0' !== value ) {
				url.searchParams.set( name, value );
			}
		} );
		var sort = new URL( window.location.href ).searchParams.get( 'em_sort' );
		if ( sort ) {
			url.searchParams.set( 'em_sort', sort );
		}
		load( url, true );
	}
	if ( form && samePage( new URL( form.action ) ) ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			window.clearTimeout( typing );
			submit();
		} );
		form.addEventListener( 'input', function () {
			window.clearTimeout( typing );
			typing = window.setTimeout( submit, 300 );
		} );
		root.addEventListener( 'change', function ( event ) {
			if ( event.target.form === form && ! form.contains( event.target ) ) {
				submit();
			}
		} );
	}
	window.history.replaceState( Object.assign( {}, window.history.state, { earmark: true } ), '' );
	window.addEventListener( 'popstate', function ( event ) {
		if ( ! event.state || ! event.state.earmark ) {
			return; // Not one of ours, e.g. a jump to an anchor.
		}
		event.stopImmediatePropagation(); // WordPress' own router would load the whole page again.
		var search = document.getElementById( 'earmark-q' );
		if ( search ) {
			search.value = new URL( window.location.href ).searchParams.get( 'em_q' ) || '';
		}
		load( window.location.href, false );
	} );
} )();
