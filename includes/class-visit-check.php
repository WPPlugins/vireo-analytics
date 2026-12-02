<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, Tracking: "Check this visit".
 *
 * Runs the current admin request through the same exclusion functions the
 * tracker and collector use and lists each reason it would not be counted.
 * Nothing about the visitor is stored; the answer goes back to the browser.
 */
final class Visit_Check {

	public const ACTION = 'vireo_check_visit';

	public static function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ __CLASS__, 'handle_ajax' ] );
	}

	public static function handle_ajax(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Forbidden.', 'vireo-analytics' ) ], 403 );
		}

		$page = isset( $_POST['page'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['page'] ) ) : '';
		$path = self::normalize_path( $page );

		wp_send_json_success( self::evaluate( self::gather( $path ) ) );
	}

	/** Reduce what was typed (a path or a full address) to a path on this site. */
	public static function normalize_path( string $input ): string {
		$input = trim( $input );
		if ( '' === $input ) {
			return '/';
		}
		$path = (string) wp_parse_url( $input, PHP_URL_PATH );
		if ( '' === $path ) {
			return '/';
		}
		return '/' === $path[0] ? $path : '/' . $path;
	}

	/**
	 * Collect the facts about this request, using the collector's own checks.
	 *
	 * @return array<string,mixed>
	 */
	private static function gather( string $path ): array {
		$server = $_SERVER; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only handed to the collector's own header checks
		$ua     = isset( $server['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $server['HTTP_USER_AGENT'] ) ) : '';
		$ip     = vireo_get_client_ip();
		$rules  = vireo_get_exclusions();

		$country = '';
		if ( ! empty( $rules['countries'] ) ) {
			$country = Geo_Lookup::country_from_headers( $server );
			if ( '' === $country && '' !== $ip ) {
				$country = Geo_Lookup::lookup( $ip );
			}
		}

		$user = wp_get_current_user();

		return [
			'role_excluded'    => vireo_user_is_excluded(),
			'roles'            => array_values( (array) ( $user->roles ?? [] ) ),
			'ip'               => $ip,
			'ip_excluded'      => '' !== $ip && ! empty( $rules['ips'] ) && vireo_ip_matches_rules( $ip, $rules['ips'] ),
			'opted_out'        => vireo_visitor_opted_out( $server ),
			'bot_category'     => Bot_Filter::classify( $ua, $server ),
			'path'             => $path,
			'path_excluded'    => ! empty( $rules['paths'] ) && vireo_path_matches_rules( $path, $rules['paths'] ),
			'country'          => $country,
			'country_excluded' => '' !== $country && in_array( strtoupper( $country ), $rules['countries'], true ),
			'consent_required' => Consent::required(),
			'load_filtered'    => ! apply_filters( 'vireo_load_tracking_script', true ),
			'page'             => self::inspect_page( $path ),
			'endpoint'         => self::inspect_endpoint(),
		];
	}

	/**
	 * Fetch the page the way a first-time visitor would and look for the tracker.
	 *
	 * @return array{state:string,status:int,delayed:bool}
	 */
	private static function inspect_page( string $path ): array {
		$response = wp_remote_get(
			home_url( $path ),
			[
				'timeout'    => 8,
				'user-agent' => 'Mozilla/5.0 (compatible; VireoSelfCheck)',
				'sslverify'  => (bool) apply_filters( 'https_local_ssl_verify', false ),
			]
		);
		if ( is_wp_error( $response ) ) {
			return [ 'state' => 'unreachable', 'status' => 0, 'delayed' => false ];
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$html   = (string) wp_remote_retrieve_body( $response );

		return [ 'status' => $status ] + self::scan_html( $html );
	}

	/**
	 * Does this markup carry the tracker, and would an optimiser hold it back?
	 *
	 * @return array{state:string,delayed:bool}
	 */
	public static function scan_html( string $html ): array {
		$has_config = false !== strpos( $html, 'vireoTracker' );
		$delayed    = false;
		$has_src    = false;

		if ( preg_match_all( '/<script\b[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( false === strpos( $tag, 'tracker.js' ) || false === stripos( $tag, 'vireo' ) ) {
					continue;
				}
				$has_src = true;
				if ( preg_match( '/\btype\s*=\s*["\']([^"\']*)["\']/i', $tag, $m ) ) {
					$type    = strtolower( trim( $m[1] ) );
					$delayed = ! in_array( $type, [ '', 'text/javascript', 'application/javascript', 'module' ], true );
				}
			}
		}

		if ( ! $has_src && ! $has_config ) {
			return [ 'state' => 'missing', 'delayed' => false ];
		}
		return [ 'state' => 'found', 'delayed' => $delayed ];
	}

	/**
	 * @return array{ok:bool,direct:bool}
	 */
	private static function inspect_endpoint(): array {
		if ( Endpoint_Installer::is_usable() ) {
			$response = wp_remote_post(
				Endpoint_Installer::url(),
				[
					'timeout'   => 5,
					'sslverify' => false,
					'body'      => [ 'test' => '1' ],
				]
			);
			$ok = is_wp_error( $response ) || 204 === (int) wp_remote_retrieve_response_code( $response );
			return [ 'ok' => $ok, 'direct' => true ];
		}

		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			[
				'timeout'   => 8,
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'body'      => [
					'action' => 'vireo_collect',
					'test'   => '1',
				],
			]
		);
		$ok = ! is_wp_error( $response ) && 204 === (int) wp_remote_retrieve_response_code( $response );
		return [ 'ok' => $ok, 'direct' => false ];
	}

	/**
	 * Turn the gathered facts into reasons, each with the setting to change.
	 *
	 * @param array<string,mixed> $facts
	 * @return array{counted:bool,reasons:array<int,array<string,string>>,notes:array<int,string>}
	 */
	public static function evaluate( array $facts ): array {
		$reasons = [];
		$notes   = [];
		$add     = static function ( string $id, string $message, string $link_label = '', string $link_url = '' ) use ( &$reasons ): void {
			$reasons[] = [
				'id'         => $id,
				'message'    => $message,
				'link_label' => $link_label,
				'link_url'   => $link_url,
			];
		};
		$tracking = Settings::url( 'tracking' );

		if ( ! empty( $facts['role_excluded'] ) ) {
			$add(
				'role',
				sprintf(
					/* translators: %s: the user's roles, comma separated. */
					__( 'You are logged in with a role that is not counted (%s). The tracker is not sent to excluded roles.', 'vireo-analytics' ),
					implode( ', ', (array) ( $facts['roles'] ?? [] ) )
				),
				__( 'Change the excluded roles', 'vireo-analytics' ),
				Settings::url( 'general' )
			);
		}

		if ( ! empty( $facts['ip_excluded'] ) ) {
			$add(
				'ip',
				sprintf(
					/* translators: %s: the visitor's IP address. */
					__( 'Your IP address (%s) is on the excluded IP list.', 'vireo-analytics' ),
					(string) ( $facts['ip'] ?? '' )
				),
				__( 'Edit excluded IP addresses', 'vireo-analytics' ),
				$tracking . '#va_excluded_ips'
			);
		}

		if ( ! empty( $facts['opted_out'] ) ) {
			$add(
				'opt_out',
				__( 'Your browser sends Do Not Track or Global Privacy Control, and Vireo honours both. Visits with either signal are not counted.', 'vireo-analytics' )
			);
		}

		if ( ! empty( $facts['consent_required'] ) ) {
			$add(
				'consent',
				__( 'This site waits for consent before counting (the vireo_require_consent filter is on). A visit is counted once the visitor accepts statistics cookies in your consent banner.', 'vireo-analytics' )
			);
		}

		if ( ! empty( $facts['bot_category'] ) ) {
			$add(
				'bot',
				__( 'This browser looks like a bot to the bot filter, so its visits are counted as bot traffic instead.', 'vireo-analytics' ),
				__( 'Try the bot filter test', 'vireo-analytics' ),
				Settings::url( 'troubleshooting' ) . '#va-bot-test-ua'
			);
		}

		if ( ! empty( $facts['path_excluded'] ) ) {
			$add(
				'path',
				sprintf(
					/* translators: %s: the page path that was checked. */
					__( 'The page %s matches an excluded path.', 'vireo-analytics' ),
					(string) ( $facts['path'] ?? '/' )
				),
				__( 'Edit excluded paths', 'vireo-analytics' ),
				$tracking . '#va_excluded_paths'
			);
		}

		if ( ! empty( $facts['country_excluded'] ) ) {
			$add(
				'country',
				sprintf(
					/* translators: %s: country code. */
					__( 'Your country (%s) is on the excluded countries list.', 'vireo-analytics' ),
					strtoupper( (string) ( $facts['country'] ?? '' ) )
				),
				__( 'Edit excluded countries', 'vireo-analytics' ),
				$tracking . '#va_excluded_countries'
			);
		}

		if ( ! empty( $facts['load_filtered'] ) ) {
			$add(
				'filter',
				__( 'Code on this site turns the tracker off through the vireo_load_tracking_script filter.', 'vireo-analytics' )
			);
		}

		$page = (array) ( $facts['page'] ?? [] );
		if ( 'unreachable' === ( $page['state'] ?? '' ) ) {
			$add(
				'page_unreachable',
				__( 'This server could not load the page to look for the tracker. A firewall or a login wall in front of the site can cause that.', 'vireo-analytics' )
			);
		} elseif ( 404 === (int) ( $page['status'] ?? 0 ) ) {
			$add(
				'page_404',
				__( 'The page does not exist (404). Pages that are not found are not counted as visits.', 'vireo-analytics' )
			);
		} elseif ( 'missing' === ( $page['state'] ?? '' ) ) {
			$add(
				'script_missing',
				__( 'The tracker is not in the page. If a caching plugin serves this page, clear its cache. If it still is not there, the theme may be missing wp_footer(), which pages need to print the tracker; a theme template can call do_action( \'vireo_print_tracking_script\' ) instead.', 'vireo-analytics' )
			);
		} elseif ( ! empty( $page['delayed'] ) ) {
			$add(
				'script_delayed',
				__( 'The tracker is in the page but an optimisation plugin holds it back until the visitor interacts, so visitors who read and leave are not counted. Exclude the Vireo tracker from delayed JavaScript in that plugin.', 'vireo-analytics' )
			);
		}

		$endpoint = (array) ( $facts['endpoint'] ?? [] );
		if ( isset( $endpoint['ok'] ) && ! $endpoint['ok'] ) {
			$add(
				'endpoint',
				! empty( $endpoint['direct'] )
					? __( 'The tracker\'s direct endpoint did not answer. Vireo switches to the slower admin-ajax route until the next recheck.', 'vireo-analytics' )
					: __( 'The collector did not answer a test request on admin-ajax.php. A firewall or security plugin may be blocking it.', 'vireo-analytics' )
			);
		}

		$notes[] = __( 'The tracker check loads the page as a logged-out visitor, which is what your readers get.', 'vireo-analytics' );

		return [
			'counted' => [] === $reasons,
			'reasons' => $reasons,
			'notes'   => $notes,
		];
	}
}
