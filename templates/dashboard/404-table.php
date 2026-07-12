<?php
/**
 * Dashboard — 404 errors table.
 *
 * Locals: $rows (array<object> with path, hits, top_referrer, referred_hits)
 *         $prior_by_path (array<string, int> keyed by path)
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
?>
<div class="va-card va-table-card">
	<div class="va-card-title"><?php esc_html_e( '404 errors', 'vireo-analytics' ); ?></div>
	<?php if ( empty( $rows ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'No 404 errors in this period', 'vireo-analytics' ); ?></div>
			<div class="va-empty-sub"><?php esc_html_e( 'Broken links and missing pages hit by visitors will appear here.', 'vireo-analytics' ); ?></div>
		</div>
	<?php else : ?>
		<table class="va-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Path', 'vireo-analytics' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Top referrer', 'vireo-analytics' ); ?></th>
					<th scope="col" class="va-num"><?php esc_html_e( 'Hits', 'vireo-analytics' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) :
					$path     = (string) $row->path;
					$hits     = (int) $row->hits;
					$referrer = isset( $row->top_referrer ) ? (string) $row->top_referrer : '';
					$prior    = isset( $prior_by_path[ $path ] ) ? (int) $prior_by_path[ $path ] : 0;
					// Rise in 404 hits is BAD, so direction = up_bad.
					$chip     = Dashboard::delta_chip( $hits - $prior, $prior, 'up_bad' );
				?>
					<tr>
						<td>
							<span title="<?php echo esc_attr( $path ); ?>"><?php echo esc_html( $path ); ?></span>
						</td>
						<td>
							<?php if ( '' !== $referrer ) : ?>
								<span title="<?php echo esc_attr( $referrer ); ?>"><?php echo esc_html( $referrer ); ?></span>
							<?php else : ?>
								<span class="va-muted">&mdash;</span>
							<?php endif; ?>
						</td>
						<td class="va-num">
							<?php echo esc_html( number_format_i18n( $hits ) ); ?>
							<?php if ( '' !== $chip ) { echo ' ' . wp_kses_post( $chip ); } ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
