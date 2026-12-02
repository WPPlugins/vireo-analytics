<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Privacy_Check {

	public const GOOD   = 'good';
	public const REVIEW = 'review';

	/** Retention beyond this many days is flagged for a second look. */
	private const LONG_RETENTION = 730;

	/**
	 * @param array<string,mixed> $settings Output of vireo_get_settings().
	 * @param array{honor_opt_out:bool,consent_api:bool,consent_required:bool,search_console?:bool} $context Runtime state that is not a stored setting.
	 * @return array<int,array{id:string,status:string,label:string,value:string,links:array<int,array{label:string,tab:string,anchor:string}>}>
	 */
	public static function rows( array $settings, array $context ): array {
		$retention = (int) ( $settings['retention_days'] ?? 730 );
		$roles     = (array) ( $settings['excluded_roles'] ?? [] );
		$ips       = vireo_parse_lines( (string) ( $settings['excluded_ips'] ?? '' ) );

		$rows = [];

		$shorten = ! empty( $settings['shorten_ip'] );
		$rows[]  = self::row(
			'ip',
			$shorten ? self::GOOD : self::REVIEW,
			__( 'IP address shortening', 'vireo-analytics' ),
			$shorten
				? __( 'On. The last part of each address is removed before it is used.', 'vireo-analytics' )
				: __( 'Off. The full address is used to count each visitor once a day and to find the country, and is not stored with the statistics.', 'vireo-analytics' ),
			[ self::link( __( 'Open setting', 'vireo-analytics' ), 'tracking', 'va_shorten_ip' ) ]
		);

		$honor  = ! empty( $context['honor_opt_out'] );
		$rows[] = self::row(
			'opt_out',
			$honor ? self::GOOD : self::REVIEW,
			__( 'Do Not Track and Global Privacy Control', 'vireo-analytics' ),
			$honor
				? __( 'Respected. Visits from browsers that send either signal are not counted.', 'vireo-analytics' )
				: __( 'Not applied. A filter on this site counts visits that send either signal.', 'vireo-analytics' ),
			[]
		);

		if ( $retention <= 0 ) {
			$retention_status = self::REVIEW;
			$retention_value  = __( 'Statistics are kept with no end date.', 'vireo-analytics' );
		} else {
			$retention_status = $retention > self::LONG_RETENTION ? self::REVIEW : self::GOOD;
			/* translators: %s: number of days, such as "730 days" */
			$retention_value = sprintf( __( 'Statistics are kept for %s.', 'vireo-analytics' ), self::days( $retention ) );
		}
		$rows[] = self::row( 'retention', $retention_status, __( 'Data retention', 'vireo-analytics' ), $retention_value, [ self::link( __( 'Open setting', 'vireo-analytics' ), 'general', 'va_retention_days' ) ] );

		if ( ! empty( $context['consent_required'] ) ) {
			$consent = __( 'Visits are recorded after the visitor allows statistics through the WP Consent API.', 'vireo-analytics' );
		} elseif ( ! empty( $context['consent_api'] ) ) {
			$consent = __( 'A consent plugin is active. Vireo records without cookies and does not wait for a statistics choice.', 'vireo-analytics' );
		} else {
			$consent = __( 'No consent plugin is active. Vireo records without cookies and does not wait for a statistics choice.', 'vireo-analytics' );
		}
		$rows[] = self::row( 'consent', self::GOOD, __( 'Consent mode', 'vireo-analytics' ), $consent, [] );

		$excluded = [];
		if ( $roles ) {
			/* translators: %s: comma-separated role names */
			$excluded[] = sprintf( __( 'Logged-in roles not counted: %s.', 'vireo-analytics' ), implode( ', ', $roles ) );
		}
		if ( $ips ) {
			/* translators: %d: number of excluded addresses or ranges */
			$excluded[] = sprintf( _n( '%d IP address or range is not counted.', '%d IP addresses or ranges are not counted.', count( $ips ), 'vireo-analytics' ), count( $ips ) );
		}
		$rows[] = self::row(
			'exclusions',
			$excluded ? self::GOOD : self::REVIEW,
			__( 'Excluded roles and IP addresses', 'vireo-analytics' ),
			$excluded ? implode( ' ', $excluded ) : __( 'None set. Visits from logged-in staff and from your own network are counted.', 'vireo-analytics' ),
			[
				self::link( __( 'Open roles setting', 'vireo-analytics' ), 'general', 'va_excluded_roles' ),
				self::link( __( 'Open IP list', 'vireo-analytics' ), 'tracking', 'va_excluded_ips' ),
			]
		);

		$rows[] = self::row(
			'stored',
			self::GOOD,
			__( 'What is stored', 'vireo-analytics' ),
			__( 'No cookies and nothing on the visitor\'s device. Visitors are told apart by an anonymous code made with a secret that is replaced every day. Statistics are kept in this site\'s own database.', 'vireo-analytics' ),
			[]
		);

		return $rows;
	}

	/**
	 * @param array<string,mixed> $settings
	 * @param array{honor_opt_out:bool,consent_api:bool,consent_required:bool,search_console?:bool} $context
	 */
	public static function statement( array $settings, array $context ): string {
		$retention = (int) ( $settings['retention_days'] ?? 730 );

		$lines = [
			__( 'This site measures visits with Vireo Analytics, which runs on the site\'s own server. It sets no cookies and stores nothing on the visitor\'s device.', 'vireo-analytics' ),
			__( 'Each visit is counted as totals: the page viewed, the referring site, the country, and the browser, operating system and device type.', 'vireo-analytics' ),
			__( 'To count each visitor once a day, an anonymous code is made from the IP address and browser, combined with a secret that is replaced every day. A visitor cannot be followed from one day to the next.', 'vireo-analytics' ),
			! empty( $settings['shorten_ip'] )
				? __( 'The last part of each IP address is removed before it is used, and the address is not stored with the statistics.', 'vireo-analytics' )
				: __( 'The IP address is held only while the visit is processed, to find the country, and is not stored with the statistics.', 'vireo-analytics' ),
		];

		if ( ! empty( $context['honor_opt_out'] ) ) {
			$lines[] = __( 'Visits are not counted when the browser sends a Do Not Track or Global Privacy Control signal.', 'vireo-analytics' );
		}
		if ( ! empty( $context['consent_required'] ) ) {
			$lines[] = __( 'Visits are recorded only after the visitor allows statistics through the consent banner.', 'vireo-analytics' );
		}

		$lines[] = $retention > 0
			/* translators: %s: number of days, such as "730 days" */
			? sprintf( __( 'Statistics are kept for %s.', 'vireo-analytics' ), self::days( $retention ) )
			: __( 'Statistics are kept with no end date.', 'vireo-analytics' );

		if ( ! empty( $settings['auto_event_clicks'] ) ) {
			$lines[] = __( 'Clicks on links to the site\'s own pages and on buttons are counted as totals, with the page, the destination path and the visible text. Query strings and anything typed into a form are not recorded.', 'vireo-analytics' );
		}
		if ( ! empty( $context['search_console'] ) ) {
			$lines[] = __( 'Search queries in the reports come from Google Search Console, which this site is connected to. No visitor data is sent to Google.', 'vireo-analytics' );
		}
		if ( ! empty( $settings['email_enabled'] ) ) {
			$lines[] = __( 'Summary totals are emailed to the recipients chosen in the email report settings.', 'vireo-analytics' );
		}
		if ( ! empty( $settings['public_dashboard'] ) || ! empty( $settings['public_counters'] ) ) {
			$lines[] = __( 'Totals for the site are shown publicly where the public dashboard or counters are enabled.', 'vireo-analytics' );
		}

		$lines[] = __( 'Visitor statistics stay in this site\'s database. They are not sent to other services and are not used for advertising.', 'vireo-analytics' );

		return implode( "\n\n", $lines );
	}

	/** @return array{honor_opt_out:bool,consent_api:bool,consent_required:bool,search_console?:bool} */
	public static function context(): array {
		return [
			'honor_opt_out'    => (bool) apply_filters( 'vireo_honor_opt_out', true ),
			'consent_api'      => Consent::api_active(),
			'consent_required' => Consent::required(),
			'search_console'   => Search_Console::configured(),
		];
	}

	private static function row( string $id, string $status, string $label, string $value, array $links ): array {
		return [
			'id'     => $id,
			'status' => $status,
			'label'  => $label,
			'value'  => $value,
			'links'  => $links,
		];
	}

	private static function link( string $label, string $tab, string $anchor ): array {
		return [
			'label'  => $label,
			'tab'    => $tab,
			'anchor' => $anchor,
		];
	}

	private static function days( int $days ): string {
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $days, 'vireo-analytics' ), $days );
	}
}
