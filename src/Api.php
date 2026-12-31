<?php
/**
 * Cliente de la API REST de Payway.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Api {

	const URLS = array(
		Options::TEST => 'https://developers.decidir.com/api/v2',
		Options::LIVE => 'https://ventasonline.payway.com.ar/api/v2',
	);

	/** Payway documenta demoras de hasta 30 segundos. */
	const TIMEOUT = 35;

	/** @var string */
	private $mode;

	public function __construct( $mode = null ) {
		$this->mode = null !== $mode && isset( self::URLS[ $mode ] ) ? $mode : Options::mode();
	}

	/** Crea un pago. Un rechazo también es una respuesta válida. */
	public function pay( array $data ) {
		return $this->request( 'POST', '/payments', $data );
	}

	/**
	 * Busca un pago por la referencia de la tienda.
	 *
	 * @return array|null
	 */
	public function find( $reference ) {
		$list = $this->request( 'GET', '/payments?siteOperationId=' . rawurlencode( $reference ), null, 10 );
		foreach ( (array) ( $list['results'] ?? array() ) as $payment ) {
			if ( $reference === ( $payment['site_transaction_id'] ?? '' ) ) {
				return $payment;
			}
		}
		return null;
	}

	public function get( $id, $with_card = false ) {
		return $this->request( 'GET', '/payments/' . rawurlencode( $id ) . ( $with_card ? '?expand=card_data' : '' ), null, 10 );
	}

	public function capture( $id, $cents ) {
		return $this->request( 'PUT', '/payments/' . rawurlencode( $id ), array( 'amount' => $cents ) );
	}

	/**
	 * Sin importe, anula o devuelve todo.
	 *
	 * @throws ApiException Si Payway no la aprueba: también responde con un detalle cuando la rechaza.
	 */
	public function refund( $id, $cents = null ) {
		$result = $this->request( 'POST', '/payments/' . rawurlencode( $id ) . '/refunds', null === $cents ? array() : array( 'amount' => $cents ) );
		$status = $result['status'] ?? '';
		if ( 'approved' === $status ) {
			return $result;
		}
		$text = is_string( $status ) ? sanitize_text_field( $status ) : '';
		/* translators: 1: estado. 2: motivo. */
		throw new ApiException( trim( sprintf( __( 'Payway no aprobó la operación (%1$s). %2$s', 'payway-woocommerce' ), $text, Messages::detail( $result ) ) ), 'rejected' === $status ? 402 : 0, $result );
	}

	/** Comprueba las dos claves. @throws ApiException Si alguna no sirve. */
	public function check() {
		$this->request( 'GET', '/payments?pageSize=1', null, 10 );
		$this->request( 'GET', '/payment-methods/1', null, 10, 'public' );
	}

	/** @throws ApiException Si Payway no responde o no acepta el pedido. */
	private function request( $method, $path, $body = null, $timeout = self::TIMEOUT, $key = 'private' ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array(
				'apikey'        => Options::key( $key, $this->mode ),
				'Content-Type'  => 'application/json',
				'Cache-Control' => 'no-cache',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( (object) $body );
		}
		$response = wp_remote_request( self::URLS[ $this->mode ] . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new ApiException( $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		// Un pago rechazado llega con código 402 y el detalle completo.
		$is_payment = is_array( $data ) && isset( $data['id'], $data['status'] );
		if ( is_array( $data ) && ( in_array( $status, array( 200, 201 ), true ) || ( 402 === $status && $is_payment ) ) ) {
			return $data;
		}
		if ( ! is_array( $data ) && $status < 400 ) {
			throw new ApiException( __( 'Payway envió una respuesta ilegible.', 'payway-woocommerce' ) );
		}
		$data   = is_array( $data ) ? $data : array();
		$errors = array();
		foreach ( (array) ( $data['validation_errors'] ?? array() ) as $error ) {
			$errors[] = is_array( $error ) ? implode( ': ', array_filter( array( $error['code'] ?? '', $error['param'] ?? '' ), 'is_string' ) ) : (string) $error;
		}
		/* translators: 1: código HTTP. 2: detalle. */
		throw new ApiException( sprintf( __( 'Payway respondió %1$d. %2$s', 'payway-woocommerce' ), $status, implode( ', ', $errors ) ), $status, $data );
	}
}
