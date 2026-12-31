<?php
/**
 * Pasarela de WooCommerce.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

class Gateway extends \WC_Payment_Gateway {

	const ID = 'pwfw';

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Payway', 'payway-woocommerce' );
		$this->method_description = __( 'Tarjetas de crédito, débito y prepagas en Argentina. El número de la tarjeta viaja del navegador a Payway y nunca pasa por la tienda.', 'payway-woocommerce' );
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );

		if ( is_admin() ) {
			$this->init_form_fields();
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'save' ) );
		}
		$this->init_settings();
		$this->enabled     = Options::get( 'enabled', 'no' );
		$this->title       = Options::get( 'title', __( 'Tarjeta de crédito o débito', 'payway-woocommerce' ) );
		$this->description = Options::get( 'description' );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thank_you' ) );
	}

	public function init_form_fields() {
		$secret = 'pwfw_secret';

		$this->form_fields = array(
			'enabled'            => array(
				'title'   => __( 'Activar', 'payway-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Cobrar con Payway', 'payway-woocommerce' ),
				'default' => 'no',
			),
			'title'              => array(
				'title'   => __( 'Título', 'payway-woocommerce' ),
				'type'    => 'text',
				'default' => __( 'Tarjeta de crédito o débito', 'payway-woocommerce' ),
			),
			'description'        => array(
				'title'   => __( 'Descripción', 'payway-woocommerce' ),
				'type'    => 'text',
				'default' => '',
			),
			'testmode'           => array(
				'title'       => __( 'Ambiente', 'payway-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Usar el ambiente de pruebas', 'payway-woocommerce' ),
				'default'     => 'yes',
				'description' => __( 'En pruebas no se cobra dinero.', 'payway-woocommerce' ),
			),
			'public_key_test'    => array(
				'title' => __( 'Clave pública de pruebas', 'payway-woocommerce' ),
				'type'  => 'text',
			),
			'private_key_test'   => array(
				'title' => __( 'Clave privada de pruebas', 'payway-woocommerce' ),
				'type'  => $secret,
			),
			'public_key_live'    => array(
				'title' => __( 'Clave pública de producción', 'payway-woocommerce' ),
				'type'  => 'text',
			),
			'private_key_live'   => array(
				'title' => __( 'Clave privada de producción', 'payway-woocommerce' ),
				'type'  => $secret,
			),
			'establishment_name' => array(
				'title'             => __( 'Nombre en el resumen', 'payway-woocommerce' ),
				'type'              => 'text',
				'custom_attributes' => array( 'maxlength' => 25 ),
				'description'       => __( 'Opcional, hasta 25 caracteres. Es el nombre que ve el cliente en el resumen de su tarjeta.', 'payway-woocommerce' ),
			),
			'cards'              => array(
				'title'       => __( 'Tarjetas y cuotas', 'payway-woocommerce' ),
				'type'        => 'pwfw_cards',
				'default'     => Cards::DEFAULTS,
				'description' => __( 'Escribe los planes de cada tarjeta que tengas habilitada en Payway y deja vacías las demás. Ejemplo: "1, 3, 6:1.15" ofrece 1 y 3 cuotas sin recargo y 6 cuotas con 15 % de recargo. Si Payway te dio un código para un plan, escríbelo después de las cuotas: "3=13" envía el código 13 y muestra 3 cuotas.', 'payway-woocommerce' ),
			),
			'clearsale_capture'  => array(
				'title'       => __( 'ClearSale', 'payway-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'En dos pasos, cobrar cuando ClearSale aprueba y anular cuando rechaza', 'payway-woocommerce' ),
				'default'     => 'yes',
				'description' => ClearSale::status_text(),
			),
			'skip_cybersource'   => array(
				'title'       => __( 'Cybersource', 'payway-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Pedir a Payway que no use Cybersource en estos pagos', 'payway-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Solo si tu comercio tiene Cybersource activo y los pagos se rechazan con "cybersource_error". Este plugin no envía los datos que Cybersource exige.', 'payway-woocommerce' ),
			),
		);
	}

	/** Campo secreto: nunca imprime el valor guardado. */
	public function generate_pwfw_secret_html( $key, $data ) {
		$name     = $this->get_field_key( $key );
		$constant = Options::constant( $key );
		$fixed    = defined( $constant );
		if ( $fixed ) {
			/* translators: %s: nombre de la constante. */
			$hint = sprintf( __( 'Definida en wp-config.php (%s).', 'payway-woocommerce' ), $constant );
		} else {
			$hint = '' !== Options::get( $key ) ? __( 'Guardada. Déjala vacía para conservarla.', 'payway-woocommerce' ) : '';
		}
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $data['title'] ); ?></label></th>
			<td class="forminp">
				<input type="password" class="input-text regular-input" autocomplete="new-password" value=""
					id="<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" <?php disabled( $fixed ); ?>>
				<p class="description"><?php echo esc_html( $hint ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_pwfw_secret_field( $key, $value ) {
		$value = is_string( $value ) ? trim( sanitize_text_field( wp_unslash( $value ) ) ) : '';
		return '' !== $value ? $value : Options::get( $key );
	}

	/** Tabla de tarjetas: un campo de planes por cada una. */
	public function generate_pwfw_cards_html( $key, $data ) {
		$name  = $this->get_field_key( $key );
		$cards = (array) Options::get( $key, Cards::DEFAULTS );
		$types = array(
			Cards::CREDIT  => __( 'Crédito', 'payway-woocommerce' ),
			Cards::DEBIT   => __( 'Débito, solo 1 cuota', 'payway-woocommerce' ),
			Cards::PREPAID => __( 'Prepaga, solo 1 cuota', 'payway-woocommerce' ),
		);
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<p class="description"><?php echo esc_html( $data['description'] ); ?></p>
				<div style="max-height:26em;overflow:auto;max-width:46em">
				<table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Tarjeta', 'payway-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Tipo', 'payway-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'ID de Payway', 'payway-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Planes', 'payway-woocommerce' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( Cards::METHODS as $id => $method ) : ?>
						<tr>
							<td><label for="<?php echo esc_attr( "$name-$id" ); ?>"><?php echo esc_html( $method[0] ); ?></label></td>
							<td><?php echo esc_html( $types[ $method[2] ] ); ?></td>
							<td><?php echo (int) $id; ?></td>
							<td><input type="text" id="<?php echo esc_attr( "$name-$id" ); ?>" name="<?php echo esc_attr( "{$name}[$id]" ); ?>" value="<?php echo esc_attr( $cards[ $id ] ?? '' ); ?>"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/** Un plan mal escrito no se guarda: queda el anterior. */
	public function validate_pwfw_cards_field( $key, $value ) {
		$previous = (array) Options::get( $key, Cards::DEFAULTS );
		$cards    = array();
		foreach ( Cards::METHODS as $id => $method ) {
			$text = is_array( $value ) && isset( $value[ $id ] ) && is_string( $value[ $id ] ) ? trim( sanitize_text_field( wp_unslash( $value[ $id ] ) ) ) : '';
			if ( '' === $text ) {
				continue;
			}
			if ( null === Cards::parse( $text, $method[2] ) ) {
				/* translators: %s: nombre de la tarjeta. */
				\WC_Admin_Settings::add_error( sprintf( __( 'Payway: los planes de %s no son válidos. Se conservaron los anteriores.', 'payway-woocommerce' ), $method[0] ) );
				$text = $previous[ $id ] ?? '';
			}
			if ( '' !== $text ) {
				$cards[ $id ] = $text;
			}
		}
		return $cards;
	}

	/** Guarda y comprueba las claves. */
	public function save() {
		$this->process_admin_options();
		if ( ! Options::is_ready() ) {
			\WC_Admin_Settings::add_error( __( 'Payway: completa las claves del ambiente elegido.', 'payway-woocommerce' ) );
			return;
		}
		try {
			( new Api() )->check();
			\WC_Admin_Settings::add_message( __( 'Payway: conexión correcta.', 'payway-woocommerce' ) );
		} catch ( ApiException $e ) {
			\WC_Admin_Settings::add_error( __( 'Payway: no se pudo comprobar la conexión.', 'payway-woocommerce' ) . ' ' . $e->getMessage() );
		}
	}

	public function is_available() {
		$is_safe = Options::TEST === Options::mode() || is_ssl() || wc_site_is_https();
		return parent::is_available() && Options::is_ready() && $is_safe && 'ARS' === get_woocommerce_currency() && Cards::enabled();
	}

	/** Datos que usa el formulario. Solo incluye la clave pública. */
	public static function script_data() {
		$cards = array();
		foreach ( Cards::enabled() as $id => $card ) {
			$cards[] = array(
				'id'      => $id,
				'name'    => $card['name'],
				'network' => $card['network'],
				'plans'   => array_values( $card['plans'] ),
			);
		}
		$locale = implode( '-', array_slice( explode( '_', get_locale() ), 0, 2 ) );
		return array(
			'url'      => Api::URLS[ Options::mode() ] . '/tokens',
			'key'      => Options::key( 'public', Options::mode() ),
			'cards'    => $cards,
			'currency' => get_woocommerce_currency(),
			'locale'   => $locale,
			'decimals' => wc_get_price_decimals(),
			'test'     => Options::TEST === Options::mode(),
			'text'     => array(
				'number'      => __( 'Número de la tarjeta', 'payway-woocommerce' ),
				'holder'      => __( 'Nombre como figura en la tarjeta', 'payway-woocommerce' ),
				'expiry'      => __( 'Vencimiento (MM/AA)', 'payway-woocommerce' ),
				'cvv'         => __( 'Código de seguridad', 'payway-woocommerce' ),
				'document'    => __( 'DNI del titular', 'payway-woocommerce' ),
				'card'        => __( 'Tarjeta', 'payway-woocommerce' ),
				'plan'        => __( 'Cuotas', 'payway-woocommerce' ),
				'choose'      => __( 'Elige una opción', 'payway-woocommerce' ),
				'one'         => __( '1 pago de {amount}', 'payway-woocommerce' ),
				'many'        => __( '{count} cuotas de {amount} (total {total})', 'payway-woocommerce' ),
				'testmode'    => __( 'Ambiente de pruebas: no se cobra dinero.', 'payway-woocommerce' ),
				'e_number'    => __( 'Revisa el número de la tarjeta.', 'payway-woocommerce' ),
				'e_network'   => __( 'No aceptamos esa tarjeta. Usa otra.', 'payway-woocommerce' ),
				'e_holder'    => __( 'Escribe el nombre como figura en la tarjeta.', 'payway-woocommerce' ),
				'e_expiry'    => __( 'Revisa el vencimiento de la tarjeta.', 'payway-woocommerce' ),
				'e_cvv'       => __( 'Revisa el código de seguridad.', 'payway-woocommerce' ),
				'e_document'  => __( 'Revisa el DNI del titular.', 'payway-woocommerce' ),
				'e_card'      => __( 'Elige el tipo de tarjeta.', 'payway-woocommerce' ),
				'e_plan'      => __( 'Elige la cantidad de cuotas.', 'payway-woocommerce' ),
				'e_data'      => __( 'Payway no aceptó los datos de la tarjeta. Revísalos.', 'payway-woocommerce' ),
				'e_connect'   => __( 'No pudimos conectar con Payway. No se cobró. Vuelve a intentar.', 'payway-woocommerce' ),
			),
		);
	}

	/** Registra el formulario común a las dos páginas de pago. */
	public static function register_assets() {
		$url = plugins_url( 'assets/', PWFW_FILE );
		wp_register_style( 'pwfw-form', $url . 'form.css', array(), PWFW_VERSION );
		wp_register_script( 'pwfw-form', $url . 'form.js', array(), PWFW_VERSION, true );
		wp_register_script( 'pwfw-classic', $url . 'classic.js', array( 'jquery', 'pwfw-form' ), PWFW_VERSION, true );
		wp_register_script( 'pwfw-blocks', $url . 'blocks.js', array( 'pwfw-form', 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ), PWFW_VERSION, true );
	}

	public function enqueue() {
		if ( ! ( is_checkout() || is_checkout_pay_page() ) || ! $this->is_available() ) {
			return;
		}
		self::register_assets();
		wp_enqueue_style( 'pwfw-form' );
		wp_enqueue_script( 'pwfw-classic' );
		wp_add_inline_script( 'pwfw-classic', 'window.pwfwData = ' . wp_json_encode( self::script_data() ) . ';', 'before' );
	}

	/** El formulario se arma en el navegador: los campos de la tarjeta no tienen nombre y no se envían a la tienda. */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( $this->description ) );
		}
		$order = is_checkout_pay_page() ? wc_get_order( absint( get_query_var( 'order-pay' ) ) ) : null;
		$total = $order ? $order->get_total() : ( WC()->cart ? WC()->cart->get_total( 'edit' ) : 0 );
		echo '<div class="pwfw-slot" data-total="' . esc_attr( (string) $total ) . '"><noscript>' . esc_html__( 'Activa JavaScript para pagar con tarjeta.', 'payway-woocommerce' ) . '</noscript></div>';
	}

	/** Valida lo que llega del navegador. */
	private static function posted() {
		$data = array();
		foreach ( array( 'token', 'bin', 'last4', 'holder', 'document', 'month', 'year', 'card', 'plan' ) as $key ) {
			// WooCommerce ya verificó el nonce del pago.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$value        = $_POST[ 'pwfw_' . $key ] ?? '';
			$data[ $key ] = is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : '';
		}
		$cards = Cards::enabled();
		$card  = $cards[ (int) $data['card'] ] ?? null;
		$plan  = $card['plans'][ (int) $data['plan'] ] ?? null;
		$valid = preg_match( '/^[A-Za-z0-9-]{8,36}$/', $data['token'] ) && preg_match( '/^\d{6}$/', $data['bin'] ) && preg_match( '/^\d{4}$/', $data['last4'] )
			&& preg_match( '/^\d{6,11}$/', $data['document'] ) && preg_match( '/^(0[1-9]|1[0-2])$/', $data['month'] ) && preg_match( '/^\d{2}$/', $data['year'] );
		if ( ! $valid || ! $plan ) {
			throw new \Exception( esc_html__( 'Faltan datos de la tarjeta. Complétalos y vuelve a intentar.', 'payway-woocommerce' ) );
		}
		// Un número de tarjeta escrito por error en el nombre no se guarda.
		$holder = strlen( preg_replace( '/\D/', '', $data['holder'] ) ) > 6 ? '' : mb_substr( $data['holder'], 0, 100 );
		return array(
			array(
				'token'     => $data['token'],
				'bin'       => $data['bin'],
				'last4'     => $data['last4'],
				'holder'    => $holder,
				'document'  => $data['document'],
				'expiry'    => $data['month'] . '/20' . $data['year'],
				'method_id' => (int) $data['card'],
			),
			$plan,
		);
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		try {
			list( $card, $plan ) = self::posted();
			if ( 'ARS' !== $order->get_currency() ) {
				throw new \Exception( esc_html__( 'Payway solo cobra pedidos en pesos argentinos.', 'payway-woocommerce' ) );
			}
			Payments::charge( $order_id, $card, $plan );
		} catch ( \Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return Payments::refund( $order_id, (float) $amount );
	}

	public function can_refund_order( $order ) {
		return $order && parent::can_refund_order( $order ) && in_array( Payments::details( $order )['state'] ?? '', array( Payments::CAPTURED, Payments::AUTHORIZED ), true );
	}

	public function thank_you( $order_id ) {
		$order   = wc_get_order( $order_id );
		$payment = $order ? Payments::details( $order ) : array();
		if ( $order && Payments::is_pending( $order ) ) {
			$text = __( 'Estamos confirmando tu pago con Payway. Te avisaremos por correo. No hace falta que pagues de nuevo.', 'payway-woocommerce' );
		} elseif ( $payment ) {
			$text = OrderAdmin::card_text( $payment );
		} else {
			return;
		}
		echo '<p class="pwfw-result">' . esc_html( $text ) . '</p>';
	}
}
