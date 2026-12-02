<?php
/**
 * Redirects for broken links.
 *
 * Turns a row of the Broken links report into a 301. When Safe Redirect
 * Manager, Redirection or Rank Math's redirections module is active, the
 * redirect is created there so it sits with the site's other redirects.
 * Otherwise Vireo Analytics keeps it in one small option and serves it itself.
 *
 * The option also records every redirect made from the report, whichever
 * plugin holds it, which is what marks a path as fixed.
 */

declare( strict_types=1 );

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Redirects_404 {

	public const OPTION        = 'vireo_404_redirects';
	public const ACTION_ADD    = 'vireo_404_redirect_add';
	public const ACTION_DELETE = 'vireo_404_redirect_delete';
	public const AJAX_SEARCH   = 'vireo_404_target_search';
	public const NONCE         = 'vireo_404_redirect';
	public const NOTICE_ARG    = 'vireo_redirect';
	public const MAX           = 1000;

	/** Engine slug for redirects Vireo Analytics serves itself. */
	public const BUILT_IN = 'vireo';

	/** @var array<string,array{to:string,via:string,at:int}>|null */
	private static ?array $cache = null;

	// ---------------------------------------------------------------------
	// Wiring
	// ---------------------------------------------------------------------

	public static function boot(): void {
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION_ADD, [ self::class, 'handle_add' ] );
			add_action( 'admin_post_' . self::ACTION_DELETE, [ self::class, 'handle_delete' ] );
			add_action( 'wp_ajax_' . self::AJAX_SEARCH, [ self::class, 'ajax_search' ] );
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		// Ahead of canonical redirects and of the 404 tracker (priority 999).
		add_action( 'template_redirect', [ self::class, 'maybe_serve' ], 1 );
	}

	// ---------------------------------------------------------------------
	// Serving
	// ---------------------------------------------------------------------

	/**
	 * Redirect a 404 that has a built-in redirect. The is_404() check comes
	 * first, so every other request pays one function call and no query.
	 */
	public static function maybe_serve(): void {
		if ( ! is_404() ) {
			return;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to a path and looked up as an array key, never output
		$path = Collector::decode_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$key  = self::key( $path );
		if ( '' === $key ) {
			return;
		}

		$all = self::all();
		if ( ! isset( $all[ $key ] ) || self::BUILT_IN !== $all[ $key ]['via'] ) {
			return;
		}

		wp_safe_redirect( self::origin() . $all[ $key ]['to'], 301 );
		exit;
	}

	// ---------------------------------------------------------------------
	// Store
	// ---------------------------------------------------------------------

	/**
	 * @return array<string,array{to:string,via:string,at:int}>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, [] );
			self::$cache = is_array( $stored ) ? $stored : [];
		}
		return self::$cache;
	}

	public static function count(): int {
		return count( self::all() );
	}

	/** The redirect made for a path, or null. */
	public static function find( string $path ): ?array {
		$all = self::all();
		$key = self::key( $path );
		return '' !== $key && isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	private static function save( array $all ): void {
		self::$cache = $all;
		update_option( self::OPTION, $all, false );
	}

	/** Normalised lookup key: decoded path, no query, no trailing slash. */
	public static function key( string $path ): string {
		$path = (string) strtok( $path, '?#' );
		$path = rtrim( $path, '/' );
		if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) ) {
			return '';
		}
		return Collector::clip( $path, 255 );
	}

	// ---------------------------------------------------------------------
	// Targets
	// ---------------------------------------------------------------------

	/** Scheme and host (and port) of this site, no path. */
	public static function origin(): string {
		$parts = wp_parse_url( home_url() );
		$out   = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
		if ( ! empty( $parts['port'] ) ) {
			$out .= ':' . $parts['port'];
		}
		return $out;
	}

	/**
	 * Reduce a typed or picked target to a same-site path (with query), or
	 * return '' when it points anywhere else.
	 */
	public static function normalize_target( string $input ): string {
		$input = trim( $input );
		if ( '' === $input || strlen( $input ) > 2000 || preg_match( '/[\x00-\x1F\x7F\s\\\\]/', $input ) ) {
			return '';
		}

		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $input ) || 0 === strpos( $input, '//' ) ) {
			$parts = wp_parse_url( 0 === strpos( $input, '//' ) ? 'https:' . $input : $input );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ) {
				return '';
			}
			$home = wp_parse_url( home_url() );
			if ( strtolower( (string) $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
				return '';
			}
			$input = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
				. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
		}

		if ( '' === $input || '/' !== $input[0] || 0 === strpos( $input, '//' ) ) {
			return '';
		}
		return $input;
	}

	// ---------------------------------------------------------------------
	// Creating and removing
	// ---------------------------------------------------------------------

	/**
	 * Which plugin holds new redirects: a supported redirect plugin when one is
	 * active, else Vireo Analytics.
	 */
	public static function engine(): string {
		$engine = self::BUILT_IN;
		if ( function_exists( 'srm_create_redirect' ) ) {
			$engine = 'srm';
		} elseif ( class_exists( '\Red_Item' ) && class_exists( '\Red_Group' ) ) {
			$engine = 'redirection';
		} elseif ( class_exists( '\RankMath\Redirections\Redirection' ) && class_exists( '\RankMath\Helper' )
			&& \RankMath\Helper::is_module_active( 'redirections' ) ) {
			$engine = 'rank-math';
		}

		$engine = (string) apply_filters( 'vireo_404_redirect_engine', $engine );
		return in_array( $engine, [ self::BUILT_IN, 'srm', 'redirection', 'rank-math' ], true ) ? $engine : self::BUILT_IN;
	}

	public static function engine_label( string $engine ): string {
		switch ( $engine ) {
			case 'srm':
				return 'Safe Redirect Manager';
			case 'redirection':
				return 'Redirection';
			case 'rank-math':
				return 'Rank Math';
			default:
				return 'Vireo Analytics';
		}
	}

	/**
	 * Create a 301 from a missing path to a same-site target.
	 *
	 * @return array{via:string}|\WP_Error
	 */
	public static function create( string $from, string $target ) {
		$key = self::key( Collector::decode_path( $from ) );
		if ( '' === $key ) {
			return new \WP_Error( 'from' );
		}

		$to = self::normalize_target( $target );
		if ( '' === $to ) {
			return new \WP_Error( 'to' );
		}

		$to_key = self::key( Collector::decode_path( (string) wp_parse_url( $to, PHP_URL_PATH ) ) );
		if ( $to_key === $key ) {
			return new \WP_Error( 'same' );
		}

		$all = self::all();
		if ( self::leads_back_to( $all, $to_key, $key ) ) {
			return new \WP_Error( 'loop' );
		}
		if ( ! isset( $all[ $key ] ) && count( $all ) >= self::MAX ) {
			return new \WP_Error( 'full' );
		}

		$via = self::engine();
		if ( self::BUILT_IN !== $via ) {
			if ( ! self::create_in_plugin( $via, $key, $to ) ) {
				$via = self::BUILT_IN;
			}
		}

		$all[ $key ] = [
			'to'  => $to,
			'via' => $via,
			'at'  => time(),
		];
		self::save( $all );

		return [ 'via' => $via ];
	}

	/**
	 * Whether following the redirects saved here from $start reaches $goal,
	 * however many hops it takes. The walk stops at a path with no redirect,
	 * on a path it has already seen, or after MAX hops.
	 *
	 * @param array<string,array{to:string,via:string,at:int}> $all
	 */
	private static function leads_back_to( array $all, string $start, string $goal ): bool {
		$seen = [];
		$at   = $start;
		for ( $hop = 0; $hop < self::MAX; $hop++ ) {
			if ( $at === $goal ) {
				return true;
			}
			if ( ! isset( $all[ $at ] ) || isset( $seen[ $at ] ) ) {
				return false;
			}
			$seen[ $at ] = true;
			$at          = self::key( Collector::decode_path( (string) wp_parse_url( $all[ $at ]['to'], PHP_URL_PATH ) ) );
		}
		return false;
	}

	/**
	 * Hand the redirect to another plugin through the functions it ships.
	 * Anything unexpected returns false and the caller keeps the redirect.
	 */
	private static function create_in_plugin( string $engine, string $from, string $to ): bool {
		try {
			if ( 'srm' === $engine ) {
				// srm_create_redirect( $from, $to, $status_code, $enable_regex ): returns a post ID or WP_Error.
				$result = srm_create_redirect( $from, self::origin() . $to, 301, false );
				return ! is_wp_error( $result ) && (int) $result > 0;
			}

			if ( 'redirection' === $engine ) {
				$group_id = 0;
				foreach ( (array) \Red_Group::get_all_for_module( 1 ) as $group ) {
					if ( ! empty( $group['enabled'] ) && ! empty( $group['id'] ) ) {
						$group_id = (int) $group['id'];
						break;
					}
				}
				if ( $group_id < 1 ) {
					return false;
				}
				$item = \Red_Item::create(
					[
						'url'         => $from,
						'match_type'  => 'url',
						'action_type' => 'url',
						'action_code' => 301,
						'action_data' => [ 'url' => self::origin() . $to ],
						'group_id'    => $group_id,
					]
				);
				return ! is_wp_error( $item ) && false !== $item;
			}

			if ( 'rank-math' === $engine ) {
				$redirection = \RankMath\Redirections\Redirection::from(
					[
						'url_to'      => self::origin() . $to,
						'sources'     => [ [ 'pattern' => ltrim( $from, '/' ), 'comparison' => 'exact' ] ],
						'header_code' => '301',
					]
				);
				$redirection->set_nocache( true );
				return (int) $redirection->save() > 0;
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return false;
	}

	/** Remove a redirect Vireo Analytics serves. Other plugins' redirects stay in those plugins. */
	public static function delete( string $path ): bool {
		$key = self::key( $path );
		$all = self::all();
		if ( '' === $key || ! isset( $all[ $key ] ) || self::BUILT_IN !== $all[ $key ]['via'] ) {
			return false;
		}
		unset( $all[ $key ] );
		self::save( $all );
		return true;
	}

	/**
	 * Add the redirects from a backup, each checked the way the form checks
	 * one. Paths that already redirect here keep their target. Restored
	 * redirects are served by Vireo Analytics, so they work on any install.
	 *
	 * @param array<mixed> $entries Path => [ 'to' => target, ... ], from the file.
	 * @return int Redirects added.
	 */
	public static function restore( array $entries ): int {
		$all   = self::all();
		$added = 0;
		foreach ( $entries as $from => $entry ) {
			if ( count( $all ) >= self::MAX ) {
				break;
			}
			if ( ! is_array( $entry ) || ! is_scalar( $entry['to'] ?? null ) ) {
				continue;
			}
			$key = self::key( Collector::decode_path( (string) $from ) );
			$to  = self::normalize_target( (string) $entry['to'] );
			if ( '' === $key || '' === $to || isset( $all[ $key ] ) ) {
				continue;
			}
			$to_key = self::key( Collector::decode_path( (string) wp_parse_url( $to, PHP_URL_PATH ) ) );
			if ( $to_key === $key || ( isset( $all[ $to_key ] ) && self::key( $all[ $to_key ]['to'] ) === $key ) ) {
				continue;
			}
			$all[ $key ] = [
				'to'  => $to,
				'via' => self::BUILT_IN,
				'at'  => isset( $entry['at'] ) && is_numeric( $entry['at'] ) ? (int) $entry['at'] : time(),
			];
			++$added;
		}
		if ( $added > 0 ) {
			self::save( $all );
		}
		return $added;
	}

	// ---------------------------------------------------------------------
	// Request handlers
	// ---------------------------------------------------------------------

	public static function handle_add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$from = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['path'] ) ) : '';
		$to   = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['target'] ) ) : '';

		$result = self::create( $from, $to );
		self::back( is_wp_error( $result ) ? 'error' : 'created', is_wp_error( $result ) ? $result->get_error_code() : '' );
	}

	public static function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'vireo-analytics' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['path'] ) ) : '';
		self::back( self::delete( $path ) ? 'removed' : 'error', 'gone' );
	}

	/** Notice text for a failure code carried back to the report. */
	public static function error_text( string $code ): string {
		switch ( $code ) {
			case 'to':
				return __( 'Enter a page on this site: a path such as /new-page/ or a full address on this domain.', 'vireo-analytics' );
			case 'same':
				return __( 'The new address is the same page. Pick a different one.', 'vireo-analytics' );
			case 'loop':
				return __( 'That page already redirects back here.', 'vireo-analytics' );
			case 'full':
				return __( 'Remove a redirect before adding another.', 'vireo-analytics' );
			case 'gone':
				return __( 'That redirect is managed in its own plugin.', 'vireo-analytics' );
			default:
				return __( 'That path can\'t be redirected.', 'vireo-analytics' );
		}
	}

	private static function back( string $state, string $code ): void {
		$referer = (string) wp_get_referer();
		$base    = '' !== $referer ? $referer : admin_url( 'admin.php?page=' . Dashboard::PAGE_SLUG );
		$args    = [ self::NOTICE_ARG => $state ];
		if ( '' !== $code ) {
			$args['vireo_redirect_code'] = $code;
		}
		wp_safe_redirect( add_query_arg( $args, remove_query_arg( [ self::NOTICE_ARG, 'vireo_redirect_code' ], $base ) ) );
		exit;
	}

	/** Suggestions for the target field: published content matching the typed text. */
	public static function ajax_search(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer above.
		$term = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['term'] ) ) : '';
		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( [] );
		}

		$posts = get_posts(
			[
				's'                      => $term,
				'post_type'              => 'any',
				'post_status'            => 'publish',
				'posts_per_page'         => 8,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		$out = [];
		foreach ( $posts as $post ) {
			$url = self::normalize_target( (string) get_permalink( $post ) );
			if ( '' !== $url ) {
				$out[] = [ 'title' => get_the_title( $post ), 'path' => $url ];
			}
		}
		wp_send_json_success( $out );
	}
}
