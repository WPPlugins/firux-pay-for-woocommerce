<?php
/**
 * Los avisos firmados que manda Firux Pay cuando un cobro se paga o vence.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/firux-pay/v1/aviso. Firux firma cada aviso con el secreto de la tienda (HMAC-SHA256 sobre
 * "{timestamp}.{cuerpo}"); un aviso sin firma válida o de hace más de 5 minutos no cuenta. Firux lo configura solo
 * al conectar la tienda.
 */
class Firux_Pay_WC_Avisos {

	/** Cuántos segundos puede tener un aviso. */
	const TOLERANCIA = 300;

	/**
	 * Registra la ruta.
	 */
	public static function iniciar() {
		add_action( 'rest_api_init', array( __CLASS__, 'ruta' ) );
	}

	/**
	 * La ruta del aviso: pública, porque la protege la firma.
	 */
	public static function ruta() {
		register_rest_route(
			'firux-pay/v1',
			'/aviso',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'recibir' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Recibe un aviso.
	 *
	 * @param WP_REST_Request $peticion La petición.
	 * @return WP_REST_Response
	 */
	public static function recibir( WP_REST_Request $peticion ) {
		$cuerpo = (string) $peticion->get_body();
		if ( ! self::firma_valida( $cuerpo, (string) $peticion->get_header( 'firux_timestamp' ), (string) $peticion->get_header( 'firux_signature' ) ) ) {
			Firux_Pay_WC_Registro::error( 'Llegó un aviso con la firma mala o vencida' );
			return new WP_REST_Response( array( 'ok' => false ), 401 );
		}
		Firux_Pay_WC_Credenciales::anotar_aviso();

		$evento = json_decode( $cuerpo, true );
		$tipo   = is_array( $evento ) ? (string) ( $evento['type'] ?? '' ) : '';
		$datos  = is_array( $evento ) && is_array( $evento['data'] ?? null ) ? $evento['data'] : array();
		$pedido = self::pedido( $datos );

		Firux_Pay_WC_Registro::detalle(
			'Aviso de Firux',
			array(
				'tipo'   => $tipo,
				'cobro'  => $datos['charge_id'] ?? '',
				'pedido' => $pedido ? $pedido->get_id() : null,
			)
		);

		if ( ! $pedido ) {
			// No es de esta tienda (o el pedido se borró): igual se responde 200 para que Firux no reintente.
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		if ( 'charge.paid' === $tipo ) {
			Firux_Pay_WC_Cobros::aplicar_pago( $pedido, $datos, 'aviso' );
		} elseif ( 'charge.expired' === $tipo && ! empty( $datos['charge_id'] ) ) {
			Firux_Pay_WC_Cobros::anotar_estado( $pedido, (string) $datos['charge_id'], 'EXPIRED' );
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * ¿La firma es de Firux y el aviso es reciente? Durante un cambio de secreto llegan dos firmas: basta una.
	 *
	 * @param string $cuerpo El cuerpo tal como llegó.
	 * @param string $momento Firux-Timestamp.
	 * @param string $cabecera Firux-Signature ("v1=…,v1=…").
	 * @return bool
	 */
	public static function firma_valida( $cuerpo, $momento, $cabecera ) {
		$secreto = Firux_Pay_WC_Credenciales::secreto();
		if ( '' === $secreto || ! ctype_digit( $momento ) || abs( time() - (int) $momento ) > self::TOLERANCIA ) {
			return false;
		}
		$esperada = hash_hmac( 'sha256', $momento . '.' . $cuerpo, $secreto );
		foreach ( explode( ',', $cabecera ) as $parte ) {
			$parte = trim( $parte );
			if ( 0 === strpos( $parte, 'v1=' ) && hash_equals( $esperada, substr( $parte, 3 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * El pedido del aviso: el de la metadata, y solo si de verdad tiene ese cobro.
	 *
	 * @param array $datos Los datos del cobro.
	 * @return WC_Order|null
	 */
	private static function pedido( array $datos ) {
		$id     = isset( $datos['metadata']['order_id'] ) ? absint( $datos['metadata']['order_id'] ) : 0;
		$pedido = $id ? wc_get_order( $id ) : null;
		if ( ! $pedido instanceof WC_Order || 'firux_pay' !== $pedido->get_payment_method() ) {
			return null;
		}
		$cobros = Firux_Pay_WC_Cobros::todos( $pedido );
		return isset( $cobros[ (string) ( $datos['charge_id'] ?? '' ) ] ) ? $pedido : null;
	}
}
