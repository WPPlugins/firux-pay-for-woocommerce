<?php
/**
 * Lo que el plugin le pide a la API de Firux Pay.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * El cliente de la API de Firux Pay (api.firux.co/v1). Solo manda lo necesario para cobrar: el número del pedido,
 * el valor y la dirección de la tienda. Nada del cliente.
 */
class Firux_Pay_WC_Api {

	/**
	 * Cambia el código de un solo uso por la llave de la tienda (al conectar).
	 *
	 * @param string $codigo El código que volvió de Firux.
	 * @param string $verificador El code_verifier de PKCE.
	 * @return array{ok: bool, estado: int, datos: ?array, error: string}
	 */
	public static function canjear( $codigo, $verificador ) {
		return self::pedir(
			'POST',
			'/oauth/store/token',
			array(
				'code'          => $codigo,
				'code_verifier' => $verificador,
				'site'          => home_url( '/' ),
			),
			array(),
			false
		);
	}

	/**
	 * Crea un cobro Bre-B.
	 *
	 * @param array  $datos El cobro.
	 * @param string $idempotencia La llave para que un reintento no cree dos cobros.
	 * @return array
	 */
	public static function crear_cobro( array $datos, $idempotencia ) {
		return self::pedir( 'POST', '/charges', $datos, array( 'Idempotency-Key' => $idempotencia ) );
	}

	/**
	 * Un cobro, con su estado.
	 *
	 * @param string $id El id del cobro (chg_…).
	 * @return array
	 */
	public static function cobro( $id ) {
		return self::pedir( 'GET', '/charges/' . rawurlencode( $id ) );
	}

	/**
	 * En modo de pruebas: simula que el cliente pagó.
	 *
	 * @param string $id El id del cobro.
	 * @return array
	 */
	public static function simular_pago( $id ) {
		return self::pedir( 'POST', '/charges/' . rawurlencode( $id ) . '/simulate_payment', array() );
	}

	/**
	 * La cuenta del comercio (el tope por cobro), guardada 10 minutos.
	 *
	 * @return array|null
	 */
	public static function cuenta() {
		$guardada = get_transient( 'firux_pay_wc_cuenta' );
		if ( is_array( $guardada ) ) {
			return $guardada;
		}
		$r = self::pedir( 'GET', '/account' );
		if ( ! $r['ok'] || ! is_array( $r['datos'] ) ) {
			return null;
		}
		set_transient( 'firux_pay_wc_cuenta', $r['datos'], 10 * MINUTE_IN_SECONDS );
		return $r['datos'];
	}

	/**
	 * La tienda se desconecta: la llave deja de servir y Firux deja de mandar avisos.
	 *
	 * @return array
	 */
	public static function desconectar() {
		return self::pedir( 'DELETE', '/connection' );
	}

	/**
	 * Una petición a la API.
	 *
	 * @param string     $metodo GET, POST o DELETE.
	 * @param string     $ruta La ruta, desde /v1.
	 * @param array|null $cuerpo El cuerpo en JSON.
	 * @param array      $cabeceras Cabeceras de más.
	 * @param bool       $con_llave Si va con la llave de la tienda.
	 * @return array{ok: bool, estado: int, datos: ?array, error: string}
	 */
	private static function pedir( $metodo, $ruta, $cuerpo = null, array $cabeceras = array(), $con_llave = true ) {
		$encabezados = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'FiruxPayForWooCommerce/' . FIRUX_PAY_WC_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		) + $cabeceras;
		if ( $con_llave ) {
			$llave = Firux_Pay_WC_Credenciales::llave();
			if ( '' === $llave ) {
				return array(
					'ok'     => false,
					'estado' => 0,
					'datos'  => null,
					'error'  => __( 'La tienda no está conectada con Firux Pay.', 'firux-pay-for-woocommerce' ),
				);
			}
			$encabezados['Authorization'] = 'Bearer ' . $llave;
		}
		$args = array(
			'method'  => $metodo,
			'timeout' => 20,
			'headers' => $encabezados,
		);
		if ( null !== $cuerpo ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( (object) $cuerpo );
		}

		$respuesta = wp_remote_request( FIRUX_PAY_API_URL . $ruta, $args );
		if ( is_wp_error( $respuesta ) ) {
			Firux_Pay_WC_Registro::error( 'Firux Pay no respondió', array( 'ruta' => $ruta, 'error' => $respuesta->get_error_message() ) );
			return array(
				'ok'     => false,
				'estado' => 0,
				'datos'  => null,
				'error'  => __( 'No pudimos hablar con Firux Pay. Revisa la conexión a internet del servidor.', 'firux-pay-for-woocommerce' ),
			);
		}

		$estado = (int) wp_remote_retrieve_response_code( $respuesta );
		$datos  = json_decode( (string) wp_remote_retrieve_body( $respuesta ), true );
		$datos  = is_array( $datos ) ? $datos : null;

		// La llave ya no sirve: desconectaron la tienda desde el panel de Firux.
		if ( 401 === $estado && $con_llave ) {
			Firux_Pay_WC_Credenciales::marcar_revocada();
		}

		$ok = $estado >= 200 && $estado < 300;
		if ( ! $ok ) {
			Firux_Pay_WC_Registro::error( 'Firux Pay respondió con un error', array( 'ruta' => $ruta, 'estado' => $estado, 'error' => self::mensaje( $datos ) ) );
		} else {
			Firux_Pay_WC_Registro::detalle( 'Firux Pay respondió', array( 'ruta' => $ruta, 'estado' => $estado ) );
		}

		return array(
			'ok'     => $ok,
			'estado' => $estado,
			'datos'  => $datos,
			'error'  => $ok ? '' : self::mensaje( $datos ),
		);
	}

	/**
	 * El mensaje de error de Firux, venga como venga.
	 *
	 * @param array|null $datos La respuesta.
	 * @return string
	 */
	private static function mensaje( $datos ) {
		if ( ! is_array( $datos ) ) {
			return __( 'Firux Pay no pudo responder. Intenta otra vez en unos minutos.', 'firux-pay-for-woocommerce' );
		}
		if ( isset( $datos['error'] ) && is_array( $datos['error'] ) ) {
			return (string) ( $datos['error']['message'] ?? '' );
		}
		return (string) ( $datos['error_description'] ?? ( $datos['message'] ?? '' ) );
	}
}
