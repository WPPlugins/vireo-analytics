/*
 * Vireo Analytics — WP admin dashboard widget.
 *
 * The extra chart series switches, and the Pageviews / Visitors switch on the
 * period block. Both figures are in the markup; the switch shows one and
 * remembers the choice per user, so the server renders the same one next time.
 */
(function () {
	'use strict';

	document.querySelectorAll('.va-dw-trend.has-extra').forEach(function (trend) {
		trend.querySelectorAll('[data-va-dw-extra]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				const next = btn.getAttribute('aria-pressed') !== 'true';
				const key = btn.getAttribute('data-va-dw-extra');
				trend.querySelectorAll('[data-va-dw-extra="' + key + '"]').forEach(function (b) {
					b.setAttribute('aria-pressed', next ? 'true' : 'false');
				});
				trend.querySelectorAll('[data-va-dw-series="' + key + '"]').forEach(function (m) {
					m.hidden = !next;
				});
				trend.classList.toggle('is-extra-on', !!trend.querySelector('[data-va-dw-extra][aria-pressed="true"]'));

				const action = btn.getAttribute('data-action');
				if (!action || !window.ajaxurl) return;
				const body = new URLSearchParams();
				body.set('action', action);
				body.set('nonce', btn.getAttribute('data-nonce') || '');
				body.set('enabled', next ? '1' : '0');
				fetch(window.ajaxurl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString(),
				}).catch(function () {});
			});
		});
	});
})();

( function () {
	'use strict';

	var root = document.querySelector( '[data-va-dw]' );
	if ( ! root ) {
		return;
	}

	function show( metric ) {
		root.setAttribute( 'data-va-dw-metric', metric );
		root.querySelectorAll( '[data-va-dw-for]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-va-dw-for' ) !== metric;
		} );
		root.querySelectorAll( '[data-va-dw-toggle]' ).forEach( function ( btn ) {
			var on = btn.getAttribute( 'data-va-dw-toggle' ) === metric;
			btn.classList.toggle( 'is-active', on );
			btn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		} );
	}

	function remember( metric ) {
		var cfg = window.vireoWidget || {};
		if ( ! cfg.ajaxUrl ) {
			return;
		}
		var body = new URLSearchParams();
		body.set( 'action', 'vireo_widget_metric' );
		body.set( 'nonce', cfg.nonce || '' );
		body.set( 'metric', metric );
		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).catch( function () {
			// The switch already happened on screen; remembering it is best effort.
		} );
	}

	root.addEventListener( 'click', function ( ev ) {
		var btn = ev.target.closest( '[data-va-dw-toggle]' );
		if ( ! btn ) {
			return;
		}
		var metric = btn.getAttribute( 'data-va-dw-toggle' );
		if ( metric === root.getAttribute( 'data-va-dw-metric' ) ) {
			return;
		}
		show( metric );
		remember( metric );
	} );
} )();
