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
 * Auto-event listeners (downloads / forms / mailto / tel / outbound)
 * read window.vireoAutoEvents (also set via wp_add_inline_script() before
 * load). Each handler is gated by its corresponding flag.
 *
 * The endpoint action name (`vireo_collect`) is routed through admin-ajax;
 * the server hook registrations are keyed on it.
 */
( function () {
	'use strict';

	var cfg = window.vireoTracker || null;
	if ( ! cfg || ! cfg.url ) {
		return;
	}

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

	function pageview() {
		var b = new URLSearchParams();
		b.set( 'action', 'vireo_collect' );
		b.set( 'kind', 'pageview' );
		b.set( 'path', cfg.path );
		if ( cfg.postId ) {
			b.set( 'post_id', cfg.postId );
		}
		b.set( 'referrer', document.referrer || '' );
		send( b.toString() );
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
		send( b.toString() );
	}

	// Replace the queue stub with the live dispatcher and drain any queued
	// calls placed before this script loaded.
	var live = function ( kind, a, b ) {
		if ( 'event' === kind ) {
			event( a, b );
		} else if ( 'pageview' === kind ) {
			pageview();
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
				if ( t.closest( '[class*="MediaPopupBox__cta"]' ) ) {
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
		document.addEventListener( 'submit', function ( e ) {
			var form = e.target;
			if ( ! form || 'FORM' !== form.tagName ) {
				return;
			}
			var id = form.id || form.getAttribute( 'name' ) || form.getAttribute( 'action' ) || 'form';
			fire( 'form_submit', String( id ).slice( 0, 100 ) );
		}, true );
	}
} )();
