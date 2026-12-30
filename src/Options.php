<?php
/**
 * Acceso a los ajustes. Las claves también pueden definirse en wp-config.php.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Options {

	const TEST = 'test';
	const LIVE = 'live';

	public static function get( $key, $default = '' ) {
		$settings = (array) get_option( 'woocommerce_' . Gateway::ID . '_settings', array() );
		return isset( $settings[ $key ] ) && '' !== $settings[ $key ] ? $settings[ $key ] : $default;
	}

	public static function is_on( $key, $default = 'no' ) {
		return 'yes' === self::get( $key, $default );
	}

	public static function mode() {
		return self::is_on( 'testmode', 'yes' ) ? self::TEST : self::LIVE;
	}

	/** Clave "public" o "private" de un ambiente. */
	public static function key( $type, $mode ) {
		$constant = self::constant( $type . '_key_' . $mode );
		return trim( defined( $constant ) ? (string) constant( $constant ) : (string) self::get( $type . '_key_' . $mode ) );
	}

	/** Por ejemplo, PWFW_PRIVATE_KEY_LIVE. */
	public static function constant( $field ) {
		return 'PWFW_' . strtoupper( $field );
	}

	public static function is_ready() {
		return '' !== self::key( 'public', self::mode() ) && '' !== self::key( 'private', self::mode() );
	}
}
