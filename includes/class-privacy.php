<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Suggested text for Settings → Privacy → Policy Guide.
 *
 * WordPress shows it beside the site's own policy page for the owner to copy
 * in. It describes what Vireo records and keeps, in the owner's voice.
 */
final class Privacy {

	public static function boot(): void {
		add_action( 'admin_init', [ self::class, 'register' ] );
	}

	public static function register(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$settings = vireo_get_settings();
		wp_add_privacy_policy_content(
			'Vireo Analytics',
			wp_kses_post( self::policy_text( (int) ( $settings['retention_days'] ?? 730 ), class_exists( Opt_Out::class ) && Opt_Out::in_use() ) )
		);
	}

	/**
	 * @param int  $retention_days Days statistics are kept, 0 for forever.
	 * @param bool $opt_out        Whether the site offers the visitor opt-out control.
	 */
	public static function policy_text( int $retention_days, bool $opt_out = false ): string {
		$paragraphs = [
			'<h2>' . esc_html__( 'Visitor statistics', 'vireo-analytics' ) . '</h2>',
			esc_html__( 'This site measures visits with Vireo Analytics, which runs on our own server. It sets no cookies and stores nothing on your device. Visits are counted as totals: pages viewed, the site you came from, your country, and your browser, operating system and device type.', 'vireo-analytics' ),
			esc_html__( 'To count each visitor once a day, Vireo makes an anonymous code from your IP address and browser, combined with a secret that is replaced every day. Yesterday\'s code cannot be matched to today\'s, so a visitor cannot be followed from one day to the next. Your IP address is used to work out your country and is not stored with the statistics. The short-lived file it waits in is deleted once the visit has been counted.', 'vireo-analytics' ),
			esc_html__( 'The statistics are not shared with anyone and are not used for advertising. Visits are not counted when your browser sends a Do Not Track or Global Privacy Control signal.', 'vireo-analytics' ),
		];

		if ( $opt_out ) {
			$paragraphs[] = esc_html__( 'You can also stop your visits being counted with the opt-out control on this site. Your choice is kept as a note in your browser\'s local storage, not in a cookie, and Vireo checks it before it sends anything. Clearing your browser\'s site data removes it.', 'vireo-analytics' );
		}

		if ( $retention_days > 0 ) {
			$paragraphs[] = esc_html(
				sprintf(
					/* translators: %s: number of days, such as "730 days" */
					__( 'Statistics are kept for %s.', 'vireo-analytics' ),
					/* translators: %d: number of days */
					sprintf( _n( '%d day', '%d days', $retention_days, 'vireo-analytics' ), $retention_days )
				)
			);
		} else {
			$paragraphs[] = esc_html__( 'Statistics are kept with no end date.', 'vireo-analytics' );
		}

		return '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for your privacy policy. Check it against how you have set Vireo Analytics up, and change what no longer fits.', 'vireo-analytics' ) . '</p>'
			. '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'vireo-analytics' ) . '</strong> '
			. implode( '', array_map( static fn( string $p ): string => 0 === strpos( $p, '<h2>' ) ? $p : '<p>' . $p . '</p>', $paragraphs ) );
	}
}
