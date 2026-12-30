<?php
/**
 * Integración con el plugin Antifraude ClearSale para WooCommerce.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class ClearSale {

	public static function init() {
		add_filter( 'csfw_payment_data', array( __CLASS__, 'payment_data' ), 5, 2 );
		add_filter( 'csfw_legal_document', array( __CLASS__, 'document' ), 5, 2 );
		add_action( 'csfw_status_received', array( __CLASS__, 'on_decision' ), 10, 2 );
	}

	/** ClearSale está configurado y analiza los pedidos de esta pasarela. */
	public static function is_active() {
		return class_exists( '\CSFW\Options' ) && \CSFW\Options::is_ready() && in_array( Gateway::ID, \CSFW\Options::methods(), true );
	}

	/** Agrega la tarjeta al pago que recibe ClearSale. */
	public static function payment_data( $data, $order ) {
		$payment = Gateway::ID === $order->get_payment_method() ? Payments::details( $order ) : array();
		if ( ! $payment ) {
			return $data;
		}
		$card = CardData::get( $order );
		return array_filter(
			array(
				'Type'               => 1, // Tarjeta.
				'CardBin'            => $payment['bin'],
				'CardEndNumber'      => $payment['last4'],
				'CardType'           => Cards::clearsale_type( $payment['method_id'] ),
				'CardHolderName'     => $card['holder'] ?? '',
				'CardExpirationDate' => $card['expiry'] ?? '',
				'QtyInstallments'    => $payment['installments'],
				'Nsu'                => $payment['ticket'],
			)
		) + $data;
	}

	/** Si la tienda no pide el documento del comprador, se usa el del titular. */
	public static function document( $document, $order ) {
		if ( '' !== $document || Gateway::ID !== $order->get_payment_method() ) {
			return $document;
		}
		return CardData::get( $order )['document'] ?? '';
	}

	/** Cobra una autorización aprobada por ClearSale y anula una rechazada. */
	public static function on_decision( $order, $code ) {
		if ( Gateway::ID !== $order->get_payment_method() || ! Options::is_on( 'clearsale_capture', 'yes' ) || \CSFW\Options::is_passive() ) {
			return;
		}
		$group = \CSFW\Status::group( $code );
		if ( \CSFW\Status::APPROVED === $group ) {
			Payments::capture( $order->get_id() );
		} elseif ( \CSFW\Status::REJECTED === $group ) {
			Payments::void( $order->get_id() );
		}
	}

	/** Avisos para la pantalla de ajustes. */
	public static function status_text() {
		if ( ! class_exists( '\CSFW\Options' ) ) {
			return __( 'El plugin de ClearSale no está activo. La pasarela funciona igual y no guarda titular, documento ni vencimiento.', 'payway-woocommerce' );
		}
		if ( ! \CSFW\Options::is_ready() ) {
			return __( 'Falta activar o configurar ClearSale en WooCommerce > Ajustes > Integración.', 'payway-woocommerce' );
		}
		if ( ! self::is_active() ) {
			return __( 'Falta elegir esta pasarela en "Medios de pago a analizar" de los ajustes de ClearSale.', 'payway-woocommerce' );
		}
		$text = __( 'ClearSale analiza los pedidos de esta pasarela.', 'payway-woocommerce' );
		if ( ! in_array( 'on-hold', (array) \CSFW\Options::get( 'send_statuses', array() ), true ) ) {
			$text .= ' ' . __( 'Si tu comercio opera en dos pasos, agrega "En espera" a los estados que inician el análisis: así ClearSale decide antes del cobro.', 'payway-woocommerce' );
		}
		return $text;
	}
}
