<?php
/**
 * Textos para el cliente y para el comercio según la respuesta de Payway.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Messages {

	/** Motivos de rechazo de la tabla oficial, agrupados por lo que puede hacer el cliente. */
	const REASONS = array(
		'call'         => array( 1, 2, 7, 60, 76 ),
		'invalid'      => array( 8, 14, 39, 49, 56 ),
		'expired'      => array( 33, 54 ),
		'funds'        => array( 51 ),
		'limit'        => array( 61, 65 ),
		'installments' => array( 45, 46, 47, 48 ),
		'retry'        => array( 28, 68, 91, 96 ),
	);

	/** Mensaje de un pago rechazado. */
	public static function for_rejection( array $payment ) {
		$id    = (int) ( $payment['status_details']['error']['reason']['id'] ?? 0 );
		$texts = array(
			'call'         => __( 'El banco pide que autorices la compra. Comunícate con el emisor de tu tarjeta y vuelve a intentar.', 'payway-woocommerce' ),
			'invalid'      => __( 'Los datos no corresponden a una tarjeta válida. Revísalos y vuelve a intentar.', 'payway-woocommerce' ),
			'expired'      => __( 'La tarjeta está vencida. Usa otra.', 'payway-woocommerce' ),
			'funds'        => __( 'La tarjeta no tiene fondos suficientes. Usa otra.', 'payway-woocommerce' ),
			'limit'        => __( 'La compra supera el límite de la tarjeta. Usa otra o comunícate con el emisor.', 'payway-woocommerce' ),
			'installments' => __( 'La tarjeta no permite esa cantidad de cuotas. Elige otra.', 'payway-woocommerce' ),
			'retry'        => __( 'El banco no responde en este momento. No se cobró. Vuelve a intentar en unos minutos.', 'payway-woocommerce' ),
		);
		foreach ( self::REASONS as $group => $ids ) {
			if ( in_array( $id, $ids, true ) ) {
				return $texts[ $group ];
			}
		}
		return __( 'El pago fue rechazado. Usa otra tarjeta o comunícate con el emisor.', 'payway-woocommerce' );
	}

	/** Mensaje de un pago que Payway no llegó a procesar. */
	public static function for_error( ApiException $e ) {
		if ( 'bin' === $e->param() || 'payment_method_id' === $e->param() ) {
			return __( 'El número no corresponde a la tarjeta elegida. Revisa si es de crédito o de débito.', 'payway-woocommerce' );
		}
		if ( 'token' === $e->param() ) {
			return __( 'Los datos de la tarjeta vencieron por seguridad. Vuelve a intentar.', 'payway-woocommerce' );
		}
		return __( 'No pudimos procesar el pago. No se cobró. Vuelve a intentar o usa otro medio de pago.', 'payway-woocommerce' );
	}

	/** Motivo para las notas del pedido. */
	public static function detail( array $payment ) {
		$error  = $payment['status_details']['error'] ?? array();
		$reason = is_array( $error ) ? (array) ( $error['reason'] ?? array() ) : array();
		$text   = array_filter( array( $error['type'] ?? '', $reason['id'] ?? '', $reason['description'] ?? '', $reason['additional_description'] ?? '' ), 'is_scalar' );
		$text   = sanitize_text_field( implode( ' ', array_map( 'strval', $text ) ) );
		if ( 'cybersource_error' === ( $error['type'] ?? '' ) ) {
			$text .= '. ' . __( 'Tu comercio tiene Cybersource activo en Payway: revisa la opción "Cybersource" en los ajustes.', 'payway-woocommerce' );
		}
		return $text;
	}
}
