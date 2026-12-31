<?php
/**
 * Medios de pago de Payway y planes de cuotas.
 *
 * @package PWFW
 */

namespace PWFW;

defined( 'ABSPATH' ) || exit;

final class Cards {

	const CREDIT  = 'credit';
	const DEBIT   = 'debit';
	const PREPAID = 'prepaid';

	/** ID de Payway => nombre, red y tipo. Tabla oficial "Medios de pago". */
	const METHODS = array(
		1   => array( 'Visa Crédito', 'visa', self::CREDIT ),
		31  => array( 'Visa Débito', 'visa', self::DEBIT ),
		114 => array( 'Visa Prepaga', 'visa', self::PREPAID ),
		104 => array( 'Mastercard Crédito', 'mastercard', self::CREDIT ),
		105 => array( 'Mastercard Débito', 'mastercard', self::DEBIT ),
		116 => array( 'Mastercard Prepaga', 'mastercard', self::PREPAID ),
		118 => array( 'Mastercard Crédito (Fiserv)', 'mastercard', self::CREDIT ),
		133 => array( 'Mastercard Débito (Fiserv)', 'mastercard', self::DEBIT ),
		142 => array( 'Mastercard Prepaga (Fiserv)', 'mastercard', self::PREPAID ),
		106 => array( 'Maestro', 'maestro', self::DEBIT ),
		136 => array( 'Maestro (Fiserv)', 'maestro', self::DEBIT ),
		65  => array( 'American Express', 'amex', self::CREDIT ),
		111 => array( 'American Express (Payway)', 'amex', self::CREDIT ),
		63  => array( 'Cabal', 'cabal', self::CREDIT ),
		108 => array( 'Cabal Débito', 'cabal', self::DEBIT ),
		120 => array( 'Cabal (Fiserv)', 'cabal', self::CREDIT ),
		24  => array( 'Naranja', 'other', self::CREDIT ),
		8   => array( 'Diners', 'diners', self::CREDIT ),
		135 => array( 'Diners (Fiserv)', 'diners', self::CREDIT ),
		139 => array( 'Discover', 'other', self::CREDIT ),
		30  => array( 'Argencard', 'other', self::CREDIT ),
		121 => array( 'Argencard (Fiserv)', 'other', self::CREDIT ),
		42  => array( 'Nativa', 'other', self::CREDIT ),
		109 => array( 'Nativa (Payway)', 'other', self::CREDIT ),
		137 => array( 'Nativa (Fiserv)', 'other', self::CREDIT ),
		23  => array( 'Tarjeta Shopping', 'other', self::CREDIT ),
		43  => array( 'Cencosud', 'other', self::CREDIT ),
		44  => array( 'Carrefour', 'other', self::CREDIT ),
		55  => array( 'Patagonia 365', 'other', self::CREDIT ),
		144 => array( 'Patagonia 365 (Payway)', 'other', self::CREDIT ),
		128 => array( 'Patagonia 365 (Fiserv)', 'other', self::CREDIT ),
		103 => array( 'Favacard', 'other', self::CREDIT ),
		38  => array( 'Credimás', 'other', self::CREDIT ),
		39  => array( 'Nevada', 'other', self::CREDIT ),
		59  => array( 'Tuya', 'other', self::CREDIT ),
		145 => array( 'Tuya (Payway)', 'other', self::CREDIT ),
		130 => array( 'Tuya (Fiserv)', 'other', self::CREDIT ),
		61  => array( 'La Anónima', 'other', self::CREDIT ),
		62  => array( 'CrediGuía', 'other', self::CREDIT ),
		138 => array( 'CrediGuía (Payway)', 'other', self::CREDIT ),
		131 => array( 'CrediGuía (Fiserv)', 'other', self::CREDIT ),
		64  => array( 'Sol', 'other', self::CREDIT ),
		143 => array( 'Sol (Payway)', 'other', self::CREDIT ),
		132 => array( 'Sol (Fiserv)', 'other', self::CREDIT ),
		29  => array( 'Italcred', 'other', self::CREDIT ),
		34  => array( 'CoopePlus', 'other', self::CREDIT ),
		37  => array( 'Nexo', 'other', self::CREDIT ),
		45  => array( 'PymeNación', 'other', self::CREDIT ),
		50  => array( 'BBPS', 'other', self::CREDIT ),
		52  => array( 'Qida', 'other', self::CREDIT ),
		54  => array( 'Grupar', 'other', self::CREDIT ),
		56  => array( 'Club Día', 'other', self::CREDIT ),
		113 => array( 'SuCrédito', 'other', self::CREDIT ),
		115 => array( 'Consumax', 'other', self::CREDIT ),
		141 => array( 'Milenia', 'other', self::CREDIT ),
	);

	const DEFAULTS = array(
		1   => '1',
		31  => '1',
		104 => '1',
		105 => '1',
	);

	/**
	 * Tarjetas activas con sus planes.
	 *
	 * @return array ID => name, network, plans (código => count, code, rate).
	 */
	public static function enabled() {
		$cards = array();
		foreach ( (array) Options::get( 'cards', self::DEFAULTS ) as $id => $text ) {
			$plans = isset( self::METHODS[ $id ] ) ? self::parse( $text, self::METHODS[ $id ][2] ) : null;
			if ( $plans ) {
				$cards[ $id ] = array(
					'name'    => self::METHODS[ $id ][0],
					'network' => self::METHODS[ $id ][1],
					'plans'   => $plans,
				);
			}
		}

		/**
		 * Permite cambiar tarjetas y planes, por ejemplo según el carrito.
		 *
		 * El navegador y el cobro usan esta misma lista: el filtro debe dar igual resultado en ambos.
		 *
		 * @param array $cards Tarjetas activas.
		 */
		return (array) apply_filters( 'pwfw_cards', $cards );
	}

	/**
	 * Lee una lista de planes: "1, 3, 6:1.15, 3=13:1.05".
	 *
	 * Cada plan es cuotas[=código de Payway][:coeficiente].
	 *
	 * @return array|null Planes por código, o null si el texto no es válido.
	 */
	public static function parse( $text, $type = self::CREDIT ) {
		$plans = array();
		foreach ( preg_split( '/,\s+|[\s;]+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			// "1,3,6" es una lista; "6:1,15" es un coeficiente con coma decimal.
			foreach ( false === strpos( $part, ':' ) ? explode( ',', $part ) : array( $part ) as $plan ) {
				if ( ! preg_match( '/^(\d{1,2})(?:=(\d{1,2}))?(?::(\d(?:[.,]\d{1,4})?))?$/', $plan, $match ) ) {
					return null;
				}
				$count = (int) $match[1];
				$code  = isset( $match[2] ) && '' !== $match[2] ? (int) $match[2] : $count;
				$rate  = isset( $match[3] ) ? (float) str_replace( ',', '.', $match[3] ) : 1.0;
				if ( $count < 1 || $code < 1 || $rate < 1 || isset( $plans[ $code ] ) || ( self::CREDIT !== $type && 1 !== $count ) ) {
					return null;
				}
				$plans[ $code ] = array(
					'count' => $count,
					'code'  => $code,
					'rate'  => $rate,
				);
			}
		}
		return $plans ? $plans : null;
	}

	/** Código de marca de ClearSale. */
	public static function clearsale_type( $method_id ) {
		$types = array(
			'diners'     => 1,
			'mastercard' => 2,
			'maestro'    => 2,
			'visa'       => 3,
			'amex'       => 5,
		);
		return $types[ self::METHODS[ $method_id ][1] ?? '' ] ?? 4;
	}
}
