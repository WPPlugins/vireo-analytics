<?php
/**
 * Leaderboard — top countries, as a table: flag, name, change and visitors.
 *
 * The map and its Map/Table toggle are gone: the list carries the numbers,
 * and a shaded world took a third of the row to say less than ten rows do.
 *
 * Locals: $countries (array of rows from Dashboard::get_countries, top ten),
 *         $va_country_coverage (from Country_Coverage::for_range).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
use VireoAnalytics\Geo_Lookup;
use VireoAnalytics\Settings;

// Without the MMDB every visitor resolves to XX. Drop the unresolved rows and
// say what's actually wrong.
$geo_rows = [];
foreach ( (array) $countries as $row ) {
	if ( 'XX' !== strtoupper( (string) $row['code'] ) ) {
		$geo_rows[] = $row;
	}
}

$geo_missing = class_exists( Geo_Lookup::class ) && ! Geo_Lookup::resolves_countries();

$va_geo_blocked = isset( $va_unavailable['countries'] ) ? (string) $va_unavailable['countries'] : '';
$va_geo_filters = isset( $filters_obj ) && $filters_obj instanceof \VireoAnalytics\Filters ? $filters_obj : null;
?>
<div class="va-card va-board va-countries-card">
	<?php echo Dashboard::card_title( __( 'Top countries', 'vireo-analytics' ), $va_period ?? [ 'label' => '', 'title' => '', 'short' => '' ], false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>

	<?php if ( '' !== $va_geo_blocked ) : ?>
		<?php $va_unavailable_card( $va_geo_blocked ); ?>
	<?php elseif ( empty( $geo_rows ) && ! empty( $va_source_note['empty'] ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-sub"><?php echo esc_html( $va_source_note['empty'] ); ?></div>
		</div>
	<?php elseif ( empty( $geo_rows ) && $geo_missing ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'Countries are not being resolved', 'vireo-analytics' ); ?></div>
			<div class="va-empty-sub">
				<?php esc_html_e( 'The geo-location database is not installed, so every visitor is recorded as unknown. Your traffic is still being counted.', 'vireo-analytics' ); ?>
			</div>
			<?php // The one next step, as a button rather than a link at the end of a sentence. ?>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<p class="va-empty-action">
					<a class="button" href="<?php echo esc_url( Settings::url( 'tracking' ) . '#va-geo' ); ?>"><?php esc_html_e( 'Set it up', 'vireo-analytics' ); ?></a>
				</p>
			<?php endif; ?>
		</div>
	<?php elseif ( empty( $geo_rows ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'No country data yet', 'vireo-analytics' ); ?></div>
			<div class="va-empty-sub"><?php esc_html_e( 'Geo-located pageviews will appear here once visitors arrive.', 'vireo-analytics' ); ?></div>
		</div>
	<?php else : ?>
		<?php
		$va_cov       = isset( $va_country_coverage ) && is_array( $va_country_coverage ) ? $va_country_coverage : null;
		$va_cov_title = '';
		if ( null !== $va_cov && null !== $va_cov['share'] && $va_cov['share'] < 99.5 ) {
			/* translators: %s: percentage of visitors whose country is known */
			$va_cov_title = sprintf( __( 'Country known for %s%% of visitors.', 'vireo-analytics' ), number_format_i18n( (float) $va_cov['share'], $va_cov['share'] < 10 ? 1 : 0 ) );
		}
		?>
		<ul class="va-board-list va-countries-table"<?php echo '' !== $va_cov_title ? ' title="' . esc_attr( $va_cov_title ) . '"' : ''; ?>>
			<?php foreach ( $geo_rows as $row ) :
				$code  = strtoupper( (string) $row['code'] );
				$name  = (string) $row['name'];
				$count = (int) $row['visitors'];
				$chip  = Dashboard::delta_chip( $row['delta'] ?? null, $row['prior'] ?? null, 'up_good', $va_prior_cover ?? null );
				// A country stands alone as a filter, so the funnel only shows when nothing else is on.
				$va_filter_btn = ( isset( $va_row_filter ) && ( null === $va_geo_filters || ! $va_geo_filters->is_active() ) )
					/* translators: %s: a country name */
					? $va_row_filter( [ 'country' => $code ], sprintf( __( 'Filter by %s', 'vireo-analytics' ), $name ) )
					: '';
			?>
				<li class="va-board-row">
					<span class="va-board-lead">
						<span class="va-flag-wrap">
							<?php $flag = vireo_country_flag_emoji( $code ); ?>
							<?php if ( '' !== $flag ) : ?>
								<span class="va-flag va-flag-emoji" role="img" aria-label="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $flag ); ?></span>
							<?php else : ?>
								<span class="va-flag-fallback" aria-hidden="true"><?php echo esc_html( $code ); ?></span>
							<?php endif; ?>
						</span>
						<span class="va-board-label">
							<span class="va-board-label-main" title="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $name ); ?></span>
							<?php if ( isset( $va_engagement['country'][ $code ] ) ) : ?>
								<?php $va_eng = \VireoAnalytics\Engagement_Basics::engagement_text( $va_engagement['country'][ $code ] ); ?>
								<span class="va-board-label-sub va-board-engagement" title="<?php echo esc_attr( $va_eng['title'] ); ?>"><?php echo esc_html( $va_eng['line'] ); ?></span>
							<?php endif; ?>
						</span>
					</span>
					<span class="va-board-tail">
						<?php echo $va_filter_btn; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built ?>
						<?php if ( '' !== $chip ) : ?><?php echo wp_kses_post( $chip ); ?><?php endif; ?>
						<span class="va-board-count" title="<?php echo esc_attr( number_format_i18n( $count ) ); ?>"><?php echo esc_html( Dashboard::abbrev( $count ) ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( ! empty( $va_source_note['partial'] ) ) : ?>
			<p class="va-empty-sub va-source-note"><?php echo esc_html( $va_source_note['partial'] ); ?></p>
		<?php endif; ?>

	<?php endif; ?>
</div>
