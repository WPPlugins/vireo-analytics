<?php
/**
 * Custom events — data layer and PHP-side helper.
 *
 * Writes land via Collector::append_event() (same buffer as pageviews).
 * The Aggregator folds `e` lines into `wp_la_event_stats`. This class owns
 * the read side (dashboard queries, REST wrapper helpers) plus the
 * `vireo_track_event()` public function for PHP-side firing.
 *
 * Bracketed namespaces are used here so we can declare both the namespaced
 * class and the global-namespace `vireo_track_event()` helper in a single file.
 */

namespace VireoAnalytics {

	defined( 'ABSPATH' ) || exit;

	final class Events {

		/**
		 * Reader-facing name for an event Vireo records itself. Anything else
		 * is a name a developer chose, so it comes back as it is.
		 */
		public static function label( string $name ): string {
			switch ( $name ) {
				case 'form_submit':
					return __( 'Form submits', 'vireo-analytics' );
				case 'outbound':
					return __( 'Outbound link clicks', 'vireo-analytics' );
				case 'download':
					return __( 'File downloads', 'vireo-analytics' );
				case 'mailto_click':
					return __( 'Email link clicks', 'vireo-analytics' );
				case 'tel_click':
					return __( 'Phone link clicks', 'vireo-analytics' );
			}
			return $name;
		}

		/**
		 * Top events for a date range, grouped by event_name. Each row is the
		 * sum of counts across all values for that event name.
		 *
		 * @return array<int, array{name:string, count:int, unique_count:int}>
		 */
		public static function top_events( string $start, string $end, int $limit = 10 ): array {
			global $wpdb;
			$table = Sites::table( 'event_stats' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, callers transient-cache
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT event_name AS name,
					        SUM(count) AS count,
					        SUM(unique_count) AS unique_count
					 FROM %i
					 WHERE date BETWEEN %s AND %s
					 GROUP BY event_name
					 ORDER BY count DESC
					 LIMIT %d',
					$table,
					$start,
					$end,
					max( 1, min( 100, $limit ) )
				),
				ARRAY_A
			);

			$out = [];
			foreach ( (array) $rows as $r ) {
				$out[] = [
					'name'         => (string) $r['name'],
					'count'        => (int) $r['count'],
					'unique_count' => (int) $r['unique_count'],
				];
			}
			return $out;
		}

		/**
		 * Events for a specific name, grouped by value. Used when a user clicks
		 * through from the top-events list into a single event's breakdown.
		 *
		 * @return array<int, array{name:string, value:string, count:int, unique_count:int}>
		 */
		public static function events_by_value( string $start, string $end, string $name, int $limit = 10 ): array {
			global $wpdb;
			$table = Sites::table( 'event_stats' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- aggregator output, callers transient-cache
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT event_name AS name, event_value AS value,
					        SUM(count) AS count,
					        SUM(unique_count) AS unique_count
					 FROM %i
					 WHERE date BETWEEN %s AND %s AND event_name = %s
					 GROUP BY event_name, event_value
					 ORDER BY count DESC
					 LIMIT %d',
					$table,
					$start,
					$end,
					$name,
					max( 1, min( 100, $limit ) )
				),
				ARRAY_A
			);

			$out = [];
			foreach ( (array) $rows as $r ) {
				$out[] = [
					'name'         => (string) $r['name'],
					'value'        => (string) $r['value'],
					'count'        => (int) $r['count'],
					'unique_count' => (int) $r['unique_count'],
				];
			}
			return $out;
		}
	}
}

namespace {

	/**
	 * Public helper for PHP-side event tracking.
	 *
	 * Example:
	 *     vireo_track_event( 'newsletter_signup', 'footer_form' );
	 *     add_action( 'woocommerce_checkout_order_processed', function ( $order_id ) {
	 *         vireo_track_event( 'order_complete', (string) $order_id );
	 *     } );
	 *
	 * Sanitizes `name` to a-z0-9_-, truncates to 100 chars. `value` is optional,
	 * truncated to 100 chars. Writes directly to the buffer — same <5ms budget
	 * as the JS path. Returns false on invalid input.
	 *
	 * Called from WP-Cron, WP-CLI or an Action Scheduler job, the request is the
	 * site's own and not a visitor's, so the event is counted with no visitor.
	 * Conversion tools that queue their deliveries call this from there, and
	 * hashing those requests filed every queued event under the server's own
	 * one or two hashes: a begin_checkout fired over a hundred times a day
	 * showed two unique visitors.
	 *
	 * Any request that has begun an Action Scheduler job is a queue runner, so
	 * it counts as background for the rest of the request. Matching begins
	 * against completions would undercount: Action Scheduler can fire
	 * failed_execution with no begin_execute (a before_execute hook throws),
	 * or both after_execute and failed_execution for one job (marking it
	 * complete throws), and the next job in the batch would then be hashed.
	 */
	function vireo_track_event( string $name, string $value = '' ): bool {
		$name = strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $name ) );
		$name = substr( $name, 0, 100 );
		if ( '' === $name ) {
			return false;
		}

		$value = substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value ), 0, 100 );

		$background = ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'did_action' ) && did_action( 'action_scheduler_begin_execute' ) > 0 );

		$visitor_hash = '';
		if ( ! $background && function_exists( 'vireo_get_client_ip' ) && class_exists( \VireoAnalytics\Salt_Manager::class ) ) {
			$ip = vireo_get_client_ip();
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
				? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
				: '';
			if ( '' !== $ip ) {
				$bundle = \VireoAnalytics\Salt_Manager::instance()->get_salts();
				$salt   = (string) ( $bundle['current'] ?? '' );
				if ( '' !== $salt ) {
					$visitor_hash = \VireoAnalytics\Salt_Manager::hash_with_salt( $ip, $ua, $salt );
				}
			}
		}

		$ok = \VireoAnalytics\Collector::append_event(
			[
				'ts'           => time(),
				'name'         => $name,
				'value'        => $value,
				'visitor_hash' => $visitor_hash,
			]
		);

		// The beacon runs the goal matcher on every event it collects; events
		// recorded here never pass through the beacon, so an event goal on
		// one of them (form_success included) would otherwise stay at zero.
		if ( function_exists( 'vireo_match_goals' ) ) {
			vireo_match_goals( [ 'kind' => 'event', 'ts' => time(), 'visitor_hash' => $visitor_hash, 'name' => $name ] );
		}

		return $ok;
	}
}
