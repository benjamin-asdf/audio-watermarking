/* Look page: shows changes in the frame at once. Only colours, font and corners change without a reload. */
( function () {
	'use strict';
	var t = window.earmarkLooks;
	var frame = document.querySelector( '.earmark-frame iframe' );
	var problem = document.getElementById( 'earmark-look-problem' );
	var looks = Array.prototype.slice.call( document.querySelectorAll( '.earmark-look' ) );
	if ( ! t || ! frame ) {
		return;
	}
	var width = 1300;

	function values( look ) {
		var all = {};
		look.querySelectorAll( '[data-name]' ).forEach( function ( field ) {
			all[ field.dataset.name ] = field.value;
		} );
		return all;
	}
	// Contrast as defined by WCAG, same as in class-looks.php.
	function luminance( hex ) {
		return [ 0.2126, 0.7152, 0.0722 ].reduce( function ( sum, weight, i ) {
			var c = parseInt( hex.substr( 1 + 2 * i, 2 ), 16 ) / 255;
			return sum + weight * ( c <= 0.04045 ? c / 12.92 : Math.pow( ( c + 0.055 ) / 1.055, 2.4 ) );
		}, 0 );
	}
	function contrast( a, b ) {
		var x = luminance( a );
		var y = luminance( b );
		return ( Math.max( x, y ) + 0.05 ) / ( Math.min( x, y ) + 0.05 );
	}

	function paint() {
		var look = document.querySelector( '.earmark-look:has(input:checked)' );
		var v = values( look );
		var problems = [];
		if ( Math.min( contrast( v.text, v.bg ), contrast( v.text, v.surface ) ) < 7 ) {
			problems.push( t.text );
		}
		if ( Math.min( contrast( v.accent, v.bg ), contrast( v.accent, v.surface ) ) < 3 ) {
			problems.push( t.buttons );
		}
		problem.textContent = problems.join( ' ' );
		look.querySelectorAll( '.earmark-swatches span' ).forEach( function ( swatch, i ) {
			swatch.style.background = [ v.bg, v.surface, v.text, v.accent ][ i ];
		} );
		var page = frame.contentDocument;
		( page ? page.querySelectorAll( '.earmark-store' ) : [] ).forEach( function ( store ) {
			[ 'bg', 'surface', 'text', 'accent' ].forEach( function ( name ) {
				store.style.setProperty( '--earmark-' + name, v[ name ] );
			} );
			store.style.setProperty( '--earmark-on-accent', contrast( v.accent, '#000000' ) > contrast( v.accent, '#ffffff' ) ? '#000000' : '#ffffff' );
			store.style.setProperty( '--earmark-radius', v.radius + 'px' );
			store.style.setProperty( '--earmark-font', t.fonts[ v.font ] );
		} );
		if ( frame.contentWindow ) {
			frame.contentWindow.dispatchEvent( new Event( 'earmark-repaint' ) );
		}
	}
	function scale() {
		var box = frame.parentNode;
		var factor = Math.min( 1, box.clientWidth / width );
		frame.style.width = width + 'px';
		frame.style.height = box.clientHeight / factor + 'px';
		frame.style.transform = 'scale(' + factor + ')';
	}

	looks.forEach( function ( look ) {
		look.addEventListener( 'input', function ( event ) {
			if ( 'look' === event.target.name ) {
				frame.src = look.dataset.preview; // Another look has other sections.
			} else {
				paint();
			}
		} );
		look.querySelector( '.earmark-look-reset' ).addEventListener( 'click', function () {
			look.querySelectorAll( '[data-default]' ).forEach( function ( field ) {
				field.value = field.dataset.default;
			} );
			paint();
		} );
	} );
	frame.addEventListener( 'load', paint );
	document.querySelectorAll( '[data-width]' ).forEach( function ( button, i, all ) {
		button.addEventListener( 'click', function () {
			width = Number( button.dataset.width );
			all.forEach( function ( other ) {
				other.setAttribute( 'aria-pressed', String( other === button ) );
			} );
			scale();
		} );
	} );
	new window.ResizeObserver( scale ).observe( frame.parentNode );
	scale();
	paint();
} )();
