<?php
/**
 * Plugin Name:          Payway para WooCommerce
 * Plugin URI:           https://github.com/Pablovildo/payway-woocommerce
 * Description:          Cobra con tarjeta en Argentina con Payway (ex Decidir) y entrega a ClearSale los datos que necesita el análisis de fraude. Plugin independiente, no oficial.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          payway-woocommerce
 *
 * @package PWFW
 */

defined( 'ABSPATH' ) || exit;

define( 'PWFW_VERSION', '0.1.0' );
define( 'PWFW_FILE', __FILE__ );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'PWFW\\' ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, 5 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PWFW_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PWFW_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			\PWFW\Plugin::boot();
		}
	}
);

// Las consultas de pagos sin confirmar se conservan: al reactivar el plugin, continúan.
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'pwfw_daily' );
	}
);
