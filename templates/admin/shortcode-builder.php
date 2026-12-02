<?php
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method.
use VireoAnalytics\Report_Shortcodes;
use VireoAnalytics\Settings;
use VireoAnalytics\Shortcode_Builder;

$reports  = Shortcode_Builder::reports();
$first    = (string) array_key_first( $reports );
$settings = admin_url( 'admin.php?page=' . Settings::PAGE_SLUG );

$periods_posts = [
	'7'   => __( 'Last 7 days', 'vireo-analytics' ),
	'30'  => __( 'Last 30 days', 'vireo-analytics' ),
	'90'  => __( 'Last 90 days', 'vireo-analytics' ),
	'all' => __( 'All time', 'vireo-analytics' ),
];
$periods_site  = [ 'today' => __( 'Today', 'vireo-analytics' ) ] + $periods_posts;
$periods_refs  = array_diff_key( $periods_posts, [ 'all' => 1 ] );
$categories    = [
	'all'      => __( 'All sources', 'vireo-analytics' ),
	'search'   => __( 'Search engines', 'vireo-analytics' ),
	'social'   => __( 'Social networks', 'vireo-analytics' ),
	'ai'       => __( 'AI assistants', 'vireo-analytics' ),
	'email'    => __( 'Email', 'vireo-analytics' ),
	'referral' => __( 'Other websites', 'vireo-analytics' ),
];
?>
<div class="wrap va-sc">
	<h1><?php esc_html_e( 'Report shortcodes', 'vireo-analytics' ); ?></h1>
	<p class="va-sc__intro"><?php esc_html_e( 'Show a Vireo number on any page, post or widget. Pick a report, set it up, check the preview and copy the shortcode.', 'vireo-analytics' ); ?></p>

	<div class="va-sc__layout">
		<form class="va-sc__form" id="va-sc-form">
			<div class="va-sc__field">
				<label for="va-sc-report"><?php esc_html_e( 'Report', 'vireo-analytics' ); ?></label>
				<select id="va-sc-report" name="report">
					<?php foreach ( $reports as $key => $report ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" data-fields="<?php echo esc_attr( implode( ' ', $report['fields'] ) ); ?>" data-description="<?php echo esc_attr( $report['description'] ); ?>" <?php selected( $key, $first ); ?>><?php echo esc_html( $report['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description" id="va-sc-description"><?php echo esc_html( $reports[ $first ]['description'] ); ?></p>
			</div>

			<div class="va-sc__field" data-field="number">
				<label for="va-sc-number"><?php esc_html_e( 'Number of items', 'vireo-analytics' ); ?></label>
				<input type="number" id="va-sc-number" name="number" value="5" min="1" max="<?php echo esc_attr( (string) Report_Shortcodes::MAX_NUMBER ); ?>" />
			</div>

			<div class="va-sc__field" data-field="post_id">
				<label for="va-sc-post-id"><?php esc_html_e( 'Post ID', 'vireo-analytics' ); ?></label>
				<input type="number" id="va-sc-post-id" name="post_id" value="" min="1" />
				<p class="description"><?php esc_html_e( 'Leave empty to count the page the shortcode is placed on. The preview needs a post ID.', 'vireo-analytics' ); ?></p>
			</div>

			<div class="va-sc__field" data-field="period_posts">
				<label for="va-sc-period-posts"><?php esc_html_e( 'Period', 'vireo-analytics' ); ?></label>
				<select id="va-sc-period-posts" name="period">
					<?php foreach ( $periods_posts as $value => $text ) : ?>
						<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( '30', (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="va-sc__field" data-field="period_site">
				<label for="va-sc-period-site"><?php esc_html_e( 'Period', 'vireo-analytics' ); ?></label>
				<select id="va-sc-period-site" name="period">
					<?php foreach ( $periods_site as $value => $text ) : ?>
						<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( '30', (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="va-sc__field" data-field="period_refs">
				<label for="va-sc-period-refs"><?php esc_html_e( 'Period', 'vireo-analytics' ); ?></label>
				<select id="va-sc-period-refs" name="period">
					<?php foreach ( $periods_refs as $value => $text ) : ?>
						<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( '30', (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="va-sc__field" data-field="metric">
				<label for="va-sc-metric"><?php esc_html_e( 'Count', 'vireo-analytics' ); ?></label>
				<select id="va-sc-metric" name="metric">
					<option value="visitors"><?php esc_html_e( 'Visitors', 'vireo-analytics' ); ?></option>
					<option value="pageviews"><?php esc_html_e( 'Pageviews', 'vireo-analytics' ); ?></option>
				</select>
			</div>

			<div class="va-sc__field" data-field="category">
				<label for="va-sc-category"><?php esc_html_e( 'Source category', 'vireo-analytics' ); ?></label>
				<select id="va-sc-category" name="category">
					<?php foreach ( $categories as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="va-sc__field" data-field="display">
				<label for="va-sc-display"><?php esc_html_e( 'Layout', 'vireo-analytics' ); ?></label>
				<select id="va-sc-display" name="display">
					<option value="list"><?php esc_html_e( 'List', 'vireo-analytics' ); ?></option>
					<option value="thumbnails"><?php esc_html_e( 'With thumbnails', 'vireo-analytics' ); ?></option>
				</select>
			</div>

			<div class="va-sc__field va-sc__field--check" data-field="show_views">
				<label for="va-sc-show-views">
					<input type="checkbox" id="va-sc-show-views" name="show_views" value="yes" />
					<?php esc_html_e( 'Show the view count next to each post', 'vireo-analytics' ); ?>
				</label>
			</div>

			<?php foreach ( $reports as $report_id => $report ) : ?>
				<?php foreach ( $report['options'] ?? [] as $opt_key => $opt ) : ?>
					<?php $opt_dom = 'va-sc-r-' . $report_id . '-' . $opt_key; ?>
					<div class="va-sc__field<?php echo 'checkbox' === $opt['type'] ? ' va-sc__field--check' : ''; ?>" data-field="<?php echo esc_attr( 'r:' . $report_id . ':' . $opt_key ); ?>" hidden>
						<?php if ( 'checkbox' === $opt['type'] ) : ?>
							<label for="<?php echo esc_attr( $opt_dom ); ?>">
								<input type="checkbox" id="<?php echo esc_attr( $opt_dom ); ?>" name="<?php echo esc_attr( $opt_key ); ?>" value="yes" <?php checked( 'yes', $opt['default'] ); ?> disabled />
								<?php echo esc_html( $opt['label'] ); ?>
							</label>
						<?php else : ?>
							<label for="<?php echo esc_attr( $opt_dom ); ?>"><?php echo esc_html( $opt['label'] ); ?></label>
							<?php if ( 'select' === $opt['type'] ) : ?>
								<select id="<?php echo esc_attr( $opt_dom ); ?>" name="<?php echo esc_attr( $opt_key ); ?>" disabled>
									<?php foreach ( $opt['choices'] as $value => $text ) : ?>
										<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (string) $value, $opt['default'] ); ?>><?php echo esc_html( $text ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php elseif ( 'number' === $opt['type'] ) : ?>
								<input type="number" id="<?php echo esc_attr( $opt_dom ); ?>" name="<?php echo esc_attr( $opt_key ); ?>" value="<?php echo esc_attr( $opt['default'] ); ?>" min="<?php echo esc_attr( (string) $opt['min'] ); ?>" max="<?php echo esc_attr( (string) $opt['max'] ); ?>" disabled />
							<?php else : ?>
								<input type="text" id="<?php echo esc_attr( $opt_dom ); ?>" name="<?php echo esc_attr( $opt_key ); ?>" value="<?php echo esc_attr( $opt['default'] ); ?>" maxlength="<?php echo esc_attr( (string) Report_Shortcodes::MAX_LABEL ); ?>" disabled />
							<?php endif; ?>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			<?php endforeach; ?>

			<div class="va-sc__field" data-field="label">
				<label for="va-sc-label"><?php esc_html_e( 'Label', 'vireo-analytics' ); ?></label>
				<input type="text" id="va-sc-label" name="label" value="" maxlength="<?php echo esc_attr( (string) Report_Shortcodes::MAX_LABEL ); ?>" />
				<p class="description"><?php esc_html_e( 'Optional text shown above a list or in front of a number.', 'vireo-analytics' ); ?></p>
			</div>
		</form>

		<div class="va-sc__side">
			<div class="va-sc__panel">
				<h2><?php esc_html_e( 'Shortcode', 'vireo-analytics' ); ?></h2>
				<div class="va-sc__code">
					<code id="va-sc-code" tabindex="0"></code>
					<button type="button" class="button button-primary" id="va-sc-copy" data-va-label="<?php esc_attr_e( 'Copy shortcode', 'vireo-analytics' ); ?>"><?php esc_html_e( 'Copy shortcode', 'vireo-analytics' ); ?></button>
				</div>
			</div>

			<div class="va-sc__panel">
				<h2><?php esc_html_e( 'Preview', 'vireo-analytics' ); ?></h2>
				<div class="va-sc__preview" id="va-sc-preview" aria-live="polite"></div>
				<p class="va-sc__notice" id="va-sc-counters-notice" hidden>
					<?php
					printf(
						/* translators: %s: link to the Settings screen */
						esc_html__( 'Site-wide numbers stay hidden from visitors until %s is turned on in Settings.', 'vireo-analytics' ),
						'<a href="' . esc_url( $settings ) . '">' . esc_html__( 'Public counters', 'vireo-analytics' ) . '</a>'
					);
					?>
				</p>
				<p class="va-sc__notice" id="va-sc-private-notice" hidden>
					<?php esc_html_e( 'This report is not shown to visitors, so the shortcode prints nothing on the page.', 'vireo-analytics' ); ?>
				</p>
			</div>
		</div>
	</div>
</div>
