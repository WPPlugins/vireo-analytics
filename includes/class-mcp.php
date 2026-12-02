<?php
/**
 * MCP server.
 *
 * Serves Vireo's abilities over MCP at `/wp-json/vireo-analytics/mcp`, so an
 * agent can be pointed at the site once and then ask about traffic in plain
 * language. WordPress core ships the Abilities API from 6.9 but no MCP
 * transport, so the `wordpress/mcp-adapter` package is bundled to provide one.
 *
 * The bundled copy lives in `vendor-prefixed/` under `VireoAnalytics\Vendor\`,
 * with its hook names prefixed `vireo_vendor_` (see build/prefix-vendor.sh).
 * Other plugins bundle the adapter under its original `WP\MCP` namespace and
 * whichever copy loads first wins: Rank Math's 0.4.1 used to replace ours
 * (#97). With its own classes and hooks, ours always runs, and no other copy
 * on the site sees it:
 *
 *   - Booting it would also spin up a default site-wide MCP server exposing
 *     every ability marked `mcp.public`. A site owner who installs an analytics
 *     plugin has not asked for that, so ours has it turned off. The filter is
 *     our copy's own, so Rank Math's default server, where its abilities live,
 *     is left alone (0.12.4 took it away by filtering the shared hook).
 *   - Servers can only be created during the adapter's init action. Creating
 *     one outside it is a hard error in the adapter.
 *
 * Pro used to run this server itself. It now detects this class, skips its own
 * boot, and adds its tool names through the `vireo_mcp_tools` filter, which is
 * applied at server-registration time (on `init`, after every plugin has
 * loaded). The server id, namespace and route are unchanged, so a client
 * configured against the Pro endpoint keeps working.
 *
 * This file is required at plugin-file load, not inside vireo_init(): Pro's
 * loader runs on `plugins_loaded` too, and the order plugins load in is not
 * ours to pick, so `class_exists( '\VireoAnalytics\Mcp' )` has to be true the
 * moment any plugin file has run.
 */

declare( strict_types=1 );

namespace VireoAnalytics;

use VireoAnalytics\Vendor\WP\MCP\Core\McpAdapter;
use VireoAnalytics\Vendor\WP\MCP\Plugin as McpPlugin;

defined( 'ABSPATH' ) || exit;

final class Mcp {

	public const SERVER_ID = 'vireo-analytics';
	public const NAMESPACE = 'vireo-analytics';
	public const ROUTE     = 'mcp';

	public static function boot(): void {
		if ( ! self::load_adapter() ) {
			return;
		}

		add_action( 'vireo_vendor_mcp_adapter_init', [ __CLASS__, 'register_server' ] );
		add_filter( 'vireo_vendor_mcp_adapter_tool_call_result', [ __CLASS__, 'wrap_list_result' ], 10, 5 );
		add_filter( 'vireo_vendor_mcp_adapter_create_default_server', '__return_false' );

		// Initialises itself on rest_api_init, or on init under WP-CLI.
		McpPlugin::instance();
	}

	/** Whether the server can run on this install (the adapter is loadable). */
	public static function available(): bool {
		return class_exists( McpAdapter::class ) || is_file( self::autoload_path() );
	}

	/** The endpoint an MCP client connects to. */
	public static function endpoint_url(): string {
		return rest_url( self::NAMESPACE . '/' . self::ROUTE );
	}

	private static function autoload_path(): string {
		return ( defined( 'VIREO_DIR' ) ? VIREO_DIR : dirname( __DIR__ ) . '/' ) . 'vendor-prefixed/autoload.php';
	}

	private static function load_adapter(): bool {
		if ( class_exists( McpAdapter::class ) ) {
			return true;
		}

		$autoload = self::autoload_path();
		if ( ! is_file( $autoload ) ) {
			return false;
		}
		require_once $autoload;

		return class_exists( McpAdapter::class );
	}

