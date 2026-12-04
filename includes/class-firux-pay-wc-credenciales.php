<?php
/**
 * La conexión de la tienda con Firux Pay: la llave de API y el secreto de los avisos, guardados cifrados.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Guarda y lee la conexión. La llave y el secreto se cifran con las llaves secretas de WordPress (wp-config.php):
 * si alguien copia la base de datos, no le sirven.
 */
class Firux_Pay_WC_Credenciales {

	const OPCION = 'firux_pay_wc_conexion';

	/**
	 * Guarda una conexión nueva.
	 *
	 * @param array $datos La respuesta de Firux al canjear el código.
	 */
	public static function guardar( array $datos ) {
		update_option(
			self::OPCION,
			array(
				'llave'      => self::cifrar( (string) ( $datos['api_key'] ?? '' ) ),
				'secreto'    => self::cifrar( (string) ( $datos['webhook_secret'] ?? '' ) ),
				'conexion'   => sanitize_text_field( (string) ( $datos['connection_id'] ?? '' ) ),
				'real'       => ! empty( $datos['livemode'] ),
				'negocio'    => sanitize_text_field( (string) ( $datos['account']['name'] ?? '' ) ),
				'desde'      => time(),
				'revocada'   => false,
				'ultimo_aviso' => 0,
			),
			false
		);
		delete_transient( 'firux_pay_wc_cuenta' );
	}

	/**
	 * Lo guardado, sin la llave ni el secreto.
	 *
	 * @return array
	 */
	public static function datos() {
		$datos = get_option( self::OPCION, array() );
		return is_array( $datos ) ? $datos : array();
	}

	/**
	 * ¿Hay una conexión que sirva?
	 *
	 * @return bool
	 */
	public static function conectada() {
		$datos = self::datos();
		return ! empty( $datos['llave'] ) && empty( $datos['revocada'] ) && '' !== self::llave();
	}

	/**
	 * ¿Cobra de verdad o está en modo de pruebas?
	 *
	 * @return bool
	 */
	public static function es_real() {
		return ! empty( self::datos()['real'] );
	}

	/**
	 * La llave de API en claro, o '' si no hay o no se pudo leer.
	 *
	 * @return string
	 */
	public static function llave() {
		return self::descifrar( (string) ( self::datos()['llave'] ?? '' ) );
	}

	/**
	 * El secreto de los avisos en claro, o ''.
	 *
	 * @return string
	 */
	public static function secreto() {
		return self::descifrar( (string) ( self::datos()['secreto'] ?? '' ) );
	}

	/**
	 * Firux respondió que la llave ya no sirve: alguien desconectó la tienda desde el panel de Firux.
	 */
	public static function marcar_revocada() {
		$datos = self::datos();
		if ( empty( $datos ) || ! empty( $datos['revocada'] ) ) {
			return;
		}
		$datos['revocada'] = true;
		update_option( self::OPCION, $datos, false );
	}

	/**
	 * Llegó un aviso firmado de Firux: sirve para el diagnóstico.
	 */
	public static function anotar_aviso() {
		$datos = self::datos();
		if ( empty( $datos ) ) {
			return;
		}
		$datos['ultimo_aviso'] = time();
		update_option( self::OPCION, $datos, false );
	}

	/**
	 * Borra la conexión de la tienda.
	 */
	public static function borrar() {
		delete_option( self::OPCION );
		delete_transient( 'firux_pay_wc_cuenta' );
	}

	/**
	 * La llave de cifrado, sacada de las llaves secretas de WordPress.
	 *
	 * @return string
	 */
	private static function clave() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|firux-pay-for-woocommerce', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Cifra un texto.
	 *
	 * @param string $texto El texto en claro.
	 * @return string
	 */
	private static function cifrar( $texto ) {
		if ( '' === $texto ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $texto, $nonce, self::clave() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- guarda bytes cifrados como texto.
	}

	/**
	 * Descifra un texto; '' si no se puede (por ejemplo, si cambiaron las llaves secretas de WordPress).
	 *
	 * @param string $cifrado El texto cifrado.
	 * @return string
	 */
	private static function descifrar( $cifrado ) {
		$bytes = '' !== $cifrado ? base64_decode( $cifrado, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- lee bytes cifrados guardados como texto.
		if ( false === $bytes || strlen( $bytes ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$texto = sodium_crypto_secretbox_open(
			substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::clave()
		);
		return false === $texto ? '' : $texto;
	}
}
