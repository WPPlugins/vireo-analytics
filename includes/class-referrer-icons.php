<?php

namespace VireoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * The logo beside a referrer, and a word on what the lesser-known ones are.
 *
 * Everything is bundled (data/referrer-icons.php, from Simple Icons, CC0).
 * Nothing is fetched from a favicon service: that would tell a third party
 * which sites send this site visitors, on every dashboard load. A host the
 * bundle does not know keeps the globe.
 */
final class Referrer_Icons {

	/**
	 * Canonical host, or a host suffix (".google." matches google.co.uk and
	 * www.google.com.br), to icon key. Matched longest suffix first.
	 */
	private const HOSTS = [
		'.google.'                                 => 'google',
		'googlequicksearchbox'                     => 'google',
		'com.google.android.gm'                    => 'gmail',
		'mail.google.com'                          => 'gmail',
		'gemini.google.com'                        => 'gemini',
		'bing.com'                                 => 'bing',
		'duckduckgo.com'                           => 'duckduckgo',
		'ecosia.org'                               => 'ecosia',
		'.yahoo.'                                  => 'yahoo',
		'yahoo.com'                                => 'yahoo',
		'.yandex.'                                 => 'yandex',
		'yandex.com'                               => 'yandex',
		'baidu.com'                                => 'baidu',
		'search.brave.com'                         => 'brave',
		'brave.com'                                => 'brave',
		'kagi.com'                                 => 'kagi',
		'startpage.com'                            => 'startpage',
		'qwant.com'                                => 'qwant',
		'chatgpt.com'                              => 'openai',
		'chat.openai.com'                          => 'openai',
		'openai.com'                               => 'openai',
		'perplexity.ai'                            => 'perplexity',
		'claude.ai'                                => 'claude',
		'anthropic.com'                            => 'claude',
		'copilot.microsoft.com'                    => 'copilot',
		'facebook.com'                             => 'facebook',
		'fb.com'                                   => 'facebook',
		'messenger.com'                            => 'facebook',
		'instagram.com'                            => 'instagram',
		'linkedin.com'                             => 'linkedin',
		'lnkd.in'                                  => 'linkedin',
		'x.com'                                    => 'x',
		'twitter.com'                              => 'x',
		't.co'                                     => 'x',
		'reddit.com'                               => 'reddit',
		'redd.it'                                  => 'reddit',
		'youtube.com'                              => 'youtube',
		'youtu.be'                                 => 'youtube',
		'pinterest.com'                            => 'pinterest',
		'.pinterest.'                              => 'pinterest',
		'pin.it'                                   => 'pinterest',
		'tiktok.com'                               => 'tiktok',
		'threads.net'                              => 'threads',
		'threads.com'                              => 'threads',
		'bsky.app'                                 => 'bluesky',
		'mastodon.social'                          => 'mastodon',
		'mastodon.online'                          => 'mastodon',
		'news.ycombinator.com'                     => 'ycombinator',
		'ycombinator.com'                          => 'ycombinator',
		'producthunt.com'                          => 'producthunt',
		'github.com'                               => 'github',
		'medium.com'                               => 'medium',
		'substack.com'                             => 'substack',
		'wordpress.org'                            => 'wordpress',
		'wordpress.com'                            => 'wordpress',
		'outlook.live.com'                         => 'outlook',
		'outlook.office.com'                       => 'outlook',
		'outlook.office365.com'                    => 'outlook',
		'slack.com'                                => 'slack',
		'com.slack'                                => 'slack',
		'discord.com'                              => 'discord',
		'discordapp.com'                           => 'discord',
		't.me'                                     => 'telegram',
		'telegram.org'                             => 'telegram',
		'telegram.me'                              => 'telegram',
		'org.telegram.messenger'                   => 'telegram',
		'whatsapp.com'                             => 'whatsapp',
		'com.whatsapp'                             => 'whatsapp',
	];

	/** @var array<string,array{path?:string,mark?:string}>|null */
	private static ?array $icons = null;

