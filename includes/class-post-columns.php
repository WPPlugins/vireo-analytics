<?php
/**
 * "Views" column on the posts + pages list tables.
 *
 * Covers the last 30 days by default, or the range picked in Settings. Loads
 * the totals in a single batched query keyed on the visible posts, so opening
 * the list table stays cheap regardless of post count.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Post_Columns {

	/** Ranges offered in Settings, in days; 0 is all time. */
	public const RANGES = [ 7, 30, 90, 0 ];

	public const DEFAULT_DAYS = 30;

	private static ?self $instance = null;

	/** @var array<int,int>|null post_id => pageviews in range */
	private ?array $pageview_cache = null;

	/** @var array<int,int> post_id => approved comments in range */
	private array $comment_cache = [];

	/**
	 * Days the column covers; 0 is all time.
	 */
	public static function days(): int {
		$days = (int) ( vireo_get_settings()['posts_column_days'] ?? self::DEFAULT_DAYS );
		/**
		 * Filters how many days the Views column on the posts and pages lists covers.
		 *
		 * @param int $days Days; 0 counts all time.
		 */
		return max( 0, (int) apply_filters( 'vireo_posts_column_days', $days ) );
	}

	/**
	 * First site day in the range, or null for all time.
	 */
	public static function start_date( int $days ): ?string {
		return $days > 0 ? vireo_bucket_date( time() - $days * DAY_IN_SECONDS ) : null;
	}

	public static function column_label( int $days ): string {
		if ( 0 === $days ) {
			return __( 'Views (all time)', 'vireo-analytics' );
		}
		/* translators: %d: number of days the view count covers */
		return sprintf( __( 'Views (%dd)', 'vireo-analytics' ), $days );
	}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'manage_posts_columns', [ $this, 'add_column' ] );
		add_filter( 'manage_pages_columns', [ $this, 'add_column' ] );
		add_action( 'manage_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
		add_action( 'manage_pages_custom_column', [ $this, 'render_column' ], 10, 2 );

		// Register the column as sortable for every public post type that uses
		// the posts list table. Hooking on `admin_init` lets us pick up custom
		// post types registered by themes/plugins too.
		add_action( 'admin_init', [ $this, 'register_sortable_columns' ] );

		// Translate `orderby=va_pageviews` into a SQL ORDER BY against the
		// totals for the column's range in va_post_stats.
		add_filter( 'posts_clauses', [ $this, 'apply_pageviews_order' ], 10, 2 );

		add_action( 'admin_enqueue_scripts', [ $this, 'column_styles' ] );
	}

	public function column_styles( $hook ): void {
		if ( 'edit.php' === $hook ) {
			wp_add_inline_style( 'list-tables', '.column-va_views .va-col-sub{display:block;color:#646970;font-size:12px;line-height:1.5}' );
		}
	}

	/**
	 * Register `va_views` as a sortable column on every list table that shows
	 * it. Hooked on admin_init so custom post types (which are registered
	 * after plugins_loaded) are covered too.
	 */
	public function register_sortable_columns(): void {
		foreach ( get_post_types( [ 'show_ui' => true ], 'names' ) as $pt ) {
			add_filter( "manage_edit-{$pt}_sortable_columns", [ $this, 'mark_sortable' ] );
		}
	}

	/**
	 * @param array<string,string|array{0:string,1:bool}> $sortable
	 * @return array<string,string|array{0:string,1:bool}>
	 */
	public function mark_sortable( $sortable ): array {
		$sortable = (array) $sortable;
		$sortable['va_views'] = 'va_pageviews';
		return $sortable;
	}

	/**
	 * When the user clicks the Views column header, join against
	 * va_post_stats and order by summed pageviews. Runs in admin posts list
	 * only, and only when `orderby=va_pageviews`.
	 *
	 * @param array<string,string> $clauses
	 * @param \WP_Query            $query
	 * @return array<string,string>
	 */
	public function apply_pageviews_order( $clauses, $query ): array {
		$clauses = (array) $clauses;
		if ( ! is_admin() || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return $clauses;
		}
		$orderby = $query->get( 'orderby' );
		if ( 'va_pageviews' !== $orderby ) {
			return $clauses;
		}

		global $wpdb;
		$order = strtoupper( (string) $query->get( 'order' ) );
		$order = 'ASC' === $order ? 'ASC' : 'DESC';

		$stats = Sites::table( 'post_stats' );
		$start = self::start_date( self::days() );

		// LEFT JOIN so posts with zero pageviews still appear (sorted last in DESC).
		// COALESCE turns NULL totals into 0 for stable ordering.
		$totals_sql = null === $start
			? $wpdb->prepare( 'SELECT post_id, SUM(pageviews) AS va_total FROM %i GROUP BY post_id', $stats )
			: $wpdb->prepare( 'SELECT post_id, SUM(pageviews) AS va_total FROM %i WHERE date >= %s GROUP BY post_id', $stats, $start );
		$join_sql   = ' LEFT JOIN (' . $totals_sql . ') va_totals ON va_totals.post_id = ' . $wpdb->posts . '.ID';

		// A viewer limited to their own posts sorts by their own totals only;
		// everyone else's posts count as zero, so the order gives nothing away.
		$author = class_exists( Roles::class ) ? Roles::author_scope() : 0;
		if ( $author > 0 ) {
			$join_sql .= $wpdb->prepare( ' AND ' . $wpdb->posts . '.post_author = %d', $author ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core table name, value bound
		}

		$clauses['join']    = (string) $clauses['join'] . $join_sql;
		$clauses['orderby'] = 'COALESCE(va_totals.va_total, 0) ' . $order . ', ' . $wpdb->posts . '.ID ' . $order;
		return $clauses;
	}

	/**
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function add_column( $columns ): array {
		$columns = (array) $columns;
		$columns['va_views'] = self::column_label( self::days() );
		return $columns;
	}

	public function render_column( $column, $post_id ): void {
		if ( 'va_views' !== $column ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( ! self::may_see( $post_id ) ) {
			echo '<span aria-hidden="true">&ndash;</span>';
			return;
		}
		$views = $this->get_views( $post_id );
		echo esc_html( number_format_i18n( $views ) );

		// Comments over the same range as the views, so the two can be compared.
		$comments = $this->comment_cache[ $post_id ] ?? 0;
		if ( $comments > 0 ) {
			$days = self::days();
			$sub  = Comment_Stats::comments_label( $comments );
			if ( $days > 0 ) {
				// Named with its range, so it isn't read as WordPress's all-time count.
				$sub = sprintf(
					/* translators: 1: comment count with its noun, e.g. "3 comments"; 2: number of days */
					_n( '%1$s in %2$s day', '%1$s in %2$s days', $days, 'vireo-analytics' ),
					$sub,
					number_format_i18n( $days )
				);
			}
			$rate = Comment_Stats::rate( $comments, $views );
			if ( null !== $rate ) {
				$sub .= ' · ' . Comment_Stats::rate_label( $rate );
			}
			echo '<span class="va-col-sub">' . esc_html( $sub ) . '</span>';
		}
	}

	/**
	 * Whether the current viewer may see this post's count. Viewers limited
	 * to their own posts see their own; for everyone else the column is
	 * unchanged.
	 */
	public static function may_see( int $post_id ): bool {
		$author = class_exists( Roles::class ) ? Roles::author_scope() : 0;
		if ( $author <= 0 ) {
			return true;
		}
		$post = get_post( $post_id );
		return $post instanceof \WP_Post && (int) $post->post_author === $author;
	}

	private function get_views( int $post_id ): int {
		if ( null === $this->pageview_cache ) {
			$this->load_cache();
		}
		return $this->pageview_cache[ $post_id ] ?? 0;
	}

	/**
	 * Batch-load pageviews in range for every post in the current query.
	 * Groups by post_id so posts that accumulate rows under multiple paths
	 * (e.g. post slug changed) still show a single total.
	 */
	private function load_cache(): void {
		global $wpdb, $wp_query;
		$this->pageview_cache = [];

		$post_ids = [];
		if ( ! empty( $wp_query->posts ) ) {
			$post_ids = wp_list_pluck( $wp_query->posts, 'ID' );
		}
		if ( empty( $post_ids ) ) {
			return;
		}

		$post_ids = array_values( array_filter( array_map( 'intval', (array) $post_ids ), [ __CLASS__, 'may_see' ] ) );
		if ( empty( $post_ids ) ) {
			return;
		}
		$table    = Sites::table( 'post_stats' );
		$start    = self::start_date( self::days() );

		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$date_sql     = null === $start ? '' : $wpdb->prepare( 'date >= %s AND ', $start );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is %d-only, generated above, and $date_sql is the output of $wpdb->prepare(); sniffer can't trace %i + spread
		$sql = $wpdb->prepare(
			"SELECT post_id, SUM(pageviews) AS total
			 FROM %i
			 WHERE {$date_sql}post_id IN ({$placeholders})
			 GROUP BY post_id",
			$table,
			...$post_ids
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- $sql is the output of $wpdb->prepare() above
		$rows = $wpdb->get_results( $sql );
		foreach ( (array) $rows as $row ) {
			$this->pageview_cache[ (int) $row->post_id ] = (int) $row->total;
		}

		$this->comment_cache = Comment_Stats::counts( $post_ids, $start ?? '1970-01-01', vireo_bucket_date() );
	}
}
