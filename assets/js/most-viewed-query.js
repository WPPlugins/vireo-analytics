( function ( wp ) {
	'use strict';

	var el                = wp.element.createElement;
	var __                = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody         = wp.components.PanelBody;
	var SelectControl     = wp.components.SelectControl;

	var NAMESPACE = 'vireo-most-viewed';
	var PREFIX    = 'vireo_views_';

	wp.blocks.registerBlockVariation( 'core/query', {
		name: NAMESPACE,
		title: __( 'Most viewed posts', 'vireo-analytics' ),
		description: __( 'Your most viewed posts for a period, counted by Vireo Analytics, shown with your theme\'s post template.', 'vireo-analytics' ),
		icon: 'chart-bar',
		category: 'theme',
		keywords: [ __( 'popular', 'vireo-analytics' ), __( 'trending', 'vireo-analytics' ), __( 'top posts', 'vireo-analytics' ) ],
		scope: [ 'inserter' ],
		isActive: [ 'namespace' ],
		attributes: {
			namespace: NAMESPACE,
			query: {
				perPage: 5,
				pages: 0,
				offset: 0,
				postType: 'post',
				order: 'desc',
				orderBy: PREFIX + '30',
				author: '',
				search: '',
				exclude: [],
				sticky: '',
				inherit: false,
			},
		},
		allowedControls: [ 'postType', 'taxQuery', 'parents' ],
		innerBlocks: [
			[
				'core/post-template',
				{},
				[
					[ 'core/post-featured-image' ],
					[ 'core/post-title' ],
					[ 'core/post-excerpt' ],
				],
			],
			[ 'core/query-pagination' ],
			[ 'core/query-no-results', {}, [ [ 'core/paragraph', { placeholder: __( 'No posts have been viewed in this period yet.', 'vireo-analytics' ) } ] ] ],
		],
	} );

	wp.hooks.addFilter( 'editor.BlockEdit', 'vireo/most-viewed-period', function ( BlockEdit ) {
		return function ( props ) {
			var a = props.attributes;
			if ( 'core/query' !== props.name || ! a || NAMESPACE !== a.namespace ) {
				return el( BlockEdit, props );
			}
			var current = String( ( a.query && a.query.orderBy ) || '' ).replace( PREFIX, '' );
			return el(
				wp.element.Fragment,
				null,
				el( BlockEdit, props ),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Most viewed', 'vireo-analytics' ) },
						el( SelectControl, {
							label: __( 'Period', 'vireo-analytics' ),
							value: current,
							options: [
								{ value: '7', label: __( 'Last 7 days', 'vireo-analytics' ) },
								{ value: '30', label: __( 'Last 30 days', 'vireo-analytics' ) },
								{ value: '90', label: __( 'Last 90 days', 'vireo-analytics' ) },
							],
							help: __( 'Posts with no views in the period are left out.', 'vireo-analytics' ),
							onChange: function ( v ) {
								props.setAttributes( { query: Object.assign( {}, a.query, { orderBy: PREFIX + v } ) } );
							},
						} )
					)
				)
			);
		};
	}, 20 );
}( window.wp ) );
