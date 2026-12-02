<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Pins the likely cause of a spike or dip on the chart without anyone typing it.
 *
 * Only object titles and types are recorded: a post title, a plugin name, a
 * version number, the names of the Vireo settings that changed. Never values,
 * never who did it.
 *
 * One row per cause per day. A bulk update of ten plugins is one note, and
 * saving the same post five times is one note, so a burst of activity cannot
 * bury the chart in pins.
 */
final class Auto_Annotations {

	public const SOURCE = 'auto';

	private const MAX_LABEL = 160;

	/** Share of a published post's text that must change for an update to count. */
	private const SUBSTANTIAL = 0.2;

	public static function boot(): void {
		add_action( 'transition_post_status', [ __CLASS__, 'on_transition' ], 10, 3 );
		add_action( 'post_updated', [ __CLASS__, 'on_post_updated' ], 10, 3 );
		add_action( 'activated_plugin', [ __CLASS__, 'on_plugin_activated' ] );
		add_action( 'switch_theme', [ __CLASS__, 'on_theme_switched' ], 10, 2 );
		add_action( 'upgrader_process_complete', [ __CLASS__, 'on_upgrade' ], 10, 2 );
		add_action( '_core_updated_successfully', [ __CLASS__, 'on_core_updated' ] );
		add_action( 'update_option_' . Settings::OPTION_KEY, [ __CLASS__, 'on_settings_updated' ], 10, 2 );
	}

	public static function enabled(): bool {
		$settings = function_exists( 'vireo_get_settings' ) ? vireo_get_settings() : [];
		return ! empty( $settings['auto_annotations'] );
	}

