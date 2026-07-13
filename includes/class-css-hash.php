<?php
/**
 * Content-hashed CSS filenames for cache-busting behind CDNs that ignore
 * query strings on static assets (notably Cloudflare).
 *
 * The canonical file is `{plugin}/assets/css/dashboard.css` — read-only,
 * ships in the plugin. On first enqueue we copy it to
 * `{uploads}/vireo-analytics-assets/dashboard.{md5[0,8]}.css` and serve from
 * there. When the canonical file changes, we build a new hashed copy and
 * prune stale ones. The current hash is cached in an option keyed by the
 * canonical file's mtime so we don't hash on every request.
 *
 * Writing to the uploads dir (rather than the plugin folder) is a
 * wp.org Plugin Directory requirement: plugin folders get wiped on
 * upgrade and aren't a permitted write location for runtime data.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class CSS_Hash {

	private const OPTION = 'vireo_css_hash';

	/**
	 * Sibling of the data dir, never under it: `vireo_data_dir()` is hardened
	 * with a deny-all .htaccess, and Apache applies that to every child, so a
	 * stylesheet written inside it would 403 and the dashboard would render
	 * unstyled.
	 */
	private const DIR_NAME = 'vireo-analytics-assets';

	/**
	 * Resolve the URL to serve for the dashboard CSS. Returns the canonical
	 * plugin URL when the hashed copy can't be built (uploads unwritable,
	 * source missing, etc.) — the result is always usable.
	 */
	public static function dashboard_url(): string {
		$source = VIREO_DIR . 'assets/css/dashboard.css';
		$canonical_url = VIREO_URL . 'assets/css/dashboard.css';

		if ( ! is_readable( $source ) ) {
			return $canonical_url;
		}

		$write_dir = self::write_dir();
		$write_url = self::write_url();
		if ( '' === $write_dir || '' === $write_url ) {
			return $canonical_url;
		}

		$mtime  = (int) @filemtime( $source );
		$cached = get_option( self::OPTION, [] );
		if ( is_array( $cached )
			&& isset( $cached['mtime'], $cached['hash'], $cached['file'] )
			&& (int) $cached['mtime'] === $mtime
			&& file_exists( $write_dir . '/' . $cached['file'] )
		) {
			return $write_url . '/' . (string) $cached['file'];
		}

		$hash = substr( (string) @md5_file( $source ), 0, 8 );
		if ( '' === $hash ) {
			return $canonical_url;
		}

		$hashed_name = "dashboard.{$hash}.css";
		$hashed_path = $write_dir . '/' . $hashed_name;

		if ( ! self::ensure_dir( $write_dir ) ) {
			return $canonical_url;
		}

		if ( ! file_exists( $hashed_path ) ) {
			if ( ! @copy( $source, $hashed_path ) ) {
				return $canonical_url;
			}
			self::prune( $write_dir, $hashed_name );
		}

		update_option(
			self::OPTION,
			[
				'mtime' => $mtime,
				'hash'  => $hash,
				'file'  => $hashed_name,
			],
			false
		);

		return $write_url . '/' . $hashed_name;
	}

	/**
	 * Backwards-compatible filename accessor. New code should call
	 * `dashboard_url()` directly. Kept so any older callers that joined the
	 * filename onto a plugin URL don't break — the value points at the
	 * hashed file under uploads, so joining with the plugin URL would 404.
	 *
	 * @deprecated since 0.2.0, use dashboard_url() instead.
	 */
	public static function dashboard_filename(): string {
		$cached = get_option( self::OPTION, [] );
		if ( is_array( $cached ) && ! empty( $cached['file'] ) ) {
			return (string) $cached['file'];
		}
		// Force a rebuild + cache update by calling dashboard_url() once.
		self::dashboard_url();
		$cached = get_option( self::OPTION, [] );
		if ( is_array( $cached ) && ! empty( $cached['file'] ) ) {
			return (string) $cached['file'];
		}
		return 'dashboard.css';
	}

	/**
	 * Filesystem path of the writable hashed-asset directory under uploads,
	 * or empty string when uploads aren't usable.
	 */
	private static function write_dir(): string {
		$base = function_exists( 'vireo_uploads_basedir' ) ? vireo_uploads_basedir() : '';
		return '' === $base ? '' : $base . '/' . self::DIR_NAME;
	}

	/**
	 * URL of the writable hashed-asset directory under uploads, or empty
	 * string when uploads aren't usable.
	 */
	private static function write_url(): string {
		$uploads = wp_upload_dir( null, false );
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}
		return rtrim( (string) $uploads['baseurl'], '/' ) . '/' . self::DIR_NAME;
	}

	/**
	 * Create the hashed-asset dir if missing. Drops an index.php to prevent
	 * directory listing on hosts that don't already disallow it.
	 */
	private static function ensure_dir( string $dir ): bool {
		if ( is_dir( $dir ) ) {
			return true;
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		return true;
	}

	/**
	 * Delete any dashboard.*.css variants that aren't the current one.
	 * Leaves any non-matching files alone.
	 */
	private static function prune( string $dir, string $keep ): void {
		$matches = glob( $dir . '/dashboard.*.css' );
		if ( ! is_array( $matches ) ) {
			return;
		}
		foreach ( $matches as $path ) {
			$name = basename( $path );
			if ( $name === $keep ) {
				continue;
			}
			if ( preg_match( '~^dashboard\.[a-f0-9]{8}\.css$~', $name ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Force a rebuild (used on activation/upgrade). Safe when source is missing.
	 */
	public static function rebuild(): void {
		delete_option( self::OPTION );
		self::dashboard_url();
	}
}
