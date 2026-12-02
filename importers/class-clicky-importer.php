<?php

namespace VireoAnalytics\Importers;

defined( 'ABSPATH' ) || exit;

/**
 * Import history out of Clicky.
 *
 * Talks to the Clicky Web Analytics API (api.clicky.com/api/stats/4) with the
 * site's ID and sitekey, and pulls the shapes Vireo stores: daily visitors and
 * pageviews, pages, referrer domains, countries and browsers.
 *
 * Every request asks for a block of days with daily=1, so one response holds a
 * result set per day, and only days inside the block that was asked for are
 * kept. Clicky answers an out-of-range date with today's figures, and writing
 * those under another day's name would be worse than writing nothing.
 *
 * Clicky counts visitors for each breakdown but not pageviews, and views for
 * pages but not visitors, so each row carries the one figure the API gives.
 */
final class Clicky_Importer extends Importer_Base {

	private const API_URL        = 'https://api.clicky.com/api/stats/4';
	private const PARAMS_OPTION  = 'vireo_clicky_import_params';
	private const CHUNK_DAYS     = 7;
	private const REMOTE_TIMEOUT = 60;
	private const ITEM_LIMIT     = 1000;

	/** Pages of ITEM_LIMIT items fetched for one list before the import gives up. */
	private const MAX_PAGES      = 50;
	private const DEFAULT_TOTAL  = 30;

	/** How far back the first-day search looks, and how many empty months end it. */
	private const MAX_MONTHS_BACK = 180;
	private const EMPTY_AFTER     = 3;
	private const EMPTY_BEFORE    = 12;

	private const TYPES = [ 'visitors-unique', 'actions-pageviews', 'pages', 'links-domains', 'countries', 'web-browsers' ];

