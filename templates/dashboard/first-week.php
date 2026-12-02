<?php
/**
 * One-time summary of Vireo's first week, on the Overview only.
 *
 * Locals: $va_first_week (First_Week::report() output). Works without
 * JavaScript: the button posts to admin-post, and dashboard.js swaps that for
 * an in-place AJAX call.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\First_Week;

$va_fw_top = [];
foreach ( $va_first_week['top'] as $va_fw_row ) {
	$va_fw_top[] = sprintf( '%s (%s)', $va_fw_row['label'], number_format_i18n( $va_fw_row['hits'] ) );
}
$va_fw_odd = $va_first_week['odd'];
?>
<section class="va-first-week" data-va-first-week aria-labelledby="va-first-week-title">
	<div class="va-first-week-body">
		<h2 class="va-first-week-title" id="va-first-week-title"><?php esc_html_e( 'Your first week', 'vireo-analytics' ); ?></h2>
		<ul class="va-first-week-list">
			<?php if ( $va_first_week['excluded'] > 0 ) : ?>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of visits kept out, 2: the biggest reasons, such as "Hosting networks (120), Search engines (40)". */
							_n(
								'Vireo kept out %1$s visit that wasn\'t a person: %2$s.',
								'Vireo kept out %1$s visits that weren\'t people: %2$s.',
								$va_first_week['excluded'],
								'vireo-analytics'
							),
							number_format_i18n( $va_first_week['excluded'] ),
							implode( ', ', $va_fw_top )
						)
					);
					?>
					<a href="<?php echo esc_url( First_Week::BOTS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the bot list', 'vireo-analytics' ); ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'vireo-analytics' ); ?></span></a>
				</li>
			<?php endif; ?>
			<?php if ( is_array( $va_fw_odd ) ) : ?>
				<li>
					<?php
					$va_fw_visitors = number_format_i18n( $va_fw_odd['visitors'] );
					if ( 'spam' === $va_fw_odd['kind'] ) {
						/* translators: 1: referrer host, 2: number of visitors. */
						$va_fw_text = _n( '%1$s sent %2$s visitor. It\'s on the referrer spam list, so it isn\'t a real referral.', '%1$s sent %2$s visitors. It\'s on the referrer spam list, so it isn\'t a real referral.', $va_fw_odd['visitors'], 'vireo-analytics' );
					} else {
						/* translators: 1: referrer host, 2: number of visitors. */
						$va_fw_text = _n( '%1$s sent %2$s visitor. That\'s usually a buyer returning from a payment page, not a real referral.', '%1$s sent %2$s visitors. That\'s usually a buyer returning from a payment page, not a real referral.', $va_fw_odd['visitors'], 'vireo-analytics' );
					}
					echo esc_html( sprintf( $va_fw_text, $va_fw_odd['host'], $va_fw_visitors ) );
					?>
					<a href="<?php echo esc_url( $va_fw_odd['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read more', 'vireo-analytics' ); ?><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'vireo-analytics' ); ?></span></a>
				</li>
			<?php endif; ?>
		</ul>
	</div>
	<form class="va-first-week-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( First_Week::ACTION ); ?>" />
		<?php wp_nonce_field( First_Week::ACTION, '_wpnonce', false ); ?>
		<button type="submit" class="button" data-va-first-week-dismiss><?php esc_html_e( 'Got it', 'vireo-analytics' ); ?></button>
	</form>
</section>
