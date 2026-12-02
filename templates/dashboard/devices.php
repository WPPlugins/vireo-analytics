<?php
/**
 * Technology — device types, browsers and operating systems, side by side.
 *
 * One full-width card, three columns, each a third of the width: the label,
 * a short bar and the share sit together, where one tab at a time stretched
 * a bar across the whole card and left the label a screen away from its
 * number. Five rows each; the rest fold into "+N more".
 *
 * Locals: $devices (keys: browsers, os, devices) from Dashboard::get_devices().
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
use VireoAnalytics\Tech_Icons;

$panels = [
	'devices'  => [ 'title' => __( 'Device types', 'vireo-analytics' ),      'rows' => $devices['devices']  ?? [], 'icon' => 'device' ],
	'browsers' => [ 'title' => __( 'Browsers', 'vireo-analytics' ),          'rows' => $devices['browsers'] ?? [], 'icon' => 'browser' ],
	'os'       => [ 'title' => __( 'Operating systems', 'vireo-analytics' ), 'rows' => $devices['os']       ?? [], 'icon' => 'os' ],
];

$va_tech_blocked = isset( $va_unavailable['devices'] ) ? (string) $va_unavailable['devices'] : '';
$va_tech_filters = isset( $filters_obj ) && $filters_obj instanceof \VireoAnalytics\Filters ? $filters_obj : null;
$va_tech_period  = $va_period ?? [ 'label' => '', 'title' => '', 'short' => '' ];

// The filters on cannot be answered from the device table: say so and stop.
if ( '' !== $va_tech_blocked ) {
	?>
	<div class="va-card va-tech-card">
		<?php echo Dashboard::card_title( __( 'Technology', 'vireo-analytics' ), $va_tech_period, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>
		<?php $va_unavailable_card( $va_tech_blocked ); ?>
	</div>
	<?php
	return;
}

$va_has_any = false;
foreach ( $panels as $p ) {
	if ( ! empty( $p['rows'] ) ) {
		$va_has_any = true;
		break;
	}
}
if ( ! $va_has_any && empty( $va_source_note['empty'] ) ) {
	return;
}

$va_shown = 5;
?>
<div class="va-card va-tech-card">
	<?php echo Dashboard::card_title( __( 'Technology', 'vireo-analytics' ), $va_tech_period, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ?>

	<div class="va-tech-cols">
	<?php foreach ( $panels as $key => $panel ) : ?>
		<section class="va-tech-col" aria-labelledby="va-tech-head-<?php echo esc_attr( $key ); ?>">
			<h3 class="va-tech-head" id="va-tech-head-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $panel['title'] ); ?></h3>
			<?php if ( empty( $panel['rows'] ) ) : ?>
				<div class="va-empty va-empty-inline">
					<div class="va-empty-sub"><?php echo ! empty( $va_source_note['empty'] ) ? esc_html( $va_source_note['empty'] ) : esc_html__( 'No data for this period.', 'vireo-analytics' ); ?></div>
				</div>
			<?php else : ?>
				<div class="va-bars va-tech-bars">
					<?php foreach ( array_slice( $panel['rows'], 0, $va_shown ) as $r ) :
						$label = (string) $r['label'];
						$pct   = (float) ( $r['pct'] ?? 0 );
						$v     = (int) ( $r['visitors'] ?? 0 );
						$pp    = isset( $r['pp_delta'] ) ? (float) $r['pp_delta'] : null;
						$chip  = Dashboard::delta_chip_pp( $pp, $r['delta'] ?? null, 'up_good', $va_prior_cover ?? null, null === $pp ? null : $pct - $pp );

						switch ( $panel['icon'] ) {
							case 'browser': $icon = Tech_Icons::browser( $label ); break;
							case 'os':      $icon = Tech_Icons::os( $label );      break;
							default:        $icon = Dashboard::device_icon( $label );
						}

						// Device type is the one of these that is a filter. Browsers and
						// systems have no rollup of their own to filter the page by.
						$va_filter_btn = '';
						if ( 'device' === $panel['icon'] && isset( $va_row_filter ) && ( null === $va_tech_filters || ! $va_tech_filters->is_active() ) ) {
							$va_type = strtolower( (string) ( $r['type'] ?? '' ) );
							if ( in_array( $va_type, \VireoAnalytics\Filters::DEVICES, true ) ) {
								/* translators: %s: a device type, such as Mobile */
								$va_filter_btn = $va_row_filter( [ 'device' => $va_type ], sprintf( __( 'Filter by %s', 'vireo-analytics' ), $label ) );
							}
						}
						// A change under a point is not shown; it is in the tooltip.
						$va_row_title = number_format_i18n( $v ) . ' ' . _n( 'visitor', 'visitors', $v, 'vireo-analytics' );
						if ( null !== $pp && abs( $pp ) >= 0.1 && abs( $pp ) < 1 ) {
							$va_row_title .= ' · ' . sprintf(
								/* translators: 1: change in percentage points, 2: the share in the prior period */
								$pp > 0 ? __( 'Up %1$s points from %2$s%%', 'vireo-analytics' ) : __( 'Down %1$s points from %2$s%%', 'vireo-analytics' ),
								number_format_i18n( abs( $pp ), 1 ),
								number_format_i18n( $pct - $pp, 1 )
							);
						}

						// Pages per visit, time and bounce rate, keyed the way each rollup stores the row.
						$va_eng_dim = [ 'device' => 'device', 'browser' => 'browser', 'os' => 'os' ][ $panel['icon'] ] ?? '';
						$va_eng_key = 'device' === $va_eng_dim ? strtolower( (string) ( $r['type'] ?? '' ) ) : $label;
						$va_eng     = isset( $va_engagement[ $va_eng_dim ][ $va_eng_key ] ) ? \VireoAnalytics\Engagement_Basics::engagement_text( $va_engagement[ $va_eng_dim ][ $va_eng_key ] ) : null;
						if ( null !== $va_eng ) {
							$va_row_title .= ' · ' . $va_eng['title'];
						}
					?>
						<div class="va-bar-row" title="<?php echo esc_attr( $va_row_title ); ?>">
							<span class="va-bar-icon" aria-hidden="true"><?php
								// Inline SVG from the bundled set or a hand-drawn glyph; no user data.
								echo $icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							?></span>
							<span class="va-bar-body">
								<span class="va-bar-label">
									<?php echo esc_html( $label ); ?>
									<?php if ( '' !== $chip ) : ?><?php echo wp_kses_post( $chip ); ?><?php endif; ?>
								</span>
								<span class="va-bar-track">
									<span class="va-bar-fill" style="width: <?php echo esc_attr( (string) $pct ); ?>%"></span>
								</span>
								<?php if ( null !== $va_eng ) : ?>
									<span class="va-bar-sub va-board-engagement"><?php echo esc_html( $va_eng['line'] ); ?></span>
								<?php endif; ?>
							</span>
							<span class="va-bar-value"><?php echo esc_html( number_format_i18n( $pct, 1 ) ); ?>%</span>
							<?php echo $va_filter_btn; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where built ?>
						</div>
					<?php endforeach; ?>
				</div>
				<?php if ( count( $panel['rows'] ) > $va_shown ) : ?>
					<p class="va-tech-more">
						<?php
						$va_rest     = array_slice( $panel['rows'], $va_shown );
						$va_more     = count( $va_rest );
						$va_more_pct = array_sum( array_map( static fn( array $x ): float => (float) ( $x['pct'] ?? 0 ), $va_rest ) );
						echo esc_html(
							sprintf(
								/* translators: 1: number of further entries, 2: their combined share */
								_n( '+%1$s more, %2$s%% together', '+%1$s more, %2$s%% together', $va_more, 'vireo-analytics' ),
								number_format_i18n( $va_more ),
								number_format_i18n( $va_more_pct, 1 )
							)
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
	</div>
	<?php if ( $va_has_any && ! empty( $va_source_note['partial'] ) ) : ?>
		<p class="va-empty-sub va-source-note"><?php echo esc_html( $va_source_note['partial'] ); ?></p>
	<?php endif; ?>
</div>
