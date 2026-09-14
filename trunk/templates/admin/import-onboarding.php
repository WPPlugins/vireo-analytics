<?php
/**
 * Onboarding banner shown on the Overview page on first run.
 *
 * Expected in scope:
 *   $ctx  array  { koko: bool, jetpack: bool, koko_summary: ?array }
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Import_Controller;

$koko_url    = add_query_arg( 'page', Import_Controller::PAGE_KOKO, admin_url( 'admin.php' ) );
$jetpack_url = add_query_arg( 'page', Import_Controller::PAGE_JETPACK, admin_url( 'admin.php' ) );

$koko_summary = $ctx['koko_summary'] ?? null;
$koko_days    = is_array( $koko_summary ) ? (int) ( $koko_summary['days'] ?? 0 ) : 0;
?>
<div class="va-card va-onboarding" data-va-onboarding>
	<button type="button" class="va-onboarding-dismiss" aria-label="<?php esc_attr_e( 'Dismiss', 'vireo-analytics' ); ?>" data-va-onboarding-dismiss>&times;</button>

	<h2 class="va-onboarding-title"><?php esc_html_e( 'Welcome to Vireo Analytics.', 'vireo-analytics' ); ?></h2>

	<?php if ( $ctx['koko'] && $ctx['jetpack'] ) : ?>
		<p class="va-onboarding-body">
			<?php
			if ( $koko_days > 0 ) {
				printf(
					/* translators: %d: number of days of Koko Analytics data available to import. */
					esc_html__( 'We noticed you have Koko Analytics (%d days of data) and Jetpack Stats. Import your existing data in a single click — takes about 30 seconds, non-destructive.', 'vireo-analytics' ),
					(int) $koko_days
				);
			} else {
				esc_html_e( 'We noticed you have Koko Analytics and Jetpack Stats. Import your existing data in a single click — takes about 30 seconds, non-destructive.', 'vireo-analytics' );
			}
			?>
		</p>
	<?php elseif ( $ctx['koko'] ) : ?>
		<p class="va-onboarding-body">
			<?php
			if ( $koko_days > 0 ) {
				printf(
					/* translators: %d: number of days of Koko Analytics data available to import. */
					esc_html__( 'We noticed you have Koko Analytics with %d days of data. Import it in one click — takes about 30 seconds, non-destructive.', 'vireo-analytics' ),
					(int) $koko_days
				);
			} else {
				esc_html_e( 'We noticed you have Koko Analytics. Import your data in one click — takes about 30 seconds, non-destructive.', 'vireo-analytics' );
			}
			?>
		</p>
	<?php elseif ( $ctx['jetpack'] ) : ?>
		<p class="va-onboarding-body">
			<?php esc_html_e( 'We noticed you have Jetpack Stats. Import your historical pageviews and referrers — takes a few minutes depending on the date range.', 'vireo-analytics' ); ?>
		</p>
	<?php endif; ?>

	<div class="va-onboarding-actions">
		<?php if ( $ctx['koko'] ) : ?>
			<a class="button button-primary" href="<?php echo esc_url( $koko_url ); ?>"><?php esc_html_e( 'Import from Koko', 'vireo-analytics' ); ?></a>
		<?php endif; ?>
		<?php if ( $ctx['jetpack'] ) : ?>
			<a class="button <?php echo $ctx['koko'] ? '' : 'button-primary'; ?>" href="<?php echo esc_url( $jetpack_url ); ?>"><?php esc_html_e( 'Import from Jetpack', 'vireo-analytics' ); ?></a>
		<?php endif; ?>
		<?php // Not `button button-link`: core's `.button` paints a bordered box and
		// `.button-link` tries to undo it, and the two fight. The result was a
		// blue-bordered box with underlined link text sitting next to the real
		// button. Own class, own styles, nothing to argue with. ?>
		<button type="button" class="va-onboarding-skip" data-va-onboarding-dismiss><?php esc_html_e( 'Start fresh', 'vireo-analytics' ); ?></button>
	</div>
</div>
