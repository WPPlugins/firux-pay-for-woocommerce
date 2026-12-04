<?php
/**
 * El registro del plugin, en WooCommerce → Estado → Registros (fuente "firux-pay").
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Anota lo que pasa para soporte. Los errores siempre; el detalle, solo si el comercio prendió el registro
 * detallado. Nunca anota la llave, el secreto ni datos del cliente.
 */
class Firux_Pay_WC_Registro {

	/**
	 * Un error: siempre se anota.
	 *
	 * @param string $mensaje Qué pasó.
	 * @param array  $contexto Datos sin secretos.
	 */
	public static function error( $mensaje, array $contexto = array() ) {
		self::anotar( 'error', $mensaje, $contexto );
	}

	/**
	 * Un detalle: solo con el registro detallado.
	 *
	 * @param string $mensaje Qué pasó.
	 * @param array  $contexto Datos sin secretos.
	 */
	public static function detalle( $mensaje, array $contexto = array() ) {
		$ajustes = get_option( 'woocommerce_firux_pay_settings', array() );
		if ( is_array( $ajustes ) && 'yes' === ( $ajustes['registro'] ?? 'no' ) ) {
			self::anotar( 'info', $mensaje, $contexto );
		}
	}

	/**
	 * Escribe en el registro de WooCommerce.
	 *
	 * @param string $nivel El nivel.
	 * @param string $mensaje Qué pasó.
	 * @param array  $contexto Datos sin secretos.
	 */
	private static function anotar( $nivel, $mensaje, array $contexto ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $nivel, $mensaje . ( $contexto ? ' ' . wp_json_encode( $contexto ) : '' ), array( 'source' => 'firux-pay' ) );
	}
}
