<?php
/**
 * Borra los ajustes y los datos personales de tarjeta. El detalle del pago queda en cada pedido como historial.
 *
 * @package PWFW
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$pwfw_sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
foreach ( $pwfw_sites as $pwfw_site ) {
	if ( is_multisite() ) {
		switch_to_blog( $pwfw_site );
	}
	delete_option( 'woocommerce_pwfw_settings' );
	wp_clear_scheduled_hook( 'pwfw_daily' );

	// El pedido puede estar en las tablas de WooCommerce o en las de WordPress.
	foreach ( array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ) as $pwfw_table ) {
		// phpcs:disable WordPress.DB
		if ( $pwfw_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $pwfw_table ) ) ) ) {
			$wpdb->query( "DELETE FROM `$pwfw_table` WHERE meta_key = '_pwfw_card'" );
		}
		// phpcs:enable
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
