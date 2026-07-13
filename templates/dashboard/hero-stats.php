<?php
/**
 * Row 1 — Hero totals.
 *
 * Locals: $hero (from Dashboard::get_hero_stats).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;

$pageviews   = (int) ( $hero['pageviews'] ?? 0 );
$visitors    = (int) ( $hero['visitors'] ?? 0 );
$avg_daily   = (int) ( $hero['avg_daily'] ?? 0 );
$prior       = $hero['prior'] ?? null;
$sparkline   = $hero['sparkline'] ?? [];

$pv_chip = null !== $prior ? Dashboard::delta_chip( $pageviews - (int) $prior['pageviews'], (int) $prior['pageviews'] ) : '';
$vi_chip = null !== $prior ? Dashboard::delta_chip( $visitors  - (int) $prior['visitors'],  (int) $prior['visitors']  ) : '';
$av_chip = null !== $prior ? Dashboard::delta_chip( $avg_daily - (int) $prior['avg_daily'], (int) $prior['avg_daily'] ) : '';
?>
<div class="va-row va-row-3 va-hero">

	<div class="va-card va-hero-card">
		<div class="va-card-title"><?php esc_html_e( 'Pageviews', 'vireo-analytics' ); ?></div>
		<div class="va-hero-body">
			<div class="va-hero-num" title="<?php echo esc_attr( number_format_i18n( $pageviews ) ); ?>"
				data-va-tween="<?php echo esc_attr( $pageviews ); ?>">
				<?php echo esc_html( Dashboard::abbrev( $pageviews ) ); ?>
			</div>
			<?php if ( '' !== $pv_chip ) : ?><div class="va-hero-chip"><?php echo wp_kses_post( $pv_chip ); ?></div><?php endif; ?>
		</div>
		<div class="va-hero-sub"><?php esc_html_e( 'in the selected range', 'vireo-analytics' ); ?></div>
	</div>

	<?php
	// Visitor identity is a salted hash and the salt is regenerated daily, so the
	// same person is deliberately unrecognisable tomorrow. Uniqueness therefore
	// only exists within a day, and a multi-day figure is the sum of daily
	// uniques: someone who came back on three days counts three times. Say so
	// rather than calling it "unique this period", which it isn't.
	$multi_day = (int) ( $hero['days'] ?? 1 ) > 1;
	$vi_sub    = $multi_day
		? __( 'daily uniques, summed', 'vireo-analytics' )
		: __( 'unique today', 'vireo-analytics' );
	$vi_hint   = $multi_day
		? __( 'Someone who visits on more than one day is counted once per day. Visitors are identified by a hash whose salt is regenerated every night, so the same person cannot be recognised across days. That is deliberate: it is what lets Vireo track visitors without cookies and without consent.', 'vireo-analytics' )
		: __( 'Unique visitors today.', 'vireo-analytics' );
	?>
	<div class="va-card va-hero-card">
		<div class="va-card-title"><?php esc_html_e( 'Visitors', 'vireo-analytics' ); ?></div>
		<div class="va-hero-body">
			<div class="va-hero-num" title="<?php echo esc_attr( number_format_i18n( $visitors ) ); ?>"
				data-va-tween="<?php echo esc_attr( $visitors ); ?>">
				<?php echo esc_html( Dashboard::abbrev( $visitors ) ); ?>
			</div>
			<?php if ( '' !== $vi_chip ) : ?><div class="va-hero-chip"><?php echo wp_kses_post( $vi_chip ); ?></div><?php endif; ?>
		</div>
		<div class="va-hero-sub" title="<?php echo esc_attr( $vi_hint ); ?>"><?php echo esc_html( $vi_sub ); ?></div>
	</div>

	<div class="va-card va-hero-card va-hero-card-spark">
		<div class="va-card-title"><?php esc_html_e( 'Average daily traffic', 'vireo-analytics' ); ?></div>
		<div class="va-hero-body">
			<div class="va-hero-num" title="<?php echo esc_attr( number_format_i18n( $avg_daily ) ); ?>"
				data-va-tween="<?php echo esc_attr( $avg_daily ); ?>">
				<?php echo esc_html( Dashboard::abbrev( $avg_daily ) ); ?>
			</div>
			<?php if ( '' !== $av_chip ) : ?><div class="va-hero-chip"><?php echo wp_kses_post( $av_chip ); ?></div><?php endif; ?>
		</div>
		<div class="va-hero-spark" data-va-hero-spark
			data-va-series="<?php echo esc_attr( wp_json_encode( $sparkline ) ); ?>"></div>
		<div class="va-hero-sub">
			<?php
			printf(
				/* translators: %d: number of days */
				esc_html( _n( 'over %d day', 'over %d days', (int) ( $hero['days'] ?? 0 ), 'vireo-analytics' ) ),
				(int) ( $hero['days'] ?? 0 )
			);
			?>
		</div>
	</div>

</div>
