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
		if ( Payments::is_pending( $order ) ) {
			// Se analizó a mano sin un pago confirmado: aprobarlo no lo da por pagado.
			if ( \CSFW\Status::APPROVED === $group && $order->is_paid() && self::moved_from_hold( $order ) ) {
				$order->update_status( 'on-hold', __( 'Payway: el pedido vuelve a "En espera" porque el pago todavía no se confirmó.', 'payway-woocommerce' ) );
			}
			return;
		}
		if ( Payments::AUTHORIZED !== ( Payments::details( $order )['state'] ?? '' ) || ! in_array( $group, array( \CSFW\Status::APPROVED, \CSFW\Status::REJECTED ), true ) ) {
			return;
		}
		$due = Payments::due( $order );
		if ( Payments::CAPTURED === $due ) {
			Payments::capture( $order->get_id() );
		} elseif ( Payments::VOIDED === $due ) {
			Payments::void( $order->get_id() );
		} else {
			$order->add_order_note( __( 'Payway: la autorización no se cobró ni se anuló, porque alguien cambió el estado del pedido durante el análisis. Pásalo a "Procesando" para cobrar o cancélalo para anular.', 'payway-woocommerce' ) );
		}
	}

	/** Lo que una decisión ya aplicada pide hacer con una autorización: cobrar, anular o nada. */
	public static function due( \WC_Order $order ) {
		if ( ! class_exists( '\CSFW\Options' ) || \CSFW\Options::is_passive() || ! Options::is_on( 'clearsale_capture', 'yes' ) || ! self::moved_from_hold( $order )
			|| \CSFW\Analysis::DONE !== $order->get_meta( \CSFW\Analysis::META_STATE ) ) {
			return '';
		}
		$group = \CSFW\Status::group( $order->get_meta( \CSFW\Analysis::META_CODE ) );
		if ( \CSFW\Status::REJECTED === $group ) {
			return Payments::VOIDED;
		}
		return \CSFW\Status::APPROVED === $group ? Payments::CAPTURED : '';
	}

	/** El pedido aprobado vuelve a "En espera" porque no se pudo cobrar: la aprobación sigue valiendo. */
	public static function keep_decision( \WC_Order $order ) {
		if ( Payments::CAPTURED === self::due( $order ) ) {
			$order->update_meta_data( \CSFW\Analysis::META_MANAGED, 'on-hold' );
			$order->save_meta_data();
		}
	}

	/** Cambia un pedido sin iniciar el análisis: todavía no hay un pago para analizar. */
	public static function without_analysis( callable $change ) {
		$listeners = array(
			array( 'woocommerce_order_status_changed', array( 'CSFW\Analysis', 'on_status' ), 3 ),
			array( 'woocommerce_before_order_object_save', array( 'CSFW\Analysis', 'ensure_task' ), 1 ),
		);
		$removed   = array();
		foreach ( $listeners as list( $hook, $listener, $count ) ) {
			$priority = has_action( $hook, $listener );
			if ( false !== $priority ) {
				remove_action( $hook, $listener, $priority );
				$removed[] = array( $hook, $listener, $priority, $count );
			}
		}
		try {
			$change();
		} finally {
			foreach ( $removed as $action ) {
				add_action( ...$action );
			}
		}
	}

	/** ClearSale ya analiza el pago actual, o no hay quien lo analice. */
	public static function has_analysis( \WC_Order $order ) {
		if ( ! self::is_active() ) {
			return true;
		}
		return '' !== (string) $order->get_meta( \CSFW\Analysis::META_STATE )
			&& ( ! $order->meta_exists( \CSFW\Analysis::META_TRANSACTION ) || $order->get_transaction_id() === $order->get_meta( \CSFW\Analysis::META_TRANSACTION ) );
	}

	/** Se confirmó un pago que estaba en duda: ahora sí hay algo para analizar, o una decisión para aplicar. */
	public static function on_confirmed( $order_id, $was_waiting ) {
		if ( ! self::is_active() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $was_waiting ) {
			\CSFW\Analysis::on_status( $order_id, 'pending', $order->get_status() );
		} elseif ( self::moved_from_hold( $order ) && ! $order->has_status( 'on-hold' ) && \CSFW\Analysis::DONE === $order->get_meta( \CSFW\Analysis::META_STATE ) ) {
			self::on_decision( $order, $order->get_meta( \CSFW\Analysis::META_CODE ) );
		}
	}

	/** El pedido estaba "En espera" y el estado actual lo puso ClearSale, no una persona. */
	public static function moved_from_hold( \WC_Order $order ) {
		return class_exists( '\CSFW\Analysis' )
			&& 'on-hold' === $order->get_meta( \CSFW\Analysis::META_PREVIOUS )
			&& $order->get_status() === $order->get_meta( \CSFW\Analysis::META_MANAGED );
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
