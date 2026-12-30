<?php
/**
 * Registro en WooCommerce > Estado > Registros. No recibe datos personales, de tarjeta ni claves.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Logger {

	public static function log( $level, $order_id, $message ) {
		wc_get_logger()->log( $level, "Pedido $order_id: $message", array( 'source' => 'payway' ) );
	}
}
