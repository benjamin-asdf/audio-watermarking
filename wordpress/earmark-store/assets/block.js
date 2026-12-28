/* Editor side of the player block; the server renders it. */
( function () {
	'use strict';
	var el = wp.element.createElement;
	var t = window.earmarkBlock || { tracks: [], albums: [], looks: [], catalogue: {} };
	var c = wp.components;

	function look( props ) {
		return el( c.SelectControl, {
			label: t.look,
			value: props.attributes.look,
			options: t.looks,
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
			onChange: function ( value ) {
				props.setAttributes( { look: value } );
			},
		} );
	}

	function edit( props ) {
		var a = props.attributes;
		var boxes = t.tracks.map( function ( track ) {
			return el( c.CheckboxControl, {
				key: track.id,
				label: track.title,
				checked: a.ids.indexOf( track.id ) >= 0,
				__nextHasNoMarginBottom: true,
				onChange: function ( on ) {
					props.setAttributes( {
						ids: on ? a.ids.concat( track.id ) : a.ids.filter( function ( id ) {
							return id !== track.id;
						} ),
					} );
				},
			} );
		} );
		return el(
			'div',
			wp.blockEditor.useBlockProps(),
			el(
				wp.blockEditor.InspectorControls,
				null,
				el(
					c.PanelBody,
					{ title: t.which },
					t.albums.length > 0 && el( c.SelectControl, {
						label: t.album,
						value: a.album,
						options: [ { value: 0, label: '–' } ].concat( t.albums ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
						onChange: function ( album ) {
							props.setAttributes( { album: Number( album ) } );
						},
					} ),
					! a.album && el( 'p', null, t.tracks.length ? t.help : t.none ),
					! a.album && boxes,
					! a.album && a.ids.length === 0 && el( c.RangeControl, {
						label: t.limit,
						value: a.limit,
						min: 1,
						max: 50,
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
						onChange: function ( limit ) {
							props.setAttributes( { limit: limit } );
						},
					} ),
					el( c.ToggleControl, {
						label: t.buy,
						checked: a.buy,
						__nextHasNoMarginBottom: true,
						onChange: function ( buy ) {
							props.setAttributes( { buy: buy } );
						},
					} ),
					look( props )
				)
			),
			t.tracks.length
				? el( c.Disabled, null, el( wp.serverSideRender, { block: 'earmark-store/player', attributes: a } ) )
				: el( c.Placeholder, { icon: 'format-audio', label: t.title }, t.none )
		);
	}

	function editCatalogue( props ) {
		return el(
			'div',
			wp.blockEditor.useBlockProps(),
			el(
				wp.blockEditor.InspectorControls,
				null,
				el(
					c.PanelBody,
					{ title: t.catalogue.title },
					look( props ),
					el( c.RangeControl, {
						label: t.catalogue.perPage,
						value: props.attributes.perPage,
						min: 5,
						max: 100,
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
						onChange: function ( perPage ) {
							props.setAttributes( { perPage: perPage } );
						},
					} )
				)
			),
			t.tracks.length
				? el( c.Disabled, null, el( wp.serverSideRender, { block: 'earmark-store/catalogue', attributes: props.attributes } ) )
				: el( c.Placeholder, { icon: 'playlist-audio', label: t.catalogue.title }, t.none )
		);
	}

	wp.blocks.registerBlockType( 'earmark-store/catalogue', {
		title: t.catalogue.title,
		description: t.catalogue.description,
		edit: editCatalogue,
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'earmark-store/player', {
		title: t.title,
		description: t.description,
		edit: edit,
		save: function () {
			return null;
		},
	} );
} )();
