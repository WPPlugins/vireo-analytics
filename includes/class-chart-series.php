<?php
/**
 * Extra series on the traffic charts, supplied by other code.
 *
 * Free draws pageviews and visitors. Anything else that belongs on the same
 * days (sales, signups, ad spend) comes in through the
 * `vireo_chart_extra_series` filter and is drawn as markers on a second,
 * right-hand axis. With nothing hooked, this returns an empty list and the
 * charts are exactly what they were.
 */

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

final class Chart_Series {

	/** One series per mark shape, so the marks never rely on colour alone. */
	public const SHAPES = [ 'diamond', 'triangle', 'square' ];

	public const DEFAULT_COLOR = '#b45309';

	private const MAX_SERIES = 3;
	private const MAX_LINES  = 4;

	/**
	 * Series for one chart, validated and aligned to the chart's buckets.
	 *
	 * The filter receives the series so far and a context array:
	 *   surface   'dashboard' or 'widget'
	 *   mode      'day', 'week', 'month' or 'year'
	 *   start     first day of the range, Y-m-d
	 *   end       last day of the range, Y-m-d
	 *   dates     the start date of every bucket, in chart order
	 *   filtered  true when a country, device or source filter is active
	 *
	 * Each series it returns is an array with:
	 *   key      slug, unique among the series
	 *   label    legend text
	 *   values   map of bucket start date => [ 'value' => int, 'lines' => string[] ];
	 *            'value' is plotted, 'lines' are the tooltip rows for that bucket
	 *   enabled  whether the series is switched on for the current user
	 *   persist  optional [ 'action' => admin-ajax action, 'nonce' => nonce ];
	 *            the toggle posts `enabled` (1 or 0) and `nonce` to that action
	 *   color    optional #rrggbb
	 *
	 * @param string[] $dates
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_chart( string $surface, string $mode, string $start, string $end, array $dates, bool $filtered ): array {
		if ( [] === $dates || 'hour' === $mode ) {
			return [];
		}

		$raw = apply_filters(
			'vireo_chart_extra_series',
			[],
			[
				'surface'  => $surface,
				'mode'     => $mode,
				'start'    => $start,
				'end'      => $end,
				'dates'    => array_values( $dates ),
				'filtered' => $filtered,
			]
		);
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out  = [];
		$seen = [];
		foreach ( $raw as $item ) {
			if ( count( $out ) >= self::MAX_SERIES ) {
				break;
			}
			$series = self::normalise( $item, $dates, count( $out ) );
			if ( null === $series || isset( $seen[ $series['key'] ] ) ) {
				continue;
			}
			$seen[ $series['key'] ] = true;
			$out[]                  = $series;
		}
		return $out;
	}

	/**
	 * @param mixed    $item
	 * @param string[] $dates
	 * @return array<string,mixed>|null
	 */
	private static function normalise( $item, array $dates, int $index ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}
		$key   = sanitize_key( (string) ( $item['key'] ?? '' ) );
		$label = trim( wp_strip_all_tags( (string) ( $item['label'] ?? '' ) ) );
		if ( '' === $key || '' === $label || ! is_array( $item['values'] ?? null ) ) {
			return null;
		}

		$points = [];
		$total  = 0;
		foreach ( $dates as $date ) {
			$cell  = $item['values'][ $date ] ?? null;
			$value = is_array( $cell ) ? max( 0, (int) ( $cell['value'] ?? 0 ) ) : 0;
			$lines = [];
			if ( $value > 0 && is_array( $cell['lines'] ?? null ) ) {
				foreach ( array_slice( array_values( $cell['lines'] ), 0, self::MAX_LINES ) as $line ) {
					$line = trim( wp_strip_all_tags( (string) $line ) );
					if ( '' !== $line ) {
						$lines[] = $line;
					}
				}
			}
			$total   += $value;
			$points[] = [ 'v' => $value, 't' => $lines ];
		}
		// A series with nothing to plot in this range gets no marks, no axis
		// and no legend entry.
		if ( 0 === $total ) {
			return null;
		}

		$persist = null;
		if ( is_array( $item['persist'] ?? null ) ) {
			$action = sanitize_key( (string) ( $item['persist']['action'] ?? '' ) );
			$nonce  = sanitize_text_field( (string) ( $item['persist']['nonce'] ?? '' ) );
			if ( '' !== $action && '' !== $nonce ) {
				$persist = [ 'action' => $action, 'nonce' => $nonce ];
			}
		}

		$color = isset( $item['color'] ) ? sanitize_hex_color( (string) $item['color'] ) : '';

		return [
			'key'     => $key,
			'label'   => $label,
			'shape'   => self::SHAPES[ $index % count( self::SHAPES ) ],
			'color'   => $color ? $color : self::DEFAULT_COLOR,
			'enabled' => ! empty( $item['enabled'] ),
			'persist' => $persist,
			'points'  => $points,
			'total'   => $total,
		];
	}

	/** Series as the chart script reads them: no more than it needs. */
	public static function for_script( array $series ): array {
		$out = [];
		foreach ( $series as $s ) {
			$out[] = [
				'key'     => $s['key'],
				'label'   => $s['label'],
				'shape'   => $s['shape'],
				'color'   => $s['color'],
				'enabled' => $s['enabled'],
				'persist' => $s['persist'],
				'points'  => $s['points'],
			];
		}
		return $out;
	}
}
