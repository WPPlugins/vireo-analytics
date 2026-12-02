/*
 * Vireo Analytics — front-end tracker beacon.
 *
 * Reads window.vireoTracker (set by wp_add_inline_script() before this file
 * loads) and fires one pageview beacon via navigator.sendBeacon() with a
 * fetch keepalive fallback. The visibilitychange + load pair covers
 * bfcache / prerender / DCL-missing visitors; a single-shot flag stops
 * double-firing.
 *
 * The `window.vireo` global is a queue stub that lets calling code do
 * `vireo('event', name, value)` before this script has booted. The stub
 * is replaced by a live function once the body runs; queued calls are
 * replayed against the live function.
 *
 * Markup events: a click on (or inside) an element carrying
 * `data-vireo-event="name"` sends that event, with the element's
 * `data-vireo-value` as its value when it has one. Always on, since the
 * attribute is the opt-in.
 *
 * Auto-event listeners (downloads / forms / mailto / tel / outbound)
 * read window.vireoAutoEvents (also set via wp_add_inline_script() before
 * load). Each handler is gated by its corresponding flag.
 *
 * The endpoint action name (`vireo_collect`) is routed through admin-ajax;
 * the server hook registrations are keyed on it.
 *
 * Headless front ends (Astro, Next.js) load this same file from another
 * origin. There is no inline config from WordPress, so the script tag carries
 * `data-endpoint` instead, the path is read from location at send time, and
 * the post ID, when the page knows it, from `<meta name="vireo:post-id">`.
 * Client-side navigations count once each: `astro:page-load` after an Astro
 * view transition, and with `data-spa="history"` a pushState or popstate.
 *
 * A connected site (its own numbers, no post matching) uses the same tag with
 * `data-site` carrying the key WordPress issued for it; every beacon then
 * carries it as `site`. The endpoint only accepts it from that site's origin.
 */
