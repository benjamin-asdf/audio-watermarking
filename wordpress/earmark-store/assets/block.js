/* Editor side of the player block; the server renders it. */
( function () {
	'use strict';
	var el = wp.element.createElement;
	var t = window.earmarkBlock || { tracks: [] };
	var c = wp.components;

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
					el( 'p', null, t.tracks.length ? t.help : t.none ),
					boxes,
					a.ids.length === 0 && el( c.RangeControl, {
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
					} )
				)
			),
			t.tracks.length
				? el( c.Disabled, null, el( wp.serverSideRender, { block: 'earmark-store/player', attributes: a } ) )
				: el( c.Placeholder, { icon: 'format-audio', label: t.title }, t.none )
		);
	}

	wp.blocks.registerBlockType( 'earmark-store/player', {
		title: t.title,
		description: t.description,
		edit: edit,
		save: function () {
			return null;
		},
	} );
} )();
