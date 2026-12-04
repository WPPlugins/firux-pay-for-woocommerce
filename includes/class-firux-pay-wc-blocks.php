<?php
/**
 * "Bre-B con Firux Pay" en el checkout de bloques.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * El método de pago en el checkout de bloques (el que trae WooCommerce por defecto). Usa los mismos ajustes que el
 * checkout clásico y manda si el cliente está en el celular o en el computador.
 */
final class Firux_Pay_WC_Blocks extends AbstractPaymentMethodType {

	/**
	 * El id del método, el mismo de la pasarela.
	 *
	 * @var string
	 */
	protected $name = 'firux_pay';

	/**
	 * Lee los ajustes.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_firux_pay_settings', array() );
	}

	/**
	 * Sale si la pasarela está disponible.
	 *
	 * @return bool
	 */
	public function is_active() {
		$pasarela = $this->pasarela();
		return $pasarela && $pasarela->is_available();
	}

	/**
	 * La pasarela, con sus textos (los de los ajustes o, si el comercio no los ha guardado, los de siempre).
	 *
	 * @return Firux_Pay_WC_Gateway|null
	 */
	private function pasarela() {
		$pasarelas = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $pasarelas['firux_pay'] ) ? $pasarelas['firux_pay'] : null;
	}

	/**
	 * El script del método.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'firux-pay-wc-blocks',
			FIRUX_PAY_WC_URL . 'assets/js/checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			FIRUX_PAY_WC_VERSION,
			true
		);
		return array( 'firux-pay-wc-blocks' );
	}

	/**
	 * Lo que el script necesita.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$pasarela = $this->pasarela();
		return array(
			'title'       => $pasarela ? $pasarela->get_title() : __( 'Bre-B', 'firux-pay-for-woocommerce' ),
			'description' => $pasarela ? $pasarela->get_description() : '',
			'supports'    => array( 'products' ),
			'logo'        => FIRUX_PAY_WC_URL . 'assets/img/bre-b.svg',
		);
	}
}
