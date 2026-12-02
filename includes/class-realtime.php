<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Pageviews in the last hour.
 *
 * The aggregator already walks every hit when it flushes, so it hands the
 * per-minute counts here once the rollups have committed; nothing is added to
 * the request that records a visit. The option holds at most an hour of
 * minutes. Hits still sitting in the buffer are read on top, so the figure is
 * right as of now rather than as of the last flush.
 *
 * Counts only, no visitors and no pages: who is on the site right now is
 * Pro's live dashboard.
 */
final class Realtime {

	public const OPTION = 'vireo_realtime_minutes';

	public const WINDOW = 3600;

	/** Width of one bar in the series, in minutes. */
	public const BUCKET_MINUTES = 5;

	/**
	 * Add flushed minute counts to what is stored, dropping anything older
	 * than the window. A connected site's hits are never recorded: the figure
	 * is this WordPress site's.
	 *
	 * @param array<int,int> $minutes Minute start (Unix time) => pageviews.
	 */
	public static function record( array $minutes, ?int $now = null ): void {
		if ( [] === $minutes || Sites::is_connected() ) {
			return;
		}
		$now    = $now ?? time();
		$stored = get_option( self::OPTION, [] );
		update_option( self::OPTION, self::merge( is_array( $stored ) ? $stored : [], $minutes, $now ), false );
	}

	/**
	 * @param array<int,int> $stored
	 * @param array<int,int> $new
	 * @return array<int,int>
	 */
	public static function merge( array $stored, array $new, int $now ): array {
		$floor = self::first_minute( $now );
		$out   = [];
		foreach ( [ $stored, $new ] as $set ) {
			foreach ( $set as $minute => $count ) {
				$minute = (int) $minute;
				if ( $minute < $floor || $count < 1 ) {
					continue;
				}
				$out[ $minute ] = ( $out[ $minute ] ?? 0 ) + (int) $count;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Pageviews in the last 60 minutes and a bar per five minutes, oldest first.
	 *
	 * @return array{pageviews:int,series:array<int,int>,as_of:int}
	 */
	public static function last_hour( ?int $now = null ): array {
		$now     = $now ?? time();
		$flushed = get_option( self::OPTION, [] );

		$rules    = function_exists( 'vireo_get_exclusions' ) ? vireo_get_exclusions() : [];
		$excluded = array_map( 'strtoupper', (array) ( $rules['countries'] ?? [] ) );
		$pending  = Pending::minutes_since( Collector::live_buffers(), self::first_minute( $now ), $excluded );

		return self::build( is_array( $flushed ) ? $flushed : [], $pending, $now );
	}

	/**
	 * @param array<int,int> $flushed
	 * @param array<int,int> $pending
	 * @return array{pageviews:int,series:array<int,int>,as_of:int}
	 */
	public static function build( array $flushed, array $pending, int $now ): array {
		$minutes = self::merge( $flushed, $pending, $now );
		$first   = self::first_minute( $now );
		$size    = self::BUCKET_MINUTES * 60;
		$series  = array_fill( 0, (int) ( self::WINDOW / $size ), 0 );

		foreach ( $minutes as $minute => $count ) {
			$slot = (int) floor( ( $minute - $first ) / $size );
			if ( isset( $series[ $slot ] ) ) {
				$series[ $slot ] += $count;
			}
		}

		return [
			'pageviews' => (int) array_sum( $minutes ),
			'series'    => $series,
			'as_of'     => $now,
		];
	}

	/** Start of the oldest minute still inside the window, the current minute included. */
	private static function first_minute( int $now ): int {
		return $now - ( $now % 60 ) - ( self::WINDOW - 60 );
	}
}
