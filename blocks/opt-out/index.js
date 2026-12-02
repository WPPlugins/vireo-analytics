( function ( wp ) {
	'use strict';

	var el                = wp.element.createElement;
	var __                = wp.i18n.__;
	var useBlockProps     = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody         = wp.components.PanelBody;
	var TextControl       = wp.components.TextControl;

	wp.blocks.registerBlockType( 'vireo/opt-out', {
		edit: function ( props ) {
			var label = props.attributes.label || __( 'Don\'t count my visits to this site', 'vireo-analytics' );

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Settings', 'vireo-analytics' ) },
						el( TextControl, {
							label: __( 'Label', 'vireo-analytics' ),
							value: props.attributes.label,
							placeholder: __( 'Don\'t count my visits to this site', 'vireo-analytics' ),
							onChange: function ( v ) {
								props.setAttributes( { label: v } );
							},
						} )
					)
				),
				el(
					'label',
					null,
					el( 'input', { type: 'checkbox', disabled: true } ),
					' ',
					el( 'span', null, label )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
