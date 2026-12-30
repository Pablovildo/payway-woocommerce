<?php
/**
 * Datos y acciones de Payway en la pantalla del pedido.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class OrderAdmin {

	public static function init() {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'panel' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_pwfw_capture', array( __CLASS__, 'capture' ) );
		add_action( 'woocommerce_order_action_pwfw_void', array( __CLASS__, 'void' ) );
		add_action( 'woocommerce_order_action_pwfw_check', array( __CLASS__, 'check' ) );
	}

	/** Por ejemplo: "Visa terminada en 4905, 3 cuotas". */
	public static function card_text( array $payment ) {
		return sprintf(
			/* translators: 1: tarjeta. 2: últimos cuatro dígitos. 3: cuotas. */
			_n( '%1$s terminada en %2$s, %3$d cuota', '%1$s terminada en %2$s, %3$d cuotas', $payment['installments'], 'payway-woocommerce' ),
			Cards::METHODS[ $payment['method_id'] ][0] ?? $payment['brand'],
			$payment['last4'],
			$payment['installments']
		);
	}

	public static function panel( $order ) {
		if ( Gateway::ID !== $order->get_payment_method() ) {
			return;
		}
		$payment = Payments::details( $order );
		$rows    = array();
		if ( Payments::is_pending( $order ) ) {
			$rows[ __( 'Estado', 'payway-woocommerce' ) ]     = __( 'Sin confirmar', 'payway-woocommerce' );
			$rows[ __( 'Referencia', 'payway-woocommerce' ) ] = $order->get_meta( Payments::META_PENDING )['reference'];
		} elseif ( $payment ) {
			$states = array(
				Payments::CAPTURED   => __( 'Cobrado', 'payway-woocommerce' ),
				/* translators: %s: fecha. */
				Payments::AUTHORIZED => sprintf( __( 'Autorizado sin cobrar, hasta el %s', 'payway-woocommerce' ), Payments::capture_limit( $order ) ),
				Payments::VOIDED     => __( 'Anulado', 'payway-woocommerce' ),
			);
			$rows   = array(
				__( 'Estado', 'payway-woocommerce' )       => $states[ $payment['state'] ] . ( Options::TEST === $payment['mode'] ? ' (' . __( 'pruebas', 'payway-woocommerce' ) . ')' : '' ),
				__( 'Tarjeta', 'payway-woocommerce' )      => self::card_text( $payment ),
				__( 'Devuelto', 'payway-woocommerce' )     => $payment['refunded'] ? html_entity_decode( wp_strip_all_tags( wc_price( $payment['refunded'] / 100, array( 'currency' => $order->get_currency() ) ) ) ) : '',
				__( 'Pago', 'payway-woocommerce' )         => $payment['id'],
				__( 'Referencia', 'payway-woocommerce' )   => $payment['reference'],
				__( 'Cupón', 'payway-woocommerce' )        => $payment['ticket'],
				__( 'Autorización', 'payway-woocommerce' ) => $payment['authorization'],
			);
		}
		if ( ! $rows ) {
			return;
		}
		echo '<div class="address"><p><strong>Payway</strong>';
		foreach ( array_filter( $rows ) as $label => $value ) {
			echo esc_html( $label . ': ' . $value ) . '<br>';
		}
		echo '</p></div>';
	}

	public static function actions( $actions, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : ( $GLOBALS['theorder'] ?? null );
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() ) {
			return $actions;
		}
		if ( Payments::is_pending( $order ) ) {
			$actions['pwfw_check'] = __( 'Payway: consultar el pago', 'payway-woocommerce' );
		} elseif ( Payments::AUTHORIZED === ( Payments::details( $order )['state'] ?? '' ) ) {
			$actions['pwfw_capture'] = __( 'Payway: cobrar la autorización', 'payway-woocommerce' );
			$actions['pwfw_void']    = __( 'Payway: anular la autorización y cancelar', 'payway-woocommerce' );
		}
		return $actions;
	}

	public static function capture( $order ) {
		Payments::capture( $order->get_id() );
	}

	public static function void( $order ) {
		if ( Payments::void( $order->get_id() ) ) {
			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		}
	}

	public static function check( $order ) {
		Payments::reconcile( $order->get_id() );
	}
}