	/**
	 * The icon key for a stored referrer host, or '' for the globe.
	 */
	public static function key_for( string $host ): string {
		$host = strtolower( trim( $host ) );
		if ( '' === $host ) {
			return '';
		}
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		// Exact hosts and their subdomains first, so gemini.google.com and the
		// Gmail package are not claimed by the dotted Google pattern.
		foreach ( self::HOSTS as $pattern => $key ) {
			if ( '.' === $pattern[0] ) {
				continue;
			}
			if ( $host === $pattern || substr( $host, -strlen( $pattern ) - 1 ) === '.' . $pattern || ( 'googlequicksearchbox' === $pattern && false !== strpos( $host, $pattern ) ) ) {
				return $key;
			}
		}
		// Then the dotted brands: google.co.uk, www.google.com.br, news.google.com.
		foreach ( self::HOSTS as $pattern => $key ) {
			if ( '.' === $pattern[0] && false !== strpos( '.' . $host . '.', $pattern ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * What a lesser-known source is, for a title attribute. Only sources in
	 * the bundle; the big names explain themselves.
	 */
	public static function description( string $host ): string {
		$notes = [
			'ecosia'     => __( 'Ecosia, a search engine that funds tree planting (results from Bing and Google).', 'vireo-analytics' ),
			'duckduckgo' => __( 'DuckDuckGo, a privacy-focused search engine.', 'vireo-analytics' ),
			'brave'      => __( 'Brave Search, the search engine built into the Brave browser.', 'vireo-analytics' ),
			'kagi'       => __( 'Kagi, a paid, ad-free search engine.', 'vireo-analytics' ),
			'startpage'  => __( 'Startpage, a privacy search engine showing Google results.', 'vireo-analytics' ),
			'qwant'      => __( 'Qwant, a French privacy search engine.', 'vireo-analytics' ),
			'yandex'     => __( 'Yandex, the largest search engine in Russia.', 'vireo-analytics' ),
			'baidu'      => __( 'Baidu, the largest search engine in China.', 'vireo-analytics' ),
			'openai'     => __( 'ChatGPT, the OpenAI assistant, citing this site in an answer.', 'vireo-analytics' ),
			'perplexity' => __( 'Perplexity, an AI answer engine, citing this site.', 'vireo-analytics' ),
			'claude'     => __( 'Claude, the Anthropic assistant, citing this site.', 'vireo-analytics' ),
			'gemini'     => __( 'Gemini, the Google assistant, citing this site.', 'vireo-analytics' ),
			'copilot'    => __( 'Microsoft Copilot, citing this site in an answer.', 'vireo-analytics' ),
			'ycombinator' => __( 'Hacker News, the Y Combinator discussion board.', 'vireo-analytics' ),
			'producthunt' => __( 'Product Hunt, a launch and discovery site for products.', 'vireo-analytics' ),
			'bluesky'    => __( 'Bluesky, a social network.', 'vireo-analytics' ),
			'mastodon'   => __( 'Mastodon, a federated social network.', 'vireo-analytics' ),
			'threads'    => __( 'Threads, the text network from Instagram.', 'vireo-analytics' ),
			'substack'   => __( 'Substack, a newsletter platform: a link in an issue or on a publication page.', 'vireo-analytics' ),
		];
		return $notes[ self::key_for( $host ) ] ?? '';
	}

	/**
	 * The inline SVG for a host: its logo, a lettered mark, or the globe.
	 * Monochrome, drawn in currentColor, 16px.
	 */
	public static function svg( string $host ): string {
		$key  = self::key_for( $host );
		$icon = '' !== $key ? ( self::icons()[ $key ] ?? null ) : null;

		if ( is_array( $icon ) && ! empty( $icon['path'] ) ) {
			return '<svg class="va-ref-icon va-ref-icon-' . esc_attr( $key ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false" fill="currentColor"><path d="' . esc_attr( (string) $icon['path'] ) . '"/></svg>';
		}
		if ( is_array( $icon ) && ! empty( $icon['mark'] ) ) {
			$mark = (string) $icon['mark'];
			$size = mb_strlen( $mark ) > 1 ? 10 : 13;
			return '<svg class="va-ref-icon va-ref-icon-mark va-ref-icon-' . esc_attr( $key ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><rect x="1" y="1" width="22" height="22" rx="5" fill="currentColor"/><text x="12" y="12" text-anchor="middle" dominant-baseline="central" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif" font-size="' . $size . '" font-weight="700" fill="#fff">' . esc_html( $mark ) . '</text></svg>';
		}
		return self::globe();
	}

	public static function globe(): string {
		return '<svg class="va-globe-icon va-ref-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="8" r="6.25"/><path d="M1.75 8h12.5M8 1.75c2 2 2.5 4 2.5 6.25S10 12.25 8 14.25M8 1.75c-2 2-2.5 4-2.5 6.25S6 12.25 8 14.25"/></svg>';
	}

	/** @return array<string,array{path?:string,mark?:string}> */
	private static function icons(): array {
		if ( null !== self::$icons ) {
			return self::$icons;
		}
		$file        = VIREO_DIR . 'data/referrer-icons.php';
		$data        = is_readable( $file ) ? require $file : [];
		self::$icons = is_array( $data ) ? $data : [];
		return self::$icons;
	}
}
