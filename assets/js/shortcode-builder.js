( function () {
	'use strict';

	var __ = window.wp.i18n.__;
	var cfg = window.vireoShortcodeBuilder;
	var form = document.getElementById( 'va-sc-form' );
	if ( ! form || ! cfg ) {
		return;
	}

	var select = document.getElementById( 'va-sc-report' );
	var description = document.getElementById( 'va-sc-description' );
	var code = document.getElementById( 'va-sc-code' );
	var preview = document.getElementById( 'va-sc-preview' );
	var notice = document.getElementById( 'va-sc-counters-notice' );
	var privateNotice = document.getElementById( 'va-sc-private-notice' );
	var copy = document.getElementById( 'va-sc-copy' );
	var fields = form.querySelectorAll( '[data-field]' );
	var timer = 0;
	var seq = 0;

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
	} );

	function showFields() {
		var option = select.options[ select.selectedIndex ];
		var wanted = ( option.getAttribute( 'data-fields' ) || '' ).split( ' ' );
		description.textContent = option.getAttribute( 'data-description' ) || '';
		for ( var i = 0; i < fields.length; i++ ) {
			var on = wanted.indexOf( fields[ i ].getAttribute( 'data-field' ) ) !== -1;
			fields[ i ].hidden = ! on;
			var controls = fields[ i ].querySelectorAll( 'input, select' );
			for ( var c = 0; c < controls.length; c++ ) {
				controls[ c ].disabled = ! on;
			}
		}
	}

	function message( text ) {
		var p = document.createElement( 'p' );
		p.className = 'va-sc__empty';
		p.textContent = text;
		preview.textContent = '';
		preview.appendChild( p );
	}

	function refresh() {
		var mine = ++seq;
		var body = new window.FormData( form );
		body.append( 'action', cfg.action );
		body.append( 'nonce', cfg.nonce );
		preview.classList.add( 'is-loading' );

		window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( mine !== seq ) {
					return;
				}
				preview.classList.remove( 'is-loading' );
				if ( ! res || ! res.success ) {
					code.textContent = '';
					message( __( 'The preview could not be loaded.', 'vireo-analytics' ) );
					return;
				}
				code.textContent = res.data.shortcode;
				notice.hidden = ! res.data.needsCounter || !! res.data.notPublic;
				privateNotice.hidden = ! res.data.notPublic;
				if ( res.data.html ) {
					// Built and escaped by the server from allow-listed options.
					preview.innerHTML = res.data.html;
				} else if ( select.value === 'post_views' && ! form.elements.post_id.value ) {
					message( __( 'Enter a post ID to preview its count. Without one, the shortcode counts the page it is placed on.', 'vireo-analytics' ) );
				} else if ( res.data.needsCounter ) {
					message( __( 'Nothing to show: visitors see nothing until public counters are on.', 'vireo-analytics' ) );
				} else {
					message( __( 'Nothing to show yet. This appears once Vireo has recorded data for it.', 'vireo-analytics' ) );
				}
			} )
			.catch( function () {
				if ( mine === seq ) {
					preview.classList.remove( 'is-loading' );
					message( __( 'The preview could not be loaded.', 'vireo-analytics' ) );
				}
			} );
	}

	function queue() {
		window.clearTimeout( timer );
		timer = window.setTimeout( refresh, 250 );
	}

	select.addEventListener( 'change', function () {
		showFields();
		refresh();
	} );
	form.addEventListener( 'input', queue );
	form.addEventListener( 'change', queue );

	copy.addEventListener( 'click', function () {
		var text = code.textContent;
		var label = copy.getAttribute( 'data-va-label' );
		var done = function () {
			copy.textContent = __( 'Copied', 'vireo-analytics' );
			window.setTimeout( function () {
				copy.textContent = label;
			}, 1600 );
		};
		if ( ! text ) {
			return;
		}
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

	showFields();
	refresh();
}() );
