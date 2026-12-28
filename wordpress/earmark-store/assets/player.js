/* Waveform player. One track plays at a time; a playlist continues with the next track. */
( function () {
	'use strict';
	var t = window.earmarkPlayer;

	function clock( seconds ) {
		var s = Math.max( 0, Math.round( seconds || 0 ) );
		return Math.floor( s / 60 ) + ':' + ( '0' + ( s % 60 ) ).slice( -2 );
	}

	function setUp( root, next ) {
		var audio = root.querySelector( 'audio' );
		var button = root.querySelector( '.earmark-play' );
		var wave = root.querySelector( '.earmark-wave' );
		var time = root.querySelector( '.earmark-time' );
		var error = root.querySelector( '.earmark-error' );
		var canvas = wave.querySelector( 'canvas' );
		var title = root.dataset.title;
		var peaks = root.dataset.peaks ? root.dataset.peaks.split( ',' ).map( Number ) : [];
		var wanted = null; // Position chosen before the audio was loaded.

		function duration() {
			return isFinite( audio.duration ) && audio.duration > 0 ? audio.duration : Number( root.dataset.duration ) || 0;
		}
		function position() {
			return null === wanted ? audio.currentTime : wanted;
		}

		function draw() {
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
			var style = window.getComputedStyle( wave );
			var c = canvas.getContext( '2d' );
			var bars = Math.max( 1, Math.min( peaks.length || 1, Math.floor( width / 3 ) ) );
			var step = width / bars;
			var played = duration() ? position() / duration() : 0;
			c.setTransform( ratio, 0, 0, ratio, 0, 0 );
			c.clearRect( 0, 0, width, height );
			for ( var i = 0; i < bars; i++ ) {
				var from = Math.floor( i * peaks.length / bars );
				var to = Math.max( from + 1, Math.floor( ( i + 1 ) * peaks.length / bars ) );
				var peak = Math.max.apply( null, peaks.slice( from, to ).concat( 0 ) );
				var h = Math.max( 2, peak / 100 * height );
				c.fillStyle = ( i + 0.5 ) / bars <= played ? style.getPropertyValue( '--earmark-accent' ) : style.getPropertyValue( '--earmark-bar' );
				c.fillRect( i * step, ( height - h ) / 2, Math.max( 1, step - 1 ), h );
			}
		}

		function show() {
			var now = position();
			var label = t.position.replace( '%1$s', clock( now ) ).replace( '%2$s', clock( duration() ) );
			time.textContent = now > 0 ? clock( now ) + ' / ' + clock( duration() ) : clock( duration() );
			wave.setAttribute( 'aria-valuemin', 0 );
			wave.setAttribute( 'aria-valuemax', Math.round( duration() ) );
			wave.setAttribute( 'aria-valuenow', Math.round( now ) );
			wave.setAttribute( 'aria-valuetext', label );
			draw();
		}
		function showState() {
			root.classList.toggle( 'is-playing', ! audio.paused );
			button.setAttribute( 'aria-label', ( audio.paused ? t.play : t.pause ).replace( '%s', title ) );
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
		function play() {
			document.querySelectorAll( '.earmark-track audio' ).forEach( function ( other ) {
				if ( other !== audio ) {
					other.pause();
				}
			} );
			error.hidden = true;
			audio.play().catch( function ( e ) {
				if ( 'AbortError' !== e.name && 'NotAllowedError' !== e.name ) {
					error.textContent = t.error;
					error.hidden = false;
				}
			} );
		}

		audio.removeAttribute( 'controls' );
		[ button, wave, time ].forEach( function ( node ) {
			node.hidden = false;
		} );
		root.classList.add( 'is-ready' );

		button.addEventListener( 'click', function () {
			if ( audio.paused ) {
				play();
			} else {
				audio.pause();
			}
		} );
		function seekToPointer( event ) {
			var box = wave.getBoundingClientRect();
			seek( ( event.clientX - box.left ) / box.width * duration() );
		}
		wave.addEventListener( 'pointerdown', function ( event ) {
			wave.setPointerCapture( event.pointerId );
			seekToPointer( event );
		} );
		wave.addEventListener( 'pointermove', function ( event ) {
			if ( wave.hasPointerCapture( event.pointerId ) ) {
				seekToPointer( event );
			}
		} );
		wave.addEventListener( 'keydown', function ( event ) {
			var to = {
				ArrowRight: position() + 5,
				ArrowUp: position() + 5,
				ArrowLeft: position() - 5,
				ArrowDown: position() - 5,
				PageUp: position() + 30,
				PageDown: position() - 30,
				Home: 0,
				End: duration(),
			}[ event.key ];
			if ( undefined !== to ) {
				seek( to );
				event.preventDefault();
			} else if ( ' ' === event.key || 'Enter' === event.key ) {
				button.click();
				event.preventDefault();
			}
		} );
		audio.addEventListener( 'loadedmetadata', function () {
			if ( null !== wanted ) {
				audio.currentTime = wanted;
				wanted = null;
			}
			show();
		} );
		audio.addEventListener( 'timeupdate', show );
		audio.addEventListener( 'play', showState );
		audio.addEventListener( 'pause', showState );
		audio.addEventListener( 'ended', function () {
			audio.currentTime = 0;
			show();
			next();
		} );
		new window.ResizeObserver( draw ).observe( wave );
		showState();
		show();
		return play;
	}

	document.querySelectorAll( '.earmark-player' ).forEach( function ( player ) {
		var starts = [];
		player.querySelectorAll( '.earmark-track' ).forEach( function ( root, i ) {
			starts.push( setUp( root, function () {
				if ( starts[ i + 1 ] ) {
					starts[ i + 1 ]();
				}
			} ) );
		} );
	} );
} )();
