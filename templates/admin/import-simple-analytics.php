<?php
/**
 * Import from Simple Analytics page template. Fills in the shared API screen.
 *
 * Expected in scope: see import-api-form.php.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template partial included inside a render method; locals are method-scoped at runtime.

$va_api = [
	'title'              => __( 'Import from Simple Analytics', 'vireo-analytics' ),
	'intro'              => __( 'Brings across daily pageviews and visitors, your pages, referrers, countries and device types, day by day. Everything is stored in your own database, the same as traffic recorded from here on.', 'vireo-analytics' ),
	'steps'              => [
		__( 'In Simple Analytics, open your account settings and choose API keys.', 'vireo-analytics' ),
		__( 'Create a key and copy it. It starts with sa_api_key_.', 'vireo-analytics' ),
		__( 'Enter the website exactly as it is listed in your dashboard, for example example.com.', 'vireo-analytics' ),
	],
	'key_label'          => __( 'API key', 'vireo-analytics' ),
	'target_label'       => __( 'Website', 'vireo-analytics' ),
	'target_placeholder' => 'example.com',
];

include VIREO_DIR . 'templates/admin/import-api-form.php';
