/* Tracks of an album: order by dragging or with the arrow buttons, add from a searchable list. */
( function ( $ ) {
	'use strict';
	var t = window.earmarkAlbum;
	var field = document.getElementById( 'earmark-tracks' );
	var chosenList = document.getElementById( 'earmark-chosen' );
	var others = document.getElementById( 'earmark-others' );
	var find = document.getElementById( 'earmark-find' );
	var say = document.getElementById( 'earmark-album-say' );
	if ( ! t || ! field ) {
		return;
	}
	var byId = {};
	t.tracks.forEach( function ( track ) {
		byId[ track.id ] = track;
	} );
	var chosen = t.chosen.map( Number );

	function button( text, label, onClick, disabled ) {
		var node = document.createElement( 'button' );
		node.type = 'button';
		node.className = 'button button-small';
		node.textContent = text;
		node.setAttribute( 'aria-label', label );
		node.disabled = !! disabled;
		node.addEventListener( 'click', onClick );
		return node;
	}
	function name( track ) {
		var node = document.createElement( 'span' );
		node.className = 'earmark-track-name';
		node.textContent = track.title + ( track.note ? ' (' + track.note + ')' : '' );
		return node;
	}
	function move( id, by ) {
		var from = chosen.indexOf( id );
		chosen.splice( from, 1 );
		chosen.splice( from + by, 0, id );
		show();
		say.textContent = t.moved.replace( '%1$s', byId[ id ].title ).replace( '%2$d', from + by + 1 ).replace( '%3$d', chosen.length );
		// The same arrow again, or the other one at the end of the list.
		var row = chosenList.querySelector( '[data-id="' + id + '"]' );
		var arrows = row.querySelectorAll( 'button' );
		var again = arrows[ by < 0 ? 0 : 1 ];
		( again.disabled ? arrows[ by < 0 ? 1 : 0 ] : again ).focus();
	}

	function show() {
		field.value = chosen.join( ',' );
		chosenList.replaceChildren();
		chosen.forEach( function ( id, i ) {
			var track = byId[ id ];
			var row = document.createElement( 'li' );
			row.dataset.id = id;
			var grip = document.createElement( 'span' );
			grip.className = 'dashicons dashicons-menu earmark-grip';
			grip.setAttribute( 'aria-hidden', 'true' );
			row.append(
				grip,
				name( track ),
				button( '↑', t.up.replace( '%s', track.title ), move.bind( null, id, -1 ), 0 === i ),
				button( '↓', t.down.replace( '%s', track.title ), move.bind( null, id, 1 ), i === chosen.length - 1 ),
				button( '×', t.remove.replace( '%s', track.title ), function () {
					chosen.splice( chosen.indexOf( id ), 1 );
					show();
					say.textContent = t.gone.replace( '%s', track.title );
					find.focus();
				} )
			);
			chosenList.append( row );
		} );
		if ( ! chosen.length ) {
			var empty = document.createElement( 'li' );
			empty.className = 'earmark-empty';
			empty.textContent = t.empty;
			chosenList.append( empty );
		}
		showOthers();
	}

	function showOthers() {
		var words = find.value.toLowerCase().split( /\s+/ ).filter( Boolean );
		var found = t.tracks.filter( function ( track ) {
			var title = track.title.toLowerCase();
			return chosen.indexOf( track.id ) < 0 && words.every( function ( word ) {
				return title.indexOf( word ) >= 0;
			} );
		} ).slice( 0, 15 );
		others.replaceChildren();
		found.forEach( function ( track ) {
			var row = document.createElement( 'li' );
			row.append( button( '+', t.add.replace( '%s', track.title ), function () {
				var place = Array.prototype.indexOf.call( others.children, row );
				chosen.push( track.id );
				show();
				var next = others.children[ Math.min( place, others.children.length - 1 ) ];
				var target = next && next.querySelector( 'button' );
				( target || find ).focus();
			} ), name( track ) );
			others.append( row );
		} );
		if ( ! found.length ) {
			var none = document.createElement( 'li' );
			none.textContent = t.none;
			others.append( none );
		}
	}

	find.addEventListener( 'input', showOthers );
	find.addEventListener( 'keydown', function ( event ) { // Enter adds the first hit instead of saving the page.
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			var first = others.querySelector( 'button' );
			if ( first && find.value ) {
				first.click();
				find.focus();
				find.select();
			}
		}
	} );
	$( chosenList ).sortable( {
		items: 'li[data-id]',
		cancel: 'button',
		axis: 'y',
		update: function () {
			chosen = Array.prototype.map.call( chosenList.querySelectorAll( '[data-id]' ), function ( row ) {
				return Number( row.dataset.id );
			} );
			show();
		},
	} );
	show();
} )( window.jQuery );
