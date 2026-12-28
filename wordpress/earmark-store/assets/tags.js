/* Tag fields as removable words with suggestions; half and double tempo. */
( function () {
	'use strict';
	var t = window.earmarkTags;
	if ( ! t ) {
		return;
	}
	var touched = document.querySelector( '[name="earmark_tags[touched]"]' );
	function touch() {
		if ( touched ) {
			touched.value = '1';
		}
	}

	document.querySelectorAll( '.earmark-tagfield' ).forEach( function ( box ) {
		var category = box.dataset.category;
		var field = box.querySelector( 'input[type="text"]' );
		var words = field.value.split( ',' ).map( function ( word ) {
			return word.trim();
		} ).filter( Boolean );
		var list = document.createElement( 'span' );
		var entry = document.createElement( 'input' );
		var options = document.createElement( 'datalist' );
		list.className = 'earmark-words';
		options.id = 'earmark-vocabulary-' + category;
		( t.vocabulary[ category ] || [] ).forEach( function ( word ) {
			options.append( new window.Option( '', word ) );
		} );
		entry.type = 'text';
		entry.id = field.id;
		entry.placeholder = t.add;
		entry.setAttribute( 'list', options.id );
		entry.autocomplete = 'off';
		field.type = 'hidden';
		field.removeAttribute( 'id' );
		field.after( list, entry, options );

		function has( word ) {
			return words.some( function ( other ) {
				return other.toLowerCase() === word.toLowerCase();
			} );
		}
		function show() {
			field.value = words.join( ', ' );
			list.replaceChildren.apply( list, words.map( function ( word ) {
				var chip = document.createElement( 'span' );
				var remove = document.createElement( 'button' );
				chip.className = 'earmark-word';
				chip.textContent = word;
				remove.type = 'button';
				remove.textContent = '×';
				remove.setAttribute( 'aria-label', t.remove.replace( '%s', word ) );
				remove.addEventListener( 'click', function () {
					words.splice( words.indexOf( word ), 1 );
					touch();
					show();
					entry.focus();
				} );
				chip.append( remove );
				return chip;
			} ) );
			box.querySelectorAll( '[data-earmark-add]' ).forEach( function ( button ) {
				button.disabled = has( button.dataset.earmarkAdd );
			} );
		}
		function add( text ) {
			text.split( ',' ).forEach( function ( word ) {
				word = word.trim();
				if ( word && ! has( word ) ) {
					words.push( word );
					touch();
				}
			} );
			show();
		}
		function take() {
			if ( entry.value.trim() ) {
				add( entry.value );
				entry.value = '';
			}
		}
		entry.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key || ',' === event.key ) {
				event.preventDefault(); // Enter would save the whole product.
				take();
			} else if ( 'Backspace' === event.key && ! entry.value && words.length ) {
				words.pop();
				touch();
				show();
			}
		} );
		entry.addEventListener( 'change', take ); // Chosen from the list, or the field was left.
		box.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-earmark-add]' );
			if ( button ) {
				add( button.dataset.earmarkAdd );
			}
		} );
		show();
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-earmark-factor], [data-earmark-bpm], [data-earmark-key]' );
		if ( ! button ) {
			return;
		}
		var box = button.closest( '.earmark-review-row, .earmark-tagging' );
		var bpm = box.querySelector( '[name$="[bpm]"]' );
		if ( button.dataset.earmarkKey ) {
			box.querySelector( '[name$="[key]"]' ).value = button.dataset.earmarkKey;
		} else if ( button.dataset.earmarkBpm ) {
			bpm.value = button.dataset.earmarkBpm;
		} else if ( Number( bpm.value ) ) {
			var next = Math.round( 10 * Number( bpm.value ) * Number( button.dataset.earmarkFactor ) ) / 10;
			if ( next >= Number( bpm.min ) && next <= Number( bpm.max ) ) {
				bpm.value = next;
			}
		}
		touch();
	} );
	document.addEventListener( 'change', function ( event ) {
		if ( event.target.closest( '.earmark-tagging' ) ) {
			touch();
		}
	} );
} )();
