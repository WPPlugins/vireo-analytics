<?php
/**
 * Bot filter — UA regex + Cloudflare signal detection.
 *
 * All methods are static and pure: identical inputs, identical verdict.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Bot_Filter {

	/**
	 * Default bot UA regex. Public so the tracker endpoint can pre-compile it.
	 */
	public const DEFAULT_UA_PATTERN = 'bot|crawl|spider|slurp|ClaudeBot|GPTBot|PerplexityBot|YandexBot|DuckDuckBot|facebookexternalhit|Twitterbot|Googlebot|Bingbot|AhrefsBot|SemrushBot|MJ12bot|DotBot|PetalBot|BingPreview|Applebot|Baiduspider|sogou|Exabot|ia_archiver|archive\.org_bot|LinkChecker|HeadlessChrome|Lighthouse|GTmetrix|Pingdom|UptimeRobot|StatusCake|site24x7|newrelic';

	/**
	 * True if the request looks like a bot.
	 *
	 * Combines UA regex with Cloudflare-provided signals (CF-Mitigated,
	 * CF-Verified-Bot, CF-Threat-Score). The UA regex is filterable via
	 * `vireo_bot_ua_pattern` when WordPress is loaded.
	 *
	 * @param string     $ua      Raw User-Agent string.
	 * @param array|null $headers Optional header map (defaults to $_SERVER).
	 */
	public static function is_bot_request( string $ua, ?array $headers = null ): bool {
		$headers = $headers ?? $_SERVER;

		if ( ! empty( $headers['HTTP_CF_MITIGATED'] ) ) {
			return true;
		}
		if ( ! empty( $headers['HTTP_CF_VERIFIED_BOT'] ) ) {
			return true;
		}
		if ( isset( $headers['HTTP_CF_THREAT_SCORE'] ) && (int) $headers['HTTP_CF_THREAT_SCORE'] >= 50 ) {
			return true;
		}

		if ( '' === $ua ) {
			// Empty UA is suspicious — treat as bot.
			return true;
		}

		$pattern = function_exists( 'apply_filters' )
			? (string) apply_filters( 'vireo_bot_ua_pattern', self::DEFAULT_UA_PATTERN )
			: self::DEFAULT_UA_PATTERN;

		return (bool) preg_match( '~(' . $pattern . ')~i', $ua );
	}

	/**
	 * True if the current request should be excluded based on UA, IP, or path.
	 * Centralises what "excluded" means so the beacon, the Koko-style hook,
	 * and the tracker endpoint all enforce identical rules.
	 *
	 * @param array{ua:string,ip:string,path:string} $request
	 * @param array|null                             $headers Optional header map (defaults to $_SERVER).
	 */
	public static function request_is_excluded( array $request, ?array $headers = null ): bool {
		$ua   = (string) ( $request['ua'] ?? '' );
		$ip   = (string) ( $request['ip'] ?? '' );
		$path = (string) ( $request['path'] ?? '' );

		if ( self::is_bot_request( $ua, $headers ) ) {
			return true;
		}

		// WP-context exclusions (IPs / paths / admin flag).
		if ( function_exists( 'vireo_get_exclusions' ) ) {
			$rules = vireo_get_exclusions();
			if ( ! empty( $rules['ips'] ) && vireo_ip_matches_rules( $ip, $rules['ips'] ) ) {
				return true;
			}
			if ( ! empty( $rules['paths'] ) && vireo_path_matches_rules( $path, $rules['paths'] ) ) {
				return true;
			}
			if ( ! empty( $rules['exclude_logged_in_admins'] )
				&& function_exists( 'is_user_logged_in' )
				&& is_user_logged_in()
				&& function_exists( 'current_user_can' )
				&& current_user_can( 'manage_options' )
			) {
				return true;
			}
		}

		return false;
	}
}
