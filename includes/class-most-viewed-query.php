<?php
/**
 * Ranks a Query Loop block by Vireo's pageviews.
 *
 * The "Most viewed posts" variation of core/query stores its period in the
 * query's orderBy value (vireo_views_7, vireo_views_30, vireo_views_90). Both
 * the front end (query_loop_block_query_vars) and the editor preview (the REST
 * posts query) turn that value into post__in over the cached top-posts list,
 * so the block renders through the theme's own post template and the editor
 * shows the same order a visitor gets.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Most_Viewed_Query {

	public const PREFIX   = 'vireo_views_';
	public const PERIODS  = [ '7', '30', '90' ];
	public const MAX_ROWS = 100;

	private const SCRIPT = 'vireo-most-viewed-query';

	public static function boot(): void {
		add_filter( 'query_loop_block_query_vars', [ self::class, 'filter_block_query' ], 10, 2 );
		add_action( 'rest_api_init', [ self::class, 'register_rest' ] );
		add_action( 'enqueue_block_editor_assets', [ self::class, 'enqueue_editor' ] );
	}

	/**
	 * The period a Query Loop orderBy value asks for, or null when the value
	 * is any other ordering.
	 *
	 * @param mixed $orderby
	 */
	public static function period_from_orderby( $orderby ): ?string {
		if ( ! is_string( $orderby ) || 0 !== strpos( $orderby, self::PREFIX ) ) {
			return null;
		}
		$period = substr( $orderby, strlen( self::PREFIX ) );
		return in_array( $period, self::PERIODS, true ) ? $period : null;
	}

	/**
	 * Every orderby value the variation can store, for the REST enum.
	 *
	 * @return string[]
	 */
	public static function orderby_values(): array {
		return array_map( static fn( string $p ): string => self::PREFIX . $p, self::PERIODS );
	}

	/**
	 * Query vars that list exactly these posts, most viewed first. An empty
	 * ranking matches nothing: post__in with no IDs would otherwise be
	 * ignored and list every post.
	 *
	 * @param array<string,mixed> $vars
	 * @param int[]               $ids
	 * @return array<string,mixed>
	 */
	public static function apply_ranking( array $vars, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		$vars['post__in'] = empty( $ids ) ? [ 0 ] : $ids;
		$vars['orderby']  = 'post__in';
		unset( $vars['order'] );
		return $vars;
	}

	/**
	 * IDs of the published posts of these types with views in the period,
	 * most viewed first. Posts without a view in the period are not in it.
	 *
	 * @param string[] $post_types
	 * @return int[]
	 */
	public static function ranked_ids( string $period, array $post_types ): array {
		$types = array_values( array_intersect( array_map( 'strval', $post_types ), Popular_Posts::allowed_types() ) );
		if ( empty( $types ) ) {
			return [];
		}
		sort( $types );

		$rows = Popular_Posts::top_posts(
			[
				'number'     => self::MAX_ROWS - 1,
				'period'     => $period,
				'post_types' => $types,
			]
		);

		$ids = [];
		foreach ( $rows as $row ) {
			if ( (int) $row['views'] > 0 ) {
				$ids[] = (int) $row['post_id'];
			}
		}
		return $ids;
	}

	/**
	 * @param array<string,mixed> $query
	 * @param \WP_Block|null      $block
	 * @return array<string,mixed>
	 */
	public static function filter_block_query( $query, $block = null ): array {
		$query  = (array) $query;
		$period = $block instanceof \WP_Block && isset( $block->context['query']['orderBy'] )
			? self::period_from_orderby( $block->context['query']['orderBy'] )
			: null;
		if ( null === $period ) {
			return $query;
		}
		$types = isset( $query['post_type'] ) ? (array) $query['post_type'] : [ 'post' ];
		return self::apply_ranking( $query, self::ranked_ids( $period, $types ) );
	}

	public static function register_rest(): void {
		foreach ( Popular_Posts::allowed_types() as $type ) {
			add_filter( "rest_{$type}_collection_params", [ self::class, 'rest_params' ] );
			add_filter( "rest_{$type}_query", [ self::class, 'rest_query' ], 10, 2 );
		}
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public static function rest_params( $params ): array {
		$params = (array) $params;
		if ( isset( $params['orderby']['enum'] ) ) {
			$params['orderby']['enum'] = array_merge( (array) $params['orderby']['enum'], self::orderby_values() );
		}
		return $params;
	}

	/**
	 * @param array<string,mixed> $args
	 * @param \WP_REST_Request    $request
	 * @return array<string,mixed>
	 */
	public static function rest_query( $args, $request ): array {
		$args   = (array) $args;
		$period = self::period_from_orderby( $request['orderby'] );
		if ( null === $period ) {
			return $args;
		}
		$types = isset( $args['post_type'] ) ? (array) $args['post_type'] : [ 'post' ];
		return self::apply_ranking( $args, self::ranked_ids( $period, $types ) );
	}

	public static function enqueue_editor(): void {
		wp_enqueue_script(
			self::SCRIPT,
			VIREO_URL . 'assets/js/most-viewed-query.js',
			[ 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-compose', 'wp-element', 'wp-hooks', 'wp-i18n' ],
			VIREO_VERSION,
			true
		);
		wp_set_script_translations( self::SCRIPT, 'vireo-analytics', VIREO_DIR . 'languages' );
	}
}
