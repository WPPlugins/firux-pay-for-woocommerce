<?php
/**
 * Que ningún pedido pagado se quede en "pendiente".
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Si el aviso de Firux no llega (un plugin de seguridad, un caché o el servidor caído), cada 5 minutos se revisan
 * los pedidos de Bre-B pendientes de las últimas 48 horas con el Action Scheduler de WooCommerce. En el pedido hay
 * un cuadro "Firux Pay" con sus cobros y el botón "Revisar el pago ahora".
 */
class Firux_Pay_WC_Revision {

	const ACCION = 'firux_pay_wc_revisar_pendientes';

	/**
	 * Registra la revisión y el cuadro del pedido.
	 */
	public static function iniciar() {
		add_action( self::ACCION, array( __CLASS__, 'revisar_pendientes' ) );
		add_action( 'init', array( __CLASS__, 'programar' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'agregar_cuadro' ), 10, 2 );
		add_action( 'admin_post_firux_pay_wc_revisar', array( __CLASS__, 'revisar_ya' ) );
	}

	/**
	 * Programa la revisión cada 5 minutos, si la tienda está conectada.
	 */
	public static function programar() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! Firux_Pay_WC_Credenciales::conectada() ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::ACCION, array(), 'firux-pay' ) ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, self::ACCION, array(), 'firux-pay' );
		}
	}

	/**
	 * Revisa hasta 20 pedidos de Bre-B pendientes de las últimas 48 horas.
	 */
	public static function revisar_pendientes() {
		if ( ! Firux_Pay_WC_Credenciales::conectada() ) {
			return;
		}
		$pedidos = wc_get_orders(
			array(
				'payment_method' => 'firux_pay',
				'status'         => array( 'pending' ),
				'date_created'   => '>' . ( time() - 2 * DAY_IN_SECONDS ),
				'limit'          => 20,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		foreach ( $pedidos as $pedido ) {
			Firux_Pay_WC_Cobros::revisar( $pedido );
		}
	}

	/**
	 * El cuadro "Firux Pay" en los pedidos pagados con Bre-B (también con HPOS).
	 *
	 * @param string           $pantalla La pantalla.
	 * @param WP_Post|WC_Order $objeto El pedido.
	 */
	public static function agregar_cuadro( $pantalla, $objeto ) {
		$pedido = $objeto instanceof WC_Order ? $objeto : ( $objeto instanceof WP_Post ? wc_get_order( $objeto->ID ) : null );
		if ( ! $pedido instanceof WC_Order || 'firux_pay' !== $pedido->get_payment_method() ) {
			return;
		}
		$pantalla_pedidos = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'firux-pay-cobros', __( 'Firux Pay', 'firux-pay-for-woocommerce' ), array( __CLASS__, 'cuadro' ), $pantalla_pedidos, 'side', 'default' );
	}

	/**
	 * Los cobros del pedido y el botón para revisar.
	 *
	 * @param WP_Post|WC_Order $objeto El pedido.
	 */
	public static function cuadro( $objeto ) {
		$pedido = $objeto instanceof WC_Order ? $objeto : wc_get_order( $objeto->ID );
		if ( ! $pedido ) {
			return;
		}
		$nombres = array(
			'PENDING' => __( 'Esperando el pago', 'firux-pay-for-woocommerce' ),
			'PAID'    => __( 'Pagado', 'firux-pay-for-woocommerce' ),
			'EXPIRED' => __( 'Vencido', 'firux-pay-for-woocommerce' ),
			'FAILED'  => __( 'Falló', 'firux-pay-for-woocommerce' ),
		);
		echo '<ul style="margin:0">';
		foreach ( Firux_Pay_WC_Cobros::todos( $pedido ) as $id => $c ) {
			// Uno pendiente cuya hora ya pasó se muestra vencido, aunque Firux todavía no lo haya avisado.
			$estado = 'PENDING' === $c['estado'] && ! Firux_Pay_WC_Cobros::sigue_vivo( $c ) ? 'EXPIRED' : $c['estado'];
			printf(
				'<li><code>%1$s</code><br>%2$s · %3$s</li>',
				esc_html( $id ),
				esc_html( 'llave' === $c['metodo'] ? __( 'Con llave', 'firux-pay-for-woocommerce' ) : __( 'Con QR', 'firux-pay-for-woocommerce' ) ),
				esc_html( $nombres[ $estado ] ?? $estado )
			);
		}
		echo '</ul>';
		if ( ! $pedido->is_paid() ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=firux_pay_wc_revisar&pedido=' . $pedido->get_id() ), 'firux_pay_wc_revisar_' . $pedido->get_id() );
			printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html__( 'Revisar el pago ahora', 'firux-pay-for-woocommerce' ) );
		}
	}

	/**
	 * El botón "Revisar el pago ahora".
	 */
	public static function revisar_ya() {
		$id = isset( $_GET['pedido'] ) ? absint( $_GET['pedido'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- se revisa abajo con check_admin_referer.
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'No tienes permiso para revisar pedidos.', 'firux-pay-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'firux_pay_wc_revisar_' . $id );

		$pedido = wc_get_order( $id );
		if ( $pedido ) {
			Firux_Pay_WC_Cobros::revisar( $pedido, true );
			$pedido = wc_get_order( $id );
			$pedido->add_order_note(
				$pedido->is_paid()
					? __( 'Se revisó con Firux Pay: el pago está confirmado.', 'firux-pay-for-woocommerce' )
					: __( 'Se revisó con Firux Pay: todavía no hay un pago para este pedido.', 'firux-pay-for-woocommerce' )
			);
		}
		wp_safe_redirect( $pedido ? $pedido->get_edit_order_url() : admin_url() );
		exit;
	}
}
