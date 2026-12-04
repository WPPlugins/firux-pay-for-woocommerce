<?php
/**
 * Los cobros Bre-B de un pedido: crearlos, revisarlos y confirmar el pago.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Un pedido puede tener varios cobros: el primero (QR o llave según el aparato), el del otro tipo si el cliente
 * cambia de aparato y uno nuevo si el anterior venció. El pedido se confirma con el primero que se pague, llegue
 * por el aviso de Firux, por la página de pago o por la revisión de cada 5 minutos: todos pasan por aplicar_pago().
 */
class Firux_Pay_WC_Cobros {

	/** Cuántos cobros puede tener un pedido. */
	const MAXIMO = 10;

	/** Lo mínimo que se puede cobrar por Bre-B con Firux Pay, en pesos. */
	const MINIMO = 2000;

	/**
	 * Si el comercio puede cobrar con la llave. Firux la puede apagar para un comercio; entonces el cobro sale con QR y
	 * la página no ofrece la llave. Si no se sabe (Firux no respondió), se asume que sí, como antes.
	 *
	 * @return bool
	 */
	public static function hay_llave() {
		$cuenta = Firux_Pay_WC_Api::cuenta();
		return ! is_array( $cuenta ) || ! isset( $cuenta['capabilities']['llave_dinamica'] ) || (bool) $cuenta['capabilities']['llave_dinamica'];
	}

