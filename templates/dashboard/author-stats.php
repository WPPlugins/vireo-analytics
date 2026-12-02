<?php
/**
 * Dashboard for a viewer limited to their own posts.
 *
 * Locals (set by Author_Stats::render): $start, $end, $preset, $va_totals, $va_has_posts,
 * $compare_param, $filters_obj, $va_pg_stats_links, $va_range_args.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;

$va_author_cards = [
	[ __( 'Pageviews', 'vireo-analytics' ), (int) $va_totals['pageviews'] ],
	[ __( 'Visitors', 'vireo-analytics' ), (int) $va_totals['visitors'] ],
	[ __( 'Posts with views', 'vireo-analytics' ), (int) $va_totals['posts'] ],
];
?>
<div class="wrap va-wrap">
	<div class="va-root va-author-stats" data-va-start="<?php echo esc_attr( $start ); ?>" data-va-end="<?php echo esc_attr( $end ); ?>">

		<header class="va-page-head">
			<h1 class="va-page-title"><?php esc_html_e( 'Your posts', 'vireo-analytics' ); ?></h1>
			<div class="va-page-sub"><?php esc_html_e( 'Traffic to the posts and pages you wrote.', 'vireo-analytics' ); ?></div>
		</header>
		<hr class="wp-header-end">

		<?php include VIREO_DIR . 'templates/dashboard/detail-range.php'; ?>

		<div class="va-row va-row-3 va-hero">
			<?php foreach ( $va_author_cards as $va_author_card ) : ?>
				<div class="va-card va-hero-card">
					<h2 class="va-card-title"><?php echo esc_html( $va_author_card[0] ); ?></h2>
					<div class="va-hero-body">
						<div class="va-hero-num" title="<?php echo esc_attr( number_format_i18n( $va_author_card[1] ) ); ?>">
							<?php echo esc_html( Dashboard::abbrev( $va_author_card[1] ) ); ?>
						</div>
					</div>
				</div>
			<?php endforeach; ?>
		</div>

		<div class="va-row va-row-1">
			<?php if ( $va_has_posts ) : ?>
				<?php include VIREO_DIR . 'templates/dashboard/pages-report.php'; ?>
			<?php else : ?>
				<div class="va-card va-pages-report">
					<h2 class="va-card-title"><?php esc_html_e( 'All pages', 'vireo-analytics' ); ?></h2>
					<div class="va-empty va-empty-inline">
						<div class="va-empty-title"><?php esc_html_e( 'Nothing published yet', 'vireo-analytics' ); ?></div>
						<div class="va-empty-sub"><?php esc_html_e( 'Each post you publish shows up here with its pageviews and visitors once readers arrive.', 'vireo-analytics' ); ?></div>
					</div>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
