<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * The dashboard for someone who may read the numbers for their own posts
 * only (Roles::OWN_CAPABILITY without Roles::CAPABILITY).
 *
 * It is a separate screen rather than the Overview with parts hidden: the
 * Overview's cards, drill-downs and AJAX handlers all read site-wide tables,
 * and each one stays behind the full capability. This screen reads only
 * va_post_stats joined to the posts this user wrote, so site totals,
 * referrers, countries and devices never reach it. A post's own screen is
 * Post_Detail, which checks authorship itself.
 */
final class Author_Stats {

	public static function render(): void {
		$author = Roles::author_scope();
		if ( $author <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state behind the capability check
		$view = isset( $_GET['view'] ) ? sanitize_key( (string) $_GET['view'] ) : '';
		if ( 'post' === $view ) {
			Post_Detail::instance()->render();
			return;
		}

		// Always this WordPress site: the posts are this site's.
		Sites::switch_to( Sites::MAIN );
		try {
			[ $start, $end, $preset ] = self::range_from_request();

			$va_totals     = self::totals( $start, $end, $author );
			$va_has_posts  = self::has_published_posts( $author );
			$compare_param = '';
			$filters_obj   = null;

			$va_pg_stats_links = true;
			$va_range_args     = [ 'page' => 'vireo-analytics' ];

			include VIREO_DIR . 'templates/dashboard/author-stats.php';
		} finally {
			Sites::restore();
		}
	}

	/**
	 * The range from the URL: a preset, a custom start and end, or the
	 * dashboard's default preset.
	 *
	 * @return array{0:string,1:string,2:string} [start, end, preset]
	 */
	public static function range_from_request(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view state behind the capability check
		$period = isset( $_GET['period'] ) ? sanitize_key( (string) $_GET['period'] ) : '';
		$start  = isset( $_GET['start_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['start_date'] ) ) : '';
		$end    = isset( $_GET['end_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['end_date'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'custom' === $period && Dashboard::valid_date( $start ) && Dashboard::valid_date( $end ) ) {
			if ( strcmp( $end, $start ) < 0 ) {
				[ $start, $end ] = [ $end, $start ];
			}
			return [ $start, $end, 'custom' ];
		}

		$preset = '' !== $period && isset( Dashboard::preset_labels()[ $period ] ) ? $period : Dashboard::default_preset();
		$range  = Dashboard::preset_range( $preset ) ?? Dashboard::preset_range( Dashboard::DEFAULT_PRESET );

		return [ (string) $range['start'], (string) $range['end'], $preset ];
	}

	/**
	 * Whether the author has published anything a reader could visit. An
	 * author with nothing out yet gets a different empty state from one whose
	 * posts had no visits in the range.
	 */
	public static function has_published_posts( int $author ): bool {
		return $author > 0 && (int) count_user_posts( $author, array_values( get_post_types( [ 'public' => true ] ) ), true ) > 0;
	}

	/**
	 * Pageviews, visitors and how many of the author's posts had traffic in
	 * the range. Visitors are summed across days, as everywhere else.
	 *
	 * @return array{pageviews:int,visitors:int,posts:int}
	 */
	public static function totals( string $start, string $end, int $author ): array {
		global $wpdb;

		$empty = [
			'pageviews' => 0,
			'visitors'  => 0,
			'posts'     => 0,
		];
		if ( $author <= 0 || Sites::is_connected() ) {
			return $empty;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one bounded rollup read for an admin screen
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(s.pageviews),0) AS pageviews,
				        COALESCE(SUM(s.visitors),0)  AS visitors,
				        COUNT(DISTINCT s.post_id)    AS posts
				 FROM %i s
				 JOIN %i wp ON wp.ID = s.post_id
				 WHERE s.date BETWEEN %s AND %s AND wp.post_author = %d',
				Sites::table( 'post_stats' ),
				$wpdb->posts,
				$start,
				$end,
				$author
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return $empty;
		}

		return [
			'pageviews' => (int) $row['pageviews'],
			'visitors'  => (int) $row['visitors'],
			'posts'     => (int) $row['posts'],
		];
	}
}
