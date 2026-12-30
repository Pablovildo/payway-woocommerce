<?php
/**
 * Error de la API de Payway.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class ApiException extends \Exception {

	/** @var array Cuerpo de la respuesta. */
	private $data;

	public function __construct( $message, $status = 0, array $data = array() ) {
		parent::__construct( $message, (int) $status );
		$this->data = $data;
	}

	/** No se sabe si Payway hizo la operación: hay que consultarla antes de repetirla. */
	public function is_uncertain() {
		$status = $this->getCode();
		return 0 === $status || in_array( $status, array( 408, 409 ), true ) || $status >= 500;
	}

	/** Parámetro que Payway rechazó, por ejemplo "bin". */
	public function param() {
		return (string) ( $this->data['validation_errors'][0]['param'] ?? '' );
	}
}