	/** @param object|\WP_Post $post */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! self::trackable_post( $post ) ) {
			return;
		}

		self::record(
			/* translators: %s: title of the post or page. */
			sprintf( __( 'Published: %s', 'vireo-analytics' ), self::post_title( $post ) ),
			'post:' . (int) $post->ID
		);
	}

	/**
	 * @param int       $post_id
	 * @param \WP_Post  $after
	 * @param \WP_Post  $before
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status || ! self::trackable_post( $after ) ) {
			return;
		}

		if ( ! self::is_substantial( (string) $before->post_title, (string) $before->post_content, (string) $after->post_title, (string) $after->post_content ) ) {
			return;
		}

		self::record(
			/* translators: %s: title of the post or page. */
			sprintf( __( 'Updated: %s', 'vireo-analytics' ), self::post_title( $after ) ),
			'post:' . (int) $post_id
		);
	}

	public static function is_substantial( string $old_title, string $old_content, string $new_title, string $new_content ): bool {
		if ( $old_title !== $new_title ) {
			return true;
		}

		$old = strlen( wp_strip_all_tags( $old_content ) );
		$new = strlen( wp_strip_all_tags( $new_content ) );

		if ( $old === $new && $old_content === $new_content ) {
			return false;
		}

		return abs( $new - $old ) / max( $old, 1 ) >= self::SUBSTANTIAL;
	}

	public static function on_plugin_activated( $plugin ): void {
		$name = self::plugin_name( (string) $plugin );

		if ( 'vireo-analytics' === dirname( (string) $plugin ) || '' === $name ) {
			return;
		}

		self::record_list( __( 'Plugin activated', 'vireo-analytics' ), [ $name ], 'plugin-activated' );
	}

	/** @param string $new_name */
	public static function on_theme_switched( $new_name, $new_theme = null ): void {
		if ( ! self::enabled() ) {
			return;
		}

		/* translators: %s: theme name. */
		$label    = mb_substr( sprintf( __( 'Theme switched to %s', 'vireo-analytics' ), self::clean( (string) $new_name ) ), 0, self::MAX_LABEL );
		$date     = vireo_bucket_date();
		$existing = self::find( $date, 'theme-switched' );

		if ( null === $existing ) {
			self::insert( $date, $label, 'theme-switched' );
		} elseif ( $label !== $existing['label'] ) {
			self::update_label( $existing['id'], $label );
		}
	}

	/**
	 * @param object $upgrader
	 * @param array  $extra
	 */
	public static function on_upgrade( $upgrader, $extra ): void {
		if ( ! is_array( $extra ) || 'update' !== ( $extra['action'] ?? '' ) ) {
			return;
		}

		$type = (string) ( $extra['type'] ?? '' );

		if ( 'plugin' === $type ) {
			$files = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : ( isset( $extra['plugin'] ) ? [ $extra['plugin'] ] : [] );
			$names = array_filter( array_map( [ __CLASS__, 'plugin_name' ], array_map( 'strval', $files ) ) );
			self::record_list( __( 'Plugins updated', 'vireo-analytics' ), array_values( $names ), 'plugins-updated' );
		} elseif ( 'theme' === $type ) {
			$slugs = isset( $extra['themes'] ) ? (array) $extra['themes'] : ( isset( $extra['theme'] ) ? [ $extra['theme'] ] : [] );
			$names = array_filter( array_map( [ __CLASS__, 'theme_name' ], array_map( 'strval', $slugs ) ) );
			self::record_list( __( 'Themes updated', 'vireo-analytics' ), array_values( $names ), 'themes-updated' );
		}
	}

	public static function on_core_updated( $version ): void {
		self::record(
			/* translators: %s: WordPress version number. */
			sprintf( __( 'WordPress updated to %s', 'vireo-analytics' ), self::clean( (string) $version ) ),
			'core-updated'
		);
	}

	/**
	 * @param mixed $old
	 * @param mixed $new
	 */
	public static function on_settings_updated( $old, $new ): void {
		if ( ! is_array( $old ) || ! is_array( $new ) ) {
			return;
		}

		$changed = [];
		foreach ( Backup::SETTINGS_KEYS as $key ) {
			if ( ( $old[ $key ] ?? null ) != ( $new[ $key ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- an unchecked box is false, absent or 0
				$changed[] = str_replace( '_', ' ', $key );
			}
		}

		self::record_list( __( 'Vireo settings changed', 'vireo-analytics' ), $changed, 'settings' );
	}

	/**
	 * Adds names to today's note for the same cause, or starts it.
	 *
	 * @param string[] $items
	 */
	public static function record_list( string $prefix, array $items, string $ref ): void {
		if ( [] === $items || ! self::enabled() ) {
			return;
		}

		$date     = vireo_bucket_date();
		$existing = self::find( $date, $ref );
		$names    = $items;
		$hidden   = 0;

		if ( null !== $existing ) {
			$body = (string) preg_replace( '/^[^:]*:\s*/', '', $existing['label'] );
			if ( 1 === preg_match( '/ \+(\d+) more$/', $body, $tail ) ) {
				$hidden = (int) $tail[1];
				$body   = substr( $body, 0, -strlen( $tail[0] ) );
			}
			$names = array_values( array_unique( array_merge( explode( ', ', $body ), $items ) ) );
		}

		$label = self::fit( $prefix . ': ', $names, $hidden );

		if ( null === $existing ) {
			self::insert( $date, $label, $ref );
		} elseif ( $label !== $existing['label'] ) {
			self::update_label( $existing['id'], $label );
		}
	}

	public static function record( string $label, string $ref ): void {
		if ( ! self::enabled() ) {
			return;
		}

		$date = vireo_bucket_date();

		if ( null !== self::find( $date, $ref ) ) {
			return;
		}

		self::insert( $date, mb_substr( $label, 0, self::MAX_LABEL ), $ref );
	}

	/** Joins as many names as fit, then says how many more there were. */
	public static function fit( string $prefix, array $names, int $hidden = 0 ): string {
		$text = $prefix . implode( ', ', $names );

		if ( 0 === $hidden && mb_strlen( $text ) <= self::MAX_LABEL ) {
			return $text;
		}

		$kept = [];
		foreach ( $names as $i => $name ) {
			$more = count( $names ) - $i + $hidden;
			/* translators: %d: how many more items there are. */
			$tail = ' ' . sprintf( __( '+%d more', 'vireo-analytics' ), $more );
			$next = $prefix . implode( ', ', array_merge( $kept, [ $name ] ) );
			if ( mb_strlen( $next . $tail ) > self::MAX_LABEL ) {
				return $prefix . implode( ', ', $kept ) . $tail;
			}
			$kept[] = $name;
		}

		if ( $hidden > 0 ) {
			/* translators: %d: how many more items there are. */
			return $prefix . implode( ', ', $kept ) . ' ' . sprintf( __( '+%d more', 'vireo-analytics' ), $hidden );
		}

		return mb_substr( $text, 0, self::MAX_LABEL );
	}

	/** @param object $post */
	private static function trackable_post( $post ): bool {
		if ( ! is_object( $post ) || ! isset( $post->ID, $post->post_type ) ) {
			return false;
		}

		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return false;
		}

		$type = get_post_type_object( (string) $post->post_type );

		return null !== $type && ! empty( $type->public ) && 'attachment' !== $post->post_type;
	}

	/** @param object $post */
	private static function post_title( $post ): string {
		$title = self::clean( (string) $post->post_title );
		return '' === $title ? __( '(no title)', 'vireo-analytics' ) : $title;
	}

	private static function plugin_name( string $file ): string {
		if ( '' === $file ) {
			return '';
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$path = WP_PLUGIN_DIR . '/' . $file;
		$name = is_readable( $path ) ? (string) ( get_plugin_data( $path, false, false )['Name'] ?? '' ) : '';

		return self::clean( '' !== $name ? $name : dirname( $file ) );
	}

	private static function theme_name( string $slug ): string {
		$theme = wp_get_theme( $slug );
		$name  = $theme->exists() ? (string) $theme->get( 'Name' ) : $slug;

		return self::clean( $name );
	}

	private static function clean( string $text ): string {
		return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) ?? '' );
	}

	/** @return array{id:int,label:string}|null */
	private static function find( string $date, string $ref ): ?array {
		global $wpdb;

		$table = Annotations::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- dedupe probe, must see the row just written
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, label FROM {$table} WHERE source = %s AND date = %s AND ref = %s LIMIT 1", self::SOURCE, $date, $ref ),
			ARRAY_A
		);

		return is_array( $row ) ? [ 'id' => (int) $row['id'], 'label' => (string) $row['label'] ] : null;
	}

	private static function insert( string $date, string $label, string $ref ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- write
		$wpdb->insert(
			Annotations::table_name(),
			[
				'date'       => $date,
				'label'      => $label,
				'source'     => self::SOURCE,
				'ref'        => substr( $ref, 0, 64 ),
				'created_by' => 0,
				'created_at' => time(),
			],
			[ '%s', '%s', '%s', '%s', '%d', '%d' ]
		);
	}

	private static function update_label( int $id, string $label ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- write
		$wpdb->update( Annotations::table_name(), [ 'label' => $label ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}
}
