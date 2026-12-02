<?php
/**
 * Import from Fathom Analytics page template. Fills in the shared API screen.
 *
 * Expected in scope: see import-api-form.php.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

$va_api = [
	'title'              => __( 'Import from Fathom Analytics', 'vireo-analytics' ),
	'intro'              => __( 'Brings across daily pageviews and visitors, your pages, referrers, countries, and browsers, operating systems and device types, day by day. Everything is stored in your own database, the same as traffic recorded from here on.', 'vireo-analytics' ),
	'steps'              => [
		__( 'In Fathom, open Settings, then API, and choose Create new.', 'vireo-analytics' ),
		__( 'Name the token and give it read access to the site, then save. Fathom shows the token once, so copy it straight away.', 'vireo-analytics' ),
		__( 'The site ID is the code after data-site in your Fathom tracking snippet.', 'vireo-analytics' ),
	],
	'key_label'          => __( 'API token', 'vireo-analytics' ),
	'target_label'       => __( 'Site ID', 'vireo-analytics' ),
	'target_placeholder' => 'ABCDEFGH',
];

include VIREO_DIR . 'templates/admin/import-api-form.php';
