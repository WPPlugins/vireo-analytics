<?php
/**
 * Dashboard — most-clicked links and buttons.
 *
 * Locals: $va_clicks (rows from Click_Stats::top), $compare (bool).
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
?>
<div class="va-card va-table-card va-clicks-card">
	<h2 class="va-card-title"><?php esc_html_e( 'Most-clicked links and buttons', 'vireo-analytics' ); ?></h2>
	<div class="va-table-scroll">
		<table class="va-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Link or button', 'vireo-analytics' ); ?></th>
					<th scope="col" class="va-clicks-page"><?php esc_html_e( 'On page', 'vireo-analytics' ); ?></th>
					<th scope="col" class="va-num"><?php esc_html_e( 'Clicks', 'vireo-analytics' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $va_clicks as $va_click ) :
					$va_is_link = 'link' === $va_click['kind'];
					$va_name    = '' !== $va_click['label'] ? $va_click['label'] : $va_click['target'];
					$va_chip    = null === $va_click['prior'] ? '' : Dashboard::delta_chip( $va_click['clicks'] - $va_click['prior'], $va_click['prior'] );
					?>
					<tr>
						<td class="va-clicks-what">
							<span class="va-clicks-name" title="<?php echo esc_attr( $va_name ); ?>"><?php echo esc_html( $va_name ); ?></span>
							<span class="va-clicks-sub va-muted">
								<?php if ( $va_is_link ) : ?>
									&rarr; <code><?php echo esc_html( $va_click['target'] ); ?></code>
								<?php else : ?>
									<?php esc_html_e( 'Button', 'vireo-analytics' ); ?>
								<?php endif; ?>
							</span>
							<span class="va-clicks-page-inline va-muted"><?php esc_html_e( 'on', 'vireo-analytics' ); ?> <code><?php echo esc_html( $va_click['page'] ); ?></code></span>
						</td>
						<td class="va-clicks-page"><code title="<?php echo esc_attr( $va_click['page'] ); ?>"><?php echo esc_html( $va_click['page'] ); ?></code></td>
						<td class="va-num">
							<?php echo esc_html( number_format_i18n( $va_click['clicks'] ) ); ?>
							<?php
							if ( '' !== $va_chip ) {
								echo ' ' . wp_kses_post( $va_chip ); }
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</div>
