/*
 * Vireo Analytics: stats panel in the block editor's document sidebar.
 *
 * Shows the post's views, visitors, top referrers and search queries for the
 * last 30 days. The panel body mounts when the panel is opened, so the REST
 * calls happen then and not on every editor load.
 */
( function ( wp, cfg ) {
	'use strict';

	if ( ! cfg || ! wp.plugins || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var useSelect = wp.data.useSelect;
	var apiFetch = wp.apiFetch;
	var Spinner = wp.components.Spinner;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	if ( ! Panel ) {
		return;
	}

	function number( n ) {
		return new Intl.NumberFormat( document.documentElement.lang || undefined ).format( n || 0 );
	}

	function list( title, rows, label, value ) {
		return el(
			'div',
			{ className: 'va-editor-list', style: { marginTop: '12px' } },
			el( 'strong', null, title ),
			el(
				'ul',
				{ style: { margin: '4px 0 0', padding: 0, listStyle: 'none' } },
				rows.map( function ( row, i ) {
					return el(
						'li',
						{ key: i, style: { display: 'flex', justifyContent: 'space-between', gap: '8px', padding: '2px 0' } },
						el( 'span', { style: { overflowWrap: 'anywhere' } }, label( row ) ),
						el( 'span', null, number( value( row ) ) )
					);
				} )
			)
		);
	}

	function Stats( props ) {
		var postId = props.postId;
		var state = useState( null );
		var data = state[ 0 ];
		var setData = state[ 1 ];
		var errState = useState( false );
		var failed = errState[ 0 ];
		var setFailed = errState[ 1 ];

		useEffect(
			function () {
				var range = '?start=' + cfg.start + '&end=' + cfg.end;
				var base = '/vireo-analytics/v1/stats/';
				var live = true;
				setData( null );
				setFailed( false );

				Promise.all( [
					apiFetch( { path: base + 'post/' + postId + range } ),
					apiFetch( { path: base + 'search-console' + range + '&post_id=' + postId + '&limit=5' } ).catch( function () {
						return null;
					} ),
				] )
					.then( function ( res ) {
						if ( live ) {
							setData( { post: res[ 0 ], gsc: res[ 1 ] } );
						}
					} )
					.catch( function () {
						if ( live ) {
							setFailed( true );
						}
					} );

				return function () {
					live = false;
				};
			},
			[ postId ]
		);

		if ( failed ) {
			return el( 'p', null, __( 'The stats could not be loaded.', 'vireo-analytics' ) );
		}
		if ( ! data ) {
			return el( Spinner );
		}

		var period = data.post.period || {};
		var referrers = ( data.post.referrers || [] ).slice( 0, 5 );
		var queries = data.gsc && data.gsc.connected ? ( data.gsc.queries || [] ).slice( 0, 5 ) : [];

		return el(
			'div',
			{ className: 'va-editor-stats' },
			el(
				'div',
				{ style: { display: 'flex', gap: '24px' } },
				el(
					'div',
					null,
					el( 'div', { style: { fontSize: '20px', fontWeight: 600 } }, number( period.pageviews ) ),
					el( 'div', null, _n( 'View', 'Views', period.pageviews || 0, 'vireo-analytics' ) )
				),
				el(
					'div',
					null,
					el( 'div', { style: { fontSize: '20px', fontWeight: 600 } }, number( period.visitors ) ),
					el( 'div', null, _n( 'Visitor', 'Visitors', period.visitors || 0, 'vireo-analytics' ) )
				)
			),
			referrers.length
				? list(
					__( 'Top referrers', 'vireo-analytics' ),
					referrers,
					function ( r ) {
						return r.host;
					},
					function ( r ) {
						return r.pageviews;
					}
				)
				: null,
			queries.length
				? list(
					__( 'Search queries', 'vireo-analytics' ),
					queries,
					function ( q ) {
						return q.query;
					},
					function ( q ) {
						return q.clicks;
					}
				)
				: null,
			el(
				'p',
				{ style: { marginTop: '12px' } },
				el( 'a', { href: cfg.postUrl + postId, target: '_blank', rel: 'noopener' }, __( 'Full post stats', 'vireo-analytics' ) )
			)
		);
	}

	function VireoPanel() {
		var post = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				id: editor.getCurrentPostId(),
				status: editor.getCurrentPostAttribute( 'status' ),
			};
		}, [] );

		return el(
			Panel,
			{
				name: 'vireo-analytics-stats',
				title: sprintf(
					/* translators: %d: number of days */
					__( 'Stats, last %d days', 'vireo-analytics' ),
					cfg.days
				),
				className: 'vireo-analytics-stats-panel',
				initialOpen: false,
			},
			'publish' === post.status || 'private' === post.status
				? el( Stats, { postId: post.id } )
				: el( 'p', null, __( 'Stats appear once the post is published.', 'vireo-analytics' ) )
		);
	}

	wp.plugins.registerPlugin( 'vireo-analytics-stats', { render: VireoPanel } );
} )( window.wp, window.vireoEditorPanel );
