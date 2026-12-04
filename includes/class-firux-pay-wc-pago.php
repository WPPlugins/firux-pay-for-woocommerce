<?php
/**
 * La página de pago, dentro de la tienda: el QR en el computador o la llave en el celular.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * En la página del pedido recibido, el cliente paga sin salir de la tienda. La página revisa el estado sola (y al
 * volver de la app del banco), deja cambiar entre QR y llave, pedir una llave nueva si vence y, en modo de pruebas,
 * simular el pago (solo quien maneja la tienda).
 */
class Firux_Pay_WC_Pago {

	/**
	 * Registra la caja y las rutas.
	 */
	public static function iniciar() {
		// Se paga en "Pagar el pedido" y, ya pagado, la página lleva a "Pedido recibido".
		add_action( 'woocommerce_receipt_firux_pay', array( __CLASS__, 'recibo' ) );
		// Si el cliente llega a "Pedido recibido" sin haber pagado, ahí también ve el QR o la llave, arriba.
		add_action( 'woocommerce_before_thankyou', array( __CLASS__, 'gracias' ), 5 );
		// Y WooCommerce no dice "recibido" mientras falta pagar (tema clásico y de bloques).
		add_filter( 'woocommerce_thankyou_order_received_title', array( __CLASS__, 'titulo_si_falta_pagar' ), 10, 2 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( __CLASS__, 'texto_si_falta_pagar' ), 10, 2 );
		add_filter( 'woocommerce_endpoint_order-received_title', array( __CLASS__, 'titulo_de_la_pagina' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rutas' ) );
	}

	/**
	 * Las rutas que usa la página. Todas piden la clave del pedido, la misma que va en la dirección de la página.
	 */
	public static function rutas() {
		$pedido = array(
			'id'  => array(
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
			'key' => array(
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		register_rest_route(
			'firux-pay/v1',
			'/pedidos/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'estado' ),
				'permission_callback' => array( __CLASS__, 'es_su_pedido' ),
				'args'                => $pedido,
			)
		);
		register_rest_route(
			'firux-pay/v1',
			'/pedidos/(?P<id>\d+)/cobro',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'otro_cobro' ),
				'permission_callback' => array( __CLASS__, 'es_su_pedido' ),
				'args'                => $pedido + array(
					'metodo' => array(
						'required' => true,
						'enum'     => array( 'qr', 'llave' ),
					),
				),
			)
		);
		register_rest_route(
			'firux-pay/v1',
			'/pedidos/(?P<id>\d+)/simular',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'simular' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_woocommerce' );
				},
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * ¿La clave es la del pedido?
	 *
	 * @param WP_REST_Request $peticion La petición.
	 * @return bool
	 */
	public static function es_su_pedido( WP_REST_Request $peticion ) {
		$pedido = wc_get_order( (int) $peticion['id'] );
		return $pedido instanceof WC_Order && 'firux_pay' === $pedido->get_payment_method()
			&& hash_equals( (string) $pedido->get_order_key(), (string) $peticion['key'] );
	}

	/**
	 * El estado del pedido. Si sigue pendiente, le pregunta a Firux (por si el aviso no ha llegado).
	 *
	 * @param WP_REST_Request $peticion La petición.
	 * @return WP_REST_Response
	 */
	public static function estado( WP_REST_Request $peticion ) {
		$pedido = wc_get_order( (int) $peticion['id'] );
		if ( ! $pedido->is_paid() && $pedido->has_status( array( 'pending', 'on-hold' ) ) ) {
			Firux_Pay_WC_Cobros::revisar( $pedido );
			$pedido = wc_get_order( $pedido->get_id() );
		}
		return self::respuesta( $pedido );
	}

	/**
	 * Otro cobro: el del otro aparato (QR o llave) o uno nuevo porque el anterior venció. Si hay uno vivo de ese
	 * método, lo vuelve a mostrar en vez de crear otro.
	 *
	 * @param WP_REST_Request $peticion La petición.
	 * @return WP_REST_Response
	 */
	public static function otro_cobro( WP_REST_Request $peticion ) {
		$pedido = wc_get_order( (int) $peticion['id'] );
		if ( $pedido->is_paid() || ! $pedido->has_status( 'pending' ) ) {
			return self::respuesta( $pedido );
		}

		$metodo = 'llave' === $peticion['metodo'] ? 'llave' : 'qr';
		if ( 'llave' === $metodo && ! Firux_Pay_WC_Cobros::hay_llave() ) {
			return self::respuesta( $pedido );
		}
		$vivo = Firux_Pay_WC_Cobros::vivo( $pedido, $metodo );
		if ( $vivo ) {
			Firux_Pay_WC_Cobros::mostrar( $pedido, $vivo['id'] );
		} else {
			$cobro = Firux_Pay_WC_Cobros::crear( $pedido, $metodo );
			if ( is_wp_error( $cobro ) ) {
				return new WP_REST_Response( array( 'error' => $cobro->get_error_message() ), 422 );
			}
		}

		return self::respuesta( wc_get_order( $pedido->get_id() ) );
	}

	/**
	 * Modo de pruebas: simula el pago del cobro que se está mostrando.
	 *
	 * @param WP_REST_Request $peticion La petición.
	 * @return WP_REST_Response
	 */
	public static function simular( WP_REST_Request $peticion ) {
		$pedido = wc_get_order( (int) $peticion['id'] );
		$cobro  = $pedido ? Firux_Pay_WC_Cobros::actual( $pedido ) : null;
		if ( ! $cobro || Firux_Pay_WC_Credenciales::es_real() ) {
			return new WP_REST_Response( array( 'error' => __( 'Solo se puede simular un pago en modo de pruebas.', 'firux-pay-for-woocommerce' ) ), 400 );
		}
		$r = Firux_Pay_WC_Api::simular_pago( $cobro['id'] );
		if ( ! $r['ok'] ) {
			return new WP_REST_Response( array( 'error' => $r['error'] ), 422 );
		}
		Firux_Pay_WC_Cobros::revisar( $pedido, true );
		return self::respuesta( wc_get_order( $pedido->get_id() ) );
	}

	/**
	 * Lo que la página necesita saber.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @return WP_REST_Response
	 */
	private static function respuesta( WC_Order $pedido ) {
		$respuesta = new WP_REST_Response( self::datos( $pedido ) );
		$respuesta->header( 'Cache-Control', 'no-store' );
		return $respuesta;
	}

	/**
	 * El estado del pedido y el cobro que se muestra.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @return array
	 */
	private static function datos( WC_Order $pedido ) {
		if ( $pedido->is_paid() ) {
			return array( 'estado' => 'pagado' );
		}
		if ( ! $pedido->has_status( 'pending' ) ) {
			return array( 'estado' => $pedido->has_status( 'on-hold' ) ? 'revision' : 'cerrado' );
		}
		$cobro = Firux_Pay_WC_Cobros::actual( $pedido );
		if ( ! $cobro ) {
			return array( 'estado' => 'cerrado' );
		}
		return array(
			'estado' => 'PENDING' === $cobro['estado'] && Firux_Pay_WC_Cobros::sigue_vivo( $cobro ) ? 'pendiente' : 'vencido',
			'metodo' => $cobro['metodo'],
			'qr'     => $cobro['qr'],
			'llave'  => $cobro['llave'],
			'vence'  => $cobro['vence'],
			'url'    => $cobro['url'],
			// Sin llave para el comercio, la página no ofrece cambiar a la llave.
			'llaves' => Firux_Pay_WC_Cobros::hay_llave(),
		);
	}

	/**
	 * La página "Pagar el pedido": la caja de pago, y al confirmarse, a "Pedido recibido".
	 *
	 * @param int $id_pedido El pedido.
	 */
	public static function recibo( $id_pedido ) {
		self::caja( $id_pedido, true );
	}

	/**
	 * "Pedido recibido" de un pedido que todavía falta pagar: la caja de pago, arriba.
	 *
	 * @param int $id_pedido El pedido.
	 */
	public static function gracias( $id_pedido ) {
		if ( self::falta_pagar( wc_get_order( $id_pedido ) ) ) {
			self::caja( $id_pedido, false );
		}
	}

	/**
	 * ¿Es un pedido de Bre-B que todavía no se ha pagado?
	 *
	 * @param mixed $pedido El pedido.
	 * @return bool
	 */
	public static function falta_pagar( $pedido ) {
		return $pedido instanceof WC_Order && 'firux_pay' === $pedido->get_payment_method() && ! $pedido->is_paid() && $pedido->has_status( 'pending' );
	}

	/**
	 * "Paga tu pedido" en vez de "Pedido recibido" mientras falta pagar.
	 *
	 * @param string $titulo El título de WooCommerce.
	 * @param mixed  $pedido El pedido.
	 * @return string
	 */
	public static function titulo_si_falta_pagar( $titulo, $pedido = null ) {
		return self::falta_pagar( $pedido ) ? __( 'Paga tu pedido', 'firux-pay-for-woocommerce' ) : $titulo;
	}

	/**
	 * El texto de arriba mientras falta pagar.
	 *
	 * @param string $texto El texto de WooCommerce.
	 * @param mixed  $pedido El pedido.
	 * @return string
	 */
	public static function texto_si_falta_pagar( $texto, $pedido = null ) {
		return self::falta_pagar( $pedido ) ? __( 'Tu pedido está reservado. Págalo con Bre-B para confirmarlo.', 'firux-pay-for-woocommerce' ) : $texto;
	}

	/**
	 * El título de la página "Pedido recibido" en el tema clásico, mientras falta pagar.
	 *
	 * @param string $titulo El título.
	 * @return string
	 */
	public static function titulo_de_la_pagina( $titulo ) {
		global $wp;
		$id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		return $id && self::falta_pagar( wc_get_order( $id ) ) ? __( 'Paga tu pedido', 'firux-pay-for-woocommerce' ) : $titulo;
	}

	/**
	 * La caja de pago.
	 *
	 * @param int  $id_pedido El pedido.
	 * @param bool $en_recibo Si es la página "Pagar el pedido" (al pagar, lleva a "Pedido recibido").
	 */
	public static function caja( $id_pedido, $en_recibo = false ) {
		$pedido = wc_get_order( $id_pedido );
		if ( ! $pedido || 'firux_pay' !== $pedido->get_payment_method() ) {
			return;
		}
		$datos  = self::datos( $pedido );
		$prueba = ! Firux_Pay_WC_Credenciales::es_real();

		wp_enqueue_style( 'firux-pay-wc-pago', FIRUX_PAY_WC_URL . 'assets/css/pago.css', array(), FIRUX_PAY_WC_VERSION );
		wp_enqueue_script( 'firux-pay-wc-qr', FIRUX_PAY_WC_URL . 'assets/js/qrcode.js', array(), '1.4.4', true );
		wp_enqueue_script( 'firux-pay-wc-pago', FIRUX_PAY_WC_URL . 'assets/js/pago.js', array( 'firux-pay-wc-qr' ), FIRUX_PAY_WC_VERSION, true );
		wp_localize_script(
			'firux-pay-wc-pago',
			'firuxPayPago',
			array(
				'estado'  => add_query_arg( 'key', $pedido->get_order_key(), rest_url( 'firux-pay/v1/pedidos/' . $pedido->get_id() ) ),
				'cobro'   => add_query_arg( 'key', $pedido->get_order_key(), rest_url( 'firux-pay/v1/pedidos/' . $pedido->get_id() . '/cobro' ) ),
				'simular' => $prueba && current_user_can( 'manage_woocommerce' ) ? rest_url( 'firux-pay/v1/pedidos/' . $pedido->get_id() . '/simular' ) : '',
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'listo'   => $en_recibo ? $pedido->get_checkout_order_received_url() : '',
				'datos'   => $datos,
				'textos'  => array(
					'copiada'    => __( 'Llave copiada', 'firux-pay-for-woocommerce' ),
					'copiar'     => __( 'Copiar llave', 'firux-pay-for-woocommerce' ),
					'verQr'      => __( '¿Vas a pagar desde otro aparato? Ver el QR', 'firux-pay-for-woocommerce' ),
					'verLlave'   => __( '¿Vas a pagar desde este celular? Ver la llave', 'firux-pay-for-woocommerce' ),
					'vence'      => __( 'Vence en', 'firux-pay-for-woocommerce' ),
					'error'      => __( 'No pudimos hacerlo. Intenta otra vez en un momento.', 'firux-pay-for-woocommerce' ),
					'pagado'     => __( '¡Pago recibido!', 'firux-pay-for-woocommerce' ),
					'cargando'   => __( 'Un momento…', 'firux-pay-for-woocommerce' ),
					'llevando'   => __( 'Te llevamos a tu pedido…', 'firux-pay-for-woocommerce' ),
					'sinAviso'   => __( 'Simulamos el pago, pero el aviso de Firux Pay no llegó a tu tienda. Revisa que un plugin de seguridad o un caché no bloquee la dirección /wp-json/firux-pay/v1/aviso.', 'firux-pay-for-woocommerce' ),
				),
			)
		);

		$valor = Firux_Pay_WC_Cobros::pesos( Firux_Pay_WC_Cobros::valor( $pedido ) );
		?>
		<section class="firux-pay" id="firux-pay" data-estado="<?php echo esc_attr( $datos['estado'] ); ?>" aria-labelledby="firux-pay-titulo">
			<div class="firux-pay__tarjeta">
				<div class="firux-pay__esperando">
					<p class="firux-pay__eyebrow" id="firux-pay-titulo"><?php esc_html_e( 'Paga con Bre-B', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay__valor"><?php echo esc_html( $valor ); ?></p>
					<?php if ( $prueba ) : ?>
						<p class="firux-pay__prueba"><?php esc_html_e( 'Modo de pruebas: este pago no mueve plata.', 'firux-pay-for-woocommerce' ); ?></p>
					<?php endif; ?>

					<div class="firux-pay__modo firux-pay__modo--qr">
						<div class="firux-pay__qr" role="img" aria-label="<?php esc_attr_e( 'Código QR de Bre-B para pagar', 'firux-pay-for-woocommerce' ); ?>"></div>
						<ol class="firux-pay__pasos">
							<li><?php esc_html_e( 'Abre la app de tu banco o billetera.', 'firux-pay-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Escanea el código con la opción de pagar con QR o Bre‑B.', 'firux-pay-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Confirma el pago. Esta página se actualiza sola.', 'firux-pay-for-woocommerce' ); ?></li>
						</ol>
					</div>

					<div class="firux-pay__modo firux-pay__modo--llave">
						<p class="firux-pay__etiqueta"><?php esc_html_e( 'Llave Bre-B', 'firux-pay-for-woocommerce' ); ?></p>
						<p class="firux-pay__llave" data-llave></p>
						<button type="button" class="firux-pay__boton" data-accion="copiar"><?php esc_html_e( 'Copiar llave', 'firux-pay-for-woocommerce' ); ?></button>
						<ol class="firux-pay__pasos">
							<li><?php esc_html_e( 'Copia la llave.', 'firux-pay-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'En la app de tu banco, elige enviar por Bre-B a una llave y pégala.', 'firux-pay-for-woocommerce' ); ?></li>
							<li><?php esc_html_e( 'Envía el monto exacto. Esta página se actualiza sola.', 'firux-pay-for-woocommerce' ); ?></li>
						</ol>
					</div>

					<p class="firux-pay__vence" data-vence hidden></p>
					<button type="button" class="firux-pay__cambiar" data-accion="cambiar"></button>
					<?php if ( $prueba && current_user_can( 'manage_woocommerce' ) ) : ?>
						<button type="button" class="firux-pay__boton firux-pay__boton--simular" data-accion="simular"><?php esc_html_e( 'Simular el pago (solo lo ves tú)', 'firux-pay-for-woocommerce' ); ?></button>
					<?php endif; ?>
					<a class="firux-pay__alterno" data-url href="#" target="_blank" rel="noopener"><?php esc_html_e( 'Abrir la página de pago de Firux Pay', 'firux-pay-for-woocommerce' ); ?></a>
				</div>

				<div class="firux-pay__vencido">
					<p class="firux-pay__titulo"><?php esc_html_e( 'El tiempo para pagar se acabó', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay__texto"><?php esc_html_e( 'Genera uno nuevo y paga en los próximos minutos.', 'firux-pay-for-woocommerce' ); ?></p>
					<button type="button" class="firux-pay__boton" data-accion="nuevo"><?php esc_html_e( 'Generar un pago nuevo', 'firux-pay-for-woocommerce' ); ?></button>
				</div>

				<div class="firux-pay__pagado" tabindex="-1">
					<span class="firux-pay__check" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
					</span>
					<p class="firux-pay__titulo"><?php esc_html_e( '¡Pago recibido!', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay__texto"><?php esc_html_e( 'Tu pedido quedó confirmado.', 'firux-pay-for-woocommerce' ); ?></p>
				</div>

				<div class="firux-pay__revision">
					<p class="firux-pay__titulo"><?php esc_html_e( 'Recibimos tu pago', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay__texto"><?php esc_html_e( 'La tienda lo está revisando y te avisará.', 'firux-pay-for-woocommerce' ); ?></p>
				</div>

				<div class="firux-pay__cerrado">
					<p class="firux-pay__titulo"><?php esc_html_e( 'Este pedido ya no está esperando el pago', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay__texto"><?php esc_html_e( 'Si quieres comprarlo, haz el pedido otra vez o escríbele a la tienda.', 'firux-pay-for-woocommerce' ); ?></p>
				</div>

				<p class="firux-pay__aviso" role="status" aria-live="polite"></p>

				<div class="firux-pay__marcas">
					<img class="firux-pay__breb" src="<?php echo esc_url( FIRUX_PAY_WC_URL . 'assets/img/bre-b.svg' ); ?>" width="93" height="28" alt="<?php esc_attr_e( 'Bre-B', 'firux-pay-for-woocommerce' ); ?>" />
					<span class="firux-pay__separador" aria-hidden="true"></span>
					<span class="firux-pay__firux"><img src="<?php echo esc_url( FIRUX_PAY_WC_URL . 'assets/img/firux-pay.png' ); ?>" width="19" height="22" alt="" /><span><?php esc_html_e( 'FIRUX PAY', 'firux-pay-for-woocommerce' ); ?></span></span>
				</div>
			</div>
		</section>
		<?php
	}
}
