<?php
/**
 * Arranque del plugin.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot() {
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = Gateway::class;
				return $gateways;
			}
		);
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Blocks() );
			}
		);
		add_filter(
			'plugin_action_links_' . plugin_basename( PWFW_FILE ),
			static function ( $links ) {
				$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Gateway::ID );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Ajustes', 'payway-woocommerce' ) . '</a>' );
				return $links;
			}
		);
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( 'pwfw_daily' ) ) {
					wp_schedule_event( time() + MINUTE_IN_SECONDS, 'daily', 'pwfw_daily' );
				}
			}
		);

		// WooCommerce muestra todos los ajustes de una pasarela en su API: las claves privadas no deben salir.
		add_filter(
			'woocommerce_rest_prepare_payment_gateway',
			static function ( $response, $gateway ) {
				if ( Gateway::ID !== $gateway->id ) {
					return $response;
				}
				$data = $response->get_data();
				foreach ( array( Options::TEST, Options::LIVE ) as $mode ) {
					if ( isset( $data['settings'][ 'private_key_' . $mode ] ) ) {
						$data['settings'][ 'private_key_' . $mode ]['value'] = '';
					}
				}
				$response->set_data( $data );
				return $response;
			},
			10,
			2
		);

		Payments::init();
		CardData::init();
		ClearSale::init();
		OrderAdmin::init();
	}
}
