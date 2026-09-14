<?php
/**
 * Read-only REST API under /wp-json/vireo-analytics/v1.
 *
 * All routes are read-only. Permission is gated by the same capability
 * (`view_vireo_analytics`) that protects the admin dashboard. Data queries
 * are delegated to the Dashboard + Events classes so query logic lives in
 * one place.
 *
 * The permission callback is filterable via `vireo_rest_permission_callback`
 * so consumers can expose a subset publicly (e.g. for shareable dashboards).
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class REST_API {

	public const NAMESPACE = 'vireo-analytics/v1';

	/** Earliest allowed date in range args — 2 years back. */
	private const MAX_RANGE_DAYS = 730;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		$date_args = [
			'start' => [
				'required'          => true,
				'type'              => 'string',
				'validate_callback' => [ $this, 'validate_date' ],
				'sanitize_callback' => [ $this, 'sanitize_date' ],
			],
			'end'   => [
				'required'          => true,
				'type'              => 'string',
				'validate_callback' => [ $this, 'validate_date' ],
				'sanitize_callback' => [ $this, 'sanitize_date' ],
			],
		];

		$limit_arg = [
			'limit' => [
				'required'          => false,
				'type'              => 'integer',
				'default'           => 10,
				'sanitize_callback' => [ $this, 'sanitize_limit' ],
			],
		];

		$permission = [ $this, 'permission_check' ];

		register_rest_route( self::NAMESPACE, '/stats/totals', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_totals' ],
			'permission_callback' => $permission,
			'args'                => $date_args,
		] );

		register_rest_route( self::NAMESPACE, '/stats/daily', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_daily' ],
			'permission_callback' => $permission,
			'args'                => $date_args,
		] );

		register_rest_route( self::NAMESPACE, '/stats/top-pages', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_top_pages' ],
			'permission_callback' => $permission,
			'args'                => array_merge( $date_args, $limit_arg ),
		] );

		register_rest_route( self::NAMESPACE, '/stats/top-referrers', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_top_referrers' ],
			'permission_callback' => $permission,
			'args'                => array_merge( $date_args, $limit_arg ),
		] );

		register_rest_route( self::NAMESPACE, '/stats/countries', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_countries' ],
			'permission_callback' => $permission,
			'args'                => array_merge( $date_args, [
				'limit' => [
					'required'          => false,
					'type'              => 'integer',
					'default'           => 20,
					'sanitize_callback' => [ $this, 'sanitize_limit' ],
				],
			] ),
		] );

		register_rest_route( self::NAMESPACE, '/stats/devices', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_devices' ],
			'permission_callback' => $permission,
			'args'                => $date_args,
		] );

		register_rest_route( self::NAMESPACE, '/stats/events', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_events' ],
			'permission_callback' => $permission,
			'args'                => array_merge( $date_args, $limit_arg, [
				'name' => [
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				],
			] ),
		] );

		register_rest_route( self::NAMESPACE, '/stats/post/(?P<id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_post' ],
			'permission_callback' => $permission,
			'args'                => array_merge( $date_args, [
				'id' => [
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				],
			] ),
		] );

		// Goals — Pro feature. The permission callback is the same Free check
		// (capability) AND the Pro gate. When Pro is inactive the route 403s,
		// keeping the surface area honest.
		$pro_permission = [ $this, 'pro_permission_check' ];

		register_rest_route( self::NAMESPACE, '/stats/goals', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_goals' ],
			'permission_callback' => $pro_permission,
			'args'                => $date_args,
		] );

		register_rest_route( self::NAMESPACE, '/stats/goals/(?P<id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'route_goal_detail' ],
			'permission_callback' => $pro_permission,
			'args'                => array_merge( $date_args, [
				'id' => [
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				],
			] ),
		] );
	}

	// ---------------------------------------------------------------------
	// Permission + validation
	// ---------------------------------------------------------------------

	/**
	 * Base permission check for the dashboard REST endpoints.
	 *
	 * The `vireo_rest_permission_callback` filter can NARROW access (e.g. require
	 * an additional capability, an IP allowlist, a feature flag) but cannot
	 * BROADEN it. The default `current_user_can( Installer::CAPABILITY )`
	 * always has to pass first — returning `true` from the filter on its own
	 * is not enough to grant access.
	 *
	 * This is a deliberate safety rail: returning `__return_true` from a
	 * snippets plugin or a stale prototype should never be enough to expose
	 * the analytics endpoints anonymously. If you genuinely need a public
	 * read endpoint, register a separate route with its own permission
	 * callback rather than weakening this one.
	 */
	public function permission_check( \WP_REST_Request $request ): bool {
		$default = current_user_can( Installer::CAPABILITY );
		if ( ! $default ) {
			return false;
		}
		return (bool) apply_filters( 'vireo_rest_permission_callback', $default, $request );
	}

	/**
	 * Pro-gated permission check. Same baseline as the regular check, plus the
	 * `vireo_pro_is_active` filter must return true. The filter is only registered
	 * by the Pro loader, so the Free build will always 403 here.
	 */
	public function pro_permission_check( \WP_REST_Request $request ): bool {
		if ( ! $this->permission_check( $request ) ) {
			return false;
		}
		return (bool) apply_filters( 'vireo_pro_is_active', false );
	}

	public function validate_date( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
	}

	public function sanitize_date( $value ): string {
		$value = is_string( $value ) ? $value : '';
		if ( ! $this->validate_date( $value ) ) {
			return '';
		}
		// Cap at 2-year lookback from today to keep queries bounded.
		$today  = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return '';
		}
		$min = $today->modify( '-' . self::MAX_RANGE_DAYS . ' days' );
		if ( $parsed < $min ) {
			return $min->format( 'Y-m-d' );
		}
		if ( $parsed > $today ) {
			return $today->format( 'Y-m-d' );
		}
		return $value;
	}

	public function sanitize_limit( $value ): int {
		$n = (int) $value;
		if ( $n < 1 ) return 1;
		if ( $n > 100 ) return 100;
		return $n;
	}

	/**
	 * @return array{0:string,1:string}|\WP_Error
	 */
	private function resolve_range( \WP_REST_Request $request ) {
		$start = (string) $request->get_param( 'start' );
		$end   = (string) $request->get_param( 'end' );

		if ( '' === $start || '' === $end ) {
			return new \WP_Error( 'vireo_rest_bad_range', __( 'Invalid start or end date.', 'vireo-analytics' ), [ 'status' => 400 ] );
		}
		if ( strcmp( $end, $start ) < 0 ) {
			return new \WP_Error( 'vireo_rest_bad_range', __( 'end must be on or after start.', 'vireo-analytics' ), [ 'status' => 400 ] );
		}
		return [ $start, $end ];
	}

	// ---------------------------------------------------------------------
	// Route callbacks
	// ---------------------------------------------------------------------

	public function route_totals( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$hero = Dashboard::instance()->get_hero_stats( $start, $end, false );
		return rest_ensure_response( [
			'pageviews' => (int) $hero['pageviews'],
			'visitors'  => (int) $hero['visitors'],
			'days'      => (int) $hero['days'],
			'avg_daily' => (int) $hero['avg_daily'],
		] );
	}

	public function route_daily( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		return rest_ensure_response( Dashboard::instance()->get_chart_data( $start, $end ) );
	}

	public function route_top_pages( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$limit = (int) $request->get_param( 'limit' );
		$rows  = Dashboard::instance()->get_top_pages( $start, $end, $limit, false );
		$out   = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'post_id'   => (int) $r['post_id'],
				'path'      => (string) $r['path'],
				'title'     => (string) $r['title'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return rest_ensure_response( $out );
	}

	public function route_top_referrers( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$limit = (int) $request->get_param( 'limit' );
		$rows  = Dashboard::instance()->get_top_referrers( $start, $end, $limit, false );
		$out   = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'url'       => (string) $r['host'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return rest_ensure_response( $out );
	}

	public function route_countries( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$limit = (int) $request->get_param( 'limit' );
		$rows  = Dashboard::instance()->get_countries( $start, $end, $limit, false );
		$out   = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'code'      => (string) $r['code'],
				'name'      => (string) $r['name'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return rest_ensure_response( $out );
	}

	public function route_devices( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$devices = Dashboard::instance()->get_devices( $start, $end, false );

		$project = static function ( array $rows ): array {
			$out = [];
			foreach ( $rows as $r ) {
				$out[] = [
					'label'    => (string) $r['label'],
					'visitors' => (int) $r['visitors'],
					'pct'      => (float) $r['pct'],
				];
			}
			return $out;
		};

		return rest_ensure_response( [
			'browsers'     => $project( $devices['browsers'] ?? [] ),
			'os'           => $project( $devices['os'] ?? [] ),
			'device_types' => $project( $devices['devices'] ?? [] ),
		] );
	}

	public function route_events( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$limit = (int) $request->get_param( 'limit' );
		$name  = (string) $request->get_param( 'name' );

		$rows = '' !== $name
			? Events::events_by_value( $start, $end, $name, $limit )
			: Events::top_events( $start, $end, $limit );

		return rest_ensure_response( $rows );
	}

	public function route_post( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$post_id = (int) $request->get_param( 'id' );
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return new \WP_Error( 'vireo_rest_not_found', __( 'Post not found.', 'vireo-analytics' ), [ 'status' => 404 ] );
		}

		$detail   = Post_Detail::instance();
		$lifetime = $detail->get_lifetime_stats( $post_id );
		$daily    = $detail->get_daily_series( $post_id, $start, $end );
		$period   = $detail->get_period_totals( $post_id, $start, $end );

		return rest_ensure_response( [
			'post_id'  => $post_id,
			'lifetime' => $lifetime,
			'period'   => $period,
			'daily'    => $daily,
		] );
	}

	// ---------------------------------------------------------------------
	// Goals (Pro)
	// ---------------------------------------------------------------------

	public function route_goals( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$cls = '\\VireoAnalytics\\Pro\\Goals';
		if ( ! class_exists( $cls ) ) {
			return new \WP_Error( 'vireo_rest_unavailable', __( 'Goals feature unavailable.', 'vireo-analytics' ), [ 'status' => 503 ] );
		}

		$goals       = $cls::all_goals();
		$range_stats = $cls::completions_in_range( $start, $end );

		$out = [];
		foreach ( $goals as $g ) {
			$gid          = (int) $g->id;
			$stats        = $range_stats[ $gid ] ?? [ 'completions' => 0, 'unique_completions' => 0, 'total_value' => 0.0 ];
			$out[] = [
				'id'                 => $gid,
				'name'               => (string) $g->name,
				'type'               => (string) $g->type,
				'pattern'            => (string) $g->pattern,
				'value'              => (float) $g->value,
				'active'             => (int) $g->active === 1,
				'completions'        => (int) $stats['completions'],
				'unique_completions' => (int) $stats['unique_completions'],
				'total_value'        => (float) $stats['total_value'],
			];
		}
		return rest_ensure_response( $out );
	}

	public function route_goal_detail( \WP_REST_Request $request ) {
		$range = $this->resolve_range( $request );
		if ( $range instanceof \WP_Error ) return $range;
		[ $start, $end ] = $range;

		$cls = '\\VireoAnalytics\\Pro\\Goals';
		if ( ! class_exists( $cls ) ) {
			return new \WP_Error( 'vireo_rest_unavailable', __( 'Goals feature unavailable.', 'vireo-analytics' ), [ 'status' => 503 ] );
		}

		$id   = (int) $request->get_param( 'id' );
		$goal = $cls::get_goal( $id );
		if ( ! $goal ) {
			return new \WP_Error( 'vireo_rest_not_found', __( 'Goal not found.', 'vireo-analytics' ), [ 'status' => 404 ] );
		}

		$range_stats = $cls::completions_in_range( $start, $end );
		$row         = $range_stats[ $id ] ?? [ 'completions' => 0, 'unique_completions' => 0, 'total_value' => 0.0 ];

		return rest_ensure_response( [
			'id'      => $id,
			'name'    => (string) $goal->name,
			'type'    => (string) $goal->type,
			'pattern' => (string) $goal->pattern,
			'value'   => (float) $goal->value,
			'active'  => (int) $goal->active === 1,
			'period'  => [
				'completions'        => (int) $row['completions'],
				'unique_completions' => (int) $row['unique_completions'],
				'total_value'        => (float) $row['total_value'],
			],
			'daily'   => $cls::daily_series( $id, $start, $end ),
		] );
	}
}
