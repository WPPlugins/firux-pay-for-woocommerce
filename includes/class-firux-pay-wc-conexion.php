<?php
/**
 * Conectar la tienda con Firux Pay con un botón.
 *
 * @package FiruxPayForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Conectar con Firux Pay": el dueño va a Firux, entra a su cuenta, autoriza y vuelve con un código de un solo uso.
 * La tienda lo cambia por su llave con PKCE (el code_verifier nunca sale del servidor de la tienda), así que nadie
 * copia llaves ni configura webhooks a mano.
 */
class Firux_Pay_WC_Conexion {

	/**
	 * Registra las acciones del panel.
	 */
	public static function iniciar() {
		add_action( 'admin_post_firux_pay_wc_conectar', array( __CLASS__, 'conectar' ) );
		add_action( 'admin_post_firux_pay_wc_vuelta', array( __CLASS__, 'vuelta' ) );
		add_action( 'admin_post_firux_pay_wc_desconectar', array( __CLASS__, 'desconectar' ) );
		add_action( 'admin_notices', array( __CLASS__, 'avisos' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'estilos' ) );
	}

	/**
	 * Los ajustes de la pasarela en WooCommerce.
	 *
	 * @return string
	 */
	public static function url_de_ajustes() {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=firux_pay' );
	}

	/**
	 * El botón: arma la petición (state y PKCE) y manda al dueño a Firux.
	 */
	public static function conectar() {
		self::exigir_permiso( 'firux_pay_wc_conectar' );

		$verificador = self::base64url( random_bytes( 48 ) );
		$state       = wp_generate_password( 40, false, false );
		set_transient(
			'firux_pay_wc_state_' . $state,
			array(
				'verificador' => $verificador,
				'usuario'     => get_current_user_id(),
			),
			20 * MINUTE_IN_SECONDS
		);

		$ambiente = isset( $_GET['ambiente'] ) && 'test' === sanitize_key( wp_unslash( $_GET['ambiente'] ) ) ? 'test' : 'live'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- exigir_permiso() ya revisó el nonce.
		$url      = FIRUX_PAY_WEB_URL . '/conectar/woocommerce?' . http_build_query(
			array(
				'sitio'                 => home_url( '/' ),
				'regreso'               => admin_url( 'admin-post.php?action=firux_pay_wc_vuelta' ),
				'aviso'                 => rest_url( 'firux-pay/v1/aviso' ),
				'state'                 => $state,
				'code_challenge'        => self::base64url( hash( 'sha256', $verificador, true ) ),
				'code_challenge_method' => 'S256',
				'ambiente'              => $ambiente,
				'nombre'                => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- va a Firux Pay, una dirección fija.
		exit;
	}

	/**
	 * La vuelta desde Firux: con el código, la tienda pide su llave.
	 */
	public static function vuelta() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para conectar la tienda.', 'firux-pay-for-woocommerce' ), 403 );
		}

		// Esta vuelta la protege el state (un valor aleatorio de un solo uso, ligado a este usuario), no un nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state  = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$codigo = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error  = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$guardado = '' !== $state ? get_transient( 'firux_pay_wc_state_' . $state ) : false;
		if ( '' !== $state ) {
			delete_transient( 'firux_pay_wc_state_' . $state );
		}
		if ( ! is_array( $guardado ) || (int) $guardado['usuario'] !== get_current_user_id() ) {
			self::volver( 'error', __( 'La conexión venció o no empezó en esta tienda. Toca "Conectar con Firux Pay" otra vez.', 'firux-pay-for-woocommerce' ) );
		}
		if ( 'access_denied' === $error ) {
			self::volver( 'aviso', __( 'No se conectó: cancelaste en Firux Pay.', 'firux-pay-for-woocommerce' ) );
		}
		if ( '' === $codigo ) {
			self::volver( 'error', __( 'Firux Pay no devolvió el código. Toca "Conectar con Firux Pay" otra vez.', 'firux-pay-for-woocommerce' ) );
		}

		$r = Firux_Pay_WC_Api::canjear( $codigo, $guardado['verificador'] );
		if ( ! $r['ok'] || empty( $r['datos']['api_key'] ) ) {
			/* translators: %s: el motivo que dio Firux Pay. */
			self::volver( 'error', sprintf( __( 'No pudimos conectar la tienda: %s', 'firux-pay-for-woocommerce' ), $r['error'] ) );
		}

		Firux_Pay_WC_Credenciales::guardar( $r['datos'] );
		Firux_Pay_WC_Revision::programar();
		Firux_Pay_WC_Registro::detalle( 'Tienda conectada con Firux Pay', array( 'real' => ! empty( $r['datos']['livemode'] ) ) );

		$negocio = (string) ( $r['datos']['account']['name'] ?? '' );
		self::volver(
			'listo',
			empty( $r['datos']['livemode'] )
				/* translators: %s: el nombre del negocio en Firux Pay. */
				? sprintf( __( 'Listo: tu tienda está conectada con Firux Pay (%s) en modo de pruebas. Haz un pedido y simula el pago para probar.', 'firux-pay-for-woocommerce' ), $negocio )
				/* translators: %s: el nombre del negocio en Firux Pay. */
				: sprintf( __( 'Listo: tu tienda está conectada con Firux Pay (%s). Ya puedes cobrar por Bre-B.', 'firux-pay-for-woocommerce' ), $negocio )
		);
	}

