/*
 * Vireo Analytics: visitor opt-out control.
 *
 * Drives the checkbox printed by the opt-out block and the [vireo_opt_out]
 * shortcode. The choice is one localStorage flag, `vireo_opt_out`, which
 * tracker.js and vitals.js read before every beacon. Vireo sets no cookie.
 * When a consent plugin built on the WP Consent API is active, the choice is
 * also recorded there as the statistics category.
 *
 * The markup is the same on every page view and ships hidden, so a cached page
 * is correct for every visitor: the state is read from the browser here.
 */
( function () {
	'use strict';

	var KEY = 'vireo_opt_out';

	function read() {
		try {
			return '1' === window.localStorage.getItem( KEY );
		} catch ( e ) {
			return false;
		}
	}

	function write( out ) {
		try {
			if ( out ) {
				window.localStorage.setItem( KEY, '1' );
			} else {
				window.localStorage.removeItem( KEY );
			}
			return read() === out;
		} catch ( e ) {
			return false;
		}
	}

	function record( out ) {
		try {
			if ( typeof window.wp_set_consent === 'function' ) {
				window.wp_set_consent( 'statistics', out ? 'deny' : 'allow' );
			}
		} catch ( e ) {}
	}

	function init() {
		var roots = document.querySelectorAll( '[data-vireo-opt-out]' );
		if ( ! roots.length ) {
			return;
		}

		function paint( message ) {
			var out = read();
			for ( var i = 0; i < roots.length; i++ ) {
				var box = roots[ i ].querySelector( 'input[type="checkbox"]' );
				var status = roots[ i ].querySelector( '[data-vireo-opt-out-status]' );
				if ( box ) {
					box.checked = out;
				}
				if ( status ) {
					status.textContent = message || roots[ i ].getAttribute( out ? 'data-out' : 'data-in' ) || '';
				}
				roots[ i ].hidden = false;
			}
		}

		for ( var i = 0; i < roots.length; i++ ) {
			( function ( root ) {
				var box = root.querySelector( 'input[type="checkbox"]' );
				if ( ! box ) {
					return;
				}
				box.addEventListener( 'change', function () {
					var out = box.checked;
					if ( ! write( out ) ) {
						paint( root.getAttribute( 'data-error' ) || '' );
						return;
					}
					record( out );
					paint();
				} );
			} )( roots[ i ] );
		}

		// Another tab changed the choice.
		window.addEventListener( 'storage', function ( e ) {
			if ( e.key === KEY || null === e.key ) {
				paint();
			}
		} );

		paint();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
