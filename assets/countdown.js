/* Saletide sale countdown. No dependencies. */
( function () {
	'use strict';

	var cfg = window.saletideCountdown || {};
	var u = cfg.units || { d: 'd', h: 'h', m: 'm', s: 's' };
	var KEY = 'saletideCountdownDismissed';

	function pad( n ) {
		return n < 10 ? '0' + n : String( n );
	}

	function format( sec ) {
		var d = Math.floor( sec / 86400 );
		var h = Math.floor( ( sec % 86400 ) / 3600 );
		var m = Math.floor( ( sec % 3600 ) / 60 );
		var s = sec % 60;
		return ( d > 0 ? d + u.d + ' ' : '' ) + pad( h ) + u.h + ' ' + pad( m ) + u.m + ' ' + pad( s ) + u.s;
	}

	function remove( el ) {
		if ( el.parentNode ) {
			el.parentNode.removeChild( el );
		}
	}

	function dismissed( end ) {
		try {
			return window.sessionStorage.getItem( KEY ) === String( end );
		} catch ( e ) {
			return false;
		}
	}

	function init() {
		var items = [];

		Array.prototype.forEach.call( document.querySelectorAll( '[data-saletide-end]' ), function ( el ) {
			var end = parseInt( el.getAttribute( 'data-saletide-end' ), 10 );
			var isBar = el.classList.contains( 'saletide-cd--bar' );
			var close = el.querySelector( '.saletide-cd__close' );

			if ( ! end || ( isBar && dismissed( end ) ) ) {
				remove( el );
				return;
			}

			if ( close ) {
				close.addEventListener( 'click', function () {
					try {
						window.sessionStorage.setItem( KEY, String( end ) );
					} catch ( e ) {}
					remove( el );
				} );
			}

			items.push( { el: el, end: end, time: el.querySelector( '.saletide-cd__time' ) } );
		} );

		function tick() {
			var now = Math.floor( Date.now() / 1000 );

			items = items.filter( function ( item ) {
				var left = item.end - now;
				if ( left <= 0 ) {
					remove( item.el );
					return false;
				}
				if ( item.time ) {
					item.time.textContent = format( left );
				}
				return true;
			} );

			if ( items.length ) {
				window.setTimeout( tick, 1000 - ( Date.now() % 1000 ) );
			}
		}

		tick();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
