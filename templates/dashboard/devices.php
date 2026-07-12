<?php
/**
 * Row 4 — Browsers / OS / Devices.
 *
 * Locals: $devices (keys: browsers, os, devices) from Dashboard::get_devices().
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;

$panels = [
	[ 'title' => __( 'Browsers', 'vireo-analytics' ),          'rows' => $devices['browsers'] ?? [], 'icon' => 'browser' ],
	[ 'title' => __( 'Operating systems', 'vireo-analytics' ), 'rows' => $devices['os']       ?? [], 'icon' => 'os' ],
	[ 'title' => __( 'Device types', 'vireo-analytics' ),      'rows' => $devices['devices']  ?? [], 'icon' => 'device' ],
];
?>
<div class="va-row va-row-3">
	<?php foreach ( $panels as $panel ) : ?>
		<div class="va-card va-bars-card">
			<div class="va-card-title"><?php echo esc_html( $panel['title'] ); ?></div>
			<?php if ( empty( $panel['rows'] ) ) : ?>
				<div class="va-empty va-empty-inline">
					<div class="va-empty-sub"><?php esc_html_e( 'No data for this period.', 'vireo-analytics' ); ?></div>
				</div>
			<?php else : ?>
				<div class="va-bars">
					<?php foreach ( $panel['rows'] as $r ) :
						$label = (string) $r['label'];
						$pct   = (float) ( $r['pct'] ?? 0 );
						$v     = (int) ( $r['visitors'] ?? 0 );
						$chip  = Dashboard::delta_chip( $r['delta'] ?? null );

						switch ( $panel['icon'] ) {
							case 'browser': $icon = Dashboard::browser_icon( $label ); break;
							case 'os':      $icon = Dashboard::os_icon( $label );      break;
							default:        $icon = Dashboard::device_icon( $label );
						}
					?>
						<div class="va-bar-row" title="<?php echo esc_attr( number_format_i18n( $v ) . ' ' . _n( 'visitor', 'visitors', $v, 'vireo-analytics' ) ); ?>">
							<span class="va-bar-icon" aria-hidden="true"><?php
								// Inline SVG returned by Dashboard::*_icon() — server-generated
								// from a hardcoded set of strings, no user data.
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
							</span>
							<span class="va-bar-value"><?php echo esc_html( number_format_i18n( $pct, 1 ) ); ?>%</span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
</div>
