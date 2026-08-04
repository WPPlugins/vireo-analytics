<?php
/**
 * WordPress Abilities API integration.
 *
 * Exposes the read-only analytics queries as registered abilities so AI agents
 * and other Abilities API clients (command palette, MCP servers) can ask "how's
 * my traffic" without learning the bespoke REST surface. Every ability reuses
 * the same Dashboard / Events / Post_Detail query logic that backs the admin
 * dashboard and REST API, so there is one source of truth for the numbers.
 *
 * Every ability is informational, declared as `meta.annotations.readonly`.
 * That nesting is load-bearing: core reads the flag from the annotations array
 * (WP_Ability::$default_annotations), and a `readonly` key at the top of `meta`
 * is stored but never consulted. With the annotation unset, the run controller
 * assumes an ability performs updates, requires POST, and answers GET with a
 * 405 — so a mislabelled read is both unreachable the obvious way and
 * advertised to agents as something that mutates the site.
 *
 * Registration is guarded by `function_exists( 'wp_register_ability' )`: the
 * Abilities API ships in WordPress core from 6.9, and earlier sites only get
 * these abilities when the Abilities API feature plugin is installed. When the
 * API is absent the init hooks never fire and this class is a no-op.
 *
 * Access is gated by the same `view_vireo_analytics` capability that protects
 * the dashboard and REST endpoints. The Pro goals abilities additionally require
 * the `vireo_pro_is_active` filter to return true, so the Free build never
 * exposes them.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public const CATEGORY = 'vireo-analytics';

	/**
	 * Annotations for an informational ability.
	 *
	 * Both spellings are deliberate. WordPress reads `readonly` / `idempotent`;
	 * MCP clients read `readOnlyHint` / `idempotentHint`. Current versions of
	 * the MCP Adapter translate between them, but older ones copy the
	 * annotations array to the tool verbatim, and whichever copy of the adapter
	 * loads first on a site wins — WooCommerce, for one, bundles its own. On
	 * those sites a WordPress-only annotation reaches the client with no
	 * readOnlyHint at all, and the agent is left to assume a traffic query might
	 * change something. Emitting both costs two array keys that core ignores.
	 */
	private const READ_ANNOTATIONS = [
		'readonly'       => true,
		'idempotent'     => true,
		'readOnlyHint'   => true,
		'idempotentHint' => true,
	];

	/** Match the REST API: cap the lookback window at 2 years. */
	private const MAX_RANGE_DAYS = 730;

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
	}

	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category( self::CATEGORY, [
			'label'       => __( 'Vireo Analytics', 'vireo-analytics' ),
			'description' => __( 'Read-only site analytics: traffic, pages, referrers, geography, devices, and events.', 'vireo-analytics' ),
		] );
	}

	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$permission   = [ $this, 'permission_check' ];
		$pro_permission = [ $this, 'pro_permission_check' ];
		$range_props  = $this->range_schema_props();

		wp_register_ability( 'vireo-analytics/get-totals', [
			'label'             => __( 'Get traffic totals', 'vireo-analytics' ),
			'description'       => __( 'Total pageviews, unique visitors, and average daily pageviews for a date range (defaults to the last 30 days).', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props ),
			'output_schema'     => [
				'type'       => 'object',
				'properties' => [
					'pageviews' => [ 'type' => 'integer' ],
					'visitors'  => [ 'type' => 'integer' ],
					'days'      => [ 'type' => 'integer' ],
					'avg_daily' => [ 'type' => 'integer' ],
				],
			],
			'execute_callback'  => [ $this, 'exec_totals' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-daily-stats', [
			'label'             => __( 'Get daily traffic series', 'vireo-analytics' ),
			'description'       => __( 'Per-day pageviews and visitors over a date range, for charting trends.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props ),
			'execute_callback'  => [ $this, 'exec_daily' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-top-pages', [
			'label'             => __( 'Get top pages', 'vireo-analytics' ),
			'description'       => __( 'Most-viewed pages for a date range, ranked by pageviews.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props + $this->limit_schema_prop( 10 ) ),
			'execute_callback'  => [ $this, 'exec_top_pages' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-top-referrers', [
			'label'             => __( 'Get top referrers', 'vireo-analytics' ),
			'description'       => __( 'Top referring sites sending traffic for a date range.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props + $this->limit_schema_prop( 10 ) ),
			'execute_callback'  => [ $this, 'exec_top_referrers' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-countries', [
			'label'             => __( 'Get traffic by country', 'vireo-analytics' ),
			'description'       => __( 'Visitor counts broken down by country for a date range.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props + $this->limit_schema_prop( 20 ) ),
			'execute_callback'  => [ $this, 'exec_countries' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-devices', [
			'label'             => __( 'Get device breakdown', 'vireo-analytics' ),
			'description'       => __( 'Visitor breakdown by browser, operating system, and device type for a date range.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props ),
			'execute_callback'  => [ $this, 'exec_devices' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-events', [
			'label'             => __( 'Get custom events', 'vireo-analytics' ),
			'description'       => __( 'Top custom events for a date range. Pass a `name` to break a single event down by value.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema(
				$range_props + $this->limit_schema_prop( 10 ) + [
					'name' => [
						'type'        => 'string',
						'description' => __( 'Optional event name to break down by value.', 'vireo-analytics' ),
					],
				]
			),
			'execute_callback'  => [ $this, 'exec_events' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		wp_register_ability( 'vireo-analytics/get-post-stats', [
			'label'             => __( 'Get stats for a post', 'vireo-analytics' ),
			'description'       => __( 'Lifetime and date-range pageviews/visitors plus a daily series for a single post or page.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema(
				$range_props + [
					'post_id' => [
						'type'        => 'integer',
						'description' => __( 'The post or page ID to report on.', 'vireo-analytics' ),
					],
				],
				[ 'post_id' ]
			),
			'execute_callback'  => [ $this, 'exec_post' ],
			'permission_callback' => $permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );

		// Goals — Pro. Permission check folds in the Pro gate, so the ability is
		// registered everywhere but only executes when Pro is active.
		wp_register_ability( 'vireo-analytics/get-goals', [
			'label'             => __( 'Get goal completions (Pro)', 'vireo-analytics' ),
			'description'       => __( 'Conversion goals with completion counts and total value for a date range. Requires Vireo Analytics Pro.', 'vireo-analytics' ),
			'category'          => self::CATEGORY,
			'input_schema'      => $this->input_schema( $range_props ),
			'execute_callback'  => [ $this, 'exec_goals' ],
			'permission_callback' => $pro_permission,
			'meta'              => [ 'annotations' => self::READ_ANNOTATIONS, 'show_in_rest' => true ],
		] );
	}

	// ---------------------------------------------------------------------
	// Permission
	// ---------------------------------------------------------------------

	/**
	 * Same capability gate as the dashboard and REST API.
	 *
	 * We deliberately do NOT reuse the REST `vireo_rest_permission_callback`
	 * filter here: that filter is documented to receive a WP_REST_Request as its
	 * second argument, and abilities only have an input array to offer. Handing a
	 * different type to existing filter callbacks would break them. The capability
	 * is the real gate, and abilities that need narrowing can use the dedicated
	 * `vireo_abilities_permission_callback` filter (default-only narrowing).
	 *
	 * @param array<string, mixed> $input
	 */
	public function permission_check( $input ): bool {
		$default = current_user_can( Installer::CAPABILITY );
		if ( ! $default ) {
			return false;
		}
		return (bool) apply_filters( 'vireo_abilities_permission_callback', $default, $input );
	}

	/**
	 * Pro-gated permission: baseline capability plus an active Pro license. The
	 * `vireo_pro_is_active` filter is only registered by the Pro loader, so the
	 * Free build always denies.
	 *
	 * @param array<string, mixed> $input
	 */
	public function pro_permission_check( $input ): bool {
		if ( ! $this->permission_check( $input ) ) {
			return false;
		}
		return (bool) apply_filters( 'vireo_pro_is_active', false );
	}

	// ---------------------------------------------------------------------
	// Execute callbacks
	// ---------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, int>|\WP_Error
	 */
	public function exec_totals( $input ) {
		[ $start, $end ] = $this->resolve_range( $input );

		$hero = Dashboard::instance()->get_hero_stats( $start, $end, false );
		return [
			'pageviews' => (int) $hero['pageviews'],
			'visitors'  => (int) $hero['visitors'],
			'days'      => (int) $hero['days'],
			'avg_daily' => (int) $hero['avg_daily'],
		];
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_daily( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
		return Dashboard::instance()->get_chart_data( $start, $end );
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_top_pages( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
		$limit = $this->resolve_limit( $input, 10 );

		$out = [];
		foreach ( Dashboard::instance()->get_top_pages( $start, $end, $limit, false ) as $r ) {
			$out[] = [
				'post_id'   => (int) $r['post_id'],
				'path'      => (string) $r['path'],
				'title'     => (string) $r['title'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_top_referrers( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
		$limit = $this->resolve_limit( $input, 10 );

		$out = [];
		foreach ( Dashboard::instance()->get_top_referrers( $start, $end, $limit, false ) as $r ) {
			$out[] = [
				'url'       => (string) $r['host'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_countries( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
		$limit = $this->resolve_limit( $input, 20 );

		$out = [];
		foreach ( Dashboard::instance()->get_countries( $start, $end, $limit, false ) as $r ) {
			$out[] = [
				'code'      => (string) $r['code'],
				'name'      => (string) $r['name'],
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_devices( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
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

		return [
			'browsers'     => $project( $devices['browsers'] ?? [] ),
			'os'           => $project( $devices['os'] ?? [] ),
			'device_types' => $project( $devices['devices'] ?? [] ),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function exec_events( $input ): array {
		[ $start, $end ] = $this->resolve_range( $input );
		$limit = $this->resolve_limit( $input, 10 );
		$name  = isset( $input['name'] ) ? sanitize_key( (string) $input['name'] ) : '';

		return '' !== $name
			? Events::events_by_value( $start, $end, $name, $limit )
			: Events::top_events( $start, $end, $limit );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_post( $input ) {
		[ $start, $end ] = $this->resolve_range( $input );

		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return new \WP_Error( 'vireo_ability_not_found', __( 'Post not found.', 'vireo-analytics' ) );
		}

		$detail = Post_Detail::instance();
		return [
			'post_id'  => $post_id,
			'lifetime' => $detail->get_lifetime_stats( $post_id ),
			'period'   => $detail->get_period_totals( $post_id, $start, $end ),
			'daily'    => $detail->get_daily_series( $post_id, $start, $end ),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function exec_goals( $input ) {
		[ $start, $end ] = $this->resolve_range( $input );

		$cls = '\\VireoAnalytics\\Pro\\Goals';
		if ( ! class_exists( $cls ) ) {
			return new \WP_Error( 'vireo_ability_unavailable', __( 'Goals feature unavailable.', 'vireo-analytics' ) );
		}

		$goals       = $cls::all_goals();
		$range_stats = $cls::completions_in_range( $start, $end );

		$out = [];
		foreach ( $goals as $g ) {
			$gid   = (int) $g->id;
			$stats = $range_stats[ $gid ] ?? [ 'completions' => 0, 'unique_completions' => 0, 'total_value' => 0.0 ];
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
		return $out;
	}

	// ---------------------------------------------------------------------
	// Input helpers
	// ---------------------------------------------------------------------

	/**
	 * Wrap a set of property definitions into an object input schema.
	 *
	 * The top-level `default` of an empty object is what lets clients call an
	 * ability with no input at all: the Abilities API runs `normalize_input()`
	 * which returns this default when input is null, and an empty object then
	 * validates cleanly against a schema whose properties are all optional. Without
	 * it, a no-argument call would fail input validation before reaching the
	 * execute callback — defeating the "dates optional" defaults.
	 *
	 * @param array<string, array<string, mixed>> $properties
	 * @param array<int, string>                  $required
	 * @return array<string, mixed>
	 */
	private function input_schema( array $properties, array $required = [] ): array {
		$schema = [
			'type'       => 'object',
			'properties' => $properties,
			'default'    => [],
		];
		if ( ! empty( $required ) ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * Shared start/end schema fragment. Both optional — callers that omit them
	 * get the last 30 days.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function range_schema_props(): array {
		return [
			'start' => [
				'type'        => 'string',
				'format'      => 'date',
				'description' => __( 'Start date (YYYY-MM-DD). Defaults to 30 days ago.', 'vireo-analytics' ),
			],
			'end'   => [
				'type'        => 'string',
				'format'      => 'date',
				'description' => __( 'End date (YYYY-MM-DD). Defaults to today.', 'vireo-analytics' ),
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function limit_schema_prop( int $default ): array {
		return [
			'limit' => [
				'type'        => 'integer',
				'default'     => $default,
				'minimum'     => 1,
				'maximum'     => 100,
				'description' => __( 'Maximum number of rows to return (1-100).', 'vireo-analytics' ),
			],
		];
	}

	/**
	 * Resolve a validated, clamped [start, end] pair from ability input. Missing
	 * dates default to the last 30 days in the site timezone. Out-of-range dates
	 * are clamped to the 2-year lookback window and to today, mirroring the REST
	 * API so the two surfaces never disagree.
	 *
	 * @param array<string, mixed> $input
	 * @return array{0:string,1:string}
	 */
	private function resolve_range( array $input ): array {
		$today = vireo_site_date();

		$end   = $this->clamp_date( isset( $input['end'] ) ? (string) $input['end'] : '', $today );
		$start = $this->clamp_date( isset( $input['start'] ) ? (string) $input['start'] : '', $today );

		if ( '' === $end ) {
			$end = $today;
		}
		if ( '' === $start ) {
			$start = ( new \DateTimeImmutable( $end ) )->modify( '-29 days' )->format( 'Y-m-d' );
			$start = $this->clamp_date( $start, $today );
		}

		// Guarantee start <= end.
		if ( strcmp( $start, $end ) > 0 ) {
			$start = $end;
		}

		return [ $start, $end ];
	}

	/**
	 * Validate a YYYY-MM-DD string and clamp it to [today - MAX_RANGE_DAYS, today].
	 * Returns '' for anything that isn't a valid date so callers can apply a default.
	 */
	private function clamp_date( string $value, string $today ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		$tz     = new \DateTimeZone( 'UTC' );
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value, $tz );
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return '';
		}
		$todayObj = \DateTimeImmutable::createFromFormat( 'Y-m-d', $today, $tz );
		if ( ! $todayObj instanceof \DateTimeImmutable ) {
			return $value;
		}
		$min = $todayObj->modify( '-' . self::MAX_RANGE_DAYS . ' days' );
		if ( $parsed < $min ) {
			return $min->format( 'Y-m-d' );
		}
		if ( $parsed > $todayObj ) {
			return $todayObj->format( 'Y-m-d' );
		}
		return $value;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function resolve_limit( array $input, int $default ): int {
		$n = isset( $input['limit'] ) ? (int) $input['limit'] : $default;
		if ( $n < 1 ) {
			return 1;
		}
		if ( $n > 100 ) {
			return 100;
		}
		return $n;
	}
}
