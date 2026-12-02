/*
 * Vireo Analytics — importer progress driver.
 *
 * Loops over the shared vireo_import_chunk AJAX endpoint until { done: true }.
 * Updates a progress bar + label element and handles cancel / errors.
 *
 * Two flows:
 *   1. Koko: autoStart=false, click "Start import" → begin loop immediately.
 *   2. Jetpack: autoStart=true when the page loads with a verified ?run=
 *      (server has already saved params). Form submit goes to admin-post.php.
 *
 * All DOM writes go through textContent / createElement — no innerHTML.
 * The security review hook will reject innerHTML.
 */
( function () {
	'use strict';

	function pickConfig() {
		if ( ! window.vireoImportConfig ) return null;
		// Pick the config whose form element actually exists on this page.
		var keys = Object.keys( window.vireoImportConfig );
		for ( var i = 0; i < keys.length; i++ ) {
			var cfg = window.vireoImportConfig[ keys[ i ] ];
			if ( cfg && cfg.formId && document.getElementById( cfg.formId ) ) {
				return cfg;
			}
		}
		return null;
	}

	function byId( id ) {
		return document.getElementById( id );
	}

	function setProgress( cfg, processed, total, label ) {
		var pct = total > 0 ? Math.min( 100, Math.round( ( processed / total ) * 100 ) ) : 0;
		var fill = byId( cfg.progressFillId );
		var pctEl = byId( cfg.progressPctId );
		var labelEl = byId( cfg.progressLabelId );
		var bar = byId( cfg.progressBarId );
		if ( fill ) fill.style.width = pct + '%';
		if ( pctEl ) pctEl.textContent = pct + '%';
		if ( labelEl ) labelEl.textContent = label || '';
		// A width alone tells a screen reader nothing; aria-valuenow is what it
		// reads, so it has to move with the fill.
		if ( bar ) {
			bar.setAttribute( 'aria-valuenow', String( pct ) );
			bar.setAttribute( 'aria-valuetext', pct + '% ' + ( label || '' ) );
		}
	}

	function showResult( cfg, kind, message ) {
		var el = byId( cfg.resultId );
		if ( ! el ) return;
		el.hidden = false;
		// Clear existing children (safer than innerHTML = '').
		while ( el.firstChild ) {
			el.removeChild( el.firstChild );
		}
		el.className = 'va-import-result va-import-result--' + kind;
		// An error has to interrupt; a success can wait for a pause.
		el.setAttribute( 'role', 'error' === kind ? 'alert' : 'status' );
		el.setAttribute( 'aria-live', 'error' === kind ? 'assertive' : 'polite' );
		var p = document.createElement( 'p' );
		p.textContent = message;
		el.appendChild( p );
		// Send focus to the outcome so a keyboard or screen-reader user lands on
		// it rather than back at the top of the form.
		if ( 'function' === typeof el.focus ) {
			el.setAttribute( 'tabindex', '-1' );
			el.focus();
		}
	}

	function showFooter( cfg ) {
		if ( ! cfg.footerId ) return;
		var el = byId( cfg.footerId );
		if ( el ) el.hidden = false;
	}

	// Once a run finishes, the warning and the start button describe a step
	// that is over. Leaving them up read as "it didn't work, try again".
	function hideBefore() {
		var els = document.querySelectorAll( '[data-va-import-before]' );
		for ( var i = 0; i < els.length; i++ ) {
			els[ i ].hidden = true;
		}
	}

	function setRunning( cfg, isRunning ) {
		var start = byId( cfg.startBtnId );
		var cancel = byId( cfg.cancelBtnId );
		var progress = byId( cfg.progressId );
		if ( start ) start.disabled = isRunning;
		if ( cancel ) {
			cancel.hidden = ! isRunning;
			cancel.disabled = false;
		}
		if ( progress ) progress.hidden = ! isRunning;
		showProgressOnly( cfg, isRunning );
	}

	// While a run is going, the progress replaces the form screen: everything
	// else in the card steps aside, and comes back when the run ends. Only what
	// this hid is restored, so the parts that were already hidden stay hidden.
	var stepped = [];

	function showProgressOnly( cfg, on ) {
		var progress = byId( cfg.progressId );
		if ( ! on ) {
			while ( stepped.length ) {
				stepped.pop().hidden = false;
			}
			return;
		}
		if ( ! progress || stepped.length ) return;

		var keep = [ byId( cfg.resultId ), cfg.footerId ? byId( cfg.footerId ) : null ];
		var node = progress;
		while ( node && node.parentNode && ! node.classList.contains( 'va-import-card' ) && ! node.classList.contains( 'va-import' ) ) {
			var siblings = node.parentNode.children;
			for ( var i = 0; i < siblings.length; i++ ) {
				var sib = siblings[ i ];
				if ( sib === node || sib.hidden || /^(SCRIPT|STYLE)$/.test( sib.tagName ) ) continue;
				var holdsKept = false;
				for ( var k = 0; k < keep.length; k++ ) {
					if ( keep[ k ] && ( sib === keep[ k ] || sib.contains( keep[ k ] ) ) ) holdsKept = true;
				}
				if ( holdsKept ) continue;
				sib.hidden = true;
				stepped.push( sib );
			}
			node = node.parentNode;
		}
		if ( 'function' === typeof progress.scrollIntoView ) {
			progress.scrollIntoView( { block: 'center' } );
		}
	}

	// The stop controls sit in the progress block, so they stay on screen while
	// the form is out of the way. The existing cancel button becomes "Stop";
	// "Stop and undo" is added beside it.
	function buildStopControls( cfg ) {
		var progress = byId( cfg.progressId );
		var stop = byId( cfg.cancelBtnId );
		if ( ! progress || ! stop ) return null;
		var i18n = window.vireoImport.i18n;

		var row = document.createElement( 'p' );
		row.className = 'va-import-stop';
		stop.textContent = i18n.stop;
		row.appendChild( stop );

		var undo = null;
		if ( 'backup' !== cfg.slug ) {
			undo = document.createElement( 'button' );
			undo.type = 'button';
			undo.className = 'button';
			undo.textContent = i18n.stopUndo;
			row.appendChild( document.createTextNode( ' ' ) );
			row.appendChild( undo );
		}
		progress.appendChild( row );

		if ( undo ) {
			var help = document.createElement( 'p' );
			help.className = 'description';
			help.textContent = i18n.stopHelp;
			progress.appendChild( help );
		}
		return { stop: stop, undo: undo };
	}

	function collectFormParams( cfg ) {
		var form = byId( cfg.formId );
		var params = {};
		if ( ! form ) return params;
		// Only pick up checkbox flags here — credentials for Jetpack are
		// stored server-side via the admin-post flow.
		var checkboxes = form.querySelectorAll( 'input[type="checkbox"]' );
		for ( var i = 0; i < checkboxes.length; i++ ) {
			var cb = checkboxes[ i ];
			if ( cb.name ) {
				params[ cb.name ] = cb.checked ? 1 : 0;
			}
		}
		return params;
	}

	/**
	 * Issue a single POST to the chunk endpoint.
	 */
	function requestChunk( cfg, offset, params, signal ) {
		var body = new URLSearchParams();
		body.append( 'action', 'vireo_import_chunk' );
		body.append( 'nonce', window.vireoImport.nonce );
		body.append( 'importer', cfg.slug );
		// Per-run state on the server is keyed by this, so a second tab or an
		// old one can't replay into or reset someone else's run.
		body.append( 'run', cfg.run || '' );
		body.append( 'offset', String( offset ) );
		body.append( 'params', JSON.stringify( params || {} ) );

		return fetch( window.vireoImport.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
			signal: signal
		} ).then( function ( res ) {
			return res.json().then( function ( json ) {
				return { ok: res.ok, json: json };
			} );
		} );
	}

	// Second half of "Stop and undo": the same undo the history offers, run on
	// the stopped import's own run id.
	function requestUndo( cfg ) {
		var body = new URLSearchParams();
		body.append( 'action', 'vireo_import_undo_run' );
		body.append( 'nonce', window.vireoImport.nonce );
		body.append( 'importer', cfg.slug );
		body.append( 'run', cfg.run || '' );

		return fetch( window.vireoImport.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) throw new Error( 'undo' );
		} );
	}

	function runLoop( cfg ) {
		setRunning( cfg, true );
		setProgress( cfg, 0, 1, window.vireoImport.i18n.starting );

		var params = collectFormParams( cfg );
		var offset = 0;
		var cancelled = false;
		var undoRequested = false;
		var finished = false;
		var abortCtl = typeof AbortController !== 'undefined' ? new AbortController() : null;

		var controls = buildStopControls( cfg );
		if ( controls ) {
			controls.stop.addEventListener( 'click', function () {
				cancelled = true;
				if ( abortCtl ) abortCtl.abort();
			}, { once: true } );
			if ( controls.undo ) {
				controls.undo.addEventListener( 'click', function () {
					cancelled = true;
					undoRequested = true;
					controls.stop.disabled = true;
					controls.undo.disabled = true;
					var labelEl = byId( cfg.progressLabelId );
					if ( labelEl ) labelEl.textContent = window.vireoImport.i18n.undoing;
					// No abort: a chunk already on the server finishes writing,
					// and the undo has to come after it to take it out too.
				}, { once: true } );
			}
		}

		// The run has stopped. Cancel is done; stop-and-undo now takes the
		// run's writes back out.
		function stopped() {
			if ( finished ) return;
			finished = true;
			if ( ! undoRequested ) {
				setRunning( cfg, false );
				showResult( cfg, 'warn', window.vireoImport.i18n.cancelled );
				return;
			}
			requestUndo( cfg ).then( function () {
				setRunning( cfg, false );
				showResult( cfg, 'ok', window.vireoImport.i18n.undone );
			} ).catch( function () {
				setRunning( cfg, false );
				showResult( cfg, 'error', window.vireoImport.i18n.undoFailed );
			} );
		}

		function step() {
			if ( cancelled ) {
				stopped();
				return;
			}

			requestChunk( cfg, offset, params, abortCtl ? abortCtl.signal : undefined )
				.then( function ( res ) {
					if ( undoRequested ) {
						stopped();
						return;
					}
					if ( ! res.json || ! res.json.success ) {
						var msg = res.json && res.json.data && res.json.data.message
							? res.json.data.message
							: window.vireoImport.i18n.errorBox;
						throw new Error( msg );
					}

					var data = res.json.data;

					// The server sends a failed chunk as an error envelope, but
					// an older build shipped it as a success carrying an error
					// key, which this loop read as a finished import. Belt and
					// braces: a payload with an error is never a completion.
					if ( data && data.error ) {
						throw new Error( data.error );
					}

					setProgress( cfg, data.next_offset || 0, data.total || 1, data.label || '' );

					if ( data.done ) {
						finished = true;
						setRunning( cfg, false );
						setProgress( cfg, data.total || 1, data.total || 1, data.label || '' );
						// `processed` is a running offset for most importers, so
						// adding it up overstated the rows. The server says what
						// was actually written.
						hideBefore();
						showResult( cfg, 'ok', data.summary
							? window.vireoImport.i18n.complete + ' ' + data.summary
							: window.vireoImport.i18n.complete
						);
						showFooter( cfg );
						return;
					}

					offset = data.next_offset || ( offset + 1 );
					// Yield to the browser before the next tick — keeps the UI
					// responsive and stops us from stacking requests.
					setTimeout( step, 0 );
				} )
				.catch( function ( err ) {
					if ( undoRequested ) {
						stopped();
						return;
					}
					finished = true;
					setRunning( cfg, false );
					if ( cancelled ) {
						showResult( cfg, 'warn', window.vireoImport.i18n.cancelled );
					} else {
						showResult( cfg, 'error', window.vireoImport.i18n.errorBox + ' ' + err.message );
					}
				} );
		}

		step();
	}

	function init() {
		var cfg = pickConfig();
		if ( ! cfg ) return;

		var form = byId( cfg.formId );
		var startBtn = byId( cfg.startBtnId );
		if ( cfg.serverSubmit ) {
			// Jetpack: form posts to admin-post.php. No JS override needed.
			// After redirect with autoStart=true, kick off the loop.
			if ( cfg.autoStart ) {
				runLoop( cfg );
			}
			return;
		}

		// Koko: hijack the submit.
		if ( form ) {
			form.addEventListener( 'submit', function ( ev ) {
				ev.preventDefault();
				runLoop( cfg );
			} );
		} else if ( startBtn ) {
			startBtn.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				runLoop( cfg );
			} );
		}
	}

	// Restoring a backup: the Replace warning and its confirmation only show
	// once Replace is picked. The server refuses Replace without the tick.
	function wireBackupModes() {
		var modes = document.querySelectorAll( '[data-va-backup-mode]' );
		var warning = document.querySelector( '[data-va-backup-replace]' );
		if ( ! modes.length || ! warning ) return;
		var update = function () {
			var replace = false;
			for ( var i = 0; i < modes.length; i++ ) {
				if ( modes[ i ].checked && 'replace' === modes[ i ].value ) replace = true;
			}
			warning.hidden = ! replace;
		};
		for ( var j = 0; j < modes.length; j++ ) {
			modes[ j ].addEventListener( 'change', update );
		}
		update();
	}

	// Jetpack: the key fields only show, and only post, when the key route is
	// picked. Disabled fields skip both validation and submission.
	function wireJetpackSource() {
		var sources = document.querySelectorAll( '[data-va-jetpack-source]' );
		var keyBox = document.querySelector( '[data-va-jetpack-key]' );
		if ( ! sources.length || ! keyBox ) return;
		var fields = keyBox.querySelectorAll( 'input' );
		var update = function () {
			var useKey = false;
			for ( var i = 0; i < sources.length; i++ ) {
				if ( sources[ i ].checked && 'key' === sources[ i ].value ) useKey = true;
			}
			keyBox.hidden = ! useKey;
			for ( var k = 0; k < fields.length; k++ ) {
				fields[ k ].disabled = ! useKey;
			}
		};
		for ( var j = 0; j < sources.length; j++ ) {
			sources[ j ].addEventListener( 'change', update );
		}
		update();
	}

	// Onboarding banner dismissal on the Overview page — a tiny helper that
	// lives in the same JS file so we don't need a separate asset.
	function wireOnboardingDismiss() {
		if ( ! window.vireoImport || ! window.vireoImport.ajaxUrl ) return;
		var banners = document.querySelectorAll( '[data-va-onboarding]' );
		if ( ! banners.length ) return;

		var dismissButtons = document.querySelectorAll( '[data-va-onboarding-dismiss]' );
		for ( var i = 0; i < dismissButtons.length; i++ ) {
			dismissButtons[ i ].addEventListener( 'click', function () {
				var body = new URLSearchParams();
				body.append( 'action', 'vireo_import_dismiss_onboarding' );
				body.append( 'nonce', window.vireoImport.nonce );
				fetch( window.vireoImport.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString()
				} );
				for ( var j = 0; j < banners.length; j++ ) {
					banners[ j ].style.display = 'none';
				}
			} );
		}
	}

	// Restoring a backup: list the sharing and email settings the chosen file
	// holds, next to the box that applies them.
	function readBackupHeader( file ) {
		var slice = file.slice( 0, 1048576 );
		return slice.slice( 0, 2 ).arrayBuffer().then( function ( buf ) {
			var magic = new Uint8Array( buf );
			var gz = magic[ 0 ] === 0x1f && magic[ 1 ] === 0x8b;
			var stream = gz ? slice.stream().pipeThrough( new DecompressionStream( 'gzip' ) ) : slice.stream();
			var reader = stream.getReader();
			var decoder = new TextDecoder();
			var text = '';

			function pump() {
				return reader.read().then( function ( chunk ) {
					if ( chunk.done ) return text;
					text += decoder.decode( chunk.value, { stream: true } );
					if ( text.indexOf( '\n' ) !== -1 ) {
						reader.cancel();
						return text;
					}
					return pump();
				} );
			}

			// A slice cut off mid-stream ends in an error once the first line is in.
			return pump().catch( function () { return text; } );
		} ).then( function ( text ) {
			try { return JSON.parse( text.split( '\n' )[ 0 ] ); } catch ( e ) { return null; }
		} );
	}

	function wireBackupSensitive() {
		var box = document.querySelector( '[data-va-backup-sensitive]' );
		var input = document.getElementById( 'va-backup-file' );
		var list = box ? box.querySelector( '[data-va-backup-held]' ) : null;
		if ( ! box || ! input || ! list || typeof DecompressionStream === 'undefined' ) return;

		input.addEventListener( 'change', function () {
			list.textContent = '';
			list.hidden = true;
			if ( ! input.files || ! input.files[ 0 ] ) return;
			readBackupHeader( input.files[ 0 ] ).then( function ( header ) {
				var main = header && header.settings && header.settings.vireo_settings;
				if ( ! main ) return;
				[ 'public_dashboard', 'public_counters', 'email_recipients', 'headless_origin' ].forEach( function ( key ) {
					var value = main[ key ];
					if ( value === undefined || value === null || value === '' || value === false ) return;
					var item = document.createElement( 'li' );
					item.textContent = ( box.getAttribute( 'data-label-' + key ) || key ) + ': ' + ( value === true ? '\u2713' : String( value ) );
					list.appendChild( item );
				} );
				list.hidden = ! list.childNodes.length;
			} ).catch( function () {} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			init();
			wireOnboardingDismiss();
			wireBackupModes();
			wireBackupSensitive();
			wireJetpackSource();
		} );
	} else {
		init();
		wireOnboardingDismiss();
		wireBackupModes();
		wireBackupSensitive();
		wireJetpackSource();
	}
} )();
