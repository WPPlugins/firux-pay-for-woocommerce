/**
 * Firux Pay for WooCommerce: en el checkout clásico, avisa si el cliente está en el celular (paga con llave) o en
 * el computador (paga con QR). Si este dato no llega, la tienda lo adivina por el navegador.
 */
( function () {
	'use strict';

	function aparato() {
		var tactil = window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches;
		return tactil && window.innerWidth < 1024 ? 'celular' : 'computador';
	}

	function llenar() {
		var campos = document.querySelectorAll( 'input.firux-pay-aparato' );
		for ( var i = 0; i < campos.length; i++ ) {
			campos[ i ].value = aparato();
		}
	}

	llenar();
	// El checkout clásico vuelve a pintar los medios de pago cuando cambia la dirección o el envío.
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'updated_checkout payment_method_selected', llenar );
	}
	document.addEventListener( 'change', llenar );
}() );
