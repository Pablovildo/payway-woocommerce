<?php
/**
 * Datos del titular para el análisis de fraude.
 *
 * Titular, documento y vencimiento se guardan en el pedido solo si alguien los va a usar,
 * y se borran cuando ClearSale los recibe. El número completo y el código de seguridad nunca
 * llegan a la tienda.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class CardData {

	const META = '_pwfw_card';

	/** Días que se conservan los datos si el pedido no llega a ClearSale. */
	const MAX_DAYS = 7;

	public static function init() {
		add_action( 'csfw_order_submitted', array( __CLASS__, 'forget' ) );
		foreach ( array( 'failed', 'cancelled', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'forget' ) );
		}
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'forget' ) );
		add_action( 'pwfw_daily', array( __CLASS__, 'forget_old' ) );
		// La API de WooCommerce y sus avisos a otros sistemas muestran todos los metadatos del pedido.
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( __CLASS__, 'hide' ) );
	}

	/** Quita los datos del titular de las respuestas de la API. */
	public static function hide( $response ) {
		$data = $response->get_data();
		if ( ! empty( $data['meta_data'] ) ) {
			$data['meta_data'] = array_values(
				array_filter(
					$data['meta_data'],
					static function ( $meta ) {
						return self::META !== ( is_object( $meta ) ? $meta->key : ( $meta['key'] ?? '' ) );
					}
				)
			);
			$response->set_data( $data );
		}
		return $response;
	}

	private static function is_needed( \WC_Order $order ) {
		/**
		 * Decide si se guardan titular, documento y vencimiento. Otro sistema de análisis puede pedirlos.
		 *
		 * @param bool      $keep  Verdadero si ClearSale analiza los pedidos de esta pasarela.
		 * @param \WC_Order $order Pedido.
		 */
		return (bool) apply_filters( 'pwfw_keep_card_data', ClearSale::is_active(), $order );
	}

	/** Guarda lo que informó el navegador. No guarda el pedido. */
	public static function remember( \WC_Order $order, array $card ) {
		$order->delete_meta_data( self::META );
		if ( self::is_needed( $order ) ) {
			$order->update_meta_data( self::META, array_intersect_key( $card, array_flip( array( 'holder', 'document', 'expiry' ) ) ) );
		}
	}

	/**
	 * Reemplaza lo que informó el navegador por lo que registró Payway.
	 *
	 * @return array Primeros seis y últimos cuatro dígitos confirmados, si Payway los informa.
	 */
	public static function verify( \WC_Order $order, Api $api, $payment_id ) {
		$card = self::get( $order );
		if ( ! $card ) {
			return array();
		}
		try {
			$data = $api->get( $payment_id, true )['card_data'] ?? array();
		} catch ( ApiException $e ) {
			Logger::log( 'warning', $order->get_id(), 'no se pudieron confirmar los datos de la tarjeta. ' . $e->getMessage() );
			return array();
		}
		$holder = is_array( $data ) ? ( $data['card_holder'] ?? array() ) : array();
		if ( ! empty( $holder['name'] ) ) {
			$card['holder'] = sanitize_text_field( $holder['name'] );
		}
		if ( ! empty( $holder['identification']['number'] ) ) {
			$card['document'] = preg_replace( '/\D/', '', (string) $holder['identification']['number'] );
		}
		$order->update_meta_data( self::META, $card );
		return preg_match( '/^(\d{6})\D+(\d{4})$/', (string) ( $data['card_number'] ?? '' ), $match )
			? array(
				'bin'   => $match[1],
				'last4' => $match[2],
			)
			: array();
	}

	/** @return array holder, document y expiry (MM/AAAA). Vacío si ya se borró. */
	public static function get( \WC_Order $order ) {
		$card = $order->get_meta( self::META );
		return is_array( $card ) ? $card : array();
	}

	/** @param \WC_Order|int $order Pedido o su ID. */
	public static function forget( $order ) {
		$order = wc_get_order( $order );
		if ( ! $order || ! $order->meta_exists( self::META ) ) {
			return;
		}
		$order->delete_meta_data( self::META );
		$order->save_meta_data();
	}

	/** Pagos abandonados o que ClearSale nunca recibió. */
	public static function forget_old() {
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'type'         => 'shop_order',
				'status'       => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
				'date_created' => '<' . ( time() - self::MAX_DAYS * DAY_IN_SECONDS ),
				'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		array_map( array( __CLASS__, 'forget' ), $orders );
	}
}
