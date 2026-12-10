/* LU3G Transfer – pagina LU3G → Transfer */
( function () {
	'use strict';

	var form = document.getElementById( 'lu3g-tr-form' );
	if ( ! form ) {
		return;
	}
	var box = document.getElementById( 'lu3g-tr-progress' );
	var el = function ( id ) {
		return document.getElementById( id );
	};
	var running = false;

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', 'lu3g_tr_' + action );
		body.append( 'nonce', LU3G_TR.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		return fetch( LU3G_TR.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.text().then( function ( t ) {
					try {
						return JSON.parse( t );
					} catch ( e ) {
						throw new Error( 'Risposta non valida dal sito (HTTP ' + r.status + '). Probabile timeout del server: riprendi il trasferimento.' );
					}
				} );
			} )
			.then( function ( j ) {
				if ( ! j.success ) {
					throw new Error( ( j.data && j.data.message ) || 'Errore.' );
				}
				return j.data;
			} );
	}

	function formData() {
		var data = {};
		new FormData( form ).forEach( function ( v, k ) {
			data[ k ] = v;
		} );
		return data;
	}

	function show( state ) {
		var active = state && state.phase && state.phase !== 'none';
		box.hidden = ! active;
		form.hidden = active;
		if ( ! active ) {
			return;
		}
		el( 'lu3g-tr-phase' ).textContent = state.label;
		el( 'lu3g-tr-bar' ).style.width = state.percent + '%';
		el( 'lu3g-tr-percent' ).textContent = state.phase === 'error' ? state.error : state.percent + '%';
		el( 'lu3g-tr-percent' ).className = state.phase === 'error' ? 'lt-msg is-error' : 'lt-progress__pct';
		box.classList.toggle( 'is-error', state.phase === 'error' );
		box.classList.toggle( 'is-done', state.phase === 'done' );

		var log = el( 'lu3g-tr-log' );
		log.innerHTML = '';
		( state.log || [] ).forEach( function ( l ) {
			var li = document.createElement( 'li' );
			var t = document.createElement( 'time' );
			t.textContent = l.time;
			li.appendChild( t );
			li.appendChild( document.createTextNode( ' ' + l.msg ) );
			log.appendChild( li );
		} );
		log.scrollTop = log.scrollHeight;

		var finished = state.phase === 'done' || state.phase === 'error';
		el( 'lu3g-tr-cancel' ).hidden = state.phase === 'done';
		el( 'lu3g-tr-cancel' ).textContent = finished ? 'Chiudi e pulisci' : 'Annulla trasferimento';
		el( 'lu3g-tr-resume' ).hidden = ! ( ( state.phase === 'error' && state.can_resume ) || ( ! running && ! finished ) );
		el( 'lu3g-tr-new' ).hidden = state.phase !== 'done';
		el( 'lu3g-tr-open' ).hidden = state.phase !== 'done';
		el( 'lu3g-tr-open' ).href = state.site_url || '#';
	}

	function loop() {
		running = true;
		el( 'lu3g-tr-resume' ).hidden = true;
		post( 'step' )
			.then( function ( state ) {
				show( state );
				if ( state.phase === 'done' || state.phase === 'error' || state.phase === 'none' ) {
					running = false;
					show( state );
					return;
				}
				setTimeout( loop, 300 );
			} )
			.catch( function ( e ) {
				running = false;
				el( 'lu3g-tr-percent' ).textContent = e.message;
				el( 'lu3g-tr-percent' ).className = 'lt-msg is-error';
				el( 'lu3g-tr-resume' ).hidden = false;
			} );
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( running ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var err = el( 'lu3g-tr-form-error' );
		err.hidden = true;
		var btn = el( 'lu3g-tr-start' );
		var label = btn.textContent;
		btn.disabled = true;
		var dest = form.querySelector( '[name=destination]:checked' ).value;
		btn.textContent = dest === 'free' ? ( shellrent ? 'Preparo l\'hosting Shellrent…' : 'Verifico il codice…' ) : 'Preparo il Plesk (fino a un minuto)…';
		post( 'start', formData() )
			.then( function ( state ) {
				show( state );
				loop();
			} )
			.catch( function ( ex ) {
				err.textContent = ex.message;
				err.hidden = false;
			} )
			.finally( function () {
				btn.disabled = false;
				btn.textContent = label;
			} );
	} );

	el( 'lu3g-tr-test' ).addEventListener( 'click', function () {
		var out = el( 'lu3g-tr-test-result' );
		out.textContent = 'Provo…';
		out.className = 'lt-msg is-muted';
		post( 'test', formData() )
			.then( function ( d ) {
				out.textContent = d.message;
				out.className = 'lt-msg is-ok';
			} )
			.catch( function ( ex ) {
				out.textContent = ex.message;
				out.className = 'lt-msg is-error';
			} );
	} );

	var proto = form.querySelector( '[name=protocol]' );
	var port = form.querySelector( '[name=port]' );
	proto.addEventListener( 'change', function () {
		port.placeholder = proto.value === 'sftp' ? '22' : '21';
	} );

	// Hosting libero: se il dominio è un hosting Shellrent dell'account gli accessi li prende il Bridge.
	var shellrent = false;
	var lookupFor = '';
	function lookup() {
		var url = el( 'lu3g-site-url' ).value.trim();
		var dest = ( form.querySelector( '[name=destination]:checked' ) || {} ).value;
		if ( dest !== 'free' || ! /^https?:\/\/[^\/]+\.[^\/]+/.test( url ) || url === lookupFor ) {
			return;
		}
		lookupFor = url;
		post( 'lookup', { site_url: url } )
			.then( function ( d ) {
				if ( url === lookupFor ) {
					shellrent = !! d.shellrent;
					syncDestination();
				}
			} )
			.catch( function () {} );
	}
	el( 'lu3g-site-url' ).addEventListener( 'change', function () {
		shellrent = false;
		lookupFor = '';
		syncDestination();
		lookup();
	} );

	// Campi dell'hosting libero solo quando serve; per i Plesk pensa a tutto il Bridge.
	function syncDestination() {
		var dest = ( form.querySelector( '[name=destination]:checked' ) || {} ).value || 'free';
		form.querySelectorAll( '[data-for]' ).forEach( function ( node ) {
			var want = node.getAttribute( 'data-for' );
			node.hidden = want === 'plesk' ? dest === 'free' : want !== dest;
		} );
		var sr = dest === 'free' && shellrent;
		el( 'lu3g-sr-note' ).hidden = ! sr;
		if ( sr ) {
			el( 'lu3g-manual' ).hidden = true;
			el( 'lu3g-dns-box' ).hidden = false;
		}
		// card della destinazione scelta evidenziata, come la scelta del logo in LU3G Manutenzione
		form.querySelectorAll( '.lt-option' ).forEach( function ( card ) {
			card.classList.toggle( 'is-checked', card.querySelector( 'input' ).checked );
		} );
	}
	form.querySelectorAll( '[name=destination]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			syncDestination();
			lookup();
		} );
	} );
	syncDestination();

	el( 'lu3g-tr-resume' ).addEventListener( 'click', function () {
		var p = box.classList.contains( 'is-error' ) ? post( 'resume' ) : Promise.resolve( null );
		p.then( function ( state ) {
			if ( state ) {
				show( state );
			}
			loop();
		} ).catch( function ( ex ) {
			el( 'lu3g-tr-percent' ).textContent = ex.message;
		} );
	} );

	el( 'lu3g-tr-cancel' ).addEventListener( 'click', function () {
		if ( running && ! window.confirm( 'Annullare il trasferimento? Il sito attuale non viene toccato.' ) ) {
			return;
		}
		running = false;
		post( 'cancel' ).then( show );
	} );

	el( 'lu3g-tr-new' ).addEventListener( 'click', function () {
		post( 'cancel' ).then( show );
	} );

	// Stato iniziale: un trasferimento lasciato a metà si mostra con "Riprendi".
	show( LU3G_TR.job );
} )();
