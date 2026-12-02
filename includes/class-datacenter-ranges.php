<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an address belongs to a hosting or cloud network.
 *
 * Scrapers that run scripts come from cloud servers, so their user agent looks
 * like a browser's but their address does not. The ranges are read from
 * data/datacenter-ranges.dat, built by build/generate-datacenter-ranges.php,
 * and only when a lookup asks for them.
 */
final class Datacenter_Ranges {

	public const CATEGORY = 'datacenter';

	/** @var array{v4:string,v6:string,n4:int,n6:int}|null */
	private static $ranges = null;

	public static function contains( string $ip ): bool {
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		// An IPv4 address that arrived inside an IPv6 socket.
		if ( 16 === strlen( $packed ) && 0 === strncmp( $packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12 ) ) {
			$packed = substr( $packed, 12 );
		}

		$ranges = self::load();
		if ( null === $ranges ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			return self::search( $ranges['v4'], $ranges['n4'], 4, $packed );
		}

		return self::search( $ranges['v6'], $ranges['n6'], 8, substr( $packed, 0, 8 ) );
	}

	private static function search( string $blob, int $count, int $width, string $key ): bool {
		$record = $width * 2;
		$low    = 0;
		$high   = $count - 1;

		while ( $low <= $high ) {
			$mid   = ( $low + $high ) >> 1;
			$start = substr( $blob, $mid * $record, $width );

			if ( strcmp( $key, $start ) < 0 ) {
				$high = $mid - 1;
				continue;
			}

			$end = substr( $blob, $mid * $record + $width, $width );
			if ( strcmp( $key, $end ) <= 0 ) {
				return true;
			}
			$low = $mid + 1;
		}

		return false;
	}

	/** @return array{v4:string,v6:string,n4:int,n6:int}|null */
	private static function load(): ?array {
		if ( null !== self::$ranges ) {
			return self::$ranges ?: null;
		}

		self::$ranges = [];

		$file = defined( 'VIREO_DIR' ) ? VIREO_DIR . 'data/datacenter-ranges.dat' : dirname( __DIR__ ) . '/data/datacenter-ranges.dat';
		$raw  = is_readable( $file ) ? file_get_contents( $file ) : false;
		if ( false === $raw || strlen( $raw ) < 12 || 0 !== strncmp( $raw, 'VDC1', 4 ) ) {
			return null;
		}

		$head = unpack( 'N2', substr( $raw, 4, 8 ) );
		$n4   = (int) $head[1];
		$n6   = (int) $head[2];
		if ( strlen( $raw ) !== 12 + $n4 * 8 + $n6 * 16 ) {
			return null;
		}

		self::$ranges = [
			'v4' => substr( $raw, 12, $n4 * 8 ),
			'v6' => substr( $raw, 12 + $n4 * 8 ),
			'n4' => $n4,
			'n6' => $n6,
		];

		return self::$ranges;
	}
}
