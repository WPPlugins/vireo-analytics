<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * A one-time look at Vireo's first week on a site: how many visits it kept
 * out, and the biggest referrer that most likely isn't a real referral.
 *
 * Shown on the Overview to anyone who can see the dashboard, once Vireo has
 * recorded seven days of its own data (imported history doesn't count), until
 * that user dismisses it.
 */
final class First_Week {

	public const ACTION   = 'vireo_first_week';
	public const MIN_DAYS = 7;

	public const BOTS_URL      = 'https://vireowp.com/bots/';
	public const REFERRERS_URL = 'https://vireowp.com/referrers/';
	private const SPAM_URL     = 'https://vireowp.com/referrers/spam/';

	/** Payment hosts with their own page in the vireowp.com referrer directory. */
	private const PAYMENT_PAGES = [ 'americanexpress.com', 'checkout.stripe.com', 'hooks.stripe.com', 'paypal.com' ];

	private const META = 'vireo_first_week_dismissed';
	private const CAP  = 'view_vireo_analytics';

	/** Registrable domains whose visitors are buyers returning from paying, not readers. */
	private const PAYMENT_DOMAINS = [
		'stripe.com',
		'stripe.network',
		'paypal.com',
		'paypal.me',
		'paypalobjects.com',
		'braintreegateway.com',
		'adyen.com',
		'klarna.com',
		'mollie.com',
		'checkout.com',
		'worldpay.com',
		'authorize.net',
		'squareup.com',
		'cardinalcommerce.com',
		'securecode.com',
		'americanexpress.com',
		'mastercard.com',
		'visa.com',
		'verifiedbyvisa.com',
		'safekey.com',
		'wallet.google.com',
		'pay.google.com',
		'pay.amazon.com',
		'payments.amazon.com',
		'checkout.shopify.com',
		'shop.app',
		'2checkout.com',
		'paddle.com',
		'fastspring.com',
	];

	public static function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ __CLASS__, 'handle_dismiss' ] );
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_dismiss' ] );
	}

	/**
	 * What the card should say for the current user, or null when it isn't
	 * due, was dismissed, or has nothing to report.
	 *
	 * @return array{excluded:int,top:array<int,array{label:string,hits:int}>,odd:?array{host:string,visitors:int,kind:string,url:string}}|null
	 */
	public static function report(): ?array {
		if ( is_network_admin() || ! current_user_can( self::CAP ) ) {
			return null;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || self::is_dismissed( get_user_meta( $user_id, self::META, true ) ) ) {
			return null;
		}
		if ( ! self::is_due( Feedback::days_counted() ) ) {
			return null;
		}

		$window = self::window( self::first_day( Feedback::own_data_cutoff() ), vireo_bucket_date() );
		if ( null === $window ) {
			return null;
		}

		$bots = Bot_Stats::summary( $window[0], $window[1] );
		$odd  = self::odd_referrer( self::top_referrers( $window[0], $window[1] ) );
		if ( $bots['total'] <= 0 && null === $odd ) {
			return null;
		}

		return [
			'excluded' => $bots['total'],
			'top'      => array_map(
				static function ( array $row ): array {
					return [
						'label' => $row['label'],
						'hits'  => $row['hits'],
					];
				},
				array_slice( $bots['by_category'], 0, 3 )
			),
			'odd'      => $odd,
		];
	}

	/** Seven days of Vireo's own data, as a count of days it recorded visits on. */
	public static function is_due( int $own_days ): bool {
		return $own_days >= self::MIN_DAYS;
	}

	/**
	 * The first seven days Vireo recorded, as [start, end]. Null until all
	 * seven are over, so today's partial numbers never sit in the summary.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function window( string $first_day, string $today ): ?array {
		$date = '/^\d{4}-\d{2}-\d{2}$/';
		if ( 1 !== preg_match( $date, $first_day ) || 1 !== preg_match( $date, $today ) ) {
			return null;
		}
		$end = gmdate( 'Y-m-d', strtotime( $first_day . ' UTC +' . ( self::MIN_DAYS - 1 ) . ' days' ) );
		return $end < $today ? [ $first_day, $end ] : null;
	}

	/**
	 * Whether a stored dismissal means "don't show again".
	 *
	 * @param mixed $raw
	 */
	public static function is_dismissed( $raw ): bool {
		return ! empty( $raw );
	}

	public static function is_payment_host( string $host ): bool {
		$host = strtolower( trim( $host ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::PAYMENT_DOMAINS as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) {
				return true;
			}
		}
		// Card 3-D Secure pages sit on the issuing bank's own domain, under a
		// label such as acs. or 3dsecure.
		return 1 === preg_match( '/(^|[.-])(3ds|3dsecure|3d-secure|acs|secure3d)([.-]|$)/', $host );
	}

	/**
	 * The biggest referrer in the list that is most likely not a real
	 * referral: a payment or bank checkout page, or a host on the bundled spam
	 * list. Rows come biggest first.
	 *
	 * @param array<int,array{host:string,visitors:int}> $rows
	 * @return array{host:string,visitors:int,kind:string,url:string}|null
	 */
	public static function odd_referrer( array $rows ): ?array {
		foreach ( $rows as $row ) {
			$host = (string) ( $row['host'] ?? '' );
			if ( '' === $host || (int) ( $row['visitors'] ?? 0 ) <= 0 ) {
				continue;
			}
			$spam = self::listed_spam_domain( $host );
			if ( null !== $spam ) {
				return [
					'host'     => $host,
					'visitors' => (int) $row['visitors'],
					'kind'     => 'spam',
					'url'      => self::SPAM_URL . self::slug( $spam ) . '/',
				];
			}
			if ( self::is_payment_host( $host ) ) {
				return [
					'host'     => $host,
					'visitors' => (int) $row['visitors'],
					'kind'     => 'payment',
					'url'      => self::payment_url( $host ),
				];
			}
		}
		return null;
	}

	private static function payment_url( string $host ): string {
		$host = strtolower( $host );
		foreach ( self::PAYMENT_PAGES as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return self::REFERRERS_URL . self::slug( $domain ) . '/';
			}
		}
		return self::REFERRERS_URL;
	}

	/** How vireowp.com turns a domain into its page slug. */
	public static function slug( string $domain ): string {
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $domain ) ), '-' );
	}

	private static function listed_spam_domain( string $host ): ?string {
		foreach ( Referrer_Spam::listed() as $domain ) {
			if ( Referrer_Spam::host_matches( $host, [ $domain ] ) ) {
				return $domain;
			}
		}
		return null;
	}

	private static function first_day( string $after ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one MIN over a table keyed by date.
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(date) FROM %i WHERE pageviews > 0 AND date > %s',
				Sites::table( 'site_stats' ),
				'' !== $after ? $after : '0000-00-00'
			)
		);
	}

	/** @return array<int,array{host:string,visitors:int}> */
	private static function top_referrers( string $start, string $end ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- reporting read over one week.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.url AS host, SUM(s.visitors) AS visitors
				 FROM %i s JOIN %i u ON u.id = s.url_id
				 WHERE s.date BETWEEN %s AND %s
				 GROUP BY u.url
				 ORDER BY visitors DESC
				 LIMIT 50',
				Sites::table( 'referrer_stats' ),
				Sites::table( 'referrer_urls' ),
				$start,
				$end
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				return [
					'host'     => (string) $row['host'],
					'visitors' => (int) $row['visitors'],
				];
			},
			$rows
		);
	}

	public static function handle_dismiss(): void {
		$ajax = wp_doing_ajax();

		if ( ! current_user_can( self::CAP ) ) {
			if ( $ajax ) {
				wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
			}
			wp_die( esc_html__( 'You do not have permission to do that.', 'vireo-analytics' ), 403 );
		}
		if ( $ajax ) {
			check_ajax_referer( self::ACTION, 'nonce' );
		} else {
			check_admin_referer( self::ACTION );
		}

		update_user_meta( get_current_user_id(), self::META, time() );

		if ( $ajax ) {
			wp_send_json_success();
		}
		wp_safe_redirect( admin_url( 'admin.php?page=vireo-analytics' ) );
		exit;
	}
}
