<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * The Black Friday offer on the Overview: shown inside the offer window, to
 * sites without Pro, until the user dismisses it. It links to the pricing page
 * and records nothing beyond the dismissal.
 */
final class Bfcm_Notice {

	public const ACTION    = 'vireo_dismiss_bfcm';
	public const CAMPAIGN  = '2026';
	public const STARTS_ON = '2026-11-17';
	public const ENDS_ON   = '2026-12-01';
	public const URL       = 'https://vireowp.com/pricing/';

	private const DISMISSED_META = 'va_bfcm_dismissed';

	public static function boot(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'ajax_dismiss' ] );
	}

	public static function in_window( string $today ): bool {
		return $today >= self::STARTS_ON && $today <= self::ENDS_ON;
	}

	/**
	 * @param string[] $dismissed Campaigns this user has dismissed.
	 */
	public static function should_show( string $today, bool $pro_active, array $dismissed ): bool {
		return ! $pro_active && self::in_window( $today ) && ! in_array( self::CAMPAIGN, $dismissed, true );
	}

	public static function visible_for_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$dismissed = get_user_meta( $user_id, self::DISMISSED_META, true );
		$dismissed = is_array( $dismissed ) ? array_map( 'strval', $dismissed ) : [];

		return self::should_show(
			vireo_bucket_date(),
			(bool) apply_filters( 'vireo_pro_is_active', false ),
			$dismissed
		);
	}

	public static function ajax_dismiss(): void {
		if ( ! current_user_can( 'view_vireo_analytics' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );

		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, self::DISMISSED_META, true );
		$dismissed = is_array( $dismissed ) ? array_map( 'strval', $dismissed ) : [];
		if ( ! in_array( self::CAMPAIGN, $dismissed, true ) ) {
			$dismissed[] = self::CAMPAIGN;
		}
		update_user_meta( $user_id, self::DISMISSED_META, array_slice( $dismissed, -10 ) );

		wp_send_json_success();
	}
}
