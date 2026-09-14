<?php
/**
 * Where readers arrive and leave, and how much they read.
 *
 * Locals: $va_sessions (Session_Stats::summary), $va_entry_pages, $va_exit_pages.
 */

defined( 'ABSPATH' ) || exit;

$va_s = is_array( $va_sessions ?? null ) ? $va_sessions : [];
if ( (int) ( $va_s['sessions'] ?? 0 ) < 1 ) {
	return;
}
?>
<div class="va-card va-sessions">
	<h2 class="va-card-title"><?php esc_html_e( 'Visits', 'vireo-analytics' ); ?></h2>

	<div class="va-ai-exchange">
		<div class="va-ai-stat">
			<span class="va-ai-num"><?php echo esc_html( number_format_i18n( (int) $va_s['sessions'] ) ); ?></span>
			<span class="va-ai-label"><?php esc_html_e( 'visits', 'vireo-analytics' ); ?></span>
		</div>
		<?php if ( null !== ( $va_s['pages_per_visit'] ?? null ) ) : ?>
		<div class="va-ai-stat">
			<span class="va-ai-num"><?php echo esc_html( number_format_i18n( (float) $va_s['pages_per_visit'], 2 ) ); ?></span>
			<span class="va-ai-label"><?php esc_html_e( 'pages per visit', 'vireo-analytics' ); ?></span>
		</div>
		<?php endif; ?>
		<?php if ( null !== ( $va_s['bounce_rate'] ?? null ) ) : ?>
		<div class="va-ai-stat">
			<span class="va-ai-num"><?php echo esc_html( number_format_i18n( (float) $va_s['bounce_rate'], 1 ) ); ?>%</span>
			<span class="va-ai-label"><?php esc_html_e( 'read one page and left', 'vireo-analytics' ); ?></span>
		</div>
		<?php endif; ?>
	</div>

	<div class="va-sessions-cols">
		<?php
		foreach (
			[
				[ __( 'Arrived on', 'vireo-analytics' ), $va_entry_pages ?? [] ],
				[ __( 'Left from', 'vireo-analytics' ), $va_exit_pages ?? [] ],
			] as $va_col
		) :
			[ $va_heading, $va_list ] = $va_col;
			if ( ! $va_list ) {
				continue;
			}
			?>
			<div class="va-sessions-col">
				<h3 class="va-sessions-sub"><?php echo esc_html( $va_heading ); ?></h3>
				<table class="va-ai-table">
					<tbody>
					<?php foreach ( $va_list as $va_row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $va_row['path'] ); ?></td>
							<td class="va-num"><?php echo esc_html( number_format_i18n( (int) $va_row['count'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endforeach; ?>
	</div>

	<p class="va-ai-note">
		<?php esc_html_e( 'A visit is a run of pages read with no gap longer than thirty minutes. Only these totals are kept; the order of pages anyone read is never stored.', 'vireo-analytics' ); ?>
	</p>
</div>
