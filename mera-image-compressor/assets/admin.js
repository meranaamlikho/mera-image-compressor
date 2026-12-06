/**
 * Mera Image Compressor – admin UI.
 */
( function () {
	'use strict';
	if ( typeof VIGIC === 'undefined' ) {
		return;
	}
	var t = VIGIC.i18n;

	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return str.replace( /%(\d+)\$s|%s/g, function ( m, n ) {
			return String( n ? args[ n - 1 ] : args[ i++ ] );
		} ).replace( /%%/g, '%' );
	}

	function post( action, extra ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', VIGIC.nonce );
		Object.keys( extra || {} ).forEach( function ( k ) {
			body.append( k, extra[ k ] );
		} );
		return fetch( VIGIC.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} );
	}

	function kb( bytes ) {
		return Math.round( ( bytes || 0 ) / 1024 ) + ' KB';
	}

	/* ---------- Settings page: bulk run ---------- */
	var startBtn = document.getElementById( 'vigic-start' );
	if ( startBtn ) {
		var stopBtn = document.getElementById( 'vigic-stop' );
		var resetBtn = document.getElementById( 'vigic-reset' );
		var bar = document.getElementById( 'vigic-bar' );
		var text = document.getElementById( 'vigic-progress-text' );
		var log = document.getElementById( 'vigic-log' );
		var running = false;
		var initialPending = 0;
		var failures = 0;

		var updateStats = function ( st ) {
			document.querySelectorAll( '#vigic-stats .vigic-num' ).forEach( function ( el ) {
				var k = el.getAttribute( 'data-key' );
				if ( st[ k ] !== undefined ) {
					el.textContent = typeof st[ k ] === 'number' ? st[ k ].toLocaleString() : st[ k ];
				}
			} );
			var done = initialPending - st.pending;
			var pct = initialPending ? Math.min( 100, Math.round( ( done / initialPending ) * 100 ) ) : 100;
			bar.style.width = pct + '%';
			text.textContent = running ? fmt( t.working, done, initialPending, pct, st.pending ) : fmt( t.pending, st.pending );
		};

		var addLog = function ( r ) {
			var li = document.createElement( 'li' );
			var d = r.data || {};
			li.className = 'vigic-s-' + r.status;
			li.textContent = '#' + r.id + ' ' + ( r.title || '' ) + ' — ' + r.status_label +
				( d.before ? ' (' + kb( d.before ) + ' → ' + kb( d.after ) + ', ' + d.files + ' ' + t.files + ')' : '' ) +
				( d.error ? ' — ' + d.error : '' );
			log.insertBefore( li, log.firstChild );
			while ( log.children.length > 200 ) {
				log.removeChild( log.lastChild );
			}
		};

		var finish = function ( msg ) {
			running = false;
			startBtn.disabled = false;
			stopBtn.disabled = true;
			text.textContent = msg;
		};

		var step = function () {
			if ( ! running ) {
				return;
			}
			post( 'vigic_bulk' ).then( function ( res ) {
				if ( ! res.success ) {
					throw new Error( ( res.data && res.data.message ) || t.error );
				}
				failures = 0;
				res.data.results.forEach( addLog );
				updateStats( res.data.stats );
				if ( ! res.data.results.length || res.data.stats.pending === 0 ) {
					finish( t.done );
				} else {
					step();
				}
			} ).catch( function ( e ) {
				failures++;
				if ( failures >= 3 ) {
					finish( fmt( t.failed, e.message ) );
				} else {
					setTimeout( step, 3000 );
				}
			} );
		};

		startBtn.addEventListener( 'click', function () {
			post( 'vigic_stats' ).then( function ( res ) {
				initialPending = res.data.stats.pending;
				if ( ! initialPending ) {
					text.textContent = t.nothing;
					return;
				}
				running = true;
				failures = 0;
				startBtn.disabled = true;
				stopBtn.disabled = false;
				updateStats( res.data.stats );
				step();
			} );
		} );

		stopBtn.addEventListener( 'click', function () {
			finish( t.stopped );
		} );

		resetBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( t.confirmReset ) ) {
				return;
			}
			post( 'vigic_reset' ).then( function ( res ) {
				initialPending = res.data.stats.pending;
				updateStats( res.data.stats );
				text.textContent = fmt( t.queued, res.data.stats.pending );
			} );
		} );
	}

	/* ---------- Delete all backups ---------- */
	var purgeBtn = document.getElementById( 'vigic-purge' );
	if ( purgeBtn ) {
		purgeBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( t.confirmPurge ) ) {
				return;
			}
			purgeBtn.disabled = true;
			purgeBtn.textContent = t.deleting;
			post( 'vigic_purge' ).then( function ( res ) {
				purgeBtn.textContent = res.success ? fmt( t.freed, res.data.freed ) : t.error;
				var el = document.getElementById( 'vigic-backup-size' );
				if ( el && res.success ) {
					el.textContent = '0 B';
				}
			} );
		} );
	}

	/* ---------- Media Library list: per-image actions ---------- */
	document.addEventListener( 'click', function ( e ) {
		var a = e.target.closest ? e.target.closest( '.vigic-act' ) : null;
		if ( ! a ) {
			return;
		}
		e.preventDefault();
		var cell = a.closest( '.vigic-cell' );
		var act = a.getAttribute( 'data-act' );
		if ( act === 'vigic_restore' && ! window.confirm( t.confirmRest ) ) {
			return;
		}
		cell.style.opacity = '0.5';
		post( act, { id: cell.getAttribute( 'data-id' ) } ).then( function ( res ) {
			cell.style.opacity = '1';
			if ( res.success ) {
				cell.innerHTML = res.data.html;
			} else {
				window.alert( ( res.data && res.data.message ) || t.error );
			}
		} ).catch( function () {
			cell.style.opacity = '1';
			window.alert( t.error );
		} );
	} );
}() );
