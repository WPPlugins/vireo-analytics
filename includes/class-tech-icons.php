<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Browser and operating-system logos for the Technology card, from the
 * bundled Simple Icons subset (data/tech-icons.php, CC0). A name the set
 * does not carry keeps the hand-drawn glyph from Dashboard.
 */
final class Tech_Icons {

	/** @var array<string,array{path?:string,mark?:string}>|null */
	private static ?array $icons = null;

	public static function browser( string $label ): string {
		$key = strtolower( trim( $label ) );
		$map = [
			'edge'       => 'edge',
			'chrome'     => 'chrome',
			'firefox'    => 'firefox',
			'safari'     => 'safari',
			'opera'      => 'opera',
			'brave'      => 'brave',
			'samsung'    => 'samsung',
			'vivaldi'    => 'vivaldi',
			'duckduckgo' => 'duckduckgo',
		];
		foreach ( $map as $needle => $icon ) {
			if ( false !== strpos( $key, $needle ) ) {
				return self::svg( $icon ) ?: Dashboard::browser_icon( $label );
			}
		}
		return Dashboard::browser_icon( $label );
	}

	public static function os( string $label ): string {
		$key = strtolower( trim( $label ) );
		$map = [
			'chromeos'  => 'chromeos',
			'chrome os' => 'chromeos',
			'windows'   => 'windows',
			'ipados'    => 'ios',
			'ios'       => 'ios',
			'iphone'    => 'ios',
			'ipad'      => 'ios',
			'mac'       => 'macos',
			'os x'      => 'macos',
			'android'   => 'android',
			'ubuntu'    => 'ubuntu',
			'linux'     => 'linux',
		];
		foreach ( $map as $needle => $icon ) {
			if ( false !== strpos( $key, $needle ) ) {
				return self::svg( $icon ) ?: Dashboard::os_icon( $label );
			}
		}
		return Dashboard::os_icon( $label );
	}

	/** The inline SVG for an icon key, or '' when the bundle lacks it. */
	public static function svg( string $key ): string {
		$icon = self::icons()[ $key ] ?? null;
		if ( is_array( $icon ) && ! empty( $icon['path'] ) ) {
			return '<svg class="va-tech-icon va-tech-icon-' . esc_attr( $key ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false" fill="currentColor"><path d="' . esc_attr( (string) $icon['path'] ) . '"/></svg>';
		}
		if ( is_array( $icon ) && ! empty( $icon['mark'] ) ) {
			return '<svg class="va-tech-icon va-tech-icon-mark va-tech-icon-' . esc_attr( $key ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><rect x="1" y="1" width="22" height="22" rx="5" fill="currentColor"/><text x="12" y="12" text-anchor="middle" dominant-baseline="central" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif" font-size="13" font-weight="700" fill="#fff">' . esc_html( (string) $icon['mark'] ) . '</text></svg>';
		}
		return '';
	}

	/** @return array<string,array{path?:string,mark?:string}> */
	private static function icons(): array {
		if ( null !== self::$icons ) {
			return self::$icons;
		}
		$file        = VIREO_DIR . 'data/tech-icons.php';
		$data        = is_readable( $file ) ? require $file : [];
		self::$icons = is_array( $data ) ? $data : [];
		return self::$icons;
	}
}
