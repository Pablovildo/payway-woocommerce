<?php
/**
 * Página de pago de bloques.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

	/** @var string */
	protected $name = Gateway::ID;

	/** @var Gateway|null */
	private $gateway;

	public function initialize() {
		$gateways      = WC()->payment_gateways()->payment_gateways();
		$this->gateway = $gateways[ Gateway::ID ] ?? null;
	}

	public function is_active() {
		return $this->gateway && $this->gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		Gateway::register_assets();
		wp_enqueue_style( 'pwfw-form' );
		return array( 'pwfw-blocks' );
	}

	public function get_payment_method_data() {
		return Gateway::script_data() + array(
			'title'       => $this->gateway->get_title(),
			'description' => $this->gateway->get_description(),
			'supports'    => array( 'products' ),
		);
	}
}
