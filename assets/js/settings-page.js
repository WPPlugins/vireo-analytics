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

	var exportForm = document.querySelector( '.va-csv-export-form' );
	if ( exportForm ) {
		var exportFormat = exportForm.querySelector( 'select[name="format"]' );
		var exportButton = exportForm.querySelector( '[data-va-label-csv]' );
		if ( exportFormat && exportButton ) {
			var syncExportLabel = function () {
				var label = exportButton.getAttribute( 'data-va-label-' + exportFormat.value );
				if ( label ) {
					exportButton.value = label;
				}
			};
			exportFormat.addEventListener( 'change', syncExportLabel );
			syncExportLabel();
		}
	}

	// Copy buttons next to the MCP snippets. The clipboard API needs a secure
	// context, which wp-admin over plain http on a LAN is not, so fall back to
	// selecting the text and asking the browser to copy that.
	var copyButtons = document.querySelectorAll( '[data-va-copy]' );
	for ( var c = 0; c < copyButtons.length; c++ ) {
		( function ( btn ) {
			var target = document.querySelector( btn.getAttribute( 'data-va-copy' ) );
			if ( ! target ) {
				return;
			}
			var label = btn.textContent;
			var done = function () {
				btn.textContent = __( 'Copied', 'vireo-analytics' );
				window.setTimeout( function () {
					btn.textContent = label;
				}, 1600 );
			};
			btn.addEventListener( 'click', function () {
				var text = target.textContent;
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( text ).then( done );
					return;
				}
				var area = document.createElement( 'textarea' );
				area.value = text;
				area.setAttribute( 'readonly', '' );
				area.style.position = 'fixed';
				area.style.left = '-9999px';
				document.body.appendChild( area );
				area.select();
				try {
					document.execCommand( 'copy' );
					done();
				} catch ( e ) {}
				document.body.removeChild( area );
			} );
		} )( copyButtons[ c ] );
	}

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

	// The weekday only applies to a weekly digest; the note under the
	// frequency select follows the choice.
	var frequency = document.querySelector( '[data-va-email-frequency]' );
	if ( frequency ) {
		var dayField = document.querySelector( '[data-va-email-day]' );
		var notes    = document.querySelectorAll( '[data-va-frequency-note]' );
		frequency.addEventListener( 'change', function () {
			if ( dayField ) {
				dayField.hidden = 'weekly' !== frequency.value;
			}
			for ( var n = 0; n < notes.length; n++ ) {
				notes[ n ].hidden = notes[ n ].getAttribute( 'data-va-frequency-note' ) !== frequency.value;
			}
		} );
	}

	// Dim the digest's dependent fields until the digest is switched on. They
	// stay in the form either way, so saving with it off keeps their values.
	var emailEnabled = document.querySelector( '[data-va-email-enabled]' );
	if ( emailEnabled ) {
		var emailDeps = document.querySelectorAll( '.va-email-dep' );
		emailEnabled.addEventListener( 'change', function () {
			for ( var d = 0; d < emailDeps.length; d++ ) {
				emailDeps[ d ].classList.toggle( 'is-off', ! emailEnabled.checked );
			}
		} );
	}

	// Several independent forms share this screen, and each Save only sends its
	// own. Warn before another form's submit, or leaving the page, drops edits.
	var guarded = document.querySelectorAll( '.va-settings form' );
	var snapshot = function ( form ) {
		var data = new URLSearchParams( new window.FormData( form ) );
		data.delete( '_wp_http_referer' );
		return data.toString();
	};
	var baseline = [];
	var leaving = false;
	for ( var g = 0; g < guarded.length; g++ ) {
		baseline.push( snapshot( guarded[ g ] ) );
	}
	var dirtyForms = function ( except ) {
		var found = [];
		for ( var i = 0; i < guarded.length; i++ ) {
			if ( guarded[ i ] !== except && snapshot( guarded[ i ] ) !== baseline[ i ] ) {
				found.push( guarded[ i ] );
			}
		}
		return found;
	};
	for ( var h = 0; h < guarded.length; h++ ) {
		guarded[ h ].addEventListener( 'submit', function ( ev ) {
			if ( ev.defaultPrevented ) {
				return;
			}
			if ( dirtyForms( ev.currentTarget ).length && ! window.confirm( __( 'Another section on this screen has changes that aren\'t saved. Continue and discard them?', 'vireo-analytics' ) ) ) {
				ev.preventDefault();
				return;
			}
			leaving = true;
		} );
	}
	window.addEventListener( 'beforeunload', function ( ev ) {
		if ( ! leaving && dirtyForms( null ).length ) {
			ev.preventDefault();
			ev.returnValue = '';
		}
	} );

	var cfg = window.vireoSettingsPage || null;
	if ( ! cfg || ! cfg.ajaxUrl || ! cfg.nonce ) {
		return;
	}

	initVisitCheck( cfg );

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
	function initVisitCheck( config ) {
		var run     = document.getElementById( 'va-visit-check-run' );
		var page    = document.getElementById( 'va-visit-check-page' );
		var box     = document.getElementById( 'va-visit-check-result' );
		var verdict = document.getElementById( 'va-visit-check-verdict' );
		var list    = document.getElementById( 'va-visit-check-reasons' );
		var notes   = document.getElementById( 'va-visit-check-notes' );
		if ( ! run || ! page || ! box || ! config.visitNonce ) {
			return;
		}

		function show( classes, text, reasons, noteText ) {
			box.className = 'va-bot-test-result ' + classes;
			verdict.textContent = text;
			while ( list.firstChild ) {
				list.removeChild( list.firstChild );
			}
			( reasons || [] ).forEach( function ( reason ) {
				var li = document.createElement( 'li' );
				li.appendChild( document.createTextNode( reason.message ) );
				if ( reason.link_url && reason.link_label ) {
					var a = document.createElement( 'a' );
					a.href = reason.link_url;
					a.textContent = reason.link_label;
					li.appendChild( a );
				}
				list.appendChild( li );
			} );
			notes.textContent = noteText || '';
			box.hidden = false;
		}

		run.addEventListener( 'click', function () {
			var body = new URLSearchParams();
			body.set( 'action', 'vireo_check_visit' );
			body.set( 'nonce', config.visitNonce );
			body.set( 'page', page.value || '' );

			run.disabled = true;
			fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} )
				.then( function ( r ) { return r.json(); } )
				.then( function ( resp ) {
					run.disabled = false;
					if ( ! resp || ! resp.success || ! resp.data ) {
						show( 'va-bot-test-error', __( 'The check could not run.', 'vireo-analytics' ), [], '' );
						return;
					}
					var d = resp.data;
					var noteText = ( d.notes || [] ).join( ' ' );
					if ( d.counted ) {
						show( 'va-bot-test-ok', __( 'All clear. This visit would be counted.', 'vireo-analytics' ), [], noteText );
					} else {
						show( 'va-bot-test-blocked', __( 'This visit would not be counted:', 'vireo-analytics' ), d.reasons, noteText );
					}
				} )
				.catch( function () {
					run.disabled = false;
					show( 'va-bot-test-error', __( 'Network error. Try again.', 'vireo-analytics' ), [], '' );
				} );
		} );
	}
} )();