	/**
	 * ISO 3166 alpha-2 => English name. Clicky reports countries by name, so
	 * the import looks the name up here, after dropping case, accents, a
	 * leading "the" and punctuation from both sides.
	 */
	private const COUNTRIES = [
		'AD' => 'Andorra', 'AE' => 'United Arab Emirates', 'AF' => 'Afghanistan', 'AG' => 'Antigua & Barbuda',
		'AI' => 'Anguilla', 'AL' => 'Albania', 'AM' => 'Armenia', 'AO' => 'Angola',
		'AQ' => 'Antarctica', 'AR' => 'Argentina', 'AS' => 'American Samoa', 'AT' => 'Austria', 'AU' => 'Australia',
		'AW' => 'Aruba', 'AX' => 'Åland Islands', 'AZ' => 'Azerbaijan', 'BA' => 'Bosnia & Herzegovina',
		'BB' => 'Barbados', 'BD' => 'Bangladesh', 'BE' => 'Belgium', 'BF' => 'Burkina Faso', 'BG' => 'Bulgaria',
		'BH' => 'Bahrain', 'BI' => 'Burundi', 'BJ' => 'Benin', 'BL' => 'St. Barthélemy', 'BM' => 'Bermuda',
		'BN' => 'Brunei', 'BO' => 'Bolivia', 'BQ' => 'Caribbean Netherlands', 'BR' => 'Brazil', 'BS' => 'Bahamas',
		'BT' => 'Bhutan', 'BV' => 'Bouvet Island', 'BW' => 'Botswana', 'BY' => 'Belarus',
		'BZ' => 'Belize', 'CA' => 'Canada', 'CC' => 'Cocos (Keeling) Islands', 'CD' => 'Congo - Kinshasa',
		'CF' => 'Central African Republic', 'CG' => 'Congo - Brazzaville', 'CH' => 'Switzerland',
		'CI' => 'Côte d’Ivoire', 'CK' => 'Cook Islands', 'CL' => 'Chile', 'CM' => 'Cameroon', 'CN' => 'China',
		'CO' => 'Colombia', 'CR' => 'Costa Rica', 'CU' => 'Cuba',
		'CV' => 'Cape Verde', 'CW' => 'Curaçao', 'CX' => 'Christmas Island', 'CY' => 'Cyprus', 'CZ' => 'Czechia',
		'DE' => 'Germany', 'DJ' => 'Djibouti', 'DK' => 'Denmark', 'DM' => 'Dominica',
		'DO' => 'Dominican Republic', 'DZ' => 'Algeria', 'EC' => 'Ecuador', 'EE' => 'Estonia',
		'EG' => 'Egypt', 'EH' => 'Western Sahara', 'ER' => 'Eritrea', 'ES' => 'Spain', 'ET' => 'Ethiopia',
		'FI' => 'Finland', 'FJ' => 'Fiji', 'FK' => 'Falkland Islands', 'FM' => 'Micronesia', 'FO' => 'Faroe Islands',
		'FR' => 'France', 'GA' => 'Gabon', 'GB' => 'United Kingdom', 'GD' => 'Grenada',
		'GE' => 'Georgia', 'GF' => 'French Guiana', 'GG' => 'Guernsey', 'GH' => 'Ghana', 'GI' => 'Gibraltar',
		'GL' => 'Greenland', 'GM' => 'Gambia', 'GN' => 'Guinea', 'GP' => 'Guadeloupe', 'GQ' => 'Equatorial Guinea',
		'GR' => 'Greece', 'GS' => 'South Georgia & South Sandwich Islands', 'GT' => 'Guatemala', 'GU' => 'Guam',
		'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HK' => 'Hong Kong SAR China', 'HM' => 'Heard & McDonald Islands',
		'HN' => 'Honduras', 'HR' => 'Croatia', 'HT' => 'Haiti', 'HU' => 'Hungary', 
		'ID' => 'Indonesia', 'IE' => 'Ireland', 'IL' => 'Israel', 'IM' => 'Isle of Man', 'IN' => 'India',
		'IO' => 'British Indian Ocean Territory', 'IQ' => 'Iraq', 'IR' => 'Iran', 'IS' => 'Iceland', 'IT' => 'Italy',
		'JE' => 'Jersey', 'JM' => 'Jamaica', 'JO' => 'Jordan', 'JP' => 'Japan', 'KE' => 'Kenya',
		'KG' => 'Kyrgyzstan', 'KH' => 'Cambodia', 'KI' => 'Kiribati', 'KM' => 'Comoros', 'KN' => 'St. Kitts & Nevis',
		'KP' => 'North Korea', 'KR' => 'South Korea', 'KW' => 'Kuwait', 'KY' => 'Cayman Islands',
		'KZ' => 'Kazakhstan', 'LA' => 'Laos', 'LB' => 'Lebanon', 'LC' => 'St. Lucia', 'LI' => 'Liechtenstein',
		'LK' => 'Sri Lanka', 'LR' => 'Liberia', 'LS' => 'Lesotho', 'LT' => 'Lithuania', 'LU' => 'Luxembourg',
		'LV' => 'Latvia', 'LY' => 'Libya', 'MA' => 'Morocco', 'MC' => 'Monaco', 'MD' => 'Moldova',
		'ME' => 'Montenegro', 'MF' => 'St. Martin', 'MG' => 'Madagascar', 'MH' => 'Marshall Islands',
		'MK' => 'North Macedonia', 'ML' => 'Mali', 'MM' => 'Myanmar (Burma)', 'MN' => 'Mongolia',
		'MO' => 'Macao SAR China', 'MP' => 'Northern Mariana Islands', 'MQ' => 'Martinique', 'MR' => 'Mauritania',
		'MS' => 'Montserrat', 'MT' => 'Malta', 'MU' => 'Mauritius', 'MV' => 'Maldives', 'MW' => 'Malawi',
		'MX' => 'Mexico', 'MY' => 'Malaysia', 'MZ' => 'Mozambique', 'NA' => 'Namibia', 'NC' => 'New Caledonia',
		'NE' => 'Niger', 'NF' => 'Norfolk Island', 'NG' => 'Nigeria', 'NI' => 'Nicaragua',
		'NL' => 'Netherlands', 'NO' => 'Norway', 'NP' => 'Nepal', 'NR' => 'Nauru', 'NU' => 'Niue',
		'NZ' => 'New Zealand', 'OM' => 'Oman', 'PA' => 'Panama', 'PE' => 'Peru', 'PF' => 'French Polynesia',
		'PG' => 'Papua New Guinea', 'PH' => 'Philippines', 'PK' => 'Pakistan', 'PL' => 'Poland',
		'PM' => 'St. Pierre & Miquelon', 'PN' => 'Pitcairn Islands', 'PR' => 'Puerto Rico',
		'PS' => 'Palestinian Territories', 'PT' => 'Portugal', 'PW' => 'Palau', 'PY' => 'Paraguay', 'QA' => 'Qatar',
		'RE' => 'Réunion', 'RO' => 'Romania', 'RS' => 'Serbia', 'RU' => 'Russia',
		'RW' => 'Rwanda', 'SA' => 'Saudi Arabia', 'SB' => 'Solomon Islands', 'SC' => 'Seychelles', 'SD' => 'Sudan',
		'SE' => 'Sweden', 'SG' => 'Singapore', 'SH' => 'St. Helena', 'SI' => 'Slovenia',
		'SJ' => 'Svalbard & Jan Mayen', 'SK' => 'Slovakia', 'SL' => 'Sierra Leone', 'SM' => 'San Marino',
		'SN' => 'Senegal', 'SO' => 'Somalia', 'SR' => 'Suriname', 'SS' => 'South Sudan',
		'ST' => 'São Tomé & Príncipe', 'SV' => 'El Salvador', 'SX' => 'Sint Maarten',
		'SY' => 'Syria', 'SZ' => 'Eswatini', 'TC' => 'Turks & Caicos Islands', 'TD' => 'Chad',
		'TF' => 'French Southern Territories', 'TG' => 'Togo', 'TH' => 'Thailand', 'TJ' => 'Tajikistan',
		'TK' => 'Tokelau', 'TL' => 'Timor-Leste', 'TM' => 'Turkmenistan', 'TN' => 'Tunisia', 'TO' => 'Tonga',
		'TR' => 'Türkiye', 'TT' => 'Trinidad & Tobago', 'TV' => 'Tuvalu', 'TW' => 'Taiwan',
		'TZ' => 'Tanzania', 'UA' => 'Ukraine', 'UG' => 'Uganda', 
		'UM' => 'U.S. Outlying Islands', 'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan',
		'VA' => 'Vatican City', 'VC' => 'St. Vincent & Grenadines', 'VE' => 'Venezuela',
		'VG' => 'British Virgin Islands', 'VI' => 'U.S. Virgin Islands', 'VN' => 'Vietnam', 'VU' => 'Vanuatu',
		'WF' => 'Wallis & Futuna', 'WS' => 'Samoa', 'XK' => 'Kosovo', 'YE' => 'Yemen',
		'YT' => 'Mayotte', 'ZA' => 'South Africa', 'ZM' => 'Zambia', 
		'ZW' => 'Zimbabwe',
	];

