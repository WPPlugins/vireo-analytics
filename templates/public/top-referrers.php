<?php
/**
 * Top referrers for the public view, as plain hosts with their counts.
 *
 * Locals: $referrers (rows from Dashboard::get_top_referrers).
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
?>
<div class="va-card va-board">
	<h2 class="va-card-title"><?php esc_html_e( 'Where visitors come from', 'vireo-analytics' ); ?></h2>
	<?php if ( empty( $referrers ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'Sites show here once they\'ve sent visitors on at least two days', 'vireo-analytics' ); ?></div>
		</div>
	<?php else : ?>
		<ul class="va-board-list">
			<?php foreach ( $referrers as $row ) :
				// A host and nothing after it: a query string on a referrer can carry a token.
				$host  = vireo_referrer_label( (string) strtok( (string) ( $row['host'] ?? '' ), '/?#' ) );
				$count = (int) ( $row['pageviews'] ?? 0 );
			?>
				<li class="va-board-row">
					<span class="va-board-lead">
						<span class="va-board-label">
							<span class="va-board-label-main" title="<?php echo esc_attr( $host ); ?>"><?php echo esc_html( $host ); ?></span>
						</span>
					</span>
					<span class="va-board-tail">
						<span class="va-board-count" title="<?php echo esc_attr( number_format_i18n( $count ) ); ?>"><?php echo esc_html( Dashboard::abbrev( $count ) ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
