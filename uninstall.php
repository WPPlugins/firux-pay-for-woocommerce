<?php
/**
 * Al borrar el plugin: desconecta la tienda de Firux Pay (para que no le sigan llegando avisos) y borra sus ajustes.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'FIRUX_PAY_API_URL' ) ) {
	define( 'FIRUX_PAY_API_URL', 'https://api.firux.co/v1' );
}
if ( ! defined( 'FIRUX_PAY_WC_VERSION' ) ) {
	define( 'FIRUX_PAY_WC_VERSION', '1.0.0' );
}

require_once __DIR__ . '/includes/class-firux-pay-wc-credenciales.php';
require_once __DIR__ . '/includes/class-firux-pay-wc-registro.php';
require_once __DIR__ . '/includes/class-firux-pay-wc-api.php';

if ( Firux_Pay_WC_Credenciales::conectada() ) {
	Firux_Pay_WC_Api::desconectar();
}
Firux_Pay_WC_Credenciales::borrar();
delete_option( 'woocommerce_firux_pay_settings' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'firux_pay_wc_revisar_pendientes' );
}