	/** Accented letters in country names, folded to plain ones for matching. */
	private const ACCENTS = [
		'Å' => 'a', 'å' => 'a', 'Ã' => 'a', 'ã' => 'a', 'Ç' => 'c', 'ç' => 'c', 'É' => 'e', 'é' => 'e',
		'è' => 'e', 'Í' => 'i', 'í' => 'i', 'Ñ' => 'n', 'ñ' => 'n', 'Ó' => 'o', 'ó' => 'o', 'ô' => 'o',
		'Ö' => 'o', 'ö' => 'o', 'Ú' => 'u', 'ú' => 'u', 'Ü' => 'u', 'ü' => 'u', 'Ý' => 'y', 'ý' => 'y',
		'ā' => 'a', 'ş' => 's', 'ğ' => 'g', 'ı' => 'i',
	];

	/** Names Clicky or older sources use for a country that the list above spells differently. */
	private const COUNTRY_ALIASES = [
		'turkey'                           => 'TR',
		'czech republic'                   => 'CZ',
		'hong kong'                        => 'HK',
		'macau'                            => 'MO',
		'myanmar'                          => 'MM',
		'burma'                            => 'MM',
		'macedonia'                        => 'MK',
		'russian federation'               => 'RU',
		'korea south'                      => 'KR',
		'republic of korea'                => 'KR',
		'korea'                            => 'KR',
		'korea north'                      => 'KP',
		'ivory coast'                      => 'CI',
		'cape verde'                       => 'CV',
		'swaziland'                        => 'SZ',
		'east timor'                       => 'TL',
		'palestinian territory'            => 'PS',
		'palestine'                        => 'PS',
		'vatican city'                     => 'VA',
		'holy see'                         => 'VA',
		'congo democratic republic'        => 'CD',
		'democratic republic of the congo' => 'CD',
		'congo republic'                   => 'CG',
		'republic of the congo'            => 'CG',
		'united states of america'         => 'US',
		'great britain'                    => 'GB',
		'uk'                               => 'GB',
		'laos'                             => 'LA',
		'syria'                            => 'SY',
		'iran'                             => 'IR',
		'brunei darussalam'                => 'BN',
		'taiwan'                           => 'TW',
		'vietnam'                          => 'VN',
		'viet nam'                         => 'VN',
		'tanzania'                         => 'TZ',
		'bolivia'                          => 'BO',
		'venezuela'                        => 'VE',
		'netherlands antilles'             => 'CW',
		'saint martin'                     => 'MF',
		'st martin'                        => 'MF',
		'reunion'                          => 'RE',
		'cote d ivoire'                    => 'CI',
	];

