<?php
/**
 * Ciclo del pago: cobrar, confirmar, capturar, anular y devolver.
 *
 * Antes de cobrar se anota una referencia única. Si la respuesta se pierde, el pago se busca
 * por esa referencia: nunca se cobra de nuevo sin saber qué pasó con el intento anterior.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Payments {

	/** Pago aprobado o autorizado. No contiene datos personales. */
	const META = '_pwfw_payment';

	/** Intento sin resultado conocido. */
	const META_PENDING = '_pwfw_pending';

	const META_FEE = '_pwfw_fee';

	/** Total sin recargo y con recargo del último plan, en centavos. */
	const META_BASE = '_pwfw_base';


	const AUTHORIZED = 'authorized';
	const CAPTURED   = 'captured';
	const VOIDED     = 'voided';
	const REJECTED   = 'rejected';
	const PENDING    = 'pending';

	/** Estados de Payway para un pago cobrado y para uno anulado o devuelto por completo. */
	const PAID     = array( 'approved', 'accredited' );
	const RETURNED = array( 'annulled', 'refunded' );

	const HOOK_RECONCILE = 'pwfw_reconcile';

	/** Esperas entre consultas de un intento sin resultado, en minutos. */
	const RETRY_MINUTES = array( 2, 5, 15, 60, 180, 720, 1440 );

	/** Consultas sin encontrar el pago antes de darlo por no realizado: unos 20 minutos. */
	const NOT_FOUND_TRIES = 3;

	/** Payway permite capturar hasta 15 días corridos después de autorizar. */
	const CAPTURE_DAYS = 15;

	const LOCK_SECONDS = 120;

	/** @var array|null Pago recién confirmado: ID del pedido y si estaba en espera. */
	private static $confirmed = null;

	/** @var bool Esta operación ya es un reintento: no programa otro ciclo ni repite la nota. */
	private static $is_retry = false;

	public static function init() {
		add_action( self::HOOK_RECONCILE, array( __CLASS__, 'reconcile' ) );
		add_action( 'pwfw_daily', array( __CLASS__, 'recover' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'on_pay' ) );
	}

	/** @return array Detalle del pago o vacío. */
	public static function details( \WC_Order $order ) {
		$payment = $order->get_meta( self::META );
		return is_array( $payment ) ? $payment : array();
	}

	public static function is_pending( \WC_Order $order ) {
		return is_array( $order->get_meta( self::META_PENDING ) );
	}

	private static function state( \WC_Order $order ) {
		return self::details( $order )['state'] ?? '';
	}

	public static function cents( $amount ) {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Cobra un pedido.
	 *
	 * @param int   $order_id Pedido.
	 * @param array $card     token, bin, last4, holder, document, expiry y method_id.
	 * @param array $plan     count, code y rate.
	 * @return string Estado del pago: captured, authorized o pending.
	 * @throws \Exception Con un mensaje para el cliente.
	 */
	public static function charge( $order_id, array $card, array $plan ) {
		if ( ! self::lock( $order_id ) ) {
			throw new \Exception( esc_html__( 'Ya estamos procesando el pago de este pedido. Espera unos segundos.', 'payway-woocommerce' ) );
		}
		try {
			return self::charge_locked( self::reload( $order_id ), $card, $plan );
		} finally {
			self::unlock( $order_id );
		}
	}

	private static function charge_locked( \WC_Order $order, array $card, array $plan ) {
		$order_id = $order->get_id();
		$state    = self::settle_previous( $order );
		if ( '' !== $state ) {
			return $state;
		}

		$old = $order->get_transaction_id();
		if ( $order->has_status( array( 'pending', 'failed' ) ) || ( self::VOIDED === self::state( $order ) && ! self::is_replaced( $order ) ) ) {
			// La transacción y la fecha de un pago que ya no vale no deben parecer otro pago.
			if ( '' !== $old && (string) ( self::details( $order )['id'] ?? '' ) !== $old ) {
				/* translators: %s: transacción. */
				$order->add_order_note( sprintf( __( 'Payway: empieza un pago nuevo. La transacción anterior del pedido era %s.', 'payway-woocommerce' ), $old ) );
			}
			$order->set_transaction_id( '' );
			$order->set_date_paid( null );
		}
		self::set_surcharge( $order, $plan );
		$api     = new Api();
		$pending = array(
			'reference' => 'WC' . $order_id . '-' . strtolower( wp_generate_password( 8, false ) ),
			'mode'      => Options::mode(),
			'time'      => time(),
			'cents'     => self::cents( $order->get_total() ),
			'method_id' => $card['method_id'],
			'bin'       => $card['bin'],
			'last4'     => $card['last4'],
			'count'     => $plan['count'],
			'code'      => $plan['code'],
			'rate'      => $plan['rate'],
		);
		CardData::remember( $order, $card );
		$order->update_meta_data( self::META_PENDING, $pending );
		$order->delete_meta_data( self::META );
		$order->save();
		// Si el proceso se corta durante el cobro, esta tarea averigua el resultado.
		self::schedule( $order_id, 0, 5 );

		try {
			$payment = $api->pay( self::request( $order, $card, $plan, $pending ) );
		} catch ( ApiException $e ) {
			Logger::log( 'error', $order_id, 'pago ' . $pending['reference'] . '. ' . $e->getMessage() );
			$order = self::reload( $order_id );
			if ( ! $e->is_uncertain() ) {
				self::fail( $order, $e->getMessage() );
				throw new \Exception( esc_html( Messages::for_error( $e ) ) );
			}
			$payment = self::look_up( $api, $pending['reference'] );
			if ( null === $payment ) {
				self::wait( $order );
				self::schedule( $order_id, 0 );
				return self::PENDING;
			}
		}

		$state = self::apply( $order, $payment );
		if ( self::PENDING === $state ) {
			self::schedule( $order_id, 0 );
		}
		if ( self::REJECTED === $state ) {
			throw new \Exception( esc_html( Messages::for_rejection( $payment ) ) );
		}
		return $state;
	}

	/**
	 * Resuelve lo que haya quedado de un intento anterior.
	 *
	 * @return string Estado si el pedido ya tiene un pago, o vacío si se puede cobrar.
	 * @throws \Exception Si todavía no se conoce el resultado.
	 */
	private static function settle_previous( \WC_Order $order ) {
		self::complete( $order );
		$state   = self::state( $order );
		$payment = self::details( $order );
		if ( self::CAPTURED === $state && ! $order->is_paid() ) {
			if ( $payment['refunded'] >= $payment['cents'] ) {
				throw new \Exception( esc_html__( 'El pago de este pedido ya fue devuelto. Haz un pedido nuevo.', 'payway-woocommerce' ) );
			}
			if ( $payment['refunded'] ) {
				throw new \Exception( esc_html__( 'Este pedido ya tiene un pago. No se cobró de nuevo: comunícate con la tienda.', 'payway-woocommerce' ) );
			}
		}
		if ( self::AUTHORIZED === $state && $order->has_status( array( 'pending', 'failed' ) ) ) {
			$status = self::current( new Api( $payment['mode'] ), $payment['id'] )['status'] ?? '';
			if ( '' === $status ) {
				throw new \Exception( esc_html__( 'Todavía estamos confirmando tu pago anterior. Espera unos minutos antes de volver a intentar.', 'payway-woocommerce' ) );
			}
			if ( in_array( $status, self::RETURNED, true ) ) {
				// Se había anulado, pero la respuesta no llegó: hay que cobrar de nuevo.
				$state            = self::VOIDED;
				$payment['state'] = $state;
				$order->update_meta_data( self::META, $payment );
				$order->save_meta_data();
			} else {
				self::finish( $order ); // La tarjeta sigue autorizada: el pedido vuelve a "En espera".
			}
		}
		if ( $order->is_paid() || in_array( $state, array( self::AUTHORIZED, self::CAPTURED ), true ) ) {
			return '' !== $state ? $state : self::CAPTURED;
		}
		$pending = $order->get_meta( self::META_PENDING );
		if ( ! is_array( $pending ) ) {
			return '';
		}
		$wait = __( 'Todavía estamos confirmando tu pago anterior. Espera unos minutos antes de volver a intentar.', 'payway-woocommerce' );
		try {
			$payment = ( new Api( $pending['mode'] ) )->find( $pending['reference'] );
		} catch ( ApiException $e ) {
			throw new \Exception( esc_html( $wait ) );
		}
		if ( null === $payment ) {
			if ( time() - $pending['time'] < self::LOCK_SECONDS ) {
				throw new \Exception( esc_html( $wait ) );
			}
			self::clear( $order );
			return '';
		}
		$state = self::apply( $order, $payment );
		return self::REJECTED === $state ? '' : $state;
	}

	/** Pedido de pago para la API. */
	private static function request( \WC_Order $order, array $card, array $plan, array $pending ) {
		$data = array(
			'site_transaction_id' => $pending['reference'],
			'token'               => $card['token'],
			'payment_method_id'   => $card['method_id'],
			'bin'                 => $card['bin'],
			'amount'              => $pending['cents'],
			'currency'            => $order->get_currency(),
			'installments'        => $plan['code'],
			'payment_type'        => 'single',
			'sub_payments'        => array(),
			'description'         => 'WooCommerce ' . $order->get_order_number(),
			'customer'            => array_filter(
				array(
					'id'         => $order->get_customer_id() ? (string) $order->get_customer_id() : 'guest-' . $order->get_id(),
					'email'      => $order->get_billing_email(),
					'ip_address' => $order->get_customer_ip_address(),
				)
			),
		);
		$name = Options::get( 'establishment_name' );
		if ( '' !== $name ) {
			$data['establishment_name'] = $name;
		}
		if ( Options::is_on( 'skip_cybersource' ) ) {
			$data['fraud_detection'] = array( 'send_to_cs' => false );
		}

		/**
		 * Permite completar el pago, por ejemplo con los datos de Cybersource.
		 *
		 * @param array     $data  Pedido de pago.
		 * @param \WC_Order $order Pedido.
		 */
		return (array) apply_filters( 'pwfw_payment_request', $data, $order );
	}

	/** Busca un pago cuya respuesta se perdió. */
	private static function look_up( Api $api, $reference ) {
		foreach ( array( 1, 3 ) as $seconds ) {
			sleep( $seconds );
			try {
				$payment = $api->find( $reference );
				if ( null !== $payment ) {
					return $payment;
				}
			} catch ( ApiException $e ) {
				continue;
			}
		}
		return null;
	}

	/** Anota el resultado en el pedido. */
	private static function apply( \WC_Order $order, array $payment ) {
		$order_id = $order->get_id();
		$order    = self::reload( $order_id ); // Pudo cambiar mientras Payway respondía: por ejemplo, otro pago.
		$pending = (array) $order->get_meta( self::META_PENDING );
		$status  = (string) ( $payment['status'] ?? '' );
		$states  = array(
			'approved'     => self::CAPTURED,
			'accredited'   => self::CAPTURED, // Aprobado y ya liquidado al comercio.
			'pre_approved' => self::AUTHORIZED,
			'rejected'     => self::REJECTED,
			'annulled'     => self::REJECTED,
			'refunded'     => self::REJECTED,
		);
		$state   = $states[ $status ] ?? self::PENDING;
		if ( self::PENDING === $state ) {
			self::wait( $order, $status );
			return $state;
		}
		if ( self::REJECTED === $state ) {
			/* translators: 1: estado. 2: motivo. */
			self::fail( $order, sprintf( __( 'Pago no aprobado (%1$s). %2$s', 'payway-woocommerce' ), $status, Messages::detail( $payment ) ) );
			return $state;
		}

		$id       = (string) $payment['id'];
		$is_other = Gateway::ID !== $order->get_payment_method();
		// Sin transacción y con este medio, alguien lo marcó como pagado a mano: este es su cobro.
		// Si está retenido por un análisis no figura como pagado, pero tiene la fecha o la transacción del otro pago.
		$has_other = '' !== $order->get_transaction_id();
		$is_paid   = $order->is_paid() || ( ! $order->has_status( array( 'pending', 'failed' ) ) && ( $order->get_date_paid() || ( $is_other && $has_other ) ) );
		if ( $is_paid && ( $is_other || $has_other ) ) {
			self::discard( $order, $state, $id, $pending['mode'] ?? null );
			return $state;
		}

		if ( $is_other ) {
			// El cliente eligió otro medio, pero pagó con este: así se puede capturar y devolver.
			$order->set_payment_method( Gateway::ID );
			$order->set_payment_method_title( 'Payway' );
		}
		$was_waiting = $order->has_status( 'on-hold' );
		$verified    = CardData::verify( $order, new Api( $pending['mode'] ?? null ), $id );
		$details     = $payment['status_details'] ?? array();
		$order->update_meta_data(
			self::META,
			array(
				'id'            => $id,
				'state'         => $state,
				'mode'          => $pending['mode'] ?? Options::mode(),
				'reference'     => $payment['site_transaction_id'] ?? '',
				'cents'         => (int) $payment['amount'],
				'refunded'      => 0,
				// Devoluciones de un pago anterior del mismo pedido: no son de este.
				'returned'      => self::cents( $order->get_total_refunded() ),
				'method_id'     => (int) $payment['payment_method_id'],
				'brand'         => sanitize_text_field( $payment['card_brand'] ?? '' ),
				'bin'           => $verified['bin'] ?? (string) ( $payment['bin'] ?? '' ),
				'last4'         => $verified['last4'] ?? ( $pending['last4'] ?? '' ),
				// La cantidad real de cuotas: el código de Payway puede ser otro número.
				'installments'  => (int) ( $pending['count'] ?? $payment['installments'] ),
				'rate'          => (float) ( $pending['rate'] ?? 1 ),
				'ticket'        => sanitize_text_field( $details['ticket'] ?? '' ),
				'authorization' => sanitize_text_field( $details['card_authorization_code'] ?? '' ),
				'time'          => time(),
			)
		);
		$order->delete_meta_data( '_pwfw_tries' );
		$order->set_transaction_id( $id );
		// Los datos se guardan antes de avisar que el pedido está pago: otros plugins los leen en ese momento.
		$order->save();
		$order = self::reload( $order_id );
		if ( self::is_replaced( $order ) ) {
			self::discard( $order, $state, $id, $pending['mode'] ?? null ); // Otra pasarela cobró en este mismo momento.
			return $state;
		}

		self::finish( $order );
		self::$confirmed = array( $order_id, $was_waiting ); // Lo que falta lo hace unlock().
		return $state;
	}

	/**
	 * Pasa el pedido al estado que corresponde a un pago ya anotado y cierra el intento.
	 *
	 * El intento se cierra al final: si el proceso se corta antes, la tarea lo completa.
	 */
	private static function finish( \WC_Order $order ) {
		$payment = self::details( $order );
		$id      = $payment['id'];
		if ( ( $payment['rate'] ?? 1 ) > 1 && ! self::has_surcharge( $order ) && self::cents( $order->get_total() ) !== (int) $payment['cents'] ) {
			// WooCommerce rehace el pedido cuando el cliente reintenta: el recargo que sí se cobró vuelve a su lugar.
			self::set_surcharge(
				$order,
				array(
					'count' => $payment['installments'],
					'rate'  => $payment['rate'],
				)
			);
			$order->save();
		}
		if ( self::due_cents( $order ) !== (int) $payment['cents'] - (int) $payment['refunded'] ) {
			$order->add_order_note( __( 'Payway: el importe cobrado no coincide con el total actual del pedido. Revísalo.', 'payway-woocommerce' ) );
		}
		$is_closed = $order->has_status( array( 'cancelled', 'refunded' ) );
		if ( self::AUTHORIZED === self::state( $order ) && $is_closed ) {
			/* translators: %s: ID del pago. */
			$order->add_order_note( sprintf( __( 'Payway: el pago %s quedó autorizado después de cancelar el pedido. Se anulará.', 'payway-woocommerce' ), $id ) );
		} elseif ( self::AUTHORIZED === self::state( $order ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
					/* translators: 1: ID del pago. 2: fecha. */
					__( 'Payway: pago %1$s autorizado, todavía sin cobrar. Hay tiempo hasta el %2$s.', 'payway-woocommerce' ),
					$id,
					self::capture_limit( $order )
				)
			);
		} else {
			/* translators: %s: ID del pago. */
			$order->add_order_note( sprintf( __( 'Payway: pago %s aprobado.', 'payway-woocommerce' ), $id ) );
			if ( $is_closed ) {
				self::warn_closed( $order );
			}
			$order->payment_complete( $id );
		}
		$order->delete_meta_data( self::META_PENDING );
		$order->save_meta_data();
	}

	/** Otra pasarela registró su pago después de este. */
	private static function is_replaced( \WC_Order $order ) {
		$id = (string) ( self::details( $order )['id'] ?? '' );
		return '' !== $id && ! in_array( $order->get_transaction_id(), array( '', $id ), true );
	}

	/** El pedido ya está pagado por otro medio: anula esta autorización o avisa que hay que devolver el cobro. */
	private static function discard( \WC_Order $order, $state, $id, $mode ) {
		$order->delete_meta_data( self::META_PENDING );
		$order->delete_meta_data( self::META );
		$order->save_meta_data();
		as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order->get_id() ), 'pwfw' );
		if ( self::AUTHORIZED === $state && self::release( new Api( $mode ), $id ) ) {
			/* translators: %s: ID del pago. */
			$order->add_order_note( sprintf( __( 'Payway: el pago %s también se autorizó, pero el pedido ya estaba pagado por otro medio. Se anuló y no se cobró.', 'payway-woocommerce' ), $id ) );
			return;
		}
		/* translators: %s: ID del pago. */
		$order->add_order_note( sprintf( __( 'Payway: ATENCIÓN, el pago %s también se aprobó, pero el pedido ya estaba pagado por otro medio. Devuélvelo desde el panel de Payway.', 'payway-woocommerce' ), $id ) );
	}

	/** Centavos del pedido sin las devoluciones de este pago. */
	private static function due_cents( \WC_Order $order ) {
		return self::cents( $order->get_total() - $order->get_total_refunded() ) + (int) ( self::details( $order )['returned'] ?? 0 );
	}

	private static function warn_closed( \WC_Order $order ) {
		$order->add_order_note( __( 'Payway: ATENCIÓN, el pedido estaba cancelado o reembolsado, pero el pago se cobró. Prepáralo o devuelve el dinero.', 'payway-woocommerce' ) );
	}

	/** Último día para capturar una autorización. */
	public static function capture_limit( \WC_Order $order ) {
		return wp_date( get_option( 'date_format' ), (int) ( self::details( $order )['time'] ?? time() ) + self::CAPTURE_DAYS * DAY_IN_SECONDS );
	}

	/** Deja el pedido en espera hasta conocer el resultado. */
	private static function wait( \WC_Order $order, $status = '' ) {
		if ( $order->has_status( array( 'pending', 'failed' ) ) ) {
			$note = '' === $status
				? __( 'Payway: no llegó la respuesta del pago. Se consultará automáticamente. No lo cobres de nuevo.', 'payway-woocommerce' )
				/* translators: %s: estado informado por Payway. */
				: sprintf( __( 'Payway: el pago quedó en estado "%s". Se consultará automáticamente.', 'payway-woocommerce' ), $status );
			ClearSale::without_analysis(
				static function () use ( $order, $note ) {
					$order->update_status( 'on-hold', $note );
				}
			);
		}
	}

	private static function fail( \WC_Order $order, $message ) {
		self::clear( $order );
		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) && ! ClearSale::moved_from_hold( $order ) ) {
			$order->add_order_note( 'Payway: ' . $message );
			return;
		}
		$order->update_status( 'failed', 'Payway: ' . $message );
	}

	/** Olvida un intento que no terminó en un pago. */
	private static function clear( \WC_Order $order ) {
		as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order->get_id() ), 'pwfw' );
		self::set_surcharge( $order, null );
		$order->delete_meta_data( self::META_PENDING );
		$order->delete_meta_data( CardData::META );
		$order->save();
	}

	private static function has_surcharge( \WC_Order $order ) {
		$known = $order->get_meta( self::META_BASE );
		if ( is_array( $known ) && self::cents( $order->get_total() ) === $known['total'] ) {
			return true;
		}
		foreach ( $order->get_fees() as $fee ) {
			if ( $fee->meta_exists( self::META_FEE ) ) {
				return true;
			}
		}
		return false;
	}

	/** Con otro medio de pago no se cobra el recargo de un intento con tarjeta que quedó sin terminar. */
	public static function on_pay( $order ) {
		// WooCommerce ya verificó el nonce del pago.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$method = $_POST['payment_method'] ?? '';
		if ( Gateway::ID !== $method && ! in_array( self::state( $order ), array( self::AUTHORIZED, self::CAPTURED ), true ) && self::has_surcharge( $order ) ) {
			self::set_surcharge( $order, null );
			$order->save();
		}
	}

	/** Suma al pedido el costo de financiación del plan. Reemplaza el de un intento anterior. */
	private static function set_surcharge( \WC_Order $order, $plan ) {
		$known   = $order->get_meta( self::META_BASE );
		$cents   = self::cents( $order->get_total() );
		$total   = (float) $order->get_total();
		$changed = false;
		foreach ( $order->get_fees() as $id => $fee ) {
			if ( $fee->meta_exists( self::META_FEE ) || ( is_array( $known ) && $fee->get_name() === $known['name'] ) ) {
				$total -= (float) $fee->get_total();
				$order->remove_item( $id );
				$changed = true;
			}
		}
		if ( is_array( $known ) && in_array( $cents, array( $known['base'], $known['total'] ), true ) ) {
			// Un corte pudo guardar el total sin la línea del recargo, o al revés: vale lo anotado.
			$total   = $known['base'] / 100;
			$changed = $changed || $cents !== $known['base'];
		}
		$amount = $plan ? round( $total * ( $plan['rate'] - 1 ), wc_get_price_decimals() ) : 0;
		if ( $amount > 0 ) {
			/* translators: %d: cantidad de cuotas. */
			$name = sprintf( __( 'Costo de financiación (%d cuotas)', 'payway-woocommerce' ), $plan['count'] );
			$fee  = new \WC_Order_Item_Fee();
			$fee->set_name( $name );
			$fee->set_tax_status( 'none' );
			$fee->set_amount( (string) $amount );
			$fee->set_total( (string) $amount );
			$fee->add_meta_data( self::META_FEE, 'yes', true );
			$order->add_item( $fee );
			$base    = $total;
			$total  += $amount;
			$changed = true;
			$order->update_meta_data(
				self::META_BASE,
				array(
					'base'  => self::cents( $base ),
					'total' => self::cents( $total ),
					'name'  => $name,
				)
			);
			$order->save_meta_data(); // Antes que el total.
		}
		if ( $changed ) {
			$order->set_total( (string) round( $total, wc_get_price_decimals() ) );
		}
	}


	private static function schedule( $order_id, $attempt, $minutes = null ) {
		as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->update_meta_data( '_pwfw_tries', $attempt );
			$order->save_meta_data();
		}
		as_schedule_single_action( time() + ( $minutes ?? self::RETRY_MINUTES[ $attempt ] ) * MINUTE_IN_SECONDS, self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
	}

	/** Averigua qué pasó con un intento sin resultado. */
	public static function reconcile( $order_id ) {
		if ( ! self::lock( $order_id ) ) {
			$order = self::reload( $order_id );
			if ( $order && ( self::is_pending( $order ) || '' !== self::due( $order ) || self::is_unfinished( $order ) ) ) {
				self::schedule( $order_id, min( (int) $order->get_meta( '_pwfw_tries' ), count( self::RETRY_MINUTES ) - 1 ) );
			}
			return;
		}
		$is_due = false;
		try {
			$order = self::reload( $order_id );
			if ( ! $order ) {
				return;
			}
			self::complete( $order );
			if ( ! self::is_pending( $order ) ) {
				$is_due = '' !== self::due( $order );
				return;
			}
			$attempt = (int) $order->get_meta( '_pwfw_tries' );
			$is_last = ! isset( self::RETRY_MINUTES[ $attempt + 1 ] );
			if ( ! $is_last ) {
				self::schedule( $order_id, $attempt + 1 ); // Antes de consultar: si el proceso se corta, sigue.
				$order = self::reload( $order_id );
			}
			$pending = $order->get_meta( self::META_PENDING );
			$payment = null;
			$known   = true;
			try {
				$payment = ( new Api( $pending['mode'] ) )->find( $pending['reference'] );
			} catch ( ApiException $e ) {
				$known = false;
				Logger::log( 'warning', $order_id, 'consulta fallida. ' . $e->getMessage() );
			}
			if ( $payment && self::PENDING !== self::apply( $order, $payment ) ) {
				$is_due = '' !== self::due( self::reload( $order_id ) ); // Por ejemplo, si lo cancelaron mientras se esperaba.
				return;
			}
			if ( ! $payment && $known && $attempt + 1 >= self::NOT_FOUND_TRIES ) {
				self::fail( $order, __( 'el pago no existe en Payway: no se cobró. El cliente puede volver a intentar.', 'payway-woocommerce' ) );
				return;
			}
			if ( $is_last ) {
				as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
				$order->update_meta_data( '_pwfw_tries', count( self::RETRY_MINUTES ) );
				$order->save_meta_data();
				$order->add_order_note( __( 'Payway: no se pudo confirmar el pago. Búscalo en el panel de Payway y usa la acción "Payway: consultar el pago".', 'payway-woocommerce' ) );
			}
		} finally {
			self::unlock( $order_id );
			if ( $is_due ) {
				self::settle( $order_id ); // Fuera del bloqueo: cobrar y anular toman el suyo.
			}
		}
	}

	/** Lo que falta hacer con una autorización: CAPTURED, VOIDED o vacío. */
	public static function due( \WC_Order $order ) {
		if ( self::AUTHORIZED !== self::state( $order ) ) {
			return '';
		}
		if ( self::is_replaced( $order ) ) {
			return self::VOIDED;
		}
		if ( Gateway::ID !== $order->get_payment_method() ) {
			return '';
		}
		if ( $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash' ) ) ) {
			return self::VOIDED;
		}
		if ( $order->is_paid() ) {
			return self::CAPTURED; // El proceso se cortó mientras se cobraba.
		}
		return ClearSale::due( $order );
	}

	/** Repite el cobro o la anulación que no se pudo hacer en su momento. */
	private static function settle( $order_id ) {
		$order = self::reload( $order_id );
		$due   = $order ? self::due( $order ) : '';
		if ( '' === $due ) {
			return; // Pudo cambiar al confirmar el pago: por ejemplo, empezó otro análisis.
		}
		$attempt = (int) $order->get_meta( '_pwfw_tries' ) + 1;
		$is_last = ! isset( self::RETRY_MINUTES[ $attempt ] );
		if ( ! $is_last ) {
			self::schedule( $order_id, $attempt );
		}
		self::$is_retry = true;
		try {
			$done = self::CAPTURED === $due ? self::capture( $order_id ) : self::void( $order_id );
		} finally {
			self::$is_retry = false;
		}
		if ( $done ) {
			return;
		}
		if ( self::CAPTURED === $due ) {
			self::back_to_hold( $order_id );
		}
		if ( $is_last ) {
			$order = self::reload( $order_id );
			$order->update_meta_data( '_pwfw_tries', count( self::RETRY_MINUTES ) );
			$order->save_meta_data();
			$order->add_order_note(
				self::CAPTURED === $due
					? __( 'Payway: ATENCIÓN, no se pudo cobrar la autorización y ya no se reintentará. Revísala en el panel de Payway.', 'payway-woocommerce' )
					: __( 'Payway: ATENCIÓN, no se pudo anular la autorización y ya no se reintentará. Revísala en el panel de Payway.', 'payway-woocommerce' )
			);
		}
	}

	/** Un pedido sin cobrar no puede figurar como pagado. */
	private static function back_to_hold( $order_id ) {
		$order = self::reload( $order_id );
		if ( $order->is_paid() && self::AUTHORIZED === self::state( $order ) ) {
			ClearSale::keep_decision( $order );
			$order->update_status( 'on-hold', __( 'Payway: el pedido vuelve a "En espera" porque no se pudo cobrar.', 'payway-woocommerce' ) );
		}
	}

	/** Termina lo que dejó un proceso que se cortó con el pago ya anotado. */
	private static function complete( \WC_Order $order ) {
		if ( self::is_pending( $order ) && self::is_replaced( $order ) && in_array( self::state( $order ), array( self::AUTHORIZED, self::CAPTURED ), true ) ) {
			$payment = self::details( $order );
			self::discard( $order, $payment['state'], $payment['id'], $payment['mode'] );
			return;
		}
		if ( self::is_unfinished( $order ) ) {
			self::finish( $order );
		} elseif ( self::is_pending( $order ) && self::details( $order ) ) {
			$order->delete_meta_data( self::META_PENDING ); // Solo faltaba cerrar el intento.
			$order->save_meta_data();
		}
		if ( self::AUTHORIZED === self::state( $order ) && $order->has_status( 'on-hold' ) && ! ClearSale::has_analysis( $order ) ) {
			self::$confirmed = array( $order->get_id(), true );
		}
	}

	/** El pago se anotó, pero el proceso se cortó antes de cambiar el estado del pedido. */
	private static function is_unfinished( \WC_Order $order ) {
		$payment = self::details( $order );
		$state   = $payment['state'] ?? '';
		if ( self::CAPTURED === $state ) {
			return ! $payment['refunded'] && $order->has_status( array( 'pending', 'failed', 'on-hold' ) );
		}
		return self::AUTHORIZED === $state
			&& ( $order->has_status( 'pending' ) || ( self::is_pending( $order ) && $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) );
	}

	/** Programa la consulta que le falta a un pago sin confirmar: por ejemplo, tras desactivar el plugin. */
	public static function recover() {
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'orderby'      => 'ID',
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => self::META_PENDING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		foreach ( $orders as $order ) {
			$attempt = (int) $order->get_meta( '_pwfw_tries' );
			if ( isset( self::RETRY_MINUTES[ $attempt ] ) && ! as_has_scheduled_action( self::HOOK_RECONCILE, array( $order->get_id() ), 'pwfw' ) ) {
				self::schedule( $order->get_id(), $attempt, 0 );
			}
		}
		// Autorizaciones que quedaron sin cobrar o sin anular. Después de ese plazo ya vencieron.
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'orderby'      => 'ID',
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'date_modified' => '>' . ( time() - self::CAPTURE_DAYS * DAY_IN_SECONDS ),
				'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => '"' . self::AUTHORIZED . '"', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'LIKE',
			)
		);
		foreach ( $orders as $order ) {
			$is_open = (int) $order->get_meta( '_pwfw_tries' ) < count( self::RETRY_MINUTES );
			if ( $is_open && ( '' !== self::due( $order ) || self::is_unfinished( $order ) ) && ! as_has_scheduled_action( self::HOOK_RECONCILE, array( $order->get_id() ), 'pwfw' ) ) {
				self::schedule( $order->get_id(), 0, 0 );
			}
		}
	}

	/** Cobrar, cancelar o devolver desde el panel también actúa sobre la autorización. */
	public static function on_status( $order_id, $from, $to ) {
		if ( ! in_array( $to, array( 'processing', 'completed', 'cancelled', 'failed', 'refunded' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$is_double = self::AUTHORIZED === self::state( $order ) || ( self::CAPTURED === self::state( $order ) && Gateway::ID !== $order->get_payment_method() );
		if ( $is_double && self::is_replaced( $order ) && in_array( $to, array( 'processing', 'completed' ), true ) ) {
			$payment = self::details( $order );
			self::discard( $order, $payment['state'], $payment['id'], $payment['mode'] );
			return;
		}
		if ( Gateway::ID !== $order->get_payment_method() || self::AUTHORIZED !== self::state( $order ) ) {
			return;
		}
		if ( ! in_array( $to, array( 'processing', 'completed' ), true ) ) {
			self::void( $order_id );
			return;
		}
		if ( ! self::capture( $order_id ) ) {
			self::back_to_hold( $order_id );
		}
	}

	/** Cobra un pago autorizado por el total actual del pedido. */
	public static function capture( $order_id ) {
		$order = self::reload( $order_id );
		if ( $order && self::is_replaced( $order ) ) {
			self::void( $order_id ); // El pedido ya está pagado con otra pasarela.
			return false;
		}
		$done = self::operate(
			$order_id,
			self::CAPTURED,
			static function ( Api $api, array $payment, \WC_Order $order ) {
				$cents = self::due_cents( $order );
				try {
					$result = $api->capture( $payment['id'], $cents );
				} catch ( ApiException $e ) {
					// Un intento anterior pudo cobrar sin que la tienda lo guardara.
					$result = self::current( $api, $payment['id'] );
					if ( ! in_array( $result['status'] ?? '', self::PAID, true ) || (int) ( $result['amount'] ?? 0 ) !== $cents ) {
						throw $e;
					}
				}
				if ( ! in_array( $result['status'] ?? '', self::PAID, true ) ) {
					throw new ApiException( Messages::detail( $result ) );
				}
				$payment['cents'] = (int) $result['amount'];
				return $payment;
			}
		);
		if ( $done ) {
			$order = self::reload( $order_id );
			if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
				self::warn_closed( $order ); // Lo cancelaron mientras se cobraba.
			}
			if ( ! $order->is_paid() ) {
				$order->payment_complete( $order->get_transaction_id() );
			}
			as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
		}
		return $done;
	}

	/** Libera un pago autorizado que no se va a cobrar. */
	public static function void( $order_id ) {
		$done = self::operate(
			$order_id,
			self::VOIDED,
			static function ( Api $api, array $payment ) {
				self::release( $api, $payment['id'], true );
				return $payment;
			}
		);
		if ( $done ) {
			as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
		}
		return $done;
	}

	/**
	 * Anula un pago en Payway.
	 *
	 * @throws ApiException Si no se pudo y se pide informarlo.
	 */
	private static function release( Api $api, $id, $is_strict = false ) {
		try {
			$api->refund( $id );
		} catch ( ApiException $e ) {
			if ( in_array( self::current( $api, $id )['status'] ?? '', self::RETURNED, true ) ) {
				return true;
			}
			if ( $is_strict ) {
				throw $e;
			}
			return false;
		}
		return true;
	}

	/** Pasos comunes de capturar y anular. */
	private static function operate( $order_id, $state, callable $action ) {
		if ( ! self::lock( $order_id ) ) {
			self::retry_later( $order_id );
			return false;
		}
		try {
			$order = self::reload( $order_id );
			if ( ! $order || self::AUTHORIZED !== self::state( $order ) ) {
				return false;
			}
			self::retry_later( $order_id, self::CAPTURED === $state ); // Antes de llamar a Payway: si el proceso se corta, la tarea lo termina.
			$order   = self::reload( $order_id );
			$payment = self::details( $order );
			try {
				$payment = $action( new Api( $payment['mode'] ), $payment, $order );
			} catch ( ApiException $e ) {
				$text = self::CAPTURED === $state
					/* translators: %s: motivo. */
					? __( 'Payway: no se pudo cobrar la autorización. %s', 'payway-woocommerce' )
					/* translators: %s: motivo. */
					: __( 'Payway: no se pudo anular la autorización. %s', 'payway-woocommerce' );
				if ( ! self::$is_retry ) {
					$order->add_order_note( sprintf( $text, $e->getMessage() ) );
				}
				Logger::log( 'error', $order_id, $e->getMessage() );
				return false;
			}
			$payment['state'] = $state;
			$order->update_meta_data( self::META, $payment );
			$order->save_meta_data();
			$order->add_order_note(
				self::CAPTURED === $state
					? __( 'Payway: autorización cobrada.', 'payway-woocommerce' )
					: __( 'Payway: autorización anulada. No se cobró.', 'payway-woocommerce' )
			);
			return true;
		} finally {
			self::unlock( $order_id );
		}
	}

	/** Si la operación hace falta por el estado del pedido, se repite sola. */
	private static function retry_later( $order_id, $is_forced = false ) {
		if ( ! self::$is_retry && ( $is_forced || '' !== self::due( self::reload( $order_id ) ) ) && ! as_has_scheduled_action( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' ) ) {
			self::schedule( $order_id, 0 );
		}
	}

	/** Estado actual en Payway, o vacío si no responde. */
	private static function current( Api $api, $id ) {
		try {
			return $api->get( $id );
		} catch ( ApiException $e ) {
			return array();
		}
	}

	/** Centavos que quedan sin devolver en Payway, o null si no se sabe. */
	private static function remaining( Api $api, $id ) {
		$current = self::current( $api, $id );
		if ( in_array( $current['status'] ?? '', self::RETURNED, true ) ) {
			return 0; // Tras una devolución total, Payway deja el importe original.
		}
		return isset( $current['amount'] ) ? (int) $current['amount'] : null;
	}

	/**
	 * Devuelve todo o una parte.
	 *
	 * @return true|\WP_Error
	 */
	public static function refund( $order_id, $amount ) {
		$cents = self::cents( $amount );
		if ( $cents < 1 ) {
			return new \WP_Error( 'pwfw', __( 'Indica un importe mayor que cero.', 'payway-woocommerce' ) );
		}
		$order = self::reload( $order_id );
		if ( self::AUTHORIZED === self::state( $order ) ) {
			if ( self::details( $order )['cents'] !== $cents ) {
				return new \WP_Error( 'pwfw', __( 'El pago está autorizado pero sin cobrar: solo se puede anular completo.', 'payway-woocommerce' ) );
			}
			return self::void( $order_id ) ? true : new \WP_Error( 'pwfw', __( 'No se pudo anular la autorización. Mira las notas del pedido.', 'payway-woocommerce' ) );
		}
		if ( self::CAPTURED !== self::state( $order ) ) {
			return new \WP_Error( 'pwfw', __( 'Este pedido no tiene un cobro de Payway para devolver.', 'payway-woocommerce' ) );
		}
		if ( ! self::lock( $order_id ) ) {
			return new \WP_Error( 'pwfw', __( 'Hay otra operación en curso con este pago. Espera unos segundos.', 'payway-woocommerce' ) );
		}
		try {
			$order   = self::reload( $order_id );
			$payment = self::details( $order );
			$api     = new Api( $payment['mode'] );
			$left    = $payment['cents'] - $payment['refunded'] - $cents;
			if ( $left < 0 ) {
				return new \WP_Error( 'pwfw', __( 'El importe supera lo que queda por devolver.', 'payway-woocommerce' ) );
			}
			// Se compara con Payway: una devolución anterior pudo hacerse sin que la tienda la guardara.
			$remaining = self::remaining( $api, $payment['id'] );
			if ( null === $remaining ) {
				return new \WP_Error( 'pwfw', __( 'No se pudo consultar el pago en Payway. No se devolvió nada: vuelve a intentar.', 'payway-woocommerce' ) );
			}
			$is_done = $remaining === $left;
			if ( ! $is_done && $remaining !== $left + $cents ) {
				return new \WP_Error( 'pwfw', __( 'Lo devuelto en Payway no coincide con el pedido. Revisa el pago en el panel de Payway. No se devolvió nada.', 'payway-woocommerce' ) );
			}
			try {
				if ( ! $is_done ) {
					$is_total = 0 === $left && 0 === $payment['refunded'];
					$api->refund( $payment['id'], $is_total ? null : $cents );
				}
			} catch ( ApiException $e ) {
				Logger::log( 'error', $order_id, 'devolución. ' . $e->getMessage() );
				if ( ! $e->is_uncertain() ) {
					return new \WP_Error( 'pwfw', $e->getMessage() );
				}
				if ( self::remaining( $api, $payment['id'] ) !== $left ) {
					return new \WP_Error( 'pwfw', __( 'Payway no confirmó la devolución. Revisa el pago en el panel de Payway antes de repetirla.', 'payway-woocommerce' ) );
				}
			}
			$payment['refunded'] += $cents;
			$order->update_meta_data( self::META, $payment );
			$order->save_meta_data();
			/* translators: %s: importe. */
			$order->add_order_note( sprintf( __( 'Payway: devolución de %s aprobada.', 'payway-woocommerce' ), html_entity_decode( wp_strip_all_tags( wc_price( $cents / 100, array( 'currency' => $order->get_currency() ) ) ) ) ) );
			return true;
		} finally {
			self::unlock( $order_id );
		}
	}

	/** Lee el pedido otra vez: otra petición pudo cambiarlo. */
	private static function reload( $order_id ) {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	/** Un solo proceso a la vez por pedido: evita cobros dobles por doble clic. */
	private static function lock( $order_id ) {
		global $wpdb;
		$name = 'pwfw_lock_' . (int) $order_id;
		// phpcs:disable WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name = %s AND option_value < %d", $name, time() - self::LOCK_SECONDS ) );
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $name, time() ) );
		// phpcs:enable
	}

	private static function unlock( $order_id ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'pwfw_lock_' . (int) $order_id ) ); // phpcs:ignore WordPress.DB
		if ( self::$confirmed ) {
			// Fuera del bloqueo: la decisión de ClearSale puede cobrar o anular, y toma el suyo.
			$confirmed       = self::$confirmed;
			self::$confirmed = null;
			ClearSale::on_confirmed( ...$confirmed );
			// Hasta aquí, si el proceso se corta, esta tarea completa el pedido.
			as_unschedule_all_actions( self::HOOK_RECONCILE, array( $order_id ), 'pwfw' );
			self::retry_later( $order_id ); // Por ejemplo, si lo cancelaron mientras pagaba.
		}
	}
}
