<?php
/**
 * Leaderboard — top countries. Renders as a heatmap by default with a
 * toggle to a precise-numbers table. The map is a vendored SVG coloured
 * by visitor quintile client-side.
 *
 * Locals: $countries     (array of rows from Dashboard::get_countries, top ten),
 *         $countries_map (every country in the range, for shading the map).
 */

defined( 'ABSPATH' ) || exit;


// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime, not true globals.
use VireoAnalytics\Dashboard;
use VireoAnalytics\Geo_Lookup;
use VireoAnalytics\Settings;

// Without the MMDB every visitor resolves to XX, which matches no country on the
// map. Left alone that paints an empty world and reads as a broken card, so drop
// the unresolved rows and say what's actually wrong.
$geo_rows = [];
foreach ( (array) $countries as $row ) {
	if ( 'XX' !== strtoupper( (string) $row['code'] ) ) {
		$geo_rows[] = $row;
	}
}

$geo_missing = class_exists( Geo_Lookup::class ) && ! Geo_Lookup::resolves_countries();

$map_rows = [];
foreach ( (array) ( $countries_map ?? $geo_rows ) as $row ) {
	if ( 'XX' === strtoupper( (string) $row['code'] ) ) {
		continue;
	}
	$map_rows[] = [
		'code'      => strtoupper( (string) $row['code'] ),
		'name'      => (string) $row['name'],
		'visitors'  => (int) $row['visitors'],
		'pageviews' => (int) $row['pageviews'],
		'rank'      => count( $map_rows ) + 1,
	];
}
$map_src = VIREO_URL . 'assets/svg/world-map.svg';
?>
<div class="va-card va-board va-countries-card" data-va-map-toggle>
	<div class="va-card-head">
		<h2 class="va-card-title"><?php esc_html_e( 'Top countries', 'vireo-analytics' ); ?></h2>
		<div class="va-view-toggle" role="group" aria-label="<?php esc_attr_e( 'View', 'vireo-analytics' ); ?>">
			<button type="button" class="va-view-btn is-active" data-va-view="map"><?php esc_html_e( 'Map', 'vireo-analytics' ); ?></button>
			<button type="button" class="va-view-btn" data-va-view="table"><?php esc_html_e( 'Table', 'vireo-analytics' ); ?></button>
		</div>
	</div>

	<?php if ( empty( $geo_rows ) && $geo_missing ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'Countries are not being resolved', 'vireo-analytics' ); ?></div>
			<div class="va-empty-sub">
				<?php esc_html_e( 'The geo-location database is not installed, so every visitor is recorded as unknown. Your traffic is still being counted.', 'vireo-analytics' ); ?>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( Settings::url( 'tracking' ) . '#va-geo' ); ?>"><?php esc_html_e( 'Set it up', 'vireo-analytics' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
	<?php elseif ( empty( $geo_rows ) ) : ?>
		<div class="va-empty va-empty-inline">
			<div class="va-empty-title"><?php esc_html_e( 'No country data yet', 'vireo-analytics' ); ?></div>
			<div class="va-empty-sub"><?php esc_html_e( 'Geo-located pageviews will appear here once visitors arrive.', 'vireo-analytics' ); ?></div>
		</div>
	<?php else : ?>

		<div class="va-world-map"
			data-va-map
			data-va-map-src="<?php echo esc_attr( esc_url( $map_src ) ); ?>"
			data-va-map-data="<?php echo esc_attr( wp_json_encode( $map_rows ) ); ?>"
			aria-label="<?php esc_attr_e( 'World map of visitor distribution', 'vireo-analytics' ); ?>"
			role="img">
		</div>

		<?php // The list stays under the map: the map shows the spread, the list the numbers, and together they fill the column. ?>
		<ul class="va-board-list va-countries-table" data-va-map-table>
			<?php foreach ( $geo_rows as $row ) :
				$code  = strtoupper( (string) $row['code'] );
				$codeL = strtolower( $code );
				$name  = (string) $row['name'];
				$count = (int) $row['visitors'];
				$chip  = Dashboard::delta_chip( $row['delta'] ?? null, $row['prior'] ?? null );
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
						</span>
					</span>
					<span class="va-board-tail">
						<?php if ( '' !== $chip ) : ?><?php echo wp_kses_post( $chip ); ?><?php endif; ?>
						<span class="va-board-count" title="<?php echo esc_attr( number_format_i18n( $count ) ); ?>"><?php echo esc_html( Dashboard::abbrev( $count ) ); ?></span>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>

	<?php endif; ?>
</div>