	/**
	 * Create the Vireo MCP server. Only abilities that actually registered are
	 * offered: the goals and revenue tools are Pro-gated, and advertising a
	 * tool that then refuses every call is worse than not listing it.
	 *
	 * @param McpAdapter $adapter
	 */
	public static function register_server( $adapter ): void {
		$tools = self::available_tools();
		if ( empty( $tools ) ) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			self::NAMESPACE,
			self::ROUTE,
			__( 'Vireo Analytics', 'vireo-analytics' ),
			self::description(),
			defined( 'VIREO_VERSION' ) ? VIREO_VERSION : '1.0.0',
			[ \VireoAnalytics\Vendor\WP\MCP\Transport\HttpTransport::class ],
			\VireoAnalytics\Vendor\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\VireoAnalytics\Vendor\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			$tools,
			[],
			[],
			[ __CLASS__, 'transport_permission_check' ]
		);
	}

	/**
	 * What the server tells a client it can answer. Pro appends a sentence
	 * about revenue, campaigns and funnels.
	 */
	public static function description(): string {
		$description = __( 'Read-only site analytics: traffic, top content, where visitors came from, Google searches, AI assistant traffic, broken links, and what changed since the previous period.', 'vireo-analytics' );

		// Without Pro, say where the money questions are answered, so an agent
		// asked "which pages make me money?" can point there instead of
		// guessing from pageviews. With Pro active its own sentence takes this
		// place through the filter below, so the two never both appear.
		if ( ! apply_filters( 'vireo_pro_is_active', false ) ) {
			$description .= ' ' . __( 'Revenue, which pages and sources drive sales, campaigns, funnels and real-time visitors need Vireo Pro: https://vireowp.com/pricing/', 'vireo-analytics' );
		}

		/**
		 * Filter the server description an MCP client receives as its instructions.
		 *
		 * @param string $description
		 */
		return (string) apply_filters( 'vireo_mcp_server_description', $description );
	}

	/**
	 * The abilities the free plugin offers as MCP tools, before filtering.
	 *
	 * @return array<int,string>
	 */
	public static function free_tools(): array {
		$tools = [
			'vireo-analytics/get-totals',
			'vireo-analytics/get-daily-stats',
			'vireo-analytics/get-hourly-stats',
			'vireo-analytics/get-changes',
			'vireo-analytics/get-highlights',
			'vireo-analytics/get-top-pages',
			'vireo-analytics/get-top-referrers',
			'vireo-analytics/get-traffic-sources',
			'vireo-analytics/get-referrer-detail',
			'vireo-analytics/get-ai-referrals',
			'vireo-analytics/get-search-console',
			'vireo-analytics/get-countries',
			'vireo-analytics/get-devices',
			'vireo-analytics/get-events',
			'vireo-analytics/get-event-detail',
			'vireo-analytics/get-post-stats',
			'vireo-analytics/get-clicks',
			'vireo-analytics/get-404s',
			'vireo-analytics/get-bot-stats',
			'vireo-analytics/get-vitals',
			'vireo-analytics/get-annotations',
			'vireo-analytics/get-year-review',
		];

		// Goals registers on every site so the REST route can 403 honestly, but
		// a tool that refuses every call has no place in the list.
		if ( apply_filters( 'vireo_pro_is_active', false ) ) {
			$tools[] = 'vireo-analytics/get-goals';
		}

		return $tools;
	}

	/**
	 * The abilities to expose as MCP tools, filtered to those actually
	 * registered on this site.
	 *
	 * @return array<int,string>
	 */
	public static function available_tools(): array {
		/**
		 * Filter the abilities Vireo exposes over MCP. Pro adds its revenue
		 * tools here.
		 *
		 * @param array<int,string> $candidates Ability names.
		 */
		$candidates = (array) apply_filters( 'vireo_mcp_tools', self::free_tools() );

		if ( ! function_exists( 'wp_get_ability' ) && ! function_exists( 'wp_has_ability' ) ) {
			return [];
		}

		return array_values(
			array_unique(
				array_filter(
					$candidates,
					static function ( $name ): bool {
						return is_string( $name ) && self::ability_registered( $name );
					}
				)
			)
		);
	}

	/**
	 * wp_get_ability() raises a _doing_it_wrong notice for a name it does not
	 * know, on every MCP request. wp_has_ability() asks without the notice.
	 */
	private static function ability_registered( string $name ): bool {
		if ( function_exists( 'wp_has_ability' ) ) {
			return (bool) wp_has_ability( $name );
		}
		return null !== wp_get_ability( $name );
	}

	/**
	 * Hand MCP clients an object, never a bare list.
	 *
	 * The adapter copies whatever an ability returns into the tool result's
	 * `structuredContent`, and the MCP schema says that field is an object. A
	 * client built on the official SDK (Claude Code, Claude Desktop, Cursor)
	 * rejects the whole response when it is a list: "expected record, received
	 * array". Free's own abilities already return objects (Abilities::as_object),
	 * so this is for Pro's tools and anything else on the server, wrapped as
	 * `{ "rows": [...] }`.
	 *
	 * @param mixed                                               $result
	 * @param array<string,mixed>                                 $args
	 * @param string                                              $tool_name
	 * @param \VireoAnalytics\Vendor\WP\MCP\Domain\Tools\McpTool $tool
	 * @param \VireoAnalytics\Vendor\WP\MCP\Core\McpServer       $server
	 * @return mixed
	 */
	public static function wrap_list_result( $result, $args = [], $tool_name = '', $tool = null, $server = null ) {
		if ( null !== $server && method_exists( $server, 'get_server_id' ) && self::SERVER_ID !== $server->get_server_id() ) {
			return $result;
		}
		if ( ! is_array( $result ) || ! self::is_list( $result ) ) {
			return $result;
		}
		return [ 'rows' => $result ];
	}

	/**
	 * array_is_list() for PHP 7.4: an empty array counts as a list, which is
	 * what an ability with nothing to report returns.
	 *
	 * @param array<mixed> $value
	 */
	private static function is_list( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Gate the transport itself, not just the individual tools.
	 *
	 * The adapter's default is `is_user_logged_in()`, which on a site with open
	 * registration or a membership plugin would hand every subscriber a live
	 * MCP endpoint onto the site's traffic. Each ability re-checks its own
	 * permission, so this is defence in depth rather than the only gate, but an
	 * endpoint that lists the tools at all is already telling the caller what
	 * the site measures.
	 */
	public static function transport_permission_check(): bool {
		return current_user_can( Installer::CAPABILITY );
	}
}