( function () {
	'use strict';

	// Which tracker this is. Sent with a connected site's beacons so the
	// plugin can tell when the site is running an older copy. Keep equal to
	// Sites::TRACKER_BUILD.
	var BUILD = '1';

	var cfg = window.vireoTracker || null;
	var script = document.currentScript || null;
	if ( ! cfg && script && script.getAttribute( 'data-endpoint' ) ) {
		cfg = {
			url: script.getAttribute( 'data-endpoint' ),
			spa: script.getAttribute( 'data-spa' ) || ''
		};
		if ( script.getAttribute( 'data-post-id' ) ) {
			cfg.postId = script.getAttribute( 'data-post-id' );
		}
		if ( script.getAttribute( 'data-site' ) ) {
			cfg.site = script.getAttribute( 'data-site' );
		}
	}
	if ( ! cfg || ! cfg.url ) {
		return;
	}

	// No path from the server means the page itself has to say where it is,
	// and that can change under a client-side router.
	var dynamic = ! cfg.path;

	// Do Not Track / Global Privacy Control. The server declines to emit this
	// script for opted-out visitors, but a page cached for someone else still
	// carries it, so check here too and never send the beacon. The endpoint
	// rejects it regardless; this just avoids the pointless request.
	if (
		navigator.globalPrivacyControl === true ||
		navigator.doNotTrack === '1' ||
		window.doNotTrack === '1' ||
		navigator.msDoNotTrack === '1'
	) {
		return;
	}

	// Browser automation. The server-side user-agent filter only catches bots
	// that declare themselves, and a headless browser driving a real engine can
	// send whatever user-agent it likes. These flags are set by the automation
	// frameworks, so they survive a spoofed user-agent.
	if (
		navigator.webdriver === true ||
		window._phantom ||
		window.__nightmare ||
		window.Cypress ||
		window.__playwright ||
		window.__puppeteer_evaluation_script__
	) {
		return;
	}

	// The visitor's own opt-out, set by the opt-out block or shortcode. It is
	// read from storage on every send rather than once at load: a cached page
	// carries this script to everyone, and a visitor can opt out, or back in,
	// while the page is open. localStorage rather than a cookie, because Vireo
	// sets none. Storage that is blocked reads as not opted out.
	function optedOut() {
		try {
			return '1' === window.localStorage.getItem( 'vireo_opt_out' );
		} catch ( e ) {
			return false;
		}
	}

	// --- consent ---------------------------------------------------------
	//
	// Only engaged when the site has asked for it; cfg.consent is absent
	// otherwise and none of this runs. Anything measured before consent
	// arrives is held rather than dropped, so granting it mid-visit does not
	// lose the pageview that prompted the banner in the first place.
	var pending = [];

	function consentGranted() {
		if ( ! cfg.consent ) {
			return true;
		}
		try {
			return typeof window.wp_has_consent === 'function' && window.wp_has_consent( cfg.consent );
		} catch ( e ) {
			return false;
		}
	}

	if ( cfg.consent ) {
		document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
			var detail = e && e.detail ? e.detail : {};
			if ( detail[ cfg.consent ] !== 'allow' || ! consentGranted() ) {
				return;
			}
			var held = pending;
			pending = [];
			for ( var i = 0; i < held.length; i++ ) {
				rawSend( held[ i ] );
			}
		} );
	}

	function send( body ) {
		if ( optedOut() ) {
			pending = [];
			return;
		}
		if ( ! consentGranted() ) {
			// Cap it. A visitor who never answers the banner should not
			// accumulate an unbounded queue over a long session.
			if ( pending.length < 20 ) {
				pending.push( body );
			}
			return;
		}
		rawSend( body );
	}

	function rawSend( body ) {
		if ( optedOut() ) {
			return;
		}
		try {
			if ( navigator.sendBeacon ) {
				var blob = new Blob( [ body ], { type: 'application/x-www-form-urlencoded' } );
				if ( navigator.sendBeacon( cfg.url, blob ) ) {
					return;
				}
			}
		} catch ( e ) {}
		try {
			fetch( cfg.url, {
				method: 'POST',
				credentials: 'omit',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body,
				keepalive: true
			} );
		} catch ( e ) {}
	}

	function currentPath() {
		return dynamic ? ( location.pathname || '/' ) : cfg.path;
	}

	// The post the front-end page says it is. Read at send time because a
	// client-side navigation swaps the <head> along with the page.
	function currentPostId() {
		if ( ! dynamic ) {
			return cfg.postId || '';
		}
		var meta = document.querySelector( 'meta[name="vireo:post-id"]' );
		if ( meta && meta.getAttribute( 'content' ) ) {
			return meta.getAttribute( 'content' );
		}
		return cfg.postId || '';
	}

	// A click from one page of this site to another is not a referral. The
	// server drops its own hosts too, but a referrer that never leaves the
	// browser is one less thing to store, and a headless front end's host is
	// one the server may not know. www. is ignored on both sides, so a site
	// served with and without it still counts its own clicks as internal.
	function sameSite( ref ) {
		try {
			var strip = function ( h ) { return String( h || '' ).toLowerCase().replace( /^www\./, '' ); };
			return strip( new URL( ref ).hostname ) === strip( location.hostname );
		} catch ( e ) {
			return false;
		}
	}

	// A newsletter link tagged utm_medium=email usually arrives with no
	// referrer and would count as direct. It's sent as <utm_source>.email,
	// which the server puts in the email channel.
	function emailReferrer() {
		try {
			var q = new URLSearchParams( location.search );
			if ( ! /^(e-?mail|newsletter)s?$/i.test( q.get( 'utm_medium' ) || '' ) ) {
				return '';
			}
			var source = ( q.get( 'utm_source' ) || '' ).toLowerCase().replace( /[^a-z0-9-]+/g, '-' ).slice( 0, 40 ).replace( /^-+|-+$/g, '' );
			return 'https://' + ( source || 'newsletter' ) + '.email/';
		} catch ( e ) {
			return '';
		}
	}

	function currentReferrer( navigated ) {
		if ( navigated ) {
			return '';
		}
		var ref = document.referrer || '';
		if ( ref && sameSite( ref ) ) {
			return '';
		}
		return emailReferrer() || ref;
	}

	var lastPath = null;
	var lastPostId = null;

	// --- time on page ----------------------------------------------------
	//
	// Active time only: the clock runs while the tab is visible and stops
	// while it is hidden, so a page left in a background tab overnight adds
	// nothing. Reported when the page is hidden or left, as the seconds added
	// since the last report, so a reader who switches away and comes back is
	// still counted in full. `n=1` marks a view's first report, which is what
	// the average divides by. Half an hour at most per view.
	var timePath = null;
	var activeMs = 0;
	var since = 0;
	var reported = 0;

	function accrue() {
		var now = Date.now();
		if ( since ) {
			activeMs += now - since;
		}
		since = 'visible' === document.visibilityState ? now : 0;
	}

	function reportTime() {
		accrue();
		var secs = Math.min( 1800, Math.round( activeMs / 1000 ) );
		if ( ! timePath || secs <= reported ) {
			return;
		}
		var b = new URLSearchParams();
		b.set( 'action', 'vireo_collect' );
		b.set( 'kind', 'time' );
		b.set( 'path', timePath );
		b.set( 'seconds', String( secs - reported ) );
		b.set( 'n', reported ? '0' : '1' );
		if ( cfg.site ) {
			b.set( 'site', cfg.site );
			b.set( 'tb', BUILD );
		}
		reported = secs;
		send( b.toString() );
	}

	// A new view, after a client-side navigation as much as on load: the
	// previous page's time is reported and the clock starts again.
	function startTime( path ) {
		reportTime();
		timePath = path;
		activeMs = 0;
		reported = 0;
		since = 0;
		accrue();
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( 'hidden' === document.visibilityState ) {
			reportTime();
		} else {
			accrue();
		}
	} );
	window.addEventListener( 'pagehide', reportTime );
	// Back from the back-forward cache: the clock was stopped when it left.
	window.addEventListener( 'pageshow', accrue );

	function pageview( navigated ) {
		var path = currentPath();
		startTime( path );
		var declared = currentPostId();
		var postId = declared;
		// After a client-side navigation a post ID equal to the previous page's
		// is more likely a <head> the router has not swapped yet than two pages
		// for one post. Leave it out; the server resolves the path on its own.
		if ( navigated && postId && postId === lastPostId ) {
			postId = '';
		}
		lastPath = path;
		lastPostId = declared;

		var b = new URLSearchParams();
		b.set( 'action', 'vireo_collect' );
		b.set( 'kind', 'pageview' );
		b.set( 'path', path );
		if ( postId && ! cfg.site ) {
			b.set( 'post_id', postId );
		}
		if ( cfg.site ) {
			b.set( 'site', cfg.site );
			b.set( 'tb', BUILD );
		}
		b.set( 'referrer', currentReferrer( navigated ) );
		send( b.toString() );
	}

	// One pageview per address. Both the Astro event and a history change can
	// announce the same navigation, and the initial load announces itself
	// twice (load, then astro:page-load).
	function navigatedTo() {
		if ( ! dynamic ) {
			return;
		}
		if ( null === lastPath ) {
			// Nothing counted yet, so this is the first load announcing itself.
			firePv();
			return;
		}
		if ( ( location.pathname || '/' ) === lastPath ) {
			return;
		}
		pageview( true );
	}

	function event( name, value ) {
		if ( ! name ) {
			return;
		}
		var b = new URLSearchParams();
		b.set( 'action', 'vireo_collect' );
		b.set( 'kind', 'event' );
		b.set( 'name', String( name ) );
		if ( value !== undefined && value !== null ) {
			b.set( 'value', String( value ) );
		}
		if ( cfg.site ) {
			b.set( 'site', cfg.site );
			b.set( 'tb', BUILD );
		}
		send( b.toString() );
	}

	// Replace the queue stub with the live dispatcher and drain any queued
	// calls placed before this script loaded.
	var live = function ( kind, a, b ) {
		if ( 'event' === kind ) {
			event( a, b );
		} else if ( 'pageview' === kind ) {
			// A front end with its own router calls this after it has
			// rendered the new page; counted as a navigation.
			pageview( dynamic && null !== lastPath );
		}
	};
	var queue = ( window.vireo && window.vireo.q ) || [];
	window.vireo = live;
	for ( var i = 0; i < queue.length; i++ ) {
		try {
			live.apply( null, queue[ i ] );
		} catch ( e ) {}
	}

	// Fire the pageview on visibility (so bfcache / prerender pages count too)
	// and again on load. Single-shot flag prevents double-firing.
	var fired = false;
	function firePv() {
		if ( fired ) {
			return;
		}
		fired = true;
		pageview();
	}

	if ( 'visible' === document.visibilityState ) {
		firePv();
	} else {
		document.addEventListener( 'visibilitychange', function () {
			if ( 'visible' === document.visibilityState ) {
				firePv();
			}
		}, { once: false } );
	}
	window.addEventListener( 'load', firePv, { once: true } );

	if ( dynamic ) {
		// Astro's <ClientRouter /> fires this after every swap, and once on the
		// initial load, which navigatedTo() recognises as already counted.
		document.addEventListener( 'astro:page-load', navigatedTo );

		if ( 'history' === cfg.spa ) {
			// Routers that drive history directly (Next.js, SvelteKit, a hand
			// rolled one). pushState runs before the new page renders, so the
			// read of the path and <head> waits a tick; popstate covers back
			// and forward.
			var pushState = history.pushState;
			history.pushState = function () {
				var result = pushState.apply( this, arguments );
				setTimeout( navigatedTo, 50 );
				return result;
			};
			window.addEventListener( 'popstate', function () {
				setTimeout( navigatedTo, 50 );
			} );
		}
	}

	// ---- Markup events ----
	document.addEventListener( 'click', function ( e ) {
		var el = e.target && e.target.closest ? e.target.closest( '[data-vireo-event]' ) : null;
		if ( ! el || el.disabled ) {
			return;
		}
		var name = ( el.getAttribute( 'data-vireo-event' ) || '' ).trim();
		if ( ! name ) {
			return;
		}
		var value = el.getAttribute( 'data-vireo-value' );
		try {
			window.vireo( 'event', name.slice( 0, 100 ), null === value ? undefined : value.slice( 0, 100 ) );
		} catch ( er ) {}
	}, true );

	// ---- Links to a connected Shopify store ----
	//
	// A click through to the store leaves the store knowing this site, not
	// this page: across domains a browser sends only the origin as the
	// referrer. The page's path travels as vireo_ref instead, so an order on
	// the store can be credited to the post that sent the buyer. A path,
	// nothing about the reader, and only on links to the stores configured.
	if ( cfg.stores && cfg.stores.length ) {
		document.addEventListener( 'click', function ( e ) {
			var a = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
			if ( ! a ) {
				return;
			}
			var to;
			try {
				to = new URL( a.getAttribute( 'href' ) || '', location.href );
			} catch ( er ) {
				return;
			}
			if ( cfg.stores.indexOf( to.origin ) === -1 || to.searchParams.has( 'vireo_ref' ) ) {
				return;
			}
			to.searchParams.set( 'vireo_ref', location.pathname || '/' );
			a.href = to.toString();
		}, true );
	}

	// ---- Auto-event listeners ----
	var flags = window.vireoAutoEvents || null;
	if ( ! flags ) {
		return;
	}

	function fire( name, value ) {
		try {
			window.vireo( 'event', name, value );
		} catch ( e ) {}
	}

	// Clicks on this site's own links and on buttons, counted per page. Only
	// the destination path (no query string, no fragment) and the element's
	// visible text are sent. Anything that is, holds or sits in a form field is
	// skipped, so nothing a visitor typed can end up in a label.
	if ( flags.ck ) {
		var fields = 'input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="textbox"], [role="combobox"], [role="searchbox"]';
		document.addEventListener( 'click', function ( e ) {
			var t = e.target;
			if ( ! t || ! t.closest ) {
				return;
			}
			var el = t.closest( 'a[href], button, [role="button"]' );
			if ( ! el || el.disabled ) {
				return;
			}
			if ( el.closest( fields ) || el.querySelector( fields ) ) {
				return;
			}

			var label = ( el.textContent || '' ).replace( /\s+/g, ' ' ).trim();
			if ( ! label ) {
				label = ( el.getAttribute( 'aria-label' ) || el.getAttribute( 'title' ) || '' ).replace( /\s+/g, ' ' ).trim();
			}
			label = label.slice( 0, 100 );

			var kind = 'button';
			var target = '';
			if ( 'A' === el.tagName ) {
				var href = ( el.getAttribute( 'href' ) || '' ).trim();
				if ( ! href || '#' === href || 0 === href.toLowerCase().indexOf( 'javascript:' ) ) {
					if ( 'button' !== el.getAttribute( 'role' ) ) {
						return;
					}
				} else {
					var to;
					try {
						to = new URL( href, location.href );
					} catch ( er ) {
						return;
					}
					if ( ( 'http:' !== to.protocol && 'https:' !== to.protocol ) || ! sameSite( to.href ) ) {
						return;
					}
					target = to.pathname || '/';
					if ( to.hash && target === ( location.pathname || '/' ) ) {
						return;
					}
					kind = 'link';
				}
			}
			if ( 'button' === kind && ! label ) {
				return;
			}

			var b = new URLSearchParams();
			b.set( 'action', 'vireo_collect' );
			b.set( 'kind', 'click' );
			b.set( 'ck', kind );
			b.set( 'path', currentPath().slice( 0, 500 ) );
			b.set( 'label', label );
			if ( 'link' === kind ) {
				b.set( 'target', target.slice( 0, 500 ) );
			}
			if ( cfg.site ) {
				b.set( 'site', cfg.site );
				b.set( 'tb', BUILD );
			}
			send( b.toString() );
		}, true );
	}

	var host = location.host;
	var dlRe = flags.exts ? new RegExp( '\\.(' + flags.exts + ')(\\?|#|$)', 'i' ) : null;

	if ( flags.dl || flags.ob || flags.ml || flags.tl ) {
		document.addEventListener( 'click', function ( e ) {
			var a = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
			if ( ! a ) {
				return;
			}
			var href = a.getAttribute( 'href' ) || '';
			if ( ! href || '#' === href.charAt( 0 ) ) {
				return;
			}

			if ( flags.ml && 0 === href.toLowerCase().indexOf( 'mailto:' ) ) {
				// Mask local-part so we don't log raw PII.
				var em = href.slice( 7 ).split( '?' )[ 0 ];
				var at = em.indexOf( '@' );
				fire( 'mailto_click', at > 0 ? em.slice( at ) : em );
				return;
			}
			if ( flags.tl && 0 === href.toLowerCase().indexOf( 'tel:' ) ) {
				fire( 'tel_click', href.slice( 4 ) );
				return;
			}

			var url;
			try {
				url = new URL( href, location.href );
			} catch ( er ) {
				return;
			}
			var external = url.host && url.host !== host;

			if ( flags.dl && dlRe && dlRe.test( url.pathname || '' ) ) {
				var name = ( url.pathname || '' ).split( '/' ).pop() || url.pathname;
				fire( 'download', name );
				return;
			}
			if ( flags.ob && external ) {
				fire( 'outbound', url.host );
			}
		}, true );
	}

	// WP RSS Aggregator and Spotlight. Their content sends readers away from
	// the page (an aggregated item to its original article, an Instagram tile
	// to the post), so the click is the only trace it leaves here.
	if ( flags.wr || flags.sl ) {
		var page = ( location.pathname || '/' ).slice( 0, 100 );
		document.addEventListener( 'click', function ( e ) {
			var t = e.target;
			if ( ! t || ! t.closest ) {
				return;
			}

			if ( flags.wr ) {
				var item = t.closest( '.wpra-item, .feed-item' );
				var link = item ? t.closest( 'a[href]' ) : null;
				if ( link ) {
					var to;
					try {
						to = new URL( link.getAttribute( 'href' ) || '', location.href );
					} catch ( er ) {
						return;
					}
					if ( to.host && to.host !== host ) {
						// The source's name as WP RSS Aggregator printed it: the
						// link inside .feed-source, or its text minus the prefix.
						var src = item.querySelector( '.feed-source' );
						var name = '';
						if ( src ) {
							var srcLink = src.querySelector( 'a' );
							name = ( srcLink ? srcLink.textContent : src.textContent.replace( /^[^:]{0,30}:\s*/, '' ) ) || '';
						}
						fire( 'wpra_click', ( name.trim() || to.host ).slice( 0, 100 ) );
					}
					return;
				}
			}

			if ( flags.sl ) {
				// The popup is rendered outside the feed, at the end of <body>.
				// Its link to Instagram is a plain button whose icon and label
				// carry the class, so a click on its padding lands on the button.
				var btn = t.closest( 'a, button' );
				if ( t.closest( '[class*="MediaPopupBox__cta"]' ) || ( btn && btn.querySelector( '[class*="MediaPopupBox__cta"]' ) ) ) {
					fire( 'spotlight_popup_link', page );
					return;
				}
				if ( ! t.closest( '.spotlight-instagram-feed, .spotlight-instagram-app' ) ) {
					return;
				}
				if ( t.closest( '.FollowButton' ) ) {
					fire( 'spotlight_follow', page );
				} else if ( t.closest( '.LoadMoreButton' ) ) {
					fire( 'spotlight_load_more', page );
				} else if ( t.closest( '.MediaTile__root' ) ) {
					fire( 'spotlight_post_click', page );
				}
			}
		}, true );
	}

	if ( flags.fm ) {
		// Forms a plugin on the server reports as `form_success` once they
		// have been accepted; counting their submit event too would add every
		// attempt that failed validation beside the one that went through.
		var served = ( flags.fs && flags.fs.length ) ? flags.fs.join( ',' ) : '';
		document.addEventListener( 'submit', function ( e ) {
			var form = e.target;
			if ( ! form || 'FORM' !== form.tagName ) {
				return;
			}
			if ( served && form.matches && form.matches( served ) ) {
				return;
			}
			var id = form.id || form.getAttribute( 'name' ) || form.getAttribute( 'action' ) || 'form';
			fire( 'form_submit', String( id ).slice( 0, 100 ) );
		}, true );
	}

	// Events a site already sends to Google Tag Manager or gtag, recorded as
	// Vireo events under the same name. I wrap dataLayer.push() and gtag()
	// rather than replace them: each wrapper runs the original first and hands
	// back what it returned, and anything that goes wrong in mine is swallowed,
	// so GTM and GA behave exactly as they did. gtag() normally pushes its
	// arguments onto the dataLayer, so one call is seen by both wrappers and
	// counted once. Events go through event() and so through the same consent
	// and opt-out checks as every other beacon.
	if ( flags.tg ) {
		// What GA records on its own, and GTM's own lifecycle events, are not
		// something the site chose to track. form_submit and file_download are
		// left to the Vireo handlers that already count them.
		var gaOwn = /^(page_view|session_start|first_visit|user_engagement|scroll|click|file_download|form_start|form_submit|view_search_results|video_start|video_progress|video_complete)$/;
		// The one parameter that becomes the event's value: the first of these
		// the call carries. Nothing else leaves the page.
		var valueParams = [ 'event_label', 'method', 'event_category', 'value' ];
		var tagSent = 0;
		var tagLimit = 30;
		var inGtag = false;
		var gtagSeen = '';
		var layerWrapped = null;

		var tagEvent = function ( name, params ) {
			if ( 'string' !== typeof name ) {
				return false;
			}
			name = name.replace( /^\s+|\s+$/g, '' );
			if ( ! name || gaOwn.test( name ) || 0 === name.indexOf( 'gtm.' ) ) {
				return false;
			}
			if ( tagSent >= tagLimit ) {
				return true;
			}
			var value;
			if ( params && 'object' === typeof params ) {
				for ( var j = 0; j < valueParams.length; j++ ) {
					var v = params[ valueParams[ j ] ];
					if ( ( 'string' === typeof v && v ) || 'number' === typeof v ) {
						value = String( v ).slice( 0, 100 );
						break;
					}
				}
			}
			tagSent++;
			event( name.slice( 0, 100 ), value );
			return true;
		};

		// A gtag call arrives as an Arguments object ('event', name, params);
		// a GTM push is a plain object with an event key.
		var tagEntry = function ( item ) {
			if ( ! item || 'object' !== typeof item ) {
				return;
			}
			if ( 'event' === item[ 0 ] && 'string' === typeof item[ 1 ] ) {
				if ( inGtag && item[ 1 ] === gtagSeen ) {
					gtagSeen = '';
				}
				tagEvent( item[ 1 ], item[ 2 ] );
			} else if ( 'string' === typeof item.event ) {
				tagEvent( item.event, item );
			}
		};

		var wrapLayer = function () {
			var layer = window.dataLayer;
			if ( ! layer || 'function' !== typeof layer.push || layer === layerWrapped ) {
				return;
			}
			layerWrapped = layer;
			var original = layer.push;
			layer.push = function () {
				var result = original.apply( this, arguments );
				try {
					for ( var k = 0; k < arguments.length; k++ ) {
						tagEntry( arguments[ k ] );
					}
				} catch ( e ) {}
				return result;
			};
			// What the page pushed before this script loaded.
			try {
				for ( var n = 0; n < layer.length; n++ ) {
					tagEntry( layer[ n ] );
				}
			} catch ( e ) {}
		};

		var wrapGtag = function () {
			var gtag = window.gtag;
			if ( 'function' !== typeof gtag || gtag.vireoTag ) {
				return;
			}
			var wrapped = function () {
				var outer = inGtag;
				var named = 'event' === arguments[ 0 ] && 'string' === typeof arguments[ 1 ];
				inGtag = true;
				gtagSeen = named ? arguments[ 1 ] : '';
				var result;
				try {
					result = gtag.apply( this, arguments );
				} finally {
					inGtag = outer;
				}
				// A gtag that did not go through the dataLayer.
				if ( named && gtagSeen === arguments[ 1 ] ) {
					try {
						tagEvent( arguments[ 1 ], arguments[ 2 ] );
					} catch ( e ) {}
				}
				gtagSeen = '';
				return result;
			};
			wrapped.vireoTag = true;
			window.gtag = wrapped;
		};

		try {
			window.dataLayer = window.dataLayer || [];
			wrapLayer();
			wrapGtag();
			// A dataLayer or gtag the page defines after this script, or swaps
			// for a new one, is picked up once it has loaded.
			window.addEventListener( 'load', function () {
				try {
					wrapLayer();
					wrapGtag();
				} catch ( e ) {}
			} );
		} catch ( e ) {}
	}
} )();
