<?php
/**
 * Public report shortcodes and the shortcode text the builder emits.
 *
 * Only aggregates a visitor could already see are offered: a post's own
 * count, popular posts, site totals and referrer hosts. Site-wide numbers
 * follow the same switch and author rule as [vireo_views global="yes"].
 * Nothing here records anything, and nothing carries a visitor, an IP or an
 * admin-only report.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Report_Shortcodes {

	public const REFERRER_PERIODS    = [ '7', '30', '90' ];
	public const REFERRER_CATEGORIES = [ 'all', 'search', 'social', 'ai', 'email', 'referral' ];
	public const SITE_PERIODS        = [ 'today', '7', '30', '90', 'all' ];
	public const METRICS             = [ 'visitors', 'pageviews' ];
	public const DISPLAYS            = [ 'list', 'thumbnails' ];

	public const MAX_NUMBER      = 20;
	public const MAX_LABEL       = 80;
	public const MIN_REFERRER_PV = 3;

	public const REGISTERED_TAG = 'vireo_report';
	public const CACHE_TTL      = 300;

	private const REFERRER_FETCH   = 40;
	private const BUILT_IN         = [ 'popular_posts', 'post_views', 'site_visitors', 'top_referrers' ];
	private const OPTION_TYPES     = [ 'select', 'number', 'text', 'checkbox' ];
	private const RESERVED_OPTIONS = [ 'id', 'label', 'report', 'action', 'nonce' ];

	public static function boot(): void {
		add_action( 'init', [ self::class, 'register' ] );
	}

	public static function register(): void {
		wp_register_style( 'vireo-reports', VIREO_URL . 'assets/css/reports.css', [], VIREO_VERSION );
		add_shortcode( 'vireo_top_referrers', [ self::class, 'referrers_shortcode' ] );
		add_shortcode( self::REGISTERED_TAG, [ self::class, 'registered_shortcode' ] );
	}

	/**
	 * Reports added through the `vireo_shortcode_reports` filter, validated.
	 *
	 * A report is kept only if it declares itself aggregate and non-personal
	 * and both callbacks can be called. It renders on a public page only when
	 * it also sets `public` and the Public counters setting is on.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function registered(): array {
		/**
		 * Filter: vireo_shortcode_reports
		 *
		 * Add reports to Vireo Analytics > Shortcodes. Keyed by report id
		 * (lowercase letters, numbers, dashes, underscores; built-in ids are
		 * refused). Each value:
		 *
		 *   label       string    Name in the report list.
		 *   description string    Optional help text.
		 *   aggregate   true      Required. The report returns only aggregate,
		 *                         non-personal totals: no visitor, IP, session
		 *                         or admin-only data. Reports without it are dropped.
		 *   public      bool      Optional, default false. Must be true for the
		 *                         shortcode to render for visitors, and then
		 *                         only while Public counters is on.
		 *   options     array     Optional, option key => definition:
		 *                         type (select|number|text|checkbox), label,
		 *                         default, choices (select: value => label),
		 *                         min and max (number).
		 *   render      callable  function ( array $atts ): string, the front-end
		 *                         HTML. $atts holds each option, already sanitised.
		 *   preview     callable  function ( array $atts ): string, the HTML shown
		 *                         in the builder. Admin-only, runs for Administrators.
		 *
		 * Output is passed through wp_kses_post() and cached for CACHE_TTL
		 * seconds per report and option set.
		 */
		$raw = apply_filters( 'vireo_shortcode_reports', [] );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $key => $def ) {
			$id = sanitize_key( (string) $key );
			if ( '' === $id || in_array( $id, self::BUILT_IN, true ) || ! is_array( $def ) ) {
				continue;
			}
			if ( true !== ( $def['aggregate'] ?? false ) || ! is_string( $def['label'] ?? null ) || '' === trim( $def['label'] ) ) {
				continue;
			}
			if ( ! is_callable( $def['render'] ?? null ) || ! is_callable( $def['preview'] ?? null ) ) {
				continue;
			}

			$options = self::clean_options( $def['options'] ?? [] );

			$out[ $id ] = [
				'label'          => wp_strip_all_tags( $def['label'] ),
				'description'    => is_string( $def['description'] ?? null ) ? wp_strip_all_tags( $def['description'] ) : '',
				'needs_counters' => true,
				'public'         => true === ( $def['public'] ?? false ),
				'custom'         => true,
				'options'        => $options,
				'fields'         => array_merge( array_map( static fn( $k ) => 'r:' . $id . ':' . $k, array_keys( $options ) ), [ 'label' ] ),
				'render'         => $def['render'],
				'preview'        => $def['preview'],
			];
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<string,array<string,mixed>>
	 */
	private static function clean_options( $raw ): array {
		$options = [];
		if ( ! is_array( $raw ) ) {
			return $options;
		}
		foreach ( $raw as $key => $def ) {
			$k = sanitize_key( (string) $key );
			if ( '' === $k || in_array( $k, self::RESERVED_OPTIONS, true ) || ! is_array( $def ) ) {
				continue;
			}
			$type = is_string( $def['type'] ?? null ) ? $def['type'] : 'text';
			if ( ! in_array( $type, self::OPTION_TYPES, true ) ) {
				continue;
			}
			$clean = [
				'type'    => $type,
				'label'   => is_string( $def['label'] ?? null ) ? wp_strip_all_tags( $def['label'] ) : $k,
				'default' => is_scalar( $def['default'] ?? null ) ? (string) $def['default'] : '',
			];
			if ( 'select' === $type ) {
				$choices = [];
				foreach ( (array) ( $def['choices'] ?? [] ) as $value => $text ) {
					if ( is_scalar( $text ) ) {
						$choices[ (string) $value ] = wp_strip_all_tags( (string) $text );
					}
				}
				if ( empty( $choices ) ) {
					continue;
				}
				$clean['choices'] = $choices;
				if ( ! isset( $choices[ $clean['default'] ] ) ) {
					$clean['default'] = (string) array_key_first( $choices );
				}
			} elseif ( 'number' === $type ) {
				$clean['min']     = isset( $def['min'] ) && is_numeric( $def['min'] ) ? (int) $def['min'] : 0;
				$clean['max']     = isset( $def['max'] ) && is_numeric( $def['max'] ) ? max( $clean['min'], (int) $def['max'] ) : max( $clean['min'], 100 );
				$clean['default'] = (string) max( $clean['min'], min( $clean['max'], (int) $clean['default'] ) );
			} elseif ( 'checkbox' === $type ) {
				$clean['default'] = 'yes' === $clean['default'] ? 'yes' : 'no';
			} else {
				$clean['default'] = self::sanitize_label( $clean['default'] );
			}
			$options[ $k ] = $clean;
		}
		return $options;
	}

	/**
	 * Option values for a registered report, from its definitions only.
	 *
	 * @param array<string,array<string,mixed>> $options
	 * @param array<string,mixed>               $raw
	 * @return array<string,string>
	 */
	public static function normalize_registered_atts( array $options, array $raw ): array {
		$out = [];
		foreach ( $options as $key => $def ) {
			$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : $def['default'];
			switch ( $def['type'] ) {
				case 'select':
					$value = isset( $def['choices'][ $value ] ) ? $value : $def['default'];
					break;
				case 'number':
					$value = is_numeric( $value ) ? (string) max( $def['min'], min( $def['max'], (int) $value ) ) : $def['default'];
					break;
				case 'checkbox':
					$value = 'yes' === $value ? 'yes' : 'no';
					break;
				default:
					$value = self::sanitize_label( $value );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $raw
	 */
	public static function build_registered_shortcode( string $id, array $raw ): string {
		$reports = self::registered();
		if ( ! isset( $reports[ $id ] ) ) {
			return '';
		}
		$parts = [ 'id' => $id ] + self::normalize_registered_atts( $reports[ $id ]['options'], $raw );
		$label = self::sanitize_label( $raw['label'] ?? '' );
		if ( '' !== $label ) {
			$parts['label'] = $label;
		}
		$out = '[' . self::REGISTERED_TAG;
		foreach ( $parts as $key => $value ) {
			$out .= ' ' . $key . '="' . $value . '"';
		}
		return $out . ']';
	}

	/**
	 * Run a registered report's callback and return safe HTML.
	 *
	 * @param array<string,string> $atts
	 */
	public static function run_callback( callable $callback, array $atts ): string {
		$html = call_user_func( $callback, $atts );
		return is_string( $html ) ? wp_kses_post( $html ) : '';
	}

	/**
	 * [vireo_report id="..." option="..." label=""]
	 *
	 * @param array<string,string>|string $atts
	 */
	public static function registered_shortcode( $atts ): string {
		$atts    = is_array( $atts ) ? $atts : [];
		$id      = sanitize_key( (string) ( $atts['id'] ?? '' ) );
		$reports = self::registered();
		if ( ! isset( $reports[ $id ] ) || ! $reports[ $id ]['public'] ) {
			return '';
		}
		if ( ! Popular_Posts::wide_counters_allowed( (int) get_the_ID() ) ) {
			return '';
		}

		$clean = self::normalize_registered_atts( $reports[ $id ]['options'], $atts );
		$key   = 'vireo_sc_' . md5( $id . wp_json_encode( $clean ) . '|' . Dashboard::cache_generation() );
		$html  = get_transient( $key );
		if ( ! is_string( $html ) ) {
			$html = self::run_callback( $reports[ $id ]['render'], $clean );
			set_transient( $key, $html, self::CACHE_TTL );
		}
		return self::with_label( $html, self::sanitize_label( $atts['label'] ?? '' ) );
	}

	// ---------------------------------------------------------------------
	// Pure helpers
	// ---------------------------------------------------------------------

	/**
	 * A caption has to survive both a shortcode attribute and the page: no
	 * markup, no quotes or brackets that would end the attribute early.
	 *
	 * @param mixed $raw
	 */
	public static function sanitize_label( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$label = wp_strip_all_tags( (string) $raw );
		$label = str_replace( [ '"', '[', ']', '<', '>', '\\' ], '', $label );
		$label = (string) preg_replace( '/[\x00-\x1F\x7F\s]+/u', ' ', $label );
		$label = trim( $label );
		return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::MAX_LABEL ) : substr( $label, 0, self::MAX_LABEL );
	}

	public static function with_label( string $html, string $label, bool $inline = false ): string {
		if ( '' === $html || '' === $label ) {
			return $html;
		}
		wp_enqueue_style( 'vireo-reports' );
		if ( $inline ) {
			return '<span class="vireo-report vireo-report--inline"><span class="vireo-report__label">' . esc_html( $label ) . '</span> ' . $html . '</span>';
		}
		return '<div class="vireo-report"><p class="vireo-report__label">' . esc_html( $label ) . '</p>' . $html . '</div>';
	}

	/**
	 * @param array<string,mixed> $raw
	 * @return array{number:int,period:string,category:string}
	 */
	public static function normalize_referrer_atts( array $raw ): array {
		$number = isset( $raw['number'] ) && is_numeric( $raw['number'] ) ? (int) $raw['number'] : 5;

		$period = isset( $raw['period'] ) && is_scalar( $raw['period'] ) ? (string) $raw['period'] : '30';
		if ( ! in_array( $period, self::REFERRER_PERIODS, true ) ) {
			$period = '30';
		}

		$category = isset( $raw['category'] ) && is_scalar( $raw['category'] ) ? strtolower( trim( (string) $raw['category'] ) ) : 'all';
		if ( ! in_array( $category, self::REFERRER_CATEGORIES, true ) ) {
			$category = 'all';
		}

		return [
			'number'   => max( 1, min( self::MAX_NUMBER, $number ) ),
			'period'   => $period,
			'category' => $category,
		];
	}

	/**
	 * @param array<int,array<string,mixed>> $rows host, pageviews and suspect, best first.
	 * @return array<int,array{host:string,pageviews:int}>
	 */
	public static function shape_referrers( array $rows, string $category, int $number ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$host = (string) ( $row['host'] ?? '' );
			$pv   = (int) ( $row['pageviews'] ?? 0 );
			if ( '' === $host || $pv < self::MIN_REFERRER_PV || ! Referrer_Spam::is_public_referrer( $row ) ) {
				continue;
			}
			if ( 'all' !== $category ) {
				$info = vireo_classify_source( $host );
				if ( ( $info['type'] ?? '' ) !== $category ) {
					continue;
				}
			}
			$out[] = [
				'host'      => $host,
				'pageviews' => $pv,
			];
			if ( count( $out ) >= $number ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The shortcode for a report and raw option values, from allowed values
	 * only, so it is safe to show, copy and run.
	 *
	 * @param array<string,mixed> $raw
	 * @param string[]|null       $allowed_types Post types a visitor may see listed.
	 */
	public static function build_shortcode( string $report, array $raw, ?array $allowed_types = null ): string {
		$label = self::sanitize_label( $raw['label'] ?? '' );

		if ( ! in_array( $report, self::BUILT_IN, true ) ) {
			return self::build_registered_shortcode( $report, $raw );
		}

		switch ( $report ) {
			case 'popular_posts':
				$a     = Popular_Posts::normalize_atts( $raw, $allowed_types ?? Popular_Posts::allowed_types() );
				$parts = [
					'number'     => (string) $a['number'],
					'period'     => $a['period'],
					'display'    => $a['display'],
					'show_views' => $a['show_views'] ? 'yes' : 'no',
				];
				$tag   = 'vireo_popular_posts';
				break;

			case 'post_views':
				$period  = isset( $raw['period'] ) && is_scalar( $raw['period'] ) ? (string) $raw['period'] : 'all';
				$post_id = isset( $raw['post_id'] ) && is_scalar( $raw['post_id'] ) ? absint( $raw['post_id'] ) : 0;
				$parts   = [];
				if ( $post_id > 0 ) {
					$parts['post_id'] = (string) $post_id;
				}
				$parts['period'] = in_array( $period, Popular_Posts::PERIODS, true ) ? $period : 'all';
				$tag             = 'vireo_views';
				break;

			case 'site_visitors':
				$period = isset( $raw['period'] ) && is_scalar( $raw['period'] ) ? (string) $raw['period'] : '30';
				$period = in_array( $period, self::SITE_PERIODS, true ) ? $period : '30';
				$metric = isset( $raw['metric'] ) && is_scalar( $raw['metric'] ) ? strtolower( (string) $raw['metric'] ) : 'visitors';
				$parts  = [
					'global' => 'yes',
					'metric' => in_array( $metric, self::METRICS, true ) ? $metric : 'visitors',
				];
				if ( 'all' !== $period ) {
					$parts['days'] = 'today' === $period ? '0' : $period;
				}
				$tag = 'vireo_views';
				break;

			case 'top_referrers':
				$a     = self::normalize_referrer_atts( $raw );
				$parts = [
					'number'   => (string) $a['number'],
					'period'   => $a['period'],
					'category' => $a['category'],
				];
				$tag   = 'vireo_top_referrers';
				break;

			default:
				return '';
		}

		if ( '' !== $label ) {
			$parts['label'] = $label;
		}

		$out = '[' . $tag;
		foreach ( $parts as $key => $value ) {
			$out .= ' ' . $key . '="' . $value . '"';
		}
		return $out . ']';
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	/**
	 * [vireo_top_referrers number="5" period="30" category="all" label=""]
	 *
	 * @param array<string,string>|string $atts
	 */
	public static function referrers_shortcode( $atts ): string {
		$atts = is_array( $atts ) ? $atts : [];
		if ( ! Popular_Posts::wide_counters_allowed( (int) get_the_ID() ) ) {
			return '';
		}
		$a = self::normalize_referrer_atts( $atts );
		return self::with_label( self::render_referrers( $a ), self::sanitize_label( $atts['label'] ?? '' ) );
	}

	/**
	 * @param array{number:int,period:string,category:string} $atts Normalised.
	 */
	public static function render_referrers( array $atts ): string {
		$range = Popular_Posts::period_range( $atts['period'], vireo_bucket_date() );
		if ( null === $range ) {
			return '';
		}

		// Dashboard caches this per range in a transient, so a list in a
		// sidebar is one query a cache period, not one a page view.
		$rows  = Dashboard::instance()->get_top_referrers( $range[0], $range[1], self::REFERRER_FETCH );
		$items = self::shape_referrers( $rows, $atts['category'], $atts['number'] );
		if ( empty( $items ) ) {
			return '';
		}

		wp_enqueue_style( 'vireo-reports' );

		$html = '<div class="vireo-top-referrers"><ol class="vireo-top-referrers__list">';
		foreach ( $items as $item ) {
			$html .= '<li class="vireo-top-referrers__item"><span class="vireo-top-referrers__host">' . esc_html( $item['host'] ) . '</span> '
				. '<span class="vireo-top-referrers__views">' . esc_html( Popular_Posts::views_label( $item['pageviews'] ) ) . '</span></li>';
		}
		return $html . '</ol></div>';
	}
}
