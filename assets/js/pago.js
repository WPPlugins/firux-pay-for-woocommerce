/**
 * Firux Pay for WooCommerce: la página de pago dentro de la tienda.
 *
 * Muestra el QR (computador) o la llave con "Copiar" (celular), cuenta el tiempo que queda, revisa el estado sola
 * (cada 4 segundos, y al instante cuando el cliente vuelve de la app del banco) y deja cambiar de QR a llave o
 * pedir uno nuevo si venció.
 */
( function () {
	'use strict';

	var conf = window.firuxPayPago;
	var raiz = document.getElementById( 'firux-pay' );
	if ( ! conf || ! raiz ) {
		return;
	}

	var t = conf.textos || {};
	var datos = conf.datos || {};
	var qrPintado = '';
	var reloj = null;
	var sondeo = null;
	var inicio = Date.now();
	var revisando = false;
	var llevando = false;

	function q( selector ) {
		return raiz.querySelector( selector );
	}

	function avisar( texto, esError ) {
		var aviso = q( '.firux-pay__aviso' );
		aviso.textContent = texto || '';
		aviso.classList.toggle( 'es-error', !! esError );
	}

	function pintar( nuevos ) {
		if ( nuevos ) {
			datos = nuevos;
		}
		raiz.setAttribute( 'data-estado', datos.estado || 'cerrado' );
		raiz.setAttribute( 'data-metodo', 'llave' === datos.metodo ? 'llave' : 'qr' );

		if ( datos.qr && datos.qr !== qrPintado && window.qrcode ) {
			var codigo = window.qrcode( 0, 'M' );
			codigo.addData( datos.qr );
			codigo.make();
			q( '.firux-pay__qr' ).innerHTML = codigo.createSvgTag( { cellSize: 4, margin: 16, scalable: true } );
			qrPintado = datos.qr;
		}
		q( '[data-llave]' ).textContent = datos.llave || '';
		var cambiar = q( '[data-accion="cambiar"]' );
		cambiar.textContent = 'llave' === datos.metodo ? t.verQr : t.verLlave;
		// Si el comercio no tiene la llave, no se ofrece: pedirla daría otro QR.
		cambiar.hidden = 'llave' !== datos.metodo && false === datos.llaves;

		var alterno = q( '[data-url]' );
		if ( datos.url ) {
			alterno.href = datos.url;
			alterno.hidden = false;
		} else {
			alterno.hidden = true;
		}

		contar();

		if ( 'pagado' === datos.estado ) {
			avisar( t.pagado );
			detener();
			q( '.firux-pay__pagado' ).focus( { preventScroll: true } );
			// En "Pagar el pedido": ya pagado, a "Pedido recibido".
			if ( conf.listo && ! llevando ) {
				llevando = true;
				q( '.firux-pay__pagado .firux-pay__texto' ).textContent += ' ' + t.llevando;
				window.setTimeout( function () {
					window.location.assign( conf.listo );
				}, 2500 );
			}
		} else if ( 'revision' === datos.estado || 'cerrado' === datos.estado ) {
			detener();
		}
	}

	// "Vence en 14:32" para la llave; "Vence en 58 min" para el QR.
	function contar() {
		var vence = q( '[data-vence]' );
		window.clearTimeout( reloj );
		if ( 'pendiente' !== datos.estado || ! datos.vence ) {
			vence.hidden = true;
			return;
		}
		var faltan = new Date( datos.vence ).getTime() - Date.now();
		if ( ! isFinite( faltan ) ) {
			vence.hidden = true;
			return;
		}
		if ( faltan <= 0 ) {
			datos.estado = 'vencido';
			pintar();
			return;
		}
		var segundos = Math.ceil( faltan / 1000 );
		var texto = segundos > 3600
			? Math.floor( segundos / 3600 ) + ' h ' + Math.ceil( ( segundos % 3600 ) / 60 ) + ' min'
			: ( segundos > 900 ? Math.ceil( segundos / 60 ) + ' min' : Math.floor( segundos / 60 ) + ':' + ( '0' + ( segundos % 60 ) ).slice( -2 ) );
		vence.textContent = t.vence + ' ' + texto;
		vence.hidden = false;
		reloj = window.setTimeout( contar, 1000 );
	}

	function pedir( url, metodo, cuerpo, nonce ) {
		var opciones = {
			method: metodo,
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { Accept: 'application/json' },
		};
		if ( cuerpo ) {
			opciones.headers[ 'Content-Type' ] = 'application/json';
			opciones.body = JSON.stringify( cuerpo );
		}
		if ( nonce ) {
			opciones.headers[ 'X-WP-Nonce' ] = nonce;
		}
		return window.fetch( url, opciones ).then( function ( r ) {
			return r.json().then( function ( json ) {
				if ( ! r.ok ) {
					throw new Error( ( json && json.error ) || t.error );
				}
				return json;
			} );
		} );
	}

	function revisar() {
		if ( revisando || 'pagado' === datos.estado ) {
			return;
		}
		revisando = true;
		pedir( conf.estado, 'GET' )
			.then( pintar )
			.catch( function () {} )
			.then( function () {
				revisando = false;
			} );
	}

	// Cada 4 segundos los primeros 10 minutos, después cada 10; a las 2 horas para.
	function programar() {
		window.clearTimeout( sondeo );
		var pasaron = Date.now() - inicio;
		if ( pasaron > 2 * 3600 * 1000 ) {
			return;
		}
		sondeo = window.setTimeout( function () {
			revisar();
			programar();
		}, pasaron < 10 * 60 * 1000 ? 4000 : 10000 );
	}

	function detener() {
		window.clearTimeout( sondeo );
		window.clearTimeout( reloj );
	}

	function ocupado( si ) {
		raiz.classList.toggle( 'es-ocupado', si );
		if ( si ) {
			avisar( t.cargando );
		}
	}

	function otroCobro( metodo ) {
		ocupado( true );
		pedir( conf.cobro, 'POST', { metodo: metodo } )
			.then( function ( json ) {
				avisar( '' );
				pintar( json );
			} )
			.catch( function ( e ) {
				avisar( e.message, true );
			} )
			.then( function () {
				ocupado( false );
			} );
	}

	function copiar( boton ) {
		var llave = datos.llave || '';
		var listo = function () {
			boton.textContent = t.copiada;
			boton.classList.add( 'es-copiada' );
			window.setTimeout( function () {
				boton.textContent = t.copiar;
				boton.classList.remove( 'es-copiada' );
			}, 2500 );
		};
		if ( window.navigator.clipboard && window.isSecureContext ) {
			window.navigator.clipboard.writeText( llave ).then( listo, function () {
				copiarALaAntigua( llave ) && listo();
			} );
		} else if ( copiarALaAntigua( llave ) ) {
			listo();
		}
	}

	function copiarALaAntigua( texto ) {
		var area = document.createElement( 'textarea' );
		area.value = texto;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( area );
		return ok;
	}

	raiz.addEventListener( 'click', function ( evento ) {
		var boton = evento.target.closest( '[data-accion]' );
		if ( ! boton ) {
			return;
		}
		var accion = boton.getAttribute( 'data-accion' );
		if ( 'copiar' === accion ) {
			copiar( boton );
		} else if ( 'cambiar' === accion ) {
			otroCobro( 'llave' === datos.metodo ? 'qr' : 'llave' );
		} else if ( 'nuevo' === accion ) {
			otroCobro( 'llave' === datos.metodo ? 'llave' : 'qr' );
		} else if ( 'simular' === accion && conf.simular ) {
			ocupado( true );
			pedir( conf.simular, 'POST', {}, conf.nonce )
				.then( function ( json ) {
					avisar( '' );
					pintar( json );
					// En pruebas el pedido se confirma con el aviso de Firux: si no llega, se le dice al comercio por qué.
					window.setTimeout( function () {
						if ( 'pagado' !== datos.estado ) {
							avisar( t.sinAviso, true );
						}
					}, 12000 );
				} )
				.catch( function ( e ) {
					avisar( e.message, true );
				} )
				.then( function () {
					ocupado( false );
				} );
		}
	} );

	// Al volver de la app del banco, se revisa al instante.
	document.addEventListener( 'visibilitychange', function () {
		if ( 'visible' === document.visibilityState ) {
			revisar();
		}
	} );
	window.addEventListener( 'focus', revisar );

	pintar();
	if ( 'pendiente' === datos.estado || 'vencido' === datos.estado ) {
		programar();
	}
}() );
