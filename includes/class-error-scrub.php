<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Database error text names the host, user, database, tables and the values
 * in the failing row. Anything stored or shown goes through here first.
 */
final class Error_Scrub {

	public const MAX_LENGTH = 160;

	private const KINDS = [
		'access denied'    => [ 1045, '/access denied/i' ],
		'missing database' => [ 1049, '/unknown database/i' ],
		'missing table'    => [ 1146, '/table .* doesn\'t exist|no such table/i' ],
		'missing column'   => [ 1054, '/unknown column/i' ],
		'deadlock'         => [ 1213, '/deadlock/i' ],
		'lock timeout'     => [ 1205, '/lock wait timeout/i' ],
		'syntax'           => [ 1064, '/error in your sql syntax/i' ],
		'connection'       => [ 2002, '/can\'t connect|connection refused|server has gone away|lost connection|too many connections|connection timed out|name or service not known|php_network_getaddresses/i' ],
		'packet size'      => [ 1153, '/max_allowed_packet/i' ],
		'collation'        => [ 1267, '/illegal mix of collations/i' ],
		'duplicate'        => [ 1062, '/duplicate entry/i' ],
		'disk full'        => [ 1114, '/is full|no space left/i' ],
	];

	/** @return array{errno:int,kind:string,detail:string} */
	public static function parse( string $raw ): array {
		$kind  = 'other';
		$errno = 0;
		foreach ( self::KINDS as $name => $rule ) {
			if ( preg_match( $rule[1], $raw ) ) {
				$kind  = $name;
				$errno = $rule[0];
				break;
			}
		}

		if ( preg_match( '/error\s+(\d{4})\b|\[(\d{4})\]|\((\d{4})\)/i', $raw, $m ) ) {
			$errno = (int) ( $m[1] ?: ( $m[2] ?? '' ) ?: ( $m[3] ?? 0 ) );
		}

		return [
			'errno'  => $errno,
			'kind'   => $kind,
			'detail' => self::scrub( $raw ),
		];
	}

	public static function scrub( string $raw ): string {
		$text = $raw;

		$text = (string) preg_replace( '/\b(?:SELECT|INSERT|REPLACE|UPDATE|DELETE|ALTER|CREATE|DROP|TRUNCATE|LOCK TABLES|START TRANSACTION)\b.*$/s', '[sql]', $text );
		$text = (string) preg_replace( '/(?<=[A-Za-z])\'(?=(?:t|s|re|ve|ll|d|m)\b)/', '', $text );
		$text = (string) preg_replace( '/\'[^\']*\'|"[^"]*"|`[^`]*`/s', '?', $text );
		$text = (string) preg_replace( '/[\'"`][^\'"`]*$/s', '?', $text );
		$text = (string) preg_replace( '/\b(getaddrinfo for|server on|server at|(?:on|to|host|for)(?=\s+\[))\s+(?:\[[^\]\s]*\]|[^\s,;()]+)(?::\d+)?/i', '$1 ?', $text );
		$text = (string) preg_replace( '/\bat\s+[^\s,()]+(?:\s*\([^)]*\))?(?=,?\s*port\b)/i', 'at ?', $text );
		$text = (string) preg_replace( '/\bhost\s+(?!\?)[\w.:-]+/i', 'host ?', $text );
		$text = (string) preg_replace( '/\b(user|host|table|database|schema|from|into|on)\s+(?!\?)[\w.@%:-]+/i', '$1 ?', $text );
		$text = (string) preg_replace( '/\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?/', '?', $text );
		$text = (string) preg_replace( '/\[?[0-9a-f]*(?::[0-9a-f]*){2,7}\]?(?::\d+)?/i', '?', $text );
		$text = (string) preg_replace( '#(?<!\w)(?:[A-Za-z]:\\\\|/)[\w.\-/\\\\]{2,}#', '?', $text );
		$text = (string) preg_replace( '/\b[\w-]+(?:\.[\w-]+)+(?::\d+)?\b/', '?', $text );

		global $wpdb;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		if ( '' !== $prefix ) {
			$text = (string) preg_replace( '/\b' . preg_quote( $prefix, '/' ) . '\w*/i', '?', $text );
		}
		$text = (string) preg_replace( '/\bwp_\w+/i', '?', $text );

		$text = (string) preg_replace( '/\b\d{3,}\b/', '?', $text );
		$text = (string) preg_replace( '/\?(?:[\s,.:;()@]*\?)+/', '?', $text );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		return strlen( $text ) > self::MAX_LENGTH ? rtrim( substr( $text, 0, self::MAX_LENGTH - 3 ) ) . '...' : $text;
	}

	/**
	 * A stored stall record as shown to a person. Records written by older
	 * versions hold the raw text in 'detail', so it is scrubbed here as well.
	 *
	 * @param array<string,mixed> $stall
	 */
	public static function summary( array $stall ): string {
		$parsed = self::parse( (string) ( $stall['detail'] ?? '' ) );
		if ( '' === $parsed['detail'] ) {
			return '';
		}

		$kind  = isset( $stall['kind'] ) && '' !== (string) $stall['kind'] ? (string) $stall['kind'] : $parsed['kind'];
		$errno = isset( $stall['errno'] ) && (int) $stall['errno'] > 0 ? (int) $stall['errno'] : $parsed['errno'];

		return sprintf( '%s%s: %s', $kind, $errno > 0 ? ' (' . $errno . ')' : '', $parsed['detail'] );
	}

	/** For exceptions that surface in admin screens or AJAX responses. */
	public static function message( string $prefix, string $raw ): string {
		$parsed = self::parse( $raw );
		return $prefix . ' ' . $parsed['kind'] . ( $parsed['errno'] > 0 ? ' (' . $parsed['errno'] . ')' : '' ) . ': ' . $parsed['detail'];
	}
}
