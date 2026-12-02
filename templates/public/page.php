<?php
/**
 * Document shell for the public dashboard. Served outside the theme, so it
 * prints its own head and the script handles itself.
 *
 * Locals: $va_public_title, $start, $end, $preset, $compare, $hero, $chart,
 * $chart_prev, $pages, $referrers, $countries, $devices, $va_public_metric.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow, noarchive">
	<title>
		<?php
		/* translators: %s: site name */
		echo esc_html( sprintf( __( '%s · Analytics', 'vireo-analytics' ), $va_public_title ) );
		?>
	</title>
	<?php wp_styles()->do_items( [ 'va-public-dashboard' ] ); ?>
</head>
<body class="va-public-page">
	<div class="va-public-shell">
		<?php include VIREO_DIR . 'templates/public/dashboard.php'; ?>
	</div>
	<?php wp_scripts()->do_items( [ 'va-dashboard' ] ); ?>
</body>
</html>
