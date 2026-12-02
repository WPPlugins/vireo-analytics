=== Vireo Analytics – Cookieless WordPress Stats & Google Analytics Alternative ===
Contributors: RebelCode, jeangalea
Tags: analytics, statistics, cookieless-analytics, google-analytics-alternative, privacy
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.32.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Cookieless WordPress analytics that keeps your Google Analytics history and shows the searches and AI assistants that send you readers.

== Description ==

Vireo Analytics counts the people who read your WordPress site and shows where they came from. It sets no cookies, and every number stays in your own database.

= Keep your Google Analytics history =

Import your past traffic from Google Analytics 4, Jetpack Stats, Koko Analytics, WP Statistics, Burst Statistics, Independent Analytics, Statify, SlimStat, Post Views Counter, Matomo, Plausible, Fathom Analytics, Simple Analytics, Cloudflare Web Analytics or Clicky. Your charts carry on from the day you switch, with no day counted twice. The [switching guides](https://vireowp.com/import/) show what comes across from each tool.

= See what changed and why =

The Overview opens with one sentence on how your traffic moved since the period before, then the channels, pages and sites behind the change. Below it are your top pages, referrers, countries and devices, each with bounce rate, pages per visit and time on page.

= The Google searches behind every post =

Connect Google Search Console and each post's stats list the searches it showed up for, with clicks, impressions and average position.

= Readers from ChatGPT and other AI assistants =

ChatGPT, Claude, Gemini, Perplexity and Copilot each show as a traffic source. Next to the readers they send, Vireo counts how often their crawlers fetched your pages, and the AI visibility scan checks that those crawlers can read your site.

= Stats where you write =

The block editor has a Stats panel with the post's views, visitors, referrers and searches for the last 30 days. Authors can have a dashboard of their own posts while the rest of the site stays private, and the Posts screen gets a Views column you can sort by.

= Real visitors only =

Vireo keeps crawlers, SEO tools, uptime monitors and AI bots out of your numbers and shows how many it removed. The [bot directory](https://vireowp.com/bots/) lists every bot it filters.

= Also in the free plugin =

* Core Web Vitals from real visitors.
* Form submissions from Contact Form 7, Gravity Forms, Ninja Forms, Formidable, Forminator, Fluent Forms, Jetpack Forms and other form plugins, plus link clicks, 404s and custom events.
* The events your site already sends to Google Tag Manager or gtag, recorded as Vireo events.
* Filters on any page, source, country or device, including exclude and contains.
* A Popular posts block, widget and shortcode, a Most viewed posts Query Loop, and view counts under your posts.
* An email digest and CSV export.
* Headless WordPress: count visits on an Astro, Next.js or static front end with one script tag. Free for one connected site; Pro adds more.
* Ask Claude, Cursor or another AI assistant about your traffic through the built-in MCP server and REST API.
* Read-only dashboard access for editors and clients, and multisite support.
* Available in English, German, Spanish, French, Italian, Japanese, Dutch, Portuguese and Russian.

= Vireo Pro =

Pro adds what stores and agencies need:

* Revenue from WooCommerce, Easy Digital Downloads, FluentCart and Freemius, credited to the page and source that brought each buyer, with goals and funnels.
* Orders and revenue for each UTM campaign, QR codes, short links and affiliate clicks.
* Heatmaps of where visitors click and scroll.
* Scheduled email reports and client dashboards with your logo.
* A live view, entry and exit pages, and on-site search analytics.
* The pages AI assistants send readers to, and weekly checks on what ChatGPT, Claude and Gemini say about your site.

Pro starts at $69 a year for one site, with a 30-day money-back guarantee. [See the Pro plans](https://vireowp.com/pricing/).

= Privacy =

Vireo sets no cookies and stores nothing in the browser to track visitors. It recognizes a returning visitor for one day only, using a scrambled code that resets every night, and it honors Do Not Track and Global Privacy Control. Visitor data stays on your site. The only outside services are the ones you choose to connect, listed under External services below.

== Installation ==

1. In WordPress, go to Plugins, Add New, search for "Vireo Analytics" and install it.
2. Activate the plugin.
3. Visit your site in a private window, then open Vireo Analytics, Overview. The visit shows up within a minute.

To bring your history across, go to Vireo Analytics, Settings, Import & export. If another analytics plugin is installed, the Overview offers to import from it.

== Frequently Asked Questions ==

= Is there a paid version? =

Yes, Vireo Pro. Everything above the Vireo Pro list is free. Pro adds revenue reports, goals and funnels, client dashboards and more connected sites. [See pricing](https://vireowp.com/pricing/).

= Is Vireo Analytics GDPR compliant? =

It uses no cookies or browser storage for tracking, and Vireo never writes raw IP addresses to its analytics tables. Turn on Shorten IP addresses under Settings, Tracking and Vireo drops the last part of each address before using it, which meets the IP rule in the French regulator CNIL's guidance on analytics without consent. Whether your site needs a banner is for you and your adviser to decide. Mention Vireo in your privacy policy.

= Can visitors opt out? =

Yes. Visitors whose browser sends `DNT: 1` or `Sec-GPC: 1` aren't recorded. Add the Visitor opt-out block or the `[vireo_opt_out]` shortcode to your privacy page and anyone can tick a box to stop their visits being counted. The choice is kept in their own browser, and passed to the WP Consent API when a consent plugin is active. Developers can change the Do Not Track handling with the `vireo_honor_opt_out` filter.

= What does the "Visitors" number mean? =

Visitors is a unique count for each day. Longer ranges show the total of daily visitors, because the code that recognizes a visitor resets every night and nothing links today's visit to tomorrow's. Pageviews are exact over any range.

= Why are my numbers lower than another plugin's? =

Vireo filters out uptime monitors, SEO crawlers and AI crawlers, and shows what it removed by category so you can compare. The `vireo_bot_ua_pattern` filter changes what counts as a bot.

= How do I switch from Google Analytics? =

Go to Settings, Import & export. Vireo reads the Google Analytics Data API with a service account key and your numeric property ID (not the G- measurement ID), and brings across daily pageviews and visitors, pages, referrers, countries, devices, outbound clicks, downloads, form submissions and custom events.

= How do I switch from Jetpack Stats? =

Go to Settings, Import & export. On a site connected to Jetpack there's nothing to fill in. Otherwise paste your WordPress.com API key and site address. Daily pageviews, top posts and referrers come across.

= How do I switch from Plausible Analytics? =

Export your site in Plausible (Site settings, Imports & Exports), then upload the zip under Settings, Import & export. Pageviews, visitors, pages, referrers, countries, devices, goals and custom events come across. No API key is needed.

= Can authors see the stats for their own posts? =

Yes. Under Settings, General, tick their role in Roles that see their own posts. Each author then gets a Your posts screen, the Pages report and post stats for the posts they wrote. Roles with access see the whole site.

= Can I ask an AI assistant about my stats? =

Yes. Vireo runs an MCP server at /wp-json/vireo-analytics/mcp. Open Settings, Search Console & API and copy the ready-made configuration for Claude Code, Claude Desktop, Cursor or another MCP client. The assistant signs in with an application password, sees only what that user can see, and has read-only access.

= Can I see Vireo stats in MainWP? =

Yes, with Vireo Pro.

= Can I show my most popular posts? =

Yes. Use the Popular posts block, the `[vireo_popular_posts]` shortcode or the Popular posts (Vireo) widget, and pick the number of posts, the period, the post types, and whether to show images and view counts. To list them in your theme's own post template, insert the Most viewed posts variation of the Query Loop block and pick 7, 30 or 90 days.

= Can I show a view count on each post? =

Yes. Turn on Public counters under Settings and pick the post types, and the count shows under each post. To place it yourself, use the Post views block or `[vireo_views]`. The View count box in the editor adds a number to the count visitors see on that post.

= Does it record my Google Tag Manager events? =

Yes, once you turn on Tag Manager and gtag events under Settings. Events your site sends with `gtag('event', ...)` or `dataLayer.push()` are recorded as Vireo events under the same name, and Tag Manager keeps working as before.

= Does it work with caching plugins? =

Yes. The tracker runs on cached pages too, once your cache has refreshed after activation.

= How do I track a custom template or landing page? =

The tracker loads through `wp_footer()`. If a theme or page builder template leaves that call out, add `<?php do_action( 'vireo_print_tracking_script' ); ?>` just before `</body>` in that template. It only prints once, so it's safe on pages that also call `wp_footer()`.

= Does it work with headless WordPress (Astro, Next.js)? =

Yes. Under Settings, Other sites, enter your front end's address and paste the script tag shown there into every page. It follows Astro view transitions, and `data-spa="history"` covers other single-page front ends. Each pageview is matched to the WordPress post at the same path, so per-post views and Search Console data work as they do with a theme.

= Does it track logged-in admins? =

Vireo leaves out visits from administrators by default. To count them, untick Administrator under Settings, General, Do not count. The same list can leave out editors or any other role.

= How long is data kept? =

Vireo rolls visitor hashes into daily totals after 24 hours and keeps those totals for two years. You can change that under Settings.

= Will it slow down my site? =

No. Vireo records the visit after the page has loaded, through a small handler that skips your plugins and theme.

== External services ==

Vireo never sends visitor data anywhere. It contacts the services below only when you set them up, and each one pulls data into your site. A site that imports nothing, connects nothing and downloads no geolocation database contacts none of them.

Once an hour the plugin sends a request to its own tracking endpoint to check it still works. That request stays on your server and carries no data about anyone.

= WordPress.com Stats API (Jetpack Stats importer) =

Used only while you run the Jetpack Stats import. On a site connected to Jetpack it calls `https://public-api.wordpress.com/rest/v1.1/sites/{site ID}/stats/` with the site ID, signed by Jetpack's connection. With an API key it calls `https://stats.wordpress.com/csv.php` with that key and the site address. Each request also carries a date range and report name. Provided by Automattic Inc.: [Terms of Service](https://wordpress.com/tos/), [Privacy Policy](https://automattic.com/privacy/).

= Google Analytics Data API (importer) =

Used only while you run the Google Analytics import. Sends your service account's credentials to `https://oauth2.googleapis.com/token` and a date range to `https://analyticsdata.googleapis.com`. Provided by Google LLC: [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).

= Cloudflare Web Analytics (importer) =

Used only while you run the Cloudflare import. Sends your API token, account ID, website and a date range to `https://api.cloudflare.com/client/v4/graphql`. Provided by Cloudflare: [Terms of Service](https://www.cloudflare.com/website-terms/), [Privacy Policy](https://www.cloudflare.com/privacypolicy/).

= Matomo (importer) =

Used only while you run the Matomo import. Sends your auth token, site ID and a date range to the Matomo Reporting API at the address you entered. For a self-hosted Matomo that's your own server. For Matomo Cloud, the [Matomo privacy policy](https://matomo.org/privacy-policy/) applies.

= Fathom Analytics (importer) =

Used only while you run the Fathom import. Sends your API token, Fathom site ID and a date range to `https://api.usefathom.com/v1/aggregations`. Provided by Fathom Analytics: [Terms of Service](https://usefathom.com/legal/terms), [Privacy Policy](https://usefathom.com/legal/privacy).

= Simple Analytics (importer) =

Used only while you run the Simple Analytics import. Sends your API key, the website's hostname and a date range to `https://simpleanalytics.com/`. Provided by Simple Analytics: [Terms of Service](https://www.simpleanalytics.com/general-terms-and-conditions), [Privacy Policy](https://www.simpleanalytics.com/privacy-policy).

= Clicky (importer) =

Used only while you run the Clicky import. Sends your site ID, sitekey and a date range to `https://api.clicky.com/api/stats/4`. Provided by Clicky: [Terms of Service](https://clicky.com/terms), [Privacy Policy](https://clicky.com/terms/privacy).

= Google Search Console =

Used once you connect Search Console. Sends your service account's credentials, the property address and a date range to `https://searchconsole.googleapis.com`, once a day and whenever you press refresh. A refresh fetches the last week first, then older history in fortnight-sized requests over a few minutes. This is the plugin's only recurring outside call, and disconnecting stops it. Provided by Google LLC: [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).

= Google PageSpeed Insights =

Used only when someone presses the PageSpeed button. Without an API key, the button opens `https://pagespeed.web.dev/` in that person's browser and the server sends nothing. With an API key added under Settings, the server calls `https://www.googleapis.com/pagespeedonline/v5/runPagespeed` with the page address, the device to test as, the admin's language and the key. Results are kept for a day. Provided by Google LLC: [Terms of Service](https://developers.google.com/terms), [Privacy Policy](https://policies.google.com/privacy).

= DB-IP (geolocation) =

Used only when you press the download button for the geolocation database. The request for the monthly file from `https://download.db-ip.com` carries no site or visitor data, and lookups then run on your own server. DB-IP Lite data is provided by DB-IP under CC BY 4.0: [Website](https://db-ip.com/), [Privacy Policy](https://db-ip.com/legal/privacy).

= MaxMind GeoLite2 (geolocation) =

Used once you save a MaxMind account ID and license key under Settings, Geo-location. The plugin sends them to `https://download.maxmind.com` to download the GeoLite2 Country database, then checks once a day for a newer file. Lookups run on your own server. This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com, used under the [GeoLite End User License Agreement](https://www.maxmind.com/en/geolite2/eula). [Privacy Policy](https://www.maxmind.com/en/privacy-policy).

== Screenshots ==

1. The overview: what changed since the period before, this week's highlights, the headline numbers, what the bot filter kept out, and daily traffic.
2. One post's stats, with the Search Console searches that brought people to it.
3. AI assistants: how many requests their crawlers made, against how many readers they sent back.
4. Top pages, referrers grouped by how people arrived, and where in the world they were.
5. Importing history from Google Analytics 4, Plausible, Koko Analytics, Jetpack Stats and other plugins.
6. Settings, including which roles can read the dashboard without being administrators.
7. Year in review, including the history you imported from another tool.
8. A Popular posts block built on your own, bot-filtered view counts.
9. Connect an AI assistant: the site's MCP endpoint and ready-made configuration for Claude Code, Claude Desktop and Cursor, under Settings.

== Changelog ==

= 0.32.1 =
* Translations: every string added in 0.32.0 is translated in all nine languages, including the editor Stats panel, Your posts, Public counters and the Visitor opt-out block.
* Fix: a setting saved while the tracking config was being refreshed takes effect right away.

= 0.32.0 =
* New: a Stats panel in the block editor shows the post's views, visitors, top referrers and search queries for the last 30 days.
* New: Settings, General, Roles that see their own posts. Users in a ticked role get a Your posts screen, the Pages report and post stats limited to the posts they wrote.
* New: Public counters can show the view count under posts of the types you pick, with no shortcode. The View count box in the editor adds a number to the count visitors see on that post.
* New: the Visitor opt-out block and `[vireo_opt_out]` shortcode give visitors a checkbox to stop their visits being counted. The choice is kept in their browser, with no cookie, and passed to the WP Consent API when a consent plugin is active.
* New: Tag Manager and gtag events, under Settings, records the events your site already sends through `gtag('event', ...)` or `dataLayer.push()` as Vireo events, up to 30 a page load.
* New: Filters take exclude, contains and number conditions under More filters, and saved views keep them.
* New: a Most viewed posts variation of the Query Loop block lists the posts with the most views over the last 7, 30 or 90 days in your theme's own post template.
* New: bounce rate, pages per visit and time on page for each referrer, source, country and device, and both engagement cards stay on a filtered Overview.
* Change: the tracking endpoint records a visit from a settings file without connecting to the database.
* Change: front-end page loads boot only the code a visitor's page needs; admin, REST, cron and MCP code loads where it's used.

= 0.31.4 =
* Fix: events sent from WP-Cron, WP-CLI or an Action Scheduler job are counted without a visitor. Conversion plugins that queue their deliveries no longer show the server as one or two unique visitors behind every event.

= 0.31.3 =
* Change: a day-long flood of one-page visits is caught sooner. The daily limit for Bursts of one-page visits is now five times a browser's usual day, with a floor of 300; the hourly limit stays at ten times. Developers can set it with `day_multiplier` in the `vireo_burst_thresholds` filter.
* Fix: visits counted as bots no longer add Core Web Vitals samples or time on page.
* New: the `vireo_pageview_filtered` action fires for every pageview counted as a bot, with its category, date, path and visitor hash, so add-ons can leave it out too.
* Fix: on sites where Cloudflare sits in front of the host's own proxy, visitors' countries come from Cloudflare's country header again instead of showing as unknown.
* New: a DB-IP country database installed from Settings is refreshed every month. If a download fails, the current file stays in place.

= 0.31.2 =
* New: bot filtering catches bursts of one-page visits. When one page gets a flood of direct visits from one kind of browser and device, far above its usual level, with nearly every visitor leaving after that page, the excess counts as bot traffic under Bursts of one-page visits. Visits with a referrer, surges spread across devices, and readers who go on to a second page all keep counting. The `vireo_burst_thresholds` filter tunes the limits.
* Change: opening Vireo Analytics from elsewhere in wp-admin shows this site. A connected site you pick stays selected while you move around the dashboard.
* Change: Vireo runs its MCP server on its own prefixed copy of the MCP adapter, so another plugin's copy can't replace it.

= 0.31.1 =
* New: Settings > General > Views column picks the period the Views column on the Posts and Pages screens covers: the last 7, 30 or 90 days, or all time. Sorting by the column follows the same period. Developers can set any number of days with the `vireo_posts_column_days` filter.

= 0.31.0 =
* Change: buttons, form controls and the admin screens follow the WP RSS Aggregator v5 admin style, so Vireo sits next to it without a visual break.
* Change: the Astro install snippet and the update notice name the @jgnpm/vireo-astro package, translated in all nine languages.

= 0.30.1 =
* Translations: every string added in 0.30.0 is translated in all nine languages, including the new Other sites and Troubleshooting settings tabs.

= 0.30.0 =
* Change: the top of the Overview is one card: the headline and its cause, the AI read when Pro is active, then the week's facts. On wide screens the week sits beside the headline.
* New: What changed leads with the channels (Search, Other sites, Direct, AI assistants, Social, Email) as before and after, biggest change first, each opening to the sites that moved. Pages and sources that moved follow on one shared scale, small moves fold into one line, a page published in the period is listed as new, and suspected junk referrers are left out.
* New: every card header names the range it covers, with both periods' dates on hover. The range and filters stay pinned under the admin bar while scrolling, as one chip naming the range on phones and tablets.
* New: referrers show the source's logo from a bundled icon set, with nothing fetched from outside the site. Browsers and operating systems get theirs too.
* Change: today is drawn as a day still in progress: a dashed last segment on the sparklines, a lighter bar marked "so far", and Average daily traffic over complete days only.
* Change: the daily chart's scale fits the current period; a prior-period day above it is marked at the top instead of shrinking every bar.
* Change: Top countries is a table with flags, changes and visitors. Technology shows device types, browsers and operating systems side by side.
* Change: a share that moved by a point or more shows its change as a percentage with an arrow, and the tooltip spells out the points and the earlier share.
* New: the dashboard widget switches its 7, 30 and 90 day figures between pageviews and visitors and remembers the choice, draws today lighter, and folds www. into the bare host in its referrer list.
* New: a Shopify store can be a connected site. Choose A Shopify store when you connect it and Vireo gives you a custom pixel to add under Settings, Customer events in the Shopify admin; the store's visits show on the dashboard under its own name. The pixel sets no cookies, keeps nothing in the browser and sends no customer details. It also sends completed checkouts, which Vireo Analytics Pro adds to Revenue as orders.
* New: links from your pages to a connected Shopify store carry the page they were clicked on, so Pro can credit a store order to the post that sent the buyer.
* Fix: with Automatic, the visitor's address is read from Cloudflare's CF-Connecting-IP only when the request came through Cloudflare. Behind any other proxy on the same server or network it follows X-Forwarded-For from the nearest hop back, and X-Real-IP is read only when you pick it.
* Fix: country headers other than Cloudflare's are believed only from proxy ranges you name with the vireo_geo_trusted_proxies filter, and Cloudflare's only from Cloudflare.
* New: a Proxy addresses setting next to Visitor IP source. A named header such as X-Forwarded-For is now believed only when the request arrives from a private network, Cloudflare or an address listed there, so a visitor reaching the server directly can't choose their own address. Sites behind another CDN should add its ranges.
* Fix: the daily pageview limit per address treats an IPv6 network (/64) as one address.
* Fix: the daily limit on new pages applies to pages that aren't a real post, and a post ID only earns the per-post allowance on that post's own address. Site Health says when the limit is reached and how to raise it with the vireo_max_new_paths_per_day filter.
* Fix: pages of a connected site count against the daily limit on new pages like the site's own.
* Change: the email sent when recording stops is on for new installs. Sites that were already running keep it off until they turn it on under Settings.
* Fix: when Jetpack Stats is turned off, the Jetpack import says to turn it on while the import runs, in place of WordPress.com's raw error.
* Fix: All time opens with the total and the day it starts from, and a range before Vireo started recording says so with the date, in place of the new-install "Collecting data" line.
* Change: Settings has two new tabs. Other sites holds connected sites and the headless front end, and Troubleshooting holds "Why wasn't my visit counted?" and the bot filter test, so Tracking is only about what gets counted. Links to the old places still open the right tab.
* Fix: the Privacy check's "Open setting" links stay on one line.

Earlier versions are listed in changelog.txt in the plugin folder.