	/**
	 * Desconectar: Firux apaga la llave y deja de mandar avisos; la tienda la olvida.
	 */
	public static function desconectar() {
		self::exigir_permiso( 'firux_pay_wc_desconectar' );

		if ( Firux_Pay_WC_Credenciales::conectada() ) {
			Firux_Pay_WC_Api::desconectar();
		}
		Firux_Pay_WC_Credenciales::borrar();

		self::volver( 'aviso', __( 'Desconectaste la tienda de Firux Pay. Bre-B ya no sale en el checkout.', 'firux-pay-for-woocommerce' ) );
	}

	/**
	 * La caja de la conexión, arriba de los ajustes de la pasarela.
	 */
	public static function caja() {
		$datos     = Firux_Pay_WC_Credenciales::datos();
		$conectada = Firux_Pay_WC_Credenciales::conectada();
		$conectar  = wp_nonce_url( admin_url( 'admin-post.php?action=firux_pay_wc_conectar' ), 'firux_pay_wc_conectar' );
		?>
		<div class="firux-pay-caja">
			<img class="firux-pay-caja__marca" src="<?php echo esc_url( FIRUX_PAY_WC_URL . 'assets/img/firux-pay.png' ); ?>" width="40" height="48" alt="<?php esc_attr_e( 'Firux Pay', 'firux-pay-for-woocommerce' ); ?>" />
			<div class="firux-pay-caja__texto">
				<?php if ( $conectada ) : ?>
					<p class="firux-pay-caja__titulo">
						<?php
						/* translators: %s: el nombre del negocio en Firux Pay. */
						echo esc_html( sprintf( __( 'Conectada con Firux Pay: %s', 'firux-pay-for-woocommerce' ), $datos['negocio'] ?? '' ) );
						?>
						<span class="firux-pay-caja__estado <?php echo Firux_Pay_WC_Credenciales::es_real() ? 'es-real' : 'es-prueba'; ?>">
							<?php echo Firux_Pay_WC_Credenciales::es_real() ? esc_html__( 'Cobros reales', 'firux-pay-for-woocommerce' ) : esc_html__( 'Modo de pruebas', 'firux-pay-for-woocommerce' ); ?>
						</span>
					</p>
					<p class="firux-pay-caja__nota">
						<?php
						echo empty( $datos['ultimo_aviso'] )
							? esc_html__( 'Todavía no llega ningún aviso de pago. Cuando un cliente pague, el pedido se confirma solo.', 'firux-pay-for-woocommerce' )
							/* translators: %s: hace cuánto llegó el último aviso. */
							: esc_html( sprintf( __( 'El último aviso de pago llegó hace %s.', 'firux-pay-for-woocommerce' ), human_time_diff( (int) $datos['ultimo_aviso'] ) ) );
						?>
					</p>
					<p class="firux-pay-caja__botones">
						<?php if ( ! Firux_Pay_WC_Credenciales::es_real() ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( $conectar ); ?>"><?php esc_html_e( 'Pasar a cobros reales', 'firux-pay-for-woocommerce' ); ?></a>
						<?php endif; ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=firux_pay_wc_desconectar' ), 'firux_pay_wc_desconectar' ) ); ?>"
							onclick="return confirm('<?php echo esc_js( __( '¿Desconectar la tienda de Firux Pay? Bre-B deja de salir en el checkout hasta que la vuelvas a conectar.', 'firux-pay-for-woocommerce' ) ); ?>');">
							<?php esc_html_e( 'Desconectar', 'firux-pay-for-woocommerce' ); ?>
						</a>
					</p>
				<?php elseif ( ! empty( $datos['revocada'] ) ) : ?>
					<p class="firux-pay-caja__titulo"><?php esc_html_e( 'Tu tienda se desconectó de Firux Pay', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay-caja__nota"><?php esc_html_e( 'La desconectaron desde el panel de Firux Pay. Mientras tanto, Bre-B no sale en el checkout.', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay-caja__botones"><a class="button button-primary button-hero" href="<?php echo esc_url( $conectar ); ?>"><?php esc_html_e( 'Conectar con Firux Pay', 'firux-pay-for-woocommerce' ); ?></a></p>
				<?php else : ?>
					<p class="firux-pay-caja__titulo"><?php esc_html_e( 'Conecta tu tienda con Firux Pay', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay-caja__nota"><?php esc_html_e( 'Entras a tu cuenta de Firux Pay, autorizas y listo. Si todavía no tienes cuenta, la creas en el camino. Los pagos llegan a tu cuenta de Firux Pay.', 'firux-pay-for-woocommerce' ); ?></p>
					<p class="firux-pay-caja__botones">
						<a class="button button-primary button-hero" href="<?php echo esc_url( $conectar ); ?>"><?php esc_html_e( 'Conectar con Firux Pay', 'firux-pay-for-woocommerce' ); ?></a>
						<a class="firux-pay-caja__enlace" href="<?php echo esc_url( add_query_arg( 'ambiente', 'test', $conectar ) ); ?>"><?php esc_html_e( 'Conectar en modo de pruebas', 'firux-pay-for-woocommerce' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Muestra el resultado de conectar o desconectar, y avisa si la tienda quedó desconectada.
	 */
	public static function avisos() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$clave = 'firux_pay_wc_aviso_' . get_current_user_id();
		$aviso = get_transient( $clave );
		if ( is_array( $aviso ) ) {
			delete_transient( $clave );
			$clase = 'listo' === $aviso['tipo'] ? 'notice-success' : ( 'error' === $aviso['tipo'] ? 'notice-error' : 'notice-info' );
			printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $clase ), esc_html( $aviso['texto'] ) );
		}

		$datos = Firux_Pay_WC_Credenciales::datos();
		if ( ! empty( $datos['revocada'] ) ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Firux Pay: tu tienda se desconectó y Bre-B no sale en el checkout.', 'firux-pay-for-woocommerce' ),
				esc_url( self::url_de_ajustes() ),
				esc_html__( 'Conéctala otra vez', 'firux-pay-for-woocommerce' )
			);
		}
	}

	/**
	 * Los estilos de la caja, solo en los ajustes de WooCommerce.
	 *
	 * @param string $pantalla La pantalla del panel.
	 */
	public static function estilos( $pantalla ) {
		if ( 'woocommerce_page_wc-settings' !== $pantalla ) {
			return;
		}
		wp_enqueue_style( 'firux-pay-wc-admin', FIRUX_PAY_WC_URL . 'assets/css/admin.css', array(), FIRUX_PAY_WC_VERSION );
	}

	/**
	 * Solo quien maneja la tienda, con el nonce de la acción.
	 *
	 * @param string $accion La acción del nonce.
	 */
	private static function exigir_permiso( $accion ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para conectar la tienda.', 'firux-pay-for-woocommerce' ), 403 );
		}
		check_admin_referer( $accion );
	}

	/**
	 * Vuelve a los ajustes con un aviso.
	 *
	 * @param string $tipo listo, aviso o error.
	 * @param string $texto El aviso.
	 */
	private static function volver( $tipo, $texto ) {
		set_transient(
			'firux_pay_wc_aviso_' . get_current_user_id(),
			array(
				'tipo'  => $tipo,
				'texto' => $texto,
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url_de_ajustes() );
		exit;
	}

	/**
	 * Base64 para URL, sin relleno (como pide PKCE).
	 *
	 * @param string $bytes Los bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE (RFC 7636) usa base64url.
	}
}