	/**
	 * Crea un cobro para el pedido.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param string   $metodo qr (computador) o llave (celular).
	 * @return string|WP_Error El id del cobro.
	 */
	public static function crear( WC_Order $pedido, $metodo ) {
		if ( 'llave' === $metodo && ! self::hay_llave() ) {
			$metodo = 'qr';
		}
		$cobros = self::todos( $pedido );
		if ( count( $cobros ) >= self::MAXIMO ) {
			return new WP_Error( 'firux_pay_maximo', __( 'Este pedido ya tuvo muchos intentos de pago. Escríbele a la tienda para terminar tu compra.', 'firux-pay-for-woocommerce' ) );
		}

		$intento = count( $cobros ) + 1;
		$numero  = (string) $pedido->get_order_number();
		$datos   = array(
			'amount'             => self::valor( $pedido ),
			'external_reference' => 1 === $intento ? $numero : $numero . '-' . $intento,
			/* translators: %s: el número del pedido. */
			'description'        => sprintf( __( 'Pedido %s', 'firux-pay-for-woocommerce' ), $numero ),
			'payment_method'     => 'llave' === $metodo ? 'llave' : 'qr',
			'metadata'           => array(
				'order_id' => (string) $pedido->get_id(),
				'origen'   => 'woocommerce',
			),
		);
		// La llave vence a los 15 minutos (la pone Firux); el QR, con el tiempo para pagar de la tienda.
		if ( 'qr' === $datos['payment_method'] ) {
			$datos['expires_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + self::minutos_para_pagar() * MINUTE_IN_SECONDS );
		}

		$r = Firux_Pay_WC_Api::crear_cobro( $datos, 'wc-' . $pedido->get_order_key() . '-' . $intento );
		if ( ! $r['ok'] || empty( $r['datos']['id'] ) ) {
			return new WP_Error( 'firux_pay_cobro', '' !== $r['error'] ? $r['error'] : __( 'No pudimos preparar el pago con Bre-B.', 'firux-pay-for-woocommerce' ) );
		}

		$c                 = $r['datos'];
		$cobros[ $c['id'] ] = array(
			'metodo' => 'llave' === ( $c['breb_method'] ?? 'qr' ) ? 'llave' : 'qr',
			'qr'     => (string) ( $c['qr_emv'] ?? '' ),
			'llave'  => (string) ( $c['breb_key'] ?? '' ),
			'vence'  => (string) ( $c['expires_at'] ?? '' ),
			'url'    => esc_url_raw( (string) ( $c['payment_url'] ?? '' ) ),
			'estado' => (string) ( $c['status'] ?? 'PENDING' ),
			'creado' => time(),
		);
		$pedido->update_meta_data( '_firux_pay_cobros', $cobros );
		$pedido->update_meta_data( '_firux_pay_cobro', $c['id'] );
		$pedido->save();

		Firux_Pay_WC_Registro::detalle(
			'Cobro creado',
			array(
				'pedido' => $pedido->get_id(),
				'cobro'  => $c['id'],
				'metodo' => $cobros[ $c['id'] ]['metodo'],
			)
		);

		return (string) $c['id'];
	}

	/**
	 * El cobro que se le está mostrando al cliente, o null.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @return array|null El cobro, con su id.
	 */
	public static function actual( WC_Order $pedido ) {
		$cobros = self::todos( $pedido );
		$id     = (string) $pedido->get_meta( '_firux_pay_cobro' );
		return isset( $cobros[ $id ] ) ? array( 'id' => $id ) + $cobros[ $id ] : null;
	}

	/**
	 * Un cobro vivo del método pedido, para no crear otro si ya hay uno.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param string   $metodo qr o llave.
	 * @return array|null
	 */
	public static function vivo( WC_Order $pedido, $metodo ) {
		foreach ( array_reverse( self::todos( $pedido ), true ) as $id => $c ) {
			if ( $c['metodo'] === $metodo && 'PENDING' === $c['estado'] && self::sigue_vivo( $c ) ) {
				return array( 'id' => $id ) + $c;
			}
		}
		return null;
	}

	/**
	 * Muestra otro cobro del pedido (al cambiar de QR a llave o al revés).
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param string   $id El id del cobro.
	 */
	public static function mostrar( WC_Order $pedido, $id ) {
		$pedido->update_meta_data( '_firux_pay_cobro', $id );
		$pedido->save();
	}

	/**
	 * Todos los cobros del pedido, del primero al último.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @return array<string, array>
	 */
	public static function todos( WC_Order $pedido ) {
		$cobros = $pedido->get_meta( '_firux_pay_cobros' );
		return is_array( $cobros ) ? $cobros : array();
	}

	/**
	 * ¿El cobro todavía se puede pagar?
	 *
	 * @param array $c El cobro.
	 * @return bool
	 */
	public static function sigue_vivo( array $c ) {
		$vence = '' !== $c['vence'] ? strtotime( $c['vence'] ) : false;
		return false === $vence || $vence > time();
	}

	/**
	 * Le pregunta a Firux por los cobros pendientes del pedido (si el aviso no llegó). Como mucho cada 10 segundos
	 * por pedido.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param bool     $ya Sin esperar los 10 segundos (el botón del pedido).
	 */
	public static function revisar( WC_Order $pedido, $ya = false ) {
		if ( $pedido->is_paid() ) {
			return;
		}
		$candado = 'firux_pay_wc_revisado_' . $pedido->get_id();
		if ( ! $ya && get_transient( $candado ) ) {
			return;
		}
		set_transient( $candado, 1, 10 );

		foreach ( array_reverse( self::todos( $pedido ), true ) as $id => $c ) {
			if ( 'PENDING' !== $c['estado'] ) {
				continue;
			}
			$r = Firux_Pay_WC_Api::cobro( $id );
			if ( ! $r['ok'] || ! is_array( $r['datos'] ) ) {
				continue;
			}
			$estado = (string) ( $r['datos']['status'] ?? 'PENDING' );
			if ( 'PAID' === $estado ) {
				self::aplicar_pago( $pedido, $r['datos'], 'revisión' );
				return;
			}
			if ( 'PENDING' !== $estado ) {
				self::anotar_estado( $pedido, $id, $estado );
			}
		}
	}

	/**
	 * Confirma el pedido con un cobro pagado. Sirve igual para el aviso de Firux y para la revisión: si ya estaba
	 * pagado, no hace nada dos veces.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param array    $c El cobro (de la API) o los datos del aviso.
	 * @param string   $origen aviso o revisión, para el registro.
	 * @return bool Si el cobro era de este pedido.
	 */
	public static function aplicar_pago( WC_Order $pedido, array $c, $origen ) {
		$id     = (string) ( $c['id'] ?? ( $c['charge_id'] ?? '' ) );
		$cobros = self::todos( $pedido );
		if ( '' === $id || ! isset( $cobros[ $id ] ) ) {
			Firux_Pay_WC_Registro::error(
				'Llegó un pago de un cobro que no es de este pedido',
				array(
					'pedido' => $pedido->get_id(),
					'cobro'  => $id,
				)
			);
			return false;
		}
		self::anotar_estado( $pedido, $id, 'PAID' );

		if ( $pedido->is_paid() ) {
			if ( $pedido->get_transaction_id() !== $id ) {
				/* translators: %s: el id del cobro. */
				$pedido->add_order_note( sprintf( __( 'Llegó otro pago por Bre-B para este pedido (cobro %s). Revísalo en tu panel de Firux Pay.', 'firux-pay-for-woocommerce' ), $id ) );
			}
			return true;
		}

		$pagado = (int) ( $c['amount_paid'] ?? ( $c['amount'] ?? 0 ) );
		if ( $pagado < self::valor( $pedido ) ) {
			$pedido->update_status(
				'on-hold',
				/* translators: %s: el valor que llegó. */
				sprintf( __( 'Llegó un pago por Bre-B de %s, menor al total del pedido. Revísalo antes de despacharlo.', 'firux-pay-for-woocommerce' ), self::pesos( $pagado ) )
			);
			return true;
		}

		$banco      = sanitize_text_field( (string) ( $c['payer_bank'] ?? '' ) );
		$referencia = sanitize_text_field( (string) ( $c['reference'] ?? '' ) );
		$nota       = '' !== $banco
			/* translators: 1: el banco desde el que pagó el cliente, 2: la referencia del pago. */
			? sprintf( __( 'Pagado por Bre-B con Firux Pay desde %1$s. Referencia: %2$s.', 'firux-pay-for-woocommerce' ), $banco, $referencia )
			/* translators: %s: la referencia del pago. */
			: sprintf( __( 'Pagado por Bre-B con Firux Pay. Referencia: %s.', 'firux-pay-for-woocommerce' ), $referencia );
		if ( ! Firux_Pay_WC_Credenciales::es_real() ) {
			$nota .= ' ' . __( '(Modo de pruebas: el pago fue simulado.)', 'firux-pay-for-woocommerce' );
		}
		$pedido->add_order_note( $nota );
		$pedido->payment_complete( $id );

		Firux_Pay_WC_Registro::detalle(
			'Pedido pagado',
			array(
				'pedido' => $pedido->get_id(),
				'cobro'  => $id,
				'origen' => $origen,
			)
		);
		return true;
	}

	/**
	 * Guarda el estado de un cobro del pedido.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @param string   $id El cobro.
	 * @param string   $estado PAID, EXPIRED o FAILED.
	 */
	public static function anotar_estado( WC_Order $pedido, $id, $estado ) {
		$cobros = self::todos( $pedido );
		if ( isset( $cobros[ $id ] ) && $cobros[ $id ]['estado'] !== $estado ) {
			$cobros[ $id ]['estado'] = $estado;
			$pedido->update_meta_data( '_firux_pay_cobros', $cobros );
			$pedido->save();
		}
	}

	/**
	 * El valor del pedido en pesos enteros, como lo cobra Bre-B.
	 *
	 * @param WC_Order $pedido El pedido.
	 * @return int
	 */
	public static function valor( WC_Order $pedido ) {
		return (int) round( (float) $pedido->get_total() );
	}

	/**
	 * Cuántos minutos tiene el cliente para pagar con QR: el tiempo de reserva del inventario de WooCommerce, o una
	 * hora si no está puesto. Nunca menos de 15 minutos.
	 *
	 * @return int
	 */
	public static function minutos_para_pagar() {
		$minutos = (int) get_option( 'woocommerce_hold_stock_minutes', 60 );
		return $minutos > 0 ? max( 15, $minutos ) : 60;
	}

	/**
	 * "$50.000".
	 *
	 * @param int $pesos El valor.
	 * @return string
	 */
	public static function pesos( $pesos ) {
		return '$' . number_format( (float) $pesos, 0, ',', '.' );
	}
}
