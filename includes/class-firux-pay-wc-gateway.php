<?php
/**
 * La pasarela "Bre-B con Firux Pay" en el checkout.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * El método de pago. Al confirmar el pedido crea el cobro Bre-B (QR si el cliente está en el computador, llave si
 * está en el celular) y lo lleva a la página del pedido, donde paga sin salir de la tienda.
 */
class Firux_Pay_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Arma la pasarela.
	 */
	public function __construct() {
		$this->id                 = 'firux_pay';
		$this->method_title       = __( 'Bre-B con Firux Pay', 'firux-pay-for-woocommerce' );
		$this->method_description = __( 'Tus clientes pagan desde la app de su banco por Bre-B: con QR si están en el computador o con llave si están en el celular. El pedido se confirma solo.', 'firux-pay-for-woocommerce' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );
		// El sello de Bre-B, a color, al lado del nombre: en el checkout y en la lista de medios de pago.
		$this->icon               = FIRUX_PAY_WC_URL . 'assets/img/bre-b.svg';

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Los ajustes.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Activar', 'firux-pay-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Ofrecer Bre-B en el checkout', 'firux-pay-for-woocommerce' ),
				'default' => 'yes',
			),
			'title'       => array(
				'title'       => __( 'Nombre en el checkout', 'firux-pay-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Lo que ve el cliente al elegir cómo pagar.', 'firux-pay-for-woocommerce' ),
				'default'     => __( 'Bre-B', 'firux-pay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Descripción', 'firux-pay-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Lo que ve el cliente debajo del nombre.', 'firux-pay-for-woocommerce' ),
				'default'     => __( 'Paga desde la app de tu banco o billetera: con QR si estás en el computador o con llave si estás en el celular.', 'firux-pay-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'registro'    => array(
				'title'       => __( 'Registro detallado', 'firux-pay-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Guardar el detalle de cada cobro para soporte', 'firux-pay-for-woocommerce' ),
				'description' => __( 'Queda en WooCommerce → Estado → Registros (fuente "firux-pay"). Nunca guarda la llave ni datos de tus clientes.', 'firux-pay-for-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * El sello de Bre-B con su tamaño, para que ningún tema lo estire ni lo encoja.
	 *
	 * @return string
	 */
	public function get_icon() {
		$icono = sprintf(
			'<img src="%1$s" alt="%2$s" width="64" height="19" class="firux-pay-icono" style="display:inline-block;width:auto;height:19px;max-height:19px;margin:0 0 0 8px;vertical-align:middle;border:0;box-shadow:none" />',
			esc_url( $this->icon ),
			esc_attr__( 'Bre-B', 'firux-pay-for-woocommerce' )
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- el filtro de WooCommerce para el ícono de cada pasarela.
		return apply_filters( 'woocommerce_gateway_icon', $icono, $this->id );
	}

	/**
	 * La caja de la conexión va arriba de los ajustes.
	 */
	public function admin_options() {
		Firux_Pay_WC_Conexion::caja();
		parent::admin_options();
	}

	/**
	 * Sale en el checkout si la tienda está conectada, cobra en pesos colombianos y el total está entre $2.000 y el
	 * tope por cobro de la cuenta.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! Firux_Pay_WC_Credenciales::conectada() ) {
			return false;
		}
		if ( 'COP' !== get_woocommerce_currency() ) {
			return false;
		}
		$cuenta = is_admin() ? null : Firux_Pay_WC_Api::cuenta();
		$minimo = is_array( $cuenta ) ? max( Firux_Pay_WC_Cobros::MINIMO, (int) ( $cuenta['limits']['minimum'] ?? 0 ) ) : Firux_Pay_WC_Cobros::MINIMO;
		$tope   = is_array( $cuenta ) ? (int) ( $cuenta['limits']['per_charge'] ?? 0 ) : 0;
		// El total solo existe en el carrito o al pagar un pedido; en el panel o la API no hay carrito.
		$total = ( function_exists( 'WC' ) && WC()->cart ) || is_wc_endpoint_url( 'order-pay' ) ? (float) $this->get_order_total() : 0.0;
		if ( $total > 0 && ( $total < $minimo || ( $tope > 0 && $total > $tope ) ) ) {
			return false;
		}
		// Con cobros reales, el negocio tiene que estar habilitado para cobrar.
		return ! ( Firux_Pay_WC_Credenciales::es_real() && is_array( $cuenta ) && empty( $cuenta['capabilities']['charges'] ) );
	}

	/**
	 * La descripción y, escondido, si el cliente está en el celular o en el computador (lo llena checkout.js).
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		echo '<input type="hidden" name="firux_pay_aparato" class="firux-pay-aparato" value="" />';
		wp_enqueue_script( 'firux-pay-wc-checkout', FIRUX_PAY_WC_URL . 'assets/js/checkout.js', array(), FIRUX_PAY_WC_VERSION, true );
	}

	/**
	 * Crea el cobro y lleva al cliente a la página del pedido para pagar.
	 *
	 * @param int $id_pedido El pedido.
	 * @return array
	 */
	public function process_payment( $id_pedido ) {
		$pedido = wc_get_order( $id_pedido );
		if ( ! $pedido ) {
			return array( 'result' => 'failure' );
		}

		// El checkout de WooCommerce ya revisó su nonce; el checkout de bloques manda este dato con el pago.
		$aparato = isset( $_POST['firux_pay_aparato'] ) ? sanitize_key( wp_unslash( $_POST['firux_pay_aparato'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$celular = 'celular' === $aparato || ( '' === $aparato && wp_is_mobile() );

		$cobro = Firux_Pay_WC_Cobros::crear( $pedido, $celular ? 'llave' : 'qr' );
		if ( is_wp_error( $cobro ) ) {
			wc_add_notice( __( 'No pudimos preparar el pago con Bre-B. Intenta otra vez o elige otro medio de pago.', 'firux-pay-for-woocommerce' ), 'error' );
			Firux_Pay_WC_Registro::error(
				'No se pudo crear el cobro',
				array(
					'pedido' => $pedido->get_id(),
					'error'  => $cobro->get_error_message(),
				)
			);
			return array( 'result' => 'failure' );
		}

		$pedido->update_status( 'pending', __( 'Esperando el pago por Bre-B.', 'firux-pay-for-woocommerce' ) );
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		// Primero la página "Pagar el pedido", con el QR o la llave. Cuando el pago se confirma, pasa sola a
		// "Pedido recibido": así nunca dice "recibido" un pedido que todavía no se ha pagado.
		return array(
			'result'   => 'success',
			'redirect' => $pedido->get_checkout_payment_url( true ),
		);
	}
}
