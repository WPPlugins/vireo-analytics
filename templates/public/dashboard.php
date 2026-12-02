<?php
/**
 * The public Overview: headline numbers, the daily chart, top pages and
 * referrers, countries and devices.
 *
 * Hero, countries and devices come from the admin partials, which render
 * numbers and nothing else. The chart and the two leaderboards have their own
 * copies here, without the wp-admin links the admin ones carry.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Public_Dashboard;

$presets = [
	'today'      => __( 'Today', 'vireo-analytics' ),
	'yesterday'  => __( 'Yesterday', 'vireo-analytics' ),
	'last_7'     => __( 'Last 7', 'vireo-analytics' ),
	'last_14'    => __( 'Last 14', 'vireo-analytics' ),
	'last_30'    => __( 'Last 30', 'vireo-analytics' ),
	'last_90'    => __( 'Last 90', 'vireo-analytics' ),
	'this_month' => __( 'This month', 'vireo-analytics' ),
	'last_month' => __( 'Last month', 'vireo-analytics' ),
	'ytd'        => __( 'YTD', 'vireo-analytics' ),
];
?>
<div class="va-root va-public" data-va-start="<?php echo esc_attr( $start ); ?>" data-va-end="<?php echo esc_attr( $end ); ?>" data-va-compare="1">

	<header class="va-page-head">
		<div class="va-brand">
			<img class="va-brand-mark" src="<?php echo esc_url( VIREO_URL . 'assets/img/vireo-mark.png' ); ?>" width="28" height="28" alt="">
			<span class="va-brand-name">Vireo <span>Analytics</span></span>
		</div>
		<h1 class="va-page-title"><?php echo esc_html( $va_public_title ); ?></h1>
		<div class="va-page-sub">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: start date, 2: end date */
					__( '%1$s to %2$s', 'vireo-analytics' ),
					vireo_format_day( $start, 'M j, Y' ),
					vireo_format_day( $end, 'M j, Y' )
				)
			);
			?>
		</div>
	</header>

	<div class="va-controls">
		<label class="va-range-select">
			<span class="screen-reader-text"><?php esc_html_e( 'Date range', 'vireo-analytics' ); ?></span>
			<select data-va-range-select>
				<?php foreach ( $presets as $key => $label ) : ?>
					<option value="<?php echo esc_url( Public_Dashboard::url( [ 'period' => $key ] ) ); ?>" <?php selected( $key, $preset ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
				<?php if ( ! empty( $va_public_custom ) ) : ?>
					<option value="custom" <?php selected( 'custom', $preset ); ?>><?php esc_html_e( 'Custom', 'vireo-analytics' ); ?></option>
				<?php endif; ?>
			</select>
		</label>
		<div class="va-preset-bar" role="group" aria-label="<?php esc_attr_e( 'Date range', 'vireo-analytics' ); ?>">
			<?php foreach ( $presets as $key => $label ) : ?>
				<a class="va-preset-btn<?php echo $key === $preset ? ' is-active' : ''; ?>" href="<?php echo esc_url( Public_Dashboard::url( [ 'period' => $key ] ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
			<?php if ( ! empty( $va_public_custom ) ) : ?>
				<a class="va-preset-btn<?php echo 'custom' === $preset ? ' is-active' : ''; ?>" href="#" data-va-custom role="button" aria-expanded="false" aria-controls="va-custom-panel"><?php esc_html_e( 'Custom', 'vireo-analytics' ); ?></a>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( ! empty( $va_public_custom ) ) : ?>
	<div class="va-custom-panel" id="va-custom-panel" data-va-custom-panel hidden>
		<form method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
			<input type="hidden" name="<?php echo esc_attr( Public_Dashboard::QUERY_VAR ); ?>" value="1" />
			<input type="hidden" name="period" value="custom" />
			<label><span><?php esc_html_e( 'Start', 'vireo-analytics' ); ?></span><input type="date" name="start_date" value="<?php echo esc_attr( $start ); ?>" required /></label>
			<label><span><?php esc_html_e( 'End', 'vireo-analytics' ); ?></span><input type="date" name="end_date" value="<?php echo esc_attr( $end ); ?>" required /></label>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Apply', 'vireo-analytics' ); ?></button>
		</form>
	</div>
	<?php endif; ?>

	<?php include VIREO_DIR . 'templates/dashboard/hero-stats.php'; ?>

	<div class="va-row">
		<?php include VIREO_DIR . 'templates/public/chart.php'; ?>
	</div>

	<div class="va-row va-row-3">
		<?php
		include VIREO_DIR . 'templates/public/top-pages.php';
		include VIREO_DIR . 'templates/public/top-referrers.php';
		include VIREO_DIR . 'templates/dashboard/countries.php';
		?>
	</div>

	<div class="va-row">
		<?php include VIREO_DIR . 'templates/dashboard/devices.php'; ?>
	</div>

	<footer class="va-public-foot">
		<?php esc_html_e( 'Read-only view. Visitors are counted without cookies or personal data.', 'vireo-analytics' ); ?>
	</footer>
</div>
