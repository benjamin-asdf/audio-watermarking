/* Track box in the product editor: upload in pieces, live status. */
( function () {
	'use strict';
	var t = window.earmarkEditor;
	var file = document.getElementById( 'earmark-file' );
	var box = document.querySelector( '.earmark-box' );
	if ( ! t || ! file || ! box ) {
		return;
	}
	var token = document.getElementById( 'earmark-upload' );
	var progress = box.querySelector( '.earmark-progress' );
	var bar = progress.querySelector( 'progress' );
	var text = document.getElementById( 'earmark-upload-text' );
	var chunk = t.chunk;
	var running = 0; // Number of the current upload; a new choice cancels the old one.
	var busy = false;

	function call( method, path, body, type ) {
		var headers = { 'X-WP-Nonce': t.nonce };
		if ( type ) {
			headers[ 'Content-Type' ] = type;
		}
		return window.fetch( t.api + path, { method: method, headers: headers, body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json().catch( function () {
					return {};
				} ).then( function ( data ) {
					if ( response.ok ) {
						return data;
					}
					var error = new Error( data.message || 'HTTP ' + response.status );
					error.status = response.status;
					throw error;
				} );
			} );
	}
	// t.api may already contain "?" on sites without pretty permalinks.
	function query( name, value ) {
		return ( t.api.indexOf( '?' ) >= 0 ? '&' : '?' ) + name + '=' + value;
	}

	function say( message, problem ) {
		text.textContent = message;
		text.classList.toggle( 'earmark-problem', !! problem );
	}
	function setBusy( on ) {
		busy = on;
		progress.hidden = ! on;
		document.querySelectorAll( '#publish, #save-post' ).forEach( function ( button ) {
			button.disabled = on;
		} );
	}

	function send( chosen, id, offset, tries, run ) {
		if ( run !== running ) {
			return Promise.resolve();
		}
		var percent = Math.floor( 100 * offset / chosen.size );
		bar.value = percent;
		say( t.uploading.replace( '%d%%', percent + '%' ) );
		if ( offset >= chosen.size ) {
			return Promise.resolve();
		}
		return call( 'POST', '/upload/' + id + query( 'offset', offset ), chosen.slice( offset, offset + chunk ), 'application/octet-stream' )
			.then( function ( data ) {
				return send( chosen, id, data.received, 0, run );
			}, function ( error ) {
				if ( 413 === error.status && chunk > 65536 ) {
					chunk = Math.floor( chunk / 2 ); // The server takes less than PHP says, e.g. nginx with 1 MB.
					return send( chosen, id, offset, 0, run );
				}
				if ( ( ! error.status || ( error.status >= 500 && 507 !== error.status ) ) && tries < 5 ) {
					return new Promise( function ( resolve ) {
						window.setTimeout( resolve, 1000 * Math.pow( 2, tries ) );
					} ).then( function () {
						return send( chosen, id, offset, tries + 1, run );
					} );
				}
				throw error;
			} );
	}

	file.addEventListener( 'change', function () {
		var chosen = file.files[ 0 ];
		var run = ++running;
		token.value = '';
		setBusy( false );
		say( '' );
		if ( ! chosen ) {
			return;
		}
		if ( chosen.size > t.max ) {
			say( t.tooBig, true );
			return;
		}
		asTrack();
		setBusy( true );
		call( 'POST', '/upload', JSON.stringify( { name: chosen.name, size: chosen.size } ), 'application/json' )
			.then( function ( data ) {
				return send( chosen, data.id, 0, 0, run ).then( function () {
					if ( run === running ) {
						setBusy( false );
						token.value = data.id;
						say( t.uploaded.replace( '%s', chosen.name ) );
						suggestTitle( chosen.name );
					}
				} );
			} )
			.catch( function ( error ) {
				if ( run === running ) {
					setBusy( false );
					file.value = '';
					say( t.failed + ' ' + ( error.status ? error.message : t.network ), true );
				}
			} );
	} );

	function suggestTitle( name ) {
		var title = document.getElementById( 'title' );
		if ( title && ! title.value ) {
			title.value = name.replace( /\.[^.]+$/, '' ).replace( /[_]+/g, ' ' );
			title.dispatchEvent( new Event( 'input' ) );
			title.dispatchEvent( new Event( 'blur' ) );
		}
	}

	// Shows the rest of the box and sets WooCommerce's product type, which a track always needs.
	function asTrack() {
		box.classList.remove( 'earmark-folded' );
		var type = document.getElementById( 'product-type' );
		if ( type && 'variable' !== type.value ) {
			type.value = 'variable';
			window.jQuery( type ).trigger( 'change' );
		}
	}
	if ( t.isTrack ) {
		window.jQuery( asTrack );
	}

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( busy ) {
			event.preventDefault();
			event.returnValue = t.leave;
		}
	} );

	var state = box.querySelector( '[data-earmark-track]' );
	if ( state ) {
		var label = state.querySelector( '.earmark-status-text' );
		var retry = state.querySelector( '.earmark-retry' );
		var show = function ( data ) {
			label.textContent = data.text;
			label.className = 'earmark-status-text earmark-is-' + data.status;
			retry.hidden = 'failed' !== data.status && 'limit' !== data.status;
			if ( 'marking' === data.status ) {
				window.setTimeout( poll, 5000 );
			}
		};
		var poll = function () {
			call( 'GET', '/status' ).then( show, function () {
				window.setTimeout( poll, 15000 );
			} );
		};
		retry.addEventListener( 'click', function () {
			call( 'POST', '/retry' ).then( show, function ( error ) {
				label.textContent = error.message;
			} );
		} );
		if ( 'marking' === state.dataset.earmarkTrack ) {
			window.setTimeout( poll, 3000 );
		}
	}
} )();
