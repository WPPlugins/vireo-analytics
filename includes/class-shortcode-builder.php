<?php
/**
 * Vireo Analytics > Shortcodes: pick a public report, set its options, see
 * it, copy the shortcode.
 *
 * The page never takes a shortcode from the browser. It sends the options,
 * the server builds the shortcode from allowed values and renders that, so
 * what is previewed is what gets copied.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Shortcode_Builder {

	public const PAGE_SLUG = 'vireo-shortcodes';
	public const ACTION    = 'vireo_shortcode_preview';

	public static function boot(): void {
		add_action( 'admin_menu', [ self::class, 'register_menu' ], 21 );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'ajax_preview' ] );
	}

	public static function register_menu(): void {
		add_submenu_page(
			'vireo-analytics',
			__( 'Report shortcodes', 'vireo-analytics' ),
			__( 'Shortcodes', 'vireo-analytics' ),
			'manage_options',
			self::PAGE_SLUG,
			[ self::class, 'render_page' ]
		);
	}

	/**
	 * Each report: label, what it needs from the Settings switch, and which
	 * option fields apply.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function reports(): array {
		return self::built_in() + Report_Shortcodes::registered();
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private static function built_in(): array {
		return [
			'popular_posts' => [
				'label'          => __( 'Popular posts', 'vireo-analytics' ),
				'description'    => __( 'The most-viewed published posts, as a list or with thumbnails.', 'vireo-analytics' ),
				'needs_counters' => false,
				'fields'         => [ 'number', 'period_posts', 'display', 'show_views', 'label' ],
			],
			'post_views'    => [
				'label'          => __( 'Post view count', 'vireo-analytics' ),
				'description'    => __( 'How many times one post was viewed. Without a post ID it counts the page the shortcode sits on.', 'vireo-analytics' ),
				'needs_counters' => false,
				'fields'         => [ 'post_id', 'period_posts', 'label' ],
			],
			'site_visitors' => [
				'label'          => __( 'Site visitors', 'vireo-analytics' ),
				'description'    => __( 'Visitors or pageviews for the whole site over a period.', 'vireo-analytics' ),
				'needs_counters' => true,
				'fields'         => [ 'metric', 'period_site', 'label' ],
			],
			'top_referrers' => [
				'label'          => __( 'Top referrers', 'vireo-analytics' ),
				'description'    => __( 'The sites and search engines sending the most traffic, optionally for one category.', 'vireo-analytics' ),
				'needs_counters' => true,
				'fields'         => [ 'number', 'period_refs', 'category', 'label' ],
			],
		];
	}

	public static function counters_enabled(): bool {
		return ! empty( vireo_get_settings()['public_counters'] );
	}

	public static function enqueue_assets( $hook ): void {
		if ( 'vireo-analytics_page_' . self::PAGE_SLUG !== (string) $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$ver = static function ( string $file ): string {
			return (string) ( @filemtime( VIREO_DIR . $file ) ?: VIREO_VERSION );
		};

		wp_enqueue_style( 'vireo-popular-posts', VIREO_URL . 'assets/css/popular-posts.css', [], VIREO_VERSION );
		wp_enqueue_style( 'vireo-reports', VIREO_URL . 'assets/css/reports.css', [], $ver( 'assets/css/reports.css' ) );
		wp_enqueue_style( 'vireo-shortcode-builder', VIREO_URL . 'assets/css/shortcode-builder.css', [ 'vireo-reports', CSS_Hash::controls_style() ], $ver( 'assets/css/shortcode-builder.css' ) );
		wp_enqueue_script( 'vireo-shortcode-builder', VIREO_URL . 'assets/js/shortcode-builder.js', [ 'wp-i18n' ], $ver( 'assets/js/shortcode-builder.js' ), true );
		wp_set_script_translations( 'vireo-shortcode-builder', 'vireo-analytics', VIREO_DIR . 'languages' );
		wp_localize_script(
			'vireo-shortcode-builder',
			'vireoShortcodeBuilder',
			[
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'action'          => self::ACTION,
				'nonce'           => wp_create_nonce( self::ACTION ),
				'countersEnabled' => self::counters_enabled(),
			]
		);
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'vireo-analytics' ), 403 );
		}
		include VIREO_DIR . 'templates/admin/shortcode-builder.php';
	}

	public static function ajax_preview(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}

		// Sanitised value by value in build_shortcode(); the keys that matter are fixed.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked above; every value is validated against an allow-list in build_shortcode()
		$raw    = wp_unslash( $_POST );
		$report = isset( $raw['report'] ) && is_scalar( $raw['report'] ) ? sanitize_key( (string) $raw['report'] ) : '';
		if ( ! isset( self::reports()[ $report ] ) ) {
			wp_send_json_error( [ 'message' => 'unknown report' ], 400 );
		}

		$shortcode = Report_Shortcodes::build_shortcode( $report, (array) $raw );
		$reports   = self::reports();
		$def       = $reports[ $report ];
		$custom    = ! empty( $def['custom'] );

		if ( $custom ) {
			$atts = Report_Shortcodes::normalize_registered_atts( $def['options'], (array) $raw );
			$html = Report_Shortcodes::with_label(
				Report_Shortcodes::run_callback( $def['preview'], $atts ),
				Report_Shortcodes::sanitize_label( $raw['label'] ?? '' )
			);
		} else {
			$html = do_shortcode( $shortcode );
		}

		wp_send_json_success(
			[
				'shortcode'    => $shortcode,
				'html'         => $html,
				'needsCounter' => $def['needs_counters'] && ! self::counters_enabled(),
				'notPublic'    => $custom && empty( $def['public'] ),
			]
		);
	}
}
