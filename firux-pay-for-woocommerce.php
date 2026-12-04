<?php
/**
 * Plugin Name:          Firux Pay for WooCommerce
 * Plugin URI:           https://firux.co/integraciones/woocommerce
 * Description:          Cobra por Bre-B en tu tienda. Tus clientes pagan desde la app de su banco, con QR en el computador o con llave en el celular, y el pedido se confirma solo.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Firux Pay
 * Author URI:           https://firux.co
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          firux-pay-for-woocommerce
 * WC requires at least: 8.6
 * WC tested up to:      11.3
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'FIRUX_PAY_WC_VERSION', '1.0.0' );
define( 'FIRUX_PAY_WC_ARCHIVO', __FILE__ );
define( 'FIRUX_PAY_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'FIRUX_PAY_WC_URL', plugin_dir_url( __FILE__ ) );

// Las direcciones de Firux Pay. Solo para desarrollo se pueden cambiar en wp-config.php.
if ( ! defined( 'FIRUX_PAY_WEB_URL' ) ) {
	define( 'FIRUX_PAY_WEB_URL', 'https://firux.co' );
}
if ( ! defined( 'FIRUX_PAY_API_URL' ) ) {
	define( 'FIRUX_PAY_API_URL', 'https://api.firux.co/v1' );
}

// Compatible con el almacenamiento de pedidos de alto rendimiento (HPOS) y con el checkout de bloques.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FIRUX_PAY_WC_ARCHIVO, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FIRUX_PAY_WC_ARCHIVO, true );
		}
	}
);

add_action( 'plugins_loaded', 'firux_pay_wc_cargar', 11 );

/**
 * Carga el plugin cuando WooCommerce ya está listo.
 */
function firux_pay_wc_cargar() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-credenciales.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-api.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-registro.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-conexion.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-cobros.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-gateway.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-pago.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-avisos.php';
	require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-revision.php';

	Firux_Pay_WC_Conexion::iniciar();
	Firux_Pay_WC_Pago::iniciar();
	Firux_Pay_WC_Avisos::iniciar();
	Firux_Pay_WC_Revision::iniciar();

	add_filter(
		'woocommerce_payment_gateways',
		static function ( $pasarelas ) {
			$pasarelas[] = 'Firux_Pay_WC_Gateway';
			return $pasarelas;
		}
	);

	add_filter( 'plugin_action_links_' . plugin_basename( FIRUX_PAY_WC_ARCHIVO ), 'firux_pay_wc_enlaces' );
}

/**
 * El enlace "Ajustes" en la lista de plugins.
 *
 * @param array $enlaces Los enlaces del plugin.
 * @return array
 */
function firux_pay_wc_enlaces( $enlaces ) {
	$ajustes = '<a href="' . esc_url( Firux_Pay_WC_Conexion::url_de_ajustes() ) . '">' . esc_html__( 'Ajustes', 'firux-pay-for-woocommerce' ) . '</a>';
	array_unshift( $enlaces, $ajustes );
	return $enlaces;
}

// El checkout de bloques (el que trae WooCommerce por defecto desde la versión 8.3).
add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once FIRUX_PAY_WC_DIR . 'includes/class-firux-pay-wc-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registro ) {
				$registro->register( new Firux_Pay_WC_Blocks() );
			}
		);
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'firux_pay_wc_revisar_pendientes' );
		}
	}
);
