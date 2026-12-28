/*
 * Waveform player. One audio element and one queue per page: a play button takes over its whole list,
 * and the queue goes on when the list is exchanged by a search. The bar at the bottom appears as soon
 * as there is more than one track in the queue.
 */
( function () {
	'use strict';
	var t = window.earmarkPlayer;
	var audio = null;
	var queue = []; // Tracks: id, src, title, artist, url, cover, duration, peaks.
	var index = -1;
	var wanted = null; // Position chosen before the audio was loaded.
	var starts = {}; // Positions chosen in tracks that are not playing, by id.
	var bar = null;

	function clock( seconds ) {
		var s = Math.max( 0, Math.round( seconds || 0 ) );
		var two = function ( n ) {
			return ( '0' + n ).slice( -2 );
		};
		return s >= 3600 ? Math.floor( s / 3600 ) + ':' + two( Math.floor( s / 60 ) % 60 ) + ':' + two( s % 60 ) : Math.floor( s / 60 ) + ':' + two( s % 60 );
	}
	function make( tag, className, attributes ) {
		var node = document.createElement( tag );
		node.className = className || '';
		Object.keys( attributes || {} ).forEach( function ( name ) {
			node.setAttribute( name, attributes[ name ] );
		} );
		return node;
	}
	function icon( path ) {
		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + path + '</svg>';
	}
	function current() {
		return queue[ index ] || null;
	}
	function rows() {
		return Array.prototype.slice.call( document.querySelectorAll( '.earmark-track.is-ready' ) );
	}
	function duration() {
		return audio && isFinite( audio.duration ) && audio.duration > 0 ? audio.duration : ( current() ? current().duration : 0 );
	}
	function position() {
		return null === wanted ? ( audio ? audio.currentTime : 0 ) : wanted;
	}

	/* ---- Drawing ---- */

	function draw( row ) {
		var track = row.earmark;
		var wave = row.querySelector( '.earmark-wave' );
		var canvas = wave.querySelector( 'canvas' );
		var ratio = window.devicePixelRatio || 1;
		var width = wave.clientWidth;
		var height = wave.clientHeight;
		if ( ! width ) {
			return;
		}
		if ( canvas.width !== Math.round( width * ratio ) || canvas.height !== Math.round( height * ratio ) ) {
			canvas.width = Math.round( width * ratio );
			canvas.height = Math.round( height * ratio );
		}
		var played = window.getComputedStyle( canvas ).color;
		var open = window.getComputedStyle( wave ).caretColor;
		var c = canvas.getContext( '2d' );
		var peaks = track.peaks;
		var bars = Math.max( 1, Math.min( peaks.length || 1, Math.floor( width / 3 ) ) );
		var step = width / bars;
		var share = track.duration ? row.earmarkAt / track.duration : 0;
		c.setTransform( ratio, 0, 0, ratio, 0, 0 );
		c.clearRect( 0, 0, width, height );
		for ( var i = 0; i < bars; i++ ) {
			var from = Math.floor( i * peaks.length / bars );
			var to = Math.max( from + 1, Math.floor( ( i + 1 ) * peaks.length / bars ) );
			var peak = Math.max.apply( null, peaks.slice( from, to ).concat( 0 ) );
			var h = Math.max( 2, peak / 100 * height );
			c.fillStyle = ( i + 0.5 ) / bars <= share ? played : open;
			c.fillRect( i * step, ( height - h ) / 2, Math.max( 1, step - 1 ), h );
		}
	}

	function showRow( row ) {
		var track = row.earmark;
		var here = current() && current().id === track.id;
		var playing = !! ( here && audio && ! audio.paused );
		var length = here ? duration() : track.duration;
		var now = here ? position() : starts[ track.id ] || 0;
		var wave = row.querySelector( '.earmark-wave' );
		row.earmarkAt = now;
		row.classList.toggle( 'is-playing', playing );
		row.classList.toggle( 'is-current', !! here );
		row.querySelector( '.earmark-play' ).setAttribute( 'aria-label', ( playing ? t.pause : t.play ).replace( '%s', track.title ) );
		row.querySelector( '.earmark-time' ).textContent = now > 0 ? clock( now ) + ' / ' + clock( length ) : clock( length );
		wave.setAttribute( 'aria-valuemin', 0 );
		wave.setAttribute( 'aria-valuemax', Math.round( length ) );
		wave.setAttribute( 'aria-valuenow', Math.round( now ) );
		wave.setAttribute( 'aria-valuetext', t.position.replace( '%1$s', clock( now ) ).replace( '%2$s', clock( length ) ) );
		draw( row );
	}
	function show() {
		var track = current();
		rows().forEach( function ( row ) {
			// Only rows that show or have shown a position need drawing while the audio runs.
			if ( ( track && row.earmark.id === track.id ) || row.classList.contains( 'is-current' ) ) {
				showRow( row );
			}
		} );
		showBar();
	}

	/* ---- The bar ---- */

	function makeBar() {
		bar = { root: make( 'div', 'earmark-bar-root' ) };
		var box = make( 'section', 'earmark-bar', { 'aria-label': t.player } );
		bar.cover = make( 'span', 'earmark-cover' );
		bar.names = make( 'div', 'earmark-names' );
		bar.title = make( 'a', 'earmark-title' );
		bar.artist = make( 'span', 'earmark-artist' );
		bar.names.append( bar.title, bar.artist );
		bar.previous = make( 'button', 'earmark-step', { type: 'button', 'aria-label': t.previous } );
		bar.previous.innerHTML = icon( '<path d="M6 5h2.5v14H6zM20 5v14L9.5 12z"/>' );
		bar.play = make( 'button', 'earmark-play', { type: 'button' } );
		bar.play.innerHTML = icon( '<path class="earmark-icon-play" d="M8 5v14l11-7z"/><path class="earmark-icon-pause" d="M7 5h4v14H7zM13 5h4v14h-4z"/>' );
		bar.next = make( 'button', 'earmark-step', { type: 'button', 'aria-label': t.next } );
		bar.next.innerHTML = icon( '<path d="M15.5 5H18v14h-2.5zM4 5l10.5 7L4 19z"/>' );
		bar.seek = make( 'input', 'earmark-seek', { type: 'range', min: 0, step: 1, 'aria-label': t.seek } );
		bar.time = make( 'span', 'earmark-time' );
		bar.toggle = make( 'button', 'earmark-queue-toggle', { type: 'button', 'aria-expanded': 'false', 'aria-controls': 'earmark-queue' } );
		bar.list = make( 'ol', 'earmark-queue', { id: 'earmark-queue' } );
		bar.list.hidden = true;
		audio = make( 'audio' );
		audio.preload = 'none';
		var buttons = make( 'div', 'earmark-steps' );
		buttons.append( bar.previous, bar.play, bar.next );
		box.append( bar.list, bar.cover, bar.names, buttons, bar.seek, bar.time, bar.toggle, audio );
		bar.root.append( box );
		bar.box = box;
		bar.root.hidden = true;
		document.body.append( bar.root );

		bar.play.addEventListener( 'click', toggle );
		bar.previous.addEventListener( 'click', function () {
			if ( audio.currentTime > 4 || 0 === index ) {
				seek( 0 );
			} else {
				go( index - 1 );
			}
		} );
		bar.next.addEventListener( 'click', function () {
			go( index + 1 );
		} );
		bar.seek.addEventListener( 'input', function () {
			seek( Number( bar.seek.value ) );
		} );
		bar.toggle.addEventListener( 'click', function () {
			showQueue( bar.list.hidden );
		} );
		bar.root.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && ! bar.list.hidden ) {
				showQueue( false );
				bar.toggle.focus();
			}
		} );
		audio.addEventListener( 'loadedmetadata', function () {
			if ( null !== wanted ) {
				audio.currentTime = wanted;
				wanted = null;
			}
			show();
		} );
		[ 'timeupdate', 'play', 'pause', 'seeked' ].forEach( function ( name ) {
			audio.addEventListener( name, show );
		} );
		audio.addEventListener( 'error', function () {
			fail();
		} );
		audio.addEventListener( 'ended', function () {
			if ( queue[ index + 1 ] ) {
				go( index + 1 );
			} else {
				audio.currentTime = 0;
				show();
			}
		} );
	}
	function dress( root ) { // The bar looks like the list it plays.
		var store = root.closest( '.earmark-store' );
		bar.root.className = 'earmark-bar-root ' + ( store ? Array.prototype.filter.call( store.classList, function ( name ) {
			return 'earmark-store' === name || 0 === name.indexOf( 'earmark-look-' );
		} ).join( ' ' ) : 'earmark-store' );
		bar.root.style.cssText = store ? store.style.cssText : '';
	}
	function showQueue( open ) {
		bar.list.hidden = ! open;
		bar.toggle.setAttribute( 'aria-expanded', String( open ) );
		if ( ! open ) {
			return;
		}
		bar.list.replaceChildren.apply( bar.list, queue.map( function ( track, i ) {
			var item = make( 'li' );
			var button = make( 'button', '', { type: 'button' } );
			button.textContent = track.title;
			if ( i === index ) {
				button.setAttribute( 'aria-current', 'true' );
			}
			button.addEventListener( 'click', function () {
				go( i );
			} );
			item.append( button );
			return item;
		} ) );
	}
	function showBar() {
		var track = current();
		var on = !! track && queue.length > 1;
		if ( ! bar ) {
			return;
		}
		bar.root.hidden = ! on;
		document.documentElement.classList.toggle( 'earmark-has-bar', on );
		if ( ! on ) {
			return;
		}
		bar.box.classList.toggle( 'is-playing', ! audio.paused );
		bar.play.setAttribute( 'aria-label', ( audio.paused ? t.play : t.pause ).replace( '%s', track.title ) );
		bar.next.disabled = ! queue[ index + 1 ];
		bar.seek.max = Math.round( duration() );
		bar.seek.value = Math.round( position() );
		bar.seek.style.setProperty( '--earmark-done', ( duration() ? 100 * position() / duration() : 0 ) + '%' );
		bar.seek.setAttribute( 'aria-valuetext', t.position.replace( '%1$s', clock( position() ) ).replace( '%2$s', clock( duration() ) ) );
		bar.time.textContent = clock( position() ) + ' / ' + clock( duration() );
		bar.toggle.textContent = t.queue + ' ' + ( index + 1 ) + '/' + queue.length;
		if ( bar.shown !== track ) {
			bar.shown = track;
			bar.title.textContent = track.title;
			bar.title.href = track.url;
			bar.artist.textContent = track.artist;
			bar.cover.replaceChildren();
			bar.cover.classList.toggle( 'is-empty', ! track.cover );
			if ( track.cover ) {
				bar.cover.append( make( 'img', '', { src: track.cover, alt: '' } ) );
			}
			if ( ! bar.list.hidden ) {
				showQueue( true );
			}
		}
	}

	/* ---- Playing ---- */

	function fail() {
		var track = current();
		rows().forEach( function ( row ) {
			if ( track && row.earmark.id === track.id ) {
				var error = row.querySelector( '.earmark-error' );
				error.textContent = t.error;
				error.hidden = false;
			}
		} );
	}
	function start() {
		audio.play().catch( function ( e ) {
			if ( 'AbortError' !== e.name && 'NotAllowedError' !== e.name ) {
				fail();
			}
		} );
	}
	function go( to ) {
		var track = queue[ to ];
		if ( ! track ) {
			return;
		}
		index = to;
		wanted = starts[ track.id ] || null;
		delete starts[ track.id ];
		document.querySelectorAll( '.earmark-error' ).forEach( function ( error ) {
			error.hidden = true;
		} );
		audio.src = track.src;
		start();
		show();
		tellSystem( track );
	}
	function toggle() {
		if ( audio.paused ) {
			start();
		} else {
			audio.pause();
		}
	}
	function seek( seconds ) {
		var to = Math.min( Math.max( 0, seconds ), Math.max( 0, duration() - 0.1 ) );
		if ( audio.readyState > 0 ) {
			audio.currentTime = to;
		} else {
			wanted = to;
		}
		show();
	}
	function playList( list, track ) {
		if ( ! bar ) {
			makeBar();
		}
		dress( list );
		queue = Array.prototype.map.call( list.querySelectorAll( '.earmark-track.is-ready' ), function ( row ) {
			return row.earmark;
		} );
		go( track ? queue.indexOf( track ) : 0 );
	}
	// Buttons of the phone's lock screen, the keyboard or a headset.
	function tellSystem( track ) {
		if ( ! ( 'mediaSession' in navigator ) || ! window.MediaMetadata ) {
			return;
		}
		navigator.mediaSession.metadata = new window.MediaMetadata( { title: track.title, artist: track.artist, artwork: track.cover ? [ { src: track.cover } ] : [] } );
		navigator.mediaSession.setActionHandler( 'previoustrack', index > 0 ? function () {
			go( index - 1 );
		} : null );
		navigator.mediaSession.setActionHandler( 'nexttrack', queue[ index + 1 ] ? function () {
			go( index + 1 );
		} : null );
	}

	/* ---- Rows ---- */

	var resized = new window.ResizeObserver( function ( entries ) {
		entries.forEach( function ( entry ) {
			draw( entry.target.closest( '.earmark-track' ) );
		} );
	} );

	function setUpRow( row, list ) {
		var own = row.querySelector( 'audio' );
		var button = row.querySelector( '.earmark-play' );
		var wave = row.querySelector( '.earmark-wave' );
		var track = row.earmark = {
			id: row.dataset.id,
			src: own.src,
			title: row.dataset.title,
			artist: row.dataset.artist,
			url: row.dataset.url,
			cover: row.dataset.cover,
			duration: Number( row.dataset.duration ) || 0,
			peaks: row.dataset.peaks ? row.dataset.peaks.split( ',' ).map( Number ) : [],
		};
		function here() {
			return !! current() && current().id === track.id;
		}
		function moveTo( seconds ) {
			if ( here() ) {
				seek( seconds );
			} else {
				starts[ track.id ] = Math.min( Math.max( 0, seconds ), Math.max( 0, track.duration - 0.1 ) );
				showRow( row );
			}
		}
		function at() {
			return here() ? position() : starts[ track.id ] || 0;
		}
		own.remove();
		button.hidden = false;
		wave.hidden = false;
		row.classList.add( 'is-ready' );

		button.addEventListener( 'click', function () {
			if ( here() ) {
				toggle();
			} else {
				playList( list, track );
			}
		} );
		function toPointer( event ) {
			var box = wave.getBoundingClientRect();
			moveTo( ( event.clientX - box.left ) / box.width * track.duration );
		}
		wave.addEventListener( 'pointerdown', function ( event ) {
			wave.setPointerCapture( event.pointerId );
			toPointer( event );
		} );
		wave.addEventListener( 'pointermove', function ( event ) {
			if ( wave.hasPointerCapture( event.pointerId ) ) {
				toPointer( event );
			}
		} );
		wave.addEventListener( 'click', function () { // Play from the place that was clicked.
			if ( ! here() ) {
				playList( list, track );
			}
		} );
		wave.addEventListener( 'keydown', function ( event ) {
			var to = {
				ArrowRight: at() + 5,
				ArrowUp: at() + 5,
				ArrowLeft: at() - 5,
				ArrowDown: at() - 5,
				PageUp: at() + 30,
				PageDown: at() - 30,
				Home: 0,
				End: track.duration,
			}[ event.key ];
			if ( undefined !== to ) {
				moveTo( to );
				event.preventDefault();
			} else if ( ' ' === event.key || 'Enter' === event.key ) {
				button.click();
				event.preventDefault();
			}
		} );
		resized.observe( wave );
		showRow( row );
	}

	function setUp( root ) {
		root.querySelectorAll( '.earmark-player' ).forEach( function ( list ) {
			list.querySelectorAll( '.earmark-track:not(.is-ready)' ).forEach( function ( row ) {
				setUpRow( row, list );
			} );
		} );
		root.querySelectorAll( '.earmark-play-all' ).forEach( function ( button ) {
			var store = button.closest( '.earmark-store' );
			var section = button.closest( '.earmark-results' );
			button.hidden = false;
			button.addEventListener( 'click', function () {
				playList( ( section || store ).querySelector( '.earmark-player' ) );
			} );
		} );
	}

	window.addEventListener( 'earmark-repaint', function () { // Colours were changed on the look page.
		rows().forEach( draw );
	} );
	window.earmarkStore = { setUp: setUp };
	setUp( document );
} )();