	public function slug(): string {
		return 'clicky';
	}

	public function name(): string {
		return __( 'Clicky', 'vireo-analytics' );
	}

	/** The API is on the other side of HTTP; nothing here needs to be found first. */
	public function is_available(): bool {
		return true;
	}

	public function count_records(): int {
		$saved = $this->get_saved_params();
		if ( '' === $saved['date_start'] || '' === $saved['date_end'] ) {
			return self::DEFAULT_TOTAL;
		}

		$start = strtotime( $saved['date_start'] );
		$end   = strtotime( $saved['date_end'] );
		if ( false === $start || false === $end || $end < $start ) {
			return self::DEFAULT_TOTAL;
		}

		return (int) floor( ( $end - $start ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * The site ID the Clicky WordPress plugin ("Clicky by Yoast" or "Clicky
	 * Analytics") holds, '' when neither has one. Only the ID is read: the
	 * keys those plugins keep beside it are never looked at.
	 */
	public static function detected_site_id(): string {
		$yoast = get_option( 'clicky', [] );
		$id    = is_array( $yoast ) ? (string) ( $yoast['site_id'] ?? '' ) : '';

		if ( '' === preg_replace( '/\D+/', '', $id ) ) {
			$analytics = json_decode( (string) get_option( 'cawp_options', '' ), true );
			$id        = is_array( $analytics ) ? (string) ( $analytics['siteid'] ?? '' ) : '';
		}

		return (string) preg_replace( '/\D+/', '', $id );
	}

	/**
	 * @param array{site_id?:string, sitekey?:string, date_start?:string, date_end?:string} $params
	 */
	public function save_params( array $params ): void {
		$existing = $this->get_saved_params();

		// The form never renders the key back, so an empty one keeps the stored key.
		$key = isset( $params['sitekey'] ) ? trim( (string) $params['sitekey'] ) : '';
		if ( '' === $key ) {
			$key = $existing['sitekey'];
		}

		update_option(
			self::PARAMS_OPTION,
			[
				'site_id'    => (string) preg_replace( '/\D+/', '', (string) ( $params['site_id'] ?? $existing['site_id'] ) ),
				'sitekey'    => $key,
				'date_start' => (string) ( $params['date_start'] ?? $existing['date_start'] ),
				'date_end'   => (string) ( $params['date_end'] ?? $existing['date_end'] ),
			],
			false
		);
	}

	/**
	 * @return array{site_id:string, sitekey:string, date_start:string, date_end:string}
	 */
	public function get_saved_params(): array {
		$raw = (array) get_option( self::PARAMS_OPTION, [] );

		return [
			'site_id'    => (string) ( $raw['site_id'] ?? '' ),
			'sitekey'    => (string) ( $raw['sitekey'] ?? '' ),
			'date_start' => (string) ( $raw['date_start'] ?? '' ),
			'date_end'   => (string) ( $raw['date_end'] ?? '' ),
		];
	}

	public function has_saved_key(): bool {
		return '' !== $this->get_saved_params()['sitekey'];
	}

	public function clear_params(): void {
		delete_option( self::PARAMS_OPTION );
	}

	/**
	 * Pull one block of days, walking back from the end of the range so the
	 * most recent figures land first.
	 *
	 * @param array<string,mixed> $params
	 * @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error?:string}
	 */
	public function import_chunk( array $params, int $offset, int $limit ): array {
		$saved = $this->get_saved_params();

		if ( '' === $saved['sitekey'] || '' === $saved['site_id'] ) {
			return $this->envelope_error( __( 'Add the Clicky site ID and sitekey first.', 'vireo-analytics' ) );
		}

		$range = $this->parse_range( $saved['date_start'], $saved['date_end'] );
		if ( null === $range ) {
			return $this->envelope_error( __( 'The date range is not valid.', 'vireo-analytics' ) );
		}

		$total = (int) floor( ( $range['end']->getTimestamp() - $range['start']->getTimestamp() ) / DAY_IN_SECONDS ) + 1;

		if ( $offset >= $total ) {
			return $this->envelope_done( $total );
		}

		$chunk_end   = $range['end']->modify( '-' . $offset . ' days' );
		$days        = min( self::CHUNK_DAYS, $total - $offset );
		$chunk_start = $chunk_end->modify( '-' . ( $days - 1 ) . ' days' );
		$from        = $chunk_start->format( 'Y-m-d' );
		$to          = $chunk_end->format( 'Y-m-d' );

		$response = $this->request_all( $saved['site_id'], $saved['sitekey'], self::TYPES, $from, $to );
		if ( is_wp_error( $response ) ) {
			return $this->envelope_error( $response->get_error_message() );
		}

		$self = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$rows = self::rows( $response, $from, $to, $self );

		// Clicky answers a block it holds nothing for (older than the plan's
		// history) with today's figures, which rows() leaves out. Nothing in
		// range means nothing further back either.
		if ( [] === $rows['dates'] ) {
			return $this->envelope_done( $total );
		}

		foreach ( $rows['site'] as $date => $day ) {
			$this->upsert_site_stats( $date, $day['visitors'], $day['pageviews'] );
		}

		$bulk = [];
		foreach ( $rows['pages'] as $row ) {
			$row['post_id'] = (int) url_to_postid( home_url( $row['path'] ) );
			$bulk[]         = $row;
		}
		$this->upsert_post_stats_bulk( $bulk );
		$this->upsert_referrer_stats_bulk( $rows['referrers'] );

		foreach ( $rows['countries'] as $row ) {
			$this->upsert_geo_stats( $row['date'], $row['code'], $row['visitors'], 0 );
		}
		foreach ( $rows['browsers'] as $row ) {
			$this->upsert_device_stats( $row['date'], $row['browser'], 'Other', $row['device_type'], $row['visitors'], 0 );
		}

		$next = $offset + $days;

		if ( $next >= $total ) {
			return $this->envelope_done( $total );
		}

		return [
			'done'        => false,
			'processed'   => $next,
			'total'       => $total,
			'next_offset' => $next,
			'label'       => sprintf(
				/* translators: 1: start date, 2: end date */
				__( 'Imported %1$s to %2$s', 'vireo-analytics' ),
				$from,
				$to
			),
		];
	}

	/**
	 * The first day Clicky recorded visitors on or before $end, '' when it has
	 * none. Looks a month at a time, newest first, and stops after a few empty
	 * months in a row once it has found data.
	 *
	 * @return string|\WP_Error
	 */
	public function first_day( string $site_id, string $sitekey, string $end ) {
		$cursor = new \DateTimeImmutable( substr( $end, 0, 7 ) . '-01', new \DateTimeZone( 'UTC' ) );
		$first  = '';
		$empty  = 0;

		for ( $i = 0; $i < self::MAX_MONTHS_BACK; $i++ ) {
			$month = $cursor->format( 'Y-m' );
			$last  = $cursor->format( 'Y-m-t' );

			$response = $this->request( $site_id, $sitekey, [ 'visitors-unique' ], $month . '-01', $last, $month );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$day = self::first_visited_day( $response, $month . '-01', $last );
			if ( '' !== $day ) {
				$first = $day;
				$empty = 0;
			} else {
				++$empty;
				if ( $empty >= ( '' !== $first ? self::EMPTY_AFTER : self::EMPTY_BEFORE ) ) {
					break;
				}
			}

			$cursor = $cursor->modify( '-1 month' );
		}

		return $first;
	}

	/**
	 * @param array<int,mixed> $response Decoded API response.
	 */
	public static function first_visited_day( array $response, string $from, string $to ): string {
		$first = '';
		foreach ( self::series( $response, 'visitors-unique' ) as $date => $items ) {
			if ( $date < $from || $date > $to || (int) ( $items[0]['value'] ?? 0 ) <= 0 ) {
				continue;
			}
			if ( '' === $first || $date < $first ) {
				$first = $date;
			}
		}
		return $first;
	}

	/**
	 * A request, then the next pages of any list that filled the limit, until
	 * every list is whole. Clicky pages a list in batches of ITEM_LIMIT.
	 *
	 * @param string[] $types
	 * @return array<int,mixed>|\WP_Error
	 */
	private function request_all( string $site_id, string $sitekey, array $types, string $from, string $to ) {
		$response = $this->request( $site_id, $sitekey, $types, $from, $to );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$full = self::full_lists( $response );

		for ( $page = 2; [] !== $full; $page++ ) {
			if ( $page > self::MAX_PAGES ) {
				return new \WP_Error( 'vireo_clicky_cap', __( 'Clicky has too many rows in one day of this site to bring across in full. Nothing from this stretch was imported.', 'vireo-analytics' ) );
			}
			$more = $this->request( $site_id, $sitekey, $types, $from, $to, '', $page );
			if ( is_wp_error( $more ) ) {
				return $more;
			}
			$next_full = self::full_lists( $more );
			foreach ( $more as $block ) {
				$type = is_array( $block ) ? (string) ( $block['type'] ?? '' ) : '';
				foreach ( (array) ( is_array( $block ) ? ( $block['dates'] ?? [] ) : [] ) as $day ) {
					$date = (string) ( is_array( $day ) ? ( $day['date'] ?? '' ) : '' );
					if ( ! isset( $full[ $type . '|' . $date ] ) ) {
						continue;
					}
					foreach ( $response as $bi => $held ) {
						if ( ! is_array( $held ) || ( $held['type'] ?? '' ) !== $type ) {
							continue;
						}
						foreach ( (array) ( $held['dates'] ?? [] ) as $di => $held_day ) {
							if ( is_array( $held_day ) && ( $held_day['date'] ?? '' ) === $date ) {
								$response[ $bi ]['dates'][ $di ]['items'] = array_merge( (array) ( $held_day['items'] ?? [] ), (array) ( $day['items'] ?? [] ) );
							}
						}
					}
				}
			}
			$full = array_intersect_key( $next_full, $full );
		}

		return $response;
	}

	/**
	 * The lists in a response that came back at the item limit, keyed "type|date".
	 *
	 * @param array<int,mixed> $response
	 * @return array<string,true>
	 */
	private static function full_lists( array $response ): array {
		$full = [];
		foreach ( $response as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			foreach ( (array) ( $block['dates'] ?? [] ) as $day ) {
				if ( is_array( $day ) && count( (array) ( $day['items'] ?? [] ) ) >= self::ITEM_LIMIT ) {
					$full[ (string) ( $block['type'] ?? '' ) . '|' . (string) ( $day['date'] ?? '' ) ] = true;
				}
			}
		}
		return $full;
	}

	/**
	 * One call to the API, decoded.
	 *
	 * @param string[] $types
	 * @return array<int,mixed>|\WP_Error
	 */
	private function request( string $site_id, string $sitekey, array $types, string $from, string $to, string $date = '', int $page = 1 ) {
		$url = add_query_arg(
			[
				'site_id' => $site_id,
				'sitekey' => $sitekey,
				'type'    => implode( ',', $types ),
				'date'    => '' !== $date ? $date : ( $from === $to ? $from : $from . ',' . $to ),
				'daily'   => 1,
				'limit'   => self::ITEM_LIMIT,
				'output'  => 'json',
				'app'     => 'Vireo Analytics',
			] + ( $page > 1 ? [ 'page' => $page ] : [] ),
			self::API_URL
		);

		$response = wp_remote_get( $url, [ 'timeout' => self::REMOTE_TIMEOUT ] );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'vireo_clicky_http', __( 'Clicky could not be reached. Try again in a moment.', 'vireo-analytics' ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		$error = self::api_error( $decoded );
		if ( '' !== $error ) {
			return new \WP_Error( 'vireo_clicky_api', $error );
		}

		if ( 200 !== $code || ! is_array( $decoded ) ) {
			return new \WP_Error(
				'vireo_clicky_parse',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Clicky returned a response that could not be read (HTTP %d).', 'vireo-analytics' ),
					$code
				)
			);
		}

		return $decoded;
	}

	/**
	 * The message Clicky puts in a failed response, which is a one-item list
	 * holding an "error" key. '' when the response isn't one.
	 *
	 * @param mixed $decoded
	 */
	public static function api_error( $decoded ): string {
		if ( ! is_array( $decoded ) || ! isset( $decoded[0] ) || ! is_array( $decoded[0] ) || ! isset( $decoded[0]['error'] ) ) {
			return '';
		}
		$message = \VireoAnalytics\Collector::clip( self::plain_text( (string) $decoded[0]['error'] ), 200 );
		return '' !== $message ? $message : __( 'Clicky refused the request.', 'vireo-analytics' );
	}

	/**
	 * One data type of a response as date => items.
	 *
	 * @param array<int,mixed> $response
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function series( array $response, string $type ): array {
		$out = [];
		foreach ( $response as $block ) {
			if ( ! is_array( $block ) || ( $block['type'] ?? '' ) !== $type ) {
				continue;
			}
			foreach ( (array) ( $block['dates'] ?? [] ) as $day ) {
				$date = (string) ( is_array( $day ) ? ( $day['date'] ?? '' ) : '' );
				if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
					$out[ $date ] = array_values( array_filter( (array) ( $day['items'] ?? [] ), 'is_array' ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Vireo's rows out of one decoded response, for the days from..to only.
	 *
	 * @param array<int,mixed> $response
	 * @return array{dates:string[],site:array<string,array{visitors:int,pageviews:int}>,pages:array<int,array<string,mixed>>,referrers:array<int,array<string,mixed>>,countries:array<int,array<string,mixed>>,browsers:array<int,array<string,mixed>>}
	 */
	public static function rows( array $response, string $from, string $to, string $self_host ): array {
		$in_range = static fn( string $date ): bool => $date >= $from && $date <= $to;
		$out      = [
			'dates'     => [],
			'site'      => [],
			'pages'     => [],
			'referrers' => [],
			'countries' => [],
			'browsers'  => [],
		];

		foreach ( [ 'visitors-unique' => 'visitors', 'actions-pageviews' => 'pageviews' ] as $type => $field ) {
			foreach ( self::series( $response, $type ) as $date => $items ) {
				if ( ! $in_range( $date ) ) {
					continue;
				}
				$out['dates'][ $date ]             = $date;
				$out['site'][ $date ]['visitors']  = $out['site'][ $date ]['visitors'] ?? 0;
				$out['site'][ $date ]['pageviews'] = $out['site'][ $date ]['pageviews'] ?? 0;
				$out['site'][ $date ][ $field ]    = (int) ( $items[0]['value'] ?? 0 );
			}
		}
		$out['dates'] = array_values( $out['dates'] );

		foreach ( self::series( $response, 'pages' ) as $date => $items ) {
			if ( ! $in_range( $date ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$path = self::path_of( (string) ( $item['url'] ?? '' ) );
				if ( '' === $path ) {
					continue;
				}
				$out['pages'][] = [
					'date'      => $date,
					'path'      => $path,
					'post_id'   => 0,
					'pageviews' => (int) ( $item['value'] ?? 0 ),
					'visitors'  => 0,
				];
			}
		}
		$out['pages'] = self::merge_rows( $out['pages'], [ 'date', 'path' ], [ 'pageviews' ] );

		foreach ( self::series( $response, 'links-domains' ) as $date => $items ) {
			if ( ! $in_range( $date ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$host = self::referrer_host( (string) ( $item['title'] ?? '' ), $self_host );
				if ( '' === $host ) {
					continue;
				}
				$out['referrers'][] = [
					'date'      => $date,
					'host'      => $host,
					'pageviews' => 0,
					'visitors'  => (int) ( $item['value'] ?? 0 ),
				];
			}
		}
		$out['referrers'] = self::merge_rows( $out['referrers'], [ 'date', 'host' ], [ 'visitors' ] );

		foreach ( self::series( $response, 'countries' ) as $date => $items ) {
			if ( ! $in_range( $date ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$code = self::country_code( (string) ( $item['title'] ?? '' ) );
				if ( '' === $code ) {
					continue;
				}
				$out['countries'][] = [
					'date'     => $date,
					'code'     => $code,
					'visitors' => (int) ( $item['value'] ?? 0 ),
				];
			}
		}
		$out['countries'] = self::merge_rows( $out['countries'], [ 'date', 'code' ], [ 'visitors' ] );

		foreach ( self::series( $response, 'web-browsers' ) as $date => $items ) {
			if ( ! $in_range( $date ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$title  = trim( html_entity_decode( (string) ( $item['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
				$mobile = 1 === preg_match( '/\smobile$/i', $title );

				$out['browsers'][] = [
					'date'        => $date,
					'browser'     => self::browser_label( $mobile ? (string) preg_replace( '/\smobile$/i', '', $title ) : $title ),
					'device_type' => $mobile ? 'Mobile' : 'Desktop',
					'visitors'    => (int) ( $item['value'] ?? 0 ),
				];
			}
		}
		$out['browsers'] = self::merge_rows( $out['browsers'], [ 'date', 'browser', 'device_type' ], [ 'visitors' ] );

		return $out;
	}

	/** ISO alpha-2 code for the country name Clicky shows, '' when it isn't one. */
	public static function country_code( string $name ): string {
		static $index = null;
		if ( null === $index ) {
			$index = self::COUNTRY_ALIASES;
			foreach ( self::COUNTRIES as $code => $label ) {
				$index[ self::country_key( $label ) ] = $code;
			}
		}
		return $index[ self::country_key( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) ] ?? '';
	}

	private static function country_key( string $name ): string {
		$name = strtolower( strtr( $name, self::ACCENTS ) );
		$name = str_replace( '&', ' and ', $name );
		$name = trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $name ) );
		return (string) preg_replace( '/^the /', '', $name );
	}

	private static function path_of( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $path ) {
			$path = '/';
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		return \VireoAnalytics\Collector::clip( $path, 500 );
	}

	/**
	 * @return array{start:\DateTimeImmutable,end:\DateTimeImmutable}|null
	 */
	private function parse_range( string $start, string $end ): ?array {
		try {
			$tz    = new \DateTimeZone( 'UTC' );
			$from  = new \DateTimeImmutable( '' !== $start ? $start : '-30 days', $tz );
			$until = new \DateTimeImmutable( '' !== $end ? $end : 'yesterday', $tz );
		} catch ( \Exception $e ) {
			return null;
		}

		if ( $until < $from ) {
			return null;
		}

		return [
			'start' => $from,
			'end'   => $until,
		];
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string} */
	private function envelope_done( int $total ): array {
		// The credentials aren't needed once the last window is in.
		$this->clear_params();
		return [
			'done'        => true,
			'processed'   => $total,
			'total'       => $total,
			'next_offset' => $total,
			'label'       => __( 'Import complete', 'vireo-analytics' ),
		];
	}

	/** @return array{done:bool,processed:int,total:int,next_offset:int,label:string,error:string} */
	private function envelope_error( string $message ): array {
		return [
			'done'        => true,
			'processed'   => 0,
			'total'       => 0,
			'next_offset' => 0,
			'label'       => __( 'Import stopped', 'vireo-analytics' ),
			'error'       => $message,
		];
	}
}
