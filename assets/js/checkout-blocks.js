/**
 * Firux Pay for WooCommerce: "Bre-B" en el checkout de bloques. Manda con el pago si el cliente está en el celular
 * (paga con llave) o en el computador (paga con QR).
 */
( function () {
	'use strict';

	var registro = window.wc && window.wc.wcBlocksRegistry;
	var ajustes = window.wc && window.wc.wcSettings ? window.wc.wcSettings.getSetting( 'firux_pay_data', {} ) : {};
	var elemento = window.wp && window.wp.element;
	if ( ! registro || ! elemento ) {
		return;
	}

	var el = elemento.createElement;
	var decodificar = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( texto ) {
		return texto;
	};
	var titulo = decodificar( ajustes.title || 'Bre-B' );

	function aparato() {
		var tactil = window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches;
		return tactil && window.innerWidth < 1024 ? 'celular' : 'computador';
	}

	function Contenido( props ) {
		var alPagar = props.eventRegistration && props.eventRegistration.onPaymentSetup;
		var respuestas = props.emitResponse && props.emitResponse.responseTypes;
		elemento.useEffect(
			function () {
				if ( ! alPagar || ! respuestas ) {
					return undefined;
				}
				return alPagar( function () {
					return {
						type: respuestas.SUCCESS,
						meta: { paymentMethodData: { firux_pay_aparato: aparato() } },
					};
				} );
			},
			[ alPagar, respuestas ]
		);
		return el( 'div', { className: 'firux-pay-descripcion' }, decodificar( ajustes.description || '' ) );
	}

	// El nombre y, al lado, el sello de Bre-B a color: da confianza.
	function Etiqueta( props ) {
		var Nombre = props.components && props.components.PaymentMethodLabel;
		return el(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			Nombre ? el( Nombre, { text: titulo } ) : el( 'span', null, titulo ),
			ajustes.logo ? el( 'img', { src: ajustes.logo, alt: '', width: 64, height: 19, style: { height: '19px', width: 'auto', display: 'block' } } ) : null
		);
	}

	registro.registerPaymentMethod( {
		name: 'firux_pay',
		label: el( Etiqueta, null ),
		content: el( Contenido, null ),
		edit: el( Contenido, null ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: titulo,
		supports: { features: ajustes.supports || [ 'products' ] },
	} );
}() );
