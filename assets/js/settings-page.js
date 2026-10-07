/*
 * Vireo Analytics — Settings page bot-filter tester.
 *
 * Reads window.vireoSettingsPage (set via wp_add_inline_script before this
 * file loads) for ajaxUrl + nonce, then posts to the vireo_test_bot_filter
 * AJAX endpoint.
 */
( function () {
	'use strict';

	var __ = window.wp.i18n.__;

	// Removing a connected site: the button only enables once the site's
	// name has been typed back. The server checks the same thing.
	var removeForms = document.querySelectorAll( '[data-va-confirm-remove]' );
	for ( var f = 0; f < removeForms.length; f++ ) {
		( function ( form ) {
			var open   = form.querySelector( '[data-va-confirm-open]' );
			var panel  = form.querySelector( '[data-va-confirm-panel]' );
			var name   = form.querySelector( '[data-va-confirm-name]' );
			var submit = form.querySelector( '[data-va-confirm-submit]' );
			var cancel = form.querySelector( '[data-va-confirm-cancel]' );
			if ( ! open || ! panel || ! name || ! submit ) {
				return;
			}
			open.addEventListener( 'click', function () {
				panel.hidden = false;
				open.hidden = true;
				name.focus();
			} );
			name.addEventListener( 'input', function () {
				submit.disabled = name.value.trim() !== name.getAttribute( 'data-va-confirm-name' );
			} );
			if ( cancel ) {
				cancel.addEventListener( 'click', function () {
					panel.hidden = true;
					open.hidden = false;
					name.value = '';
					submit.disabled = true;
				} );
			}
		} )( removeForms[ f ] );
	}

	var cfg = window.vireoSettingsPage || null;
	if ( ! cfg || ! cfg.ajaxUrl || ! cfg.nonce ) {
		return;
	}

	var btn     = document.getElementById( 'va-bot-test-run' );
	var ua      = document.getElementById( 'va-bot-test-ua' );
	var out     = document.getElementById( 'va-bot-test-result' );
	var verdict = document.getElementById( 'va-bot-test-verdict' );
	var reason  = document.getElementById( 'va-bot-test-reason' );

	if ( ! btn || ! ua || ! out ) {
		return;
	}

	function show( classes, verdictText, reasonText ) {
		out.className = 'va-bot-test-result ' + classes;
		verdict.textContent = verdictText || '';
		reason.textContent = reasonText || '';
		out.hidden = false;
	}

	btn.addEventListener( 'click', function () {
		var body = new URLSearchParams();
		body.set( 'action', 'vireo_test_bot_filter' );
		body.set( 'nonce', cfg.nonce );
		body.set( 'ua', ua.value || '' );

		btn.disabled = true;
		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( resp ) {
				btn.disabled = false;
				if ( ! resp || ! resp.success || ! resp.data ) {
					show( 'va-bot-test-error', ( resp && resp.data && resp.data.message ) || __( 'Request failed.', 'vireo-analytics' ), '' );
					return;
				}
				var d = resp.data;
				show( d.is_bot ? 'va-bot-test-blocked' : 'va-bot-test-ok', d.verdict || '', d.reason || '' );
			} )
			.catch( function () {
				btn.disabled = false;
				show( 'va-bot-test-error', __( 'Network error — try again.', 'vireo-analytics' ), '' );
			} );
	} );
} )();
