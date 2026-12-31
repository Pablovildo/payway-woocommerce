<?php
/**
 * Pruebas contra un WordPress con WooCommerce reales. Solo se simulan las respuestas de Payway y ClearSale.
 *
 * Uso: WP_PATH=/ruta/al/wordpress php tests/integration.php
 * Usa un sitio de pruebas descartable: crea pedidos y cambia los ajustes de los plugins.
 * Las pruebas de ClearSale necesitan su plugin activo; sin él se omiten.
 */

use PWFW\CardData;
use PWFW\Cards;
use PWFW\Payments;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
error_reporting( E_ALL );
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require rtrim( getenv( 'WP_PATH' ), '/' ) . '/wp-load.php';

$failures = 0;
function check( $name, $actual, $expected = true ) {
	global $failures;
	$ok        = $actual === $expected;
	$failures += $ok ? 0 : 1;
	echo ( $ok ? '  ok    ' : '  FALLA ' ) . $name . ( $ok ? '' : ' => ' . wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', se esperaba ' . wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
add_filter( 'pre_wp_mail', '__return_true' );

/** Payway simulado, con las respuestas reales de su ambiente de pruebas como modelo. */
$bank     = array();
$requests = array();
$replies  = array(); // Respuestas forzadas para los próximos pedidos que no son consultas.
$offline  = false;
$antifraud = array();
$during   = null;

function http( $code, $body ) {
	return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$bank, &$requests, &$replies, &$offline, &$antifraud, &$during ) {
		if ( false !== strpos( $url, 'sandbox.clear.sale' ) ) {
			$body = json_decode( $args['body'], true );
			if ( false !== strpos( $url, 'auth/login' ) ) {
				return http( 200, array( 'Token' => array( 'Value' => 'T', 'ExpirationDate' => gmdate( 'c', time() + 86400 ) ) ) );
			}
			$antifraud[] = $body;
			return http( 200, array( 'Orders' => array( array( 'ID' => $body['Orders'][0]['ID'] ?? $body['Orders'][0], 'Status' => 'NVO', 'Score' => '10' ) ) ) );
		}
		if ( ! preg_match( '#^https://(developers\.decidir\.com|ventasonline\.payway\.com\.ar)/api/v2(/.*)$#', $url, $match ) ) {
			return $pre;
		}
		$method     = $args['method'];
		$path       = $match[2];
		$body       = json_decode( $args['body'] ?? '', true );
		$requests[] = array( "$method $path", $body, $args['headers']['apikey'], $match[1] );
		if ( $offline ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		$reply = 'GET' === $method ? null : array_shift( $replies );
		if ( is_array( $reply ) ) {
			return http( $reply[0], $reply[1] );
		}
		$after = static function ( $result ) use ( $reply ) {
			// "lost": Payway hizo la operación, pero la respuesta no llegó.
			return 'lost' === $reply ? new WP_Error( 'http_request_failed', 'cURL error 28' ) : $result;
		};
		if ( 'POST /payments' === "$method $path" ) {
			$id     = 1000 + count( $bank ) + wp_rand( 1, 9 ) * 100000;
			$status = in_array( $reply, array( 'pre_approved', 'rejected', 'review' ), true ) ? $reply : 'approved';
			$error  = 'rejected' === $status ? array( 'type' => 'invalid_card', 'reason' => array( 'id' => 51, 'description' => 'FONDOS INSUFICIENTES', 'additional_description' => '' ) ) : null;
			$bank[ $id ] = array(
				'id'                  => $id,
				'site_transaction_id' => $body['site_transaction_id'],
				'payment_method_id'   => $body['payment_method_id'],
				'card_brand'          => 'Visa',
				'amount'              => $body['amount'],
				'status'              => $status,
				'status_details'      => array( 'ticket' => '6157', 'card_authorization_code' => '172524', 'address_validation_code' => 'VTE0011', 'error' => $error ),
				'bin'                 => $body['bin'],
				'installments'        => $body['installments'],
				'card_data'           => "/tokens/$id",
			);
			if ( $during ) {
				$during( $body );
			}
			return $after( http( 'rejected' === $status ? 402 : 201, $bank[ $id ] ) );
		}
		if ( 0 === strpos( $path, '/payments?siteOperationId=' ) ) {
			$reference = substr( $path, 26 );
			return http( 200, array( 'results' => array_values( array_filter( $bank, static function ( $payment ) use ( $reference ) {
				return $payment['site_transaction_id'] === $reference;
			} ) ) ) );
		}
		preg_match( '#^/payments/(\d+)(/refunds|\?expand=card_data)?$#', $path, $part );
		$id = $part[1] ?? 0;
		if ( ! isset( $bank[ $id ] ) ) {
			return http( 404, array( 'error_type' => 'not_found_error' ) );
		}
		if ( 'PUT' === $method ) {
			$bank[ $id ]['status'] = 'approved';
			$bank[ $id ]['amount'] = $body['amount'];
			return $after( http( 200, $bank[ $id ] ) );
		}
		if ( 'POST' === $method ) {
			// Sin importe anula y deja el importe original; con importe, lo resta.
			$bank[ $id ]['amount'] -= $body['amount'] ?? 0;
			$bank[ $id ]['status']  = isset( $body['amount'] ) && $bank[ $id ]['amount'] ? 'approved' : 'annulled';
			return $after( http( 201, array( 'id' => 1, 'status' => 'approved', 'amount' => $body['amount'] ?? 0 ) ) );
		}
		$payment = $bank[ $id ];
		if ( ! empty( $part[2] ) ) {
			$payment['card_data'] = array( 'card_number' => '450799XXXXXX4905', 'card_holder' => array( 'identification' => array( 'type' => 'dni', 'number' => '25123456' ), 'name' => 'JOSE PEREZ' ) );
		}
		return http( 200, $payment );
	},
	10,
	3
);

function settings( array $changes = array() ) {
	update_option(
		'woocommerce_pwfw_settings',
		$changes + array(
			'enabled'          => 'yes',
			'testmode'         => 'yes',
			'public_key_test'  => 'PUBLICA-PRUEBA',
			'private_key_test' => 'PRIVADA-PRUEBA',
			'public_key_live'  => 'PUBLICA-REAL',
			'private_key_live' => 'PRIVADA-REAL',
			'cards'            => array( 1 => '1, 3, 6:1.15, 12=18:1,3', 31 => '1' ),
		)
	);
}

$has_clearsale = class_exists( '\CSFW\Options' );
function clearsale( array $changes = array() ) {
	update_option(
		'woocommerce_csfw_settings',
		$changes + array(
			'enabled'          => 'yes',
			'environment'      => 'sandbox',
			'api_key'          => 'K',
			'client_id'        => 'C',
			'client_secret'    => 'S',
			'methods'          => array( 'pwfw' ),
			'send_statuses'    => array( 'processing', 'completed', 'on-hold' ),
			'passive'          => 'no',
			'status_analyzing' => 'csfw-review',
			'status_approved'  => '',
			'status_rejected'  => 'csfw-rejected',
		)
	);
	delete_transient( 'csfw_token' );
}

$product = new WC_Product_Simple();
$product->set_name( 'Prueba' );
$product->set_regular_price( '100.10' );
$product->save();

function order() {
	global $product;
	$order = wc_create_order();
	$order->add_product( $product, 1 );
	$order->set_billing_first_name( 'Ana' );
	$order->set_billing_last_name( 'Prueba' );
	$order->set_billing_email( 'ana@example.com' );
	$order->set_billing_country( 'AR' );
	$order->set_currency( 'ARS' );
	$order->set_customer_ip_address( '200.1.1.1' );
	$order->set_payment_method( 'pwfw' );
	$order->update_meta_data( '_csfw_session_id', wp_generate_uuid4() );
	$order->calculate_totals();
	$order->save();
	return $order->get_id();
}

function form( array $changes = array() ) {
	$_POST = $changes + array(
		'pwfw_token'    => wp_generate_uuid4(),
		'pwfw_bin'      => '450799',
		'pwfw_last4'    => '4905',
		'pwfw_holder'   => 'Jose Perez',
		'pwfw_document' => '25123456',
		'pwfw_month'    => '12',
		'pwfw_year'     => '34',
		'pwfw_card'     => '1',
		'pwfw_plan'     => '1',
	);
}

function gateway() {
	return WC()->payment_gateways()->payment_gateways()['pwfw'];
}

/** Paga y devuelve el resultado con los mensajes al cliente. */
function pay( $order_id, array $changes = array() ) {
	form( $changes );
	wc_clear_notices();
	$result  = gateway()->process_payment( $order_id )['result'];
	$notices = array_column( wc_get_notices( 'error' ), 'notice' );
	return $notices ? $notices[0] : $result;
}

function fresh( $order_id ) {
	wp_cache_flush();
	return wc_get_order( $order_id );
}
function details( $order_id ) {
	return Payments::details( fresh( $order_id ) );
}
function notes( $order_id ) {
	return implode( ' | ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order_id ) ), 'content' ) );
}
function calls( $start ) {
	global $requests;
	return array_column( array_slice( $requests, $start ), 0 );
}

wc_load_cart();
settings();
if ( $has_clearsale ) {
	clearsale();
}

echo "Planes\n";
check( 'lista simple', array_keys( Cards::parse( '1,3,6' ) ), array( 1, 3, 6 ) );
check( 'coeficiente con punto y con coma', array_column( Cards::parse( '6:1.15, 12:1,3' ), 'rate' ), array( 1.15, 1.3 ) );
check( 'código de Payway', Cards::parse( '3=13:1.05' ), array( 13 => array( 'count' => 3, 'code' => 13, 'rate' => 1.05 ) ) );
foreach ( array( 'x', '0', '6:0.9', '3 3', '6:', '100', '3=0' ) as $bad ) {
	check( "inválido: $bad", Cards::parse( $bad ), null );
}
check( 'débito sin cuotas', Cards::parse( '1, 3', Cards::DEBIT ), null );

echo "Pago aprobado\n";
$id    = order();
$start = count( $requests );
$seen  = null;
$spy   = static function ( $order_id ) use ( &$seen ) {
	$seen = array( details( $order_id )['last4'] ?? '', CardData::get( wc_get_order( $order_id ) )['holder'] ?? '' );
};
add_action( 'woocommerce_order_status_processing', $spy, 1 );
check( 'resultado', pay( $id ), 'success' );
remove_action( 'woocommerce_order_status_processing', $spy, 1 );
$order = fresh( $id );
$sent  = $requests[ $start ][1];
check( 'estado', $order->get_status(), 'processing' );
check( 'transacción', $order->get_transaction_id(), (string) details( $id )['id'] );
check( 'importe en centavos', $sent['amount'], 10010 );
check( 'referencia', 1 === preg_match( "/^WC$id-[a-z0-9]{8}$/", $sent['site_transaction_id'] ) );
check( 'clave privada de pruebas', array( $requests[ $start ][2], $requests[ $start ][3] ), array( 'PRIVADA-PRUEBA', 'developers.decidir.com' ) );
check( 'sin Cybersource por defecto', isset( $sent['fraud_detection'] ), false );
check( 'sin intento pendiente', Payments::is_pending( $order ), false );
check( 'sin tarea de consulta', as_has_scheduled_action( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' ), false );
if ( $has_clearsale ) {
	check( 'datos guardados antes de avisar el pago', $seen, array( '4905', 'JOSE PEREZ' ) );
}
$start = count( $requests );
check( 'pagar de nuevo no cobra', array( pay( $id ), calls( $start ) ), array( 'success', array() ) );
check( 'redondeo', array( Payments::cents( 19.99 ), Payments::cents( 1.005 * 100 ), Payments::cents( '1234567.89' ) ), array( 1999, 10050, 123456789 ) );

echo "Cuotas\n";
$id    = order();
$start = count( $requests );
pay( $id, array( 'pwfw_plan' => '6' ) );
$order = fresh( $id );
check( 'recargo en el pedido', array( $order->get_total(), $requests[ $start ][1]['amount'], $requests[ $start ][1]['installments'] ), array( '115.12', 11512, 6 ) );
$before = $order->get_total();
$order->calculate_totals( false );
check( 'el total se mantiene al recalcular', wc_format_decimal( $order->get_total(), 2 ), wc_format_decimal( $before, 2 ) );
$id    = order();
$start = count( $requests );
pay( $id, array( 'pwfw_plan' => '18' ) );
check( 'código propio del plan', array( $requests[ $start ][1]['installments'], details( $id )['installments'] ), array( 18, 12 ) );
$start = count( $requests );
foreach ( array( array( 'pwfw_plan' => '24' ), array( 'pwfw_card' => '65' ), array( 'pwfw_token' => '' ), array( 'pwfw_bin' => '4507990000004905' ), array( 'pwfw_token' => array( 'x' ) ) ) as $bad ) {
	check( 'dato inválido: ' . wp_json_encode( $bad ), 0 === strpos( pay( order(), $bad ), 'Faltan datos' ) );
}
check( 'no llegó a Payway', calls( $start ), array() );

echo "Rechazo y nuevo intento\n";
$id        = order();
$replies[] = 'rejected';
check( 'mensaje', pay( $id, array( 'pwfw_plan' => '6' ) ), 'La tarjeta no tiene fondos suficientes. Usa otra.' );
$order = fresh( $id );
check( 'estado', $order->get_status(), 'failed' );
check( 'sin recargo', $order->get_total(), '100.10' );
check( 'sin datos personales', $order->meta_exists( CardData::META ), false );
check( 'motivo en la nota', false !== strpos( notes( $id ), '51 FONDOS INSUFICIENTES' ) );
check( 'segundo intento', array( pay( $id, array( 'pwfw_plan' => '6' ) ), fresh( $id )->get_status(), fresh( $id )->get_total() ), array( 'success', 'processing', '115.12' ) );
$id        = order();
$replies[] = array( 400, array( 'error_type' => 'invalid_request_error', 'validation_errors' => array( array( 'code' => 'invalid_param', 'param' => 'bin' ) ) ) );
check( 'tarjeta equivocada', 0 === strpos( pay( $id ), 'El número no corresponde' ) );
$id        = order();
$replies[] = array( 401, array( 'message' => 'Invalid authentication credentials' ) );
check( 'clave inválida', 0 === strpos( pay( $id ), 'No pudimos procesar' ) );
$replies[] = array( 402, array( 'id' => 5, 'status' => 'rejected', 'status_details' => array( 'error' => array( 'type' => 'cybersource_error', 'reason' => array( 'id' => -1, 'description' => '' ) ) ) ) );
pay( $id );
check( 'aviso de Cybersource', false !== strpos( notes( $id ), 'revisa la opción' ) );

echo "Respuesta perdida\n";
$id        = order();
$start     = count( $requests );
$replies[] = 'lost';
check( 'se encuentra el pago', array( pay( $id ), fresh( $id )->get_status() ), array( 'success', 'processing' ) );
check( 'un solo cobro', count( array_keys( calls( $start ), 'POST /payments', true ) ), 1 );

$id      = order();
$offline = true;
check( 'sin conexión, queda en espera', array( pay( $id ), fresh( $id )->get_status() ), array( 'success', 'on-hold' ) );
check( 'con tarea de consulta', as_has_scheduled_action( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' ) );
check( 'otro intento espera', 0 === strpos( pay( $id ), 'Todavía estamos confirmando' ) );
$offline = false;
check( 'recién enviado también espera', 0 === strpos( pay( $id ), 'Todavía estamos confirmando' ) );
foreach ( array( 1, 2, 3 ) as $try ) {
	check( "consulta $try", fresh( $id )->get_status(), 'on-hold' );
	Payments::reconcile( $id );
}
check( 'no existe: falla y se puede pagar', array( fresh( $id )->get_status(), pay( $id ), fresh( $id )->get_status() ), array( 'failed', 'success', 'processing' ) );

$id        = order();
$replies[] = 'review';
check( 'en revisión', array( pay( $id ), fresh( $id )->get_status() ), array( 'success', 'on-hold' ) );
$payment                         = array_key_last( $bank );
$bank[ $payment ]['status'] = 'approved';
Payments::reconcile( $id );
check( 'se aprueba después', array( fresh( $id )->get_status(), details( $id )['last4'] ), array( 'processing', '4905' ) );

// El proceso se corta durante el cobro.
$id     = order();
$during = static function () {
	throw new Error( 'corte' );
};
try {
	pay( $id );
} catch ( Error $e ) {
	unset( $e );
}
$during = null;
check( 'corte: queda anotado', array( Payments::is_pending( fresh( $id ) ), as_has_scheduled_action( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' ) ), array( true, true ) );
$start = count( $requests );
check( 'corte: al reintentar no cobra dos veces', array( pay( $id ), fresh( $id )->get_status(), in_array( 'POST /payments', calls( $start ), true ) ), array( 'success', 'processing', false ) );

// Doble clic: el segundo pedido llega durante el cobro.
$id     = order();
$second = null;
$during = static function () use ( $id, &$second, &$during ) {
	$during = null;
	$second = pay( $id );
};
$start = count( $requests );
pay( $id );
check( 'doble clic', array( 0 === strpos( $second, 'Ya estamos procesando' ), count( array_keys( calls( $start ), 'POST /payments', true ) ), fresh( $id )->get_status() ), array( true, 1, 'processing' ) );

// Otro medio pagó el pedido mientras se confirmaba.
$id      = order();
$offline = true;
pay( $id );
$offline = false;
$pending = fresh( $id )->get_meta( Payments::META_PENDING );
$order   = fresh( $id );
$order->payment_complete( 'OTRO' );
$bank[77] = array( 'id' => 77, 'site_transaction_id' => $pending['reference'], 'status' => 'approved', 'amount' => 10010, 'payment_method_id' => 1 );
Payments::reconcile( $id );
check( 'cobro doble avisado', array( false !== strpos( notes( $id ), 'ATENCIÓN' ), fresh( $id )->get_transaction_id() ), array( true, 'OTRO' ) );

// El comercio lo marcó como pagado a mano mientras se confirmaba.
$id      = order();
$offline = true;
pay( $id );
$offline = false;
$pending = fresh( $id )->get_meta( Payments::META_PENDING );
fresh( $id )->update_status( 'processing' );
$bank[78] = array( 'id' => 78, 'site_transaction_id' => $pending['reference'], 'status' => 'approved', 'amount' => 10010, 'payment_method_id' => 1 );
Payments::reconcile( $id );
check( 'marcado a mano: se asocia el cobro', array( fresh( $id )->get_transaction_id(), fresh( $id )->get_status(), strpos( notes( $id ), 'ATENCIÓN' ) ), array( '78', 'processing', false ) );

echo "Devoluciones\n";
$id    = order();
pay( $id );
$start = count( $requests );
check( 'parcial', gateway()->process_refund( $id, '10.10' ), true );
$replies[] = 'lost';
check( 'respuesta perdida, comprobada', gateway()->process_refund( $id, 20 ), true );
$replies[] = array( 500, array() );
check( 'no confirmada', is_wp_error( gateway()->process_refund( $id, 5 ) ) );
$replies[] = array( 400, array( 'validation_errors' => array( array( 'code' => 'invalid_param', 'param' => 'amount' ) ) ) );
check( 'rechazada', is_wp_error( gateway()->process_refund( $id, 5 ) ) );
check( 'más de lo que queda', is_wp_error( gateway()->process_refund( $id, 5000 ) ) );
check( 'el resto', gateway()->process_refund( $id, 70 ), true );
check( 'importes', array( $requests[ $start + 1 ][1], details( $id )['refunded'] ), array( array( 'amount' => 1010 ), 10010 ) );
$id = order();
pay( $id );
$start = count( $requests );
$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => '100.10', 'refund_payment' => true ) );
check( 'total', array( is_wp_error( $refund ), $requests[ $start + 1 ][1], fresh( $id )->get_status() ), array( false, array(), 'refunded' ) );
$id = order();
pay( $id );
$replies[] = 'lost';
check( 'total con respuesta perdida, comprobada', array( gateway()->process_refund( $id, '100.10' ), details( $id )['refunded'], $bank[ details( $id )['id'] ]['amount'] ), array( true, 10010, 10010 ) );
$id = order();
pay( $id );
$payment_id = details( $id )['id'];
$bank[ $payment_id ]['amount'] -= 1000; // Payway devolvió, pero la tienda no llegó a guardarlo.
$start = count( $requests );
check( 'repetida: se registra sin devolver de nuevo', array( gateway()->process_refund( $id, 10 ), details( $id )['refunded'], count( $requests ) - $start ), array( true, 1000, 1 ) );
$bank[ $payment_id ]['amount'] -= 123;
check( 'no coincide con Payway: no devuelve', array( is_wp_error( gateway()->process_refund( $id, 10 ) ), $bank[ $payment_id ]['amount'] ), array( true, 8887 ) );
$offline = true;
check( 'sin conexión: no devuelve', array( is_wp_error( gateway()->process_refund( $id, 10 ) ), details( $id )['refunded'] ), array( true, 1000 ) );
$offline = false;
settings( array( 'testmode' => 'no' ) );
$id    = order();
$start = count( $requests );
pay( $id );
check( 'producción', array( $requests[ $start ][2], $requests[ $start ][3] ), array( 'PRIVADA-REAL', 'ventasonline.payway.com.ar' ) );
settings();
$start = count( $requests );
gateway()->process_refund( $id, 5 );
check( 'devuelve en el ambiente del cobro', $requests[ $start ][3], 'ventasonline.payway.com.ar' );

echo "Dos pasos\n";
$two = static function () use ( &$replies ) {
	$id        = order();
	$replies[] = 'pre_approved';
	pay( $id );
	return $id;
};
$id = $two();
check( 'autorizado', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'on-hold', 'authorized' ) );
check( 'devolución parcial no permitida', is_wp_error( gateway()->process_refund( $id, 5 ) ) );
fresh( $id )->update_status( 'processing' );
check( 'procesar cobra', array( details( $id )['state'], fresh( $id )->get_status(), null !== fresh( $id )->get_date_paid() ), array( 'captured', 'processing', true ) );
$id = $two();
fresh( $id )->update_status( 'cancelled' );
check( 'cancelar anula', array( details( $id )['state'], $bank[ details( $id )['id'] ]['status'] ), array( 'voided', 'annulled' ) );
$id        = $two();
$replies[] = array( 400, array( 'validation_errors' => array( array( 'code' => 'State error', 'param' => 'expired' ) ) ) );
fresh( $id )->update_status( 'completed' );
check( 'si no se cobra, vuelve a espera', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'on-hold', 'authorized' ) );
$replies[] = 'lost';
do_action( 'woocommerce_order_action_pwfw_capture', fresh( $id ) );
check( 'cobro con respuesta perdida', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'processing', 'captured' ) );
$id     = $two();
$refund = wc_create_refund( array( 'order_id' => $id, 'amount' => '100.10', 'refund_payment' => true ) );
check( 'devolver todo anula', array( is_wp_error( $refund ), details( $id )['state'] ), array( false, 'voided' ) );

echo "Payway rechaza una operación\n";
$refused   = array( 402, array( 'id' => 1, 'status' => 'rejected', 'status_details' => array( 'error' => array( 'type' => 'invalid_transaction', 'reason' => array( 'id' => 25, 'description' => 'NO EXISTE ORIGINAL' ) ) ) ) );
$id        = order();
pay( $id );
$replies[] = $refused;
$refund    = wc_create_refund( array( 'order_id' => $id, 'amount' => '100.10', 'refund_payment' => true ) );
check( 'devolución rechazada: no se registra', array( is_wp_error( $refund ), fresh( $id )->get_status(), details( $id )['refunded'], $bank[ details( $id )['id'] ]['status'] ), array( true, 'processing', 0, 'approved' ) );
check( 'y dice el motivo', false !== strpos( $refund->get_error_message(), 'NO EXISTE ORIGINAL' ) );
$replies[] = array( 200, array( 'id' => 1 ) );
check( 'respuesta sin estado: tampoco', array( is_wp_error( gateway()->process_refund( $id, '100.10' ) ), details( $id )['refunded'] ), array( true, 0 ) );
$id        = $two();
$replies[] = $refused;
fresh( $id )->update_status( 'cancelled' );
check( 'anulación rechazada: sigue autorizado y avisa', array( details( $id )['state'], false !== strpos( notes( $id ), 'no se pudo anular' ) ), array( 'authorized', true ) );
$gone                                      = array( 400, array( 'validation_errors' => array( array( 'code' => 'invalid_status', 'param' => 'status' ) ) ) );
$id                                        = $two();
$bank[ details( $id )['id'] ]['status']    = 'approved';
$replies[]                                 = $gone;
fresh( $id )->update_status( 'processing' );
check( 'ya estaba cobrada en Payway: se registra', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'processing', 'captured' ) );
$id                                        = $two();
$bank[ details( $id )['id'] ]['status']    = 'annulled';
$replies[]                                 = $gone;
fresh( $id )->update_status( 'cancelled' );
check( 'ya estaba anulada en Payway: se registra', details( $id )['state'], 'voided' );

echo "Consultas que no se pierden\n";
$task    = static function ( $id ) {
	return as_get_scheduled_actions( array( 'hook' => Payments::HOOK_RECONCILE, 'args' => array( $id ), 'status' => 'pending' ), 'ids' );
};
$unknown = static function () use ( &$offline ) {
	$id      = order();
	$offline = true;
	pay( $id );
	$offline = false;
	return $id;
};
$id  = $unknown();
$cut = static function ( $pre, $args, $url ) {
	if ( strpos( $url, 'siteOperationId' ) ) {
		throw new Error( 'corte' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $cut, 1, 3 );
try {
	ActionScheduler::runner()->process_action( $task( $id )[0] );
} catch ( Throwable $e ) {
	unset( $e );
}
remove_filter( 'pre_http_request', $cut, 1 );
check( 'corte durante la consulta: queda otra programada', array( Payments::is_pending( fresh( $id ) ), count( $task( $id ) ) ), array( true, 1 ) );
as_unschedule_all_actions( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' );
do_action( 'pwfw_daily' );
check( 'sin tarea: la revisión diaria la repone', count( $task( $id ) ), 1 );
$offline = true;
for ( $i = 0; $i < 8; $i++ ) {
	Payments::reconcile( $id );
}
$offline = false;
do_action( 'pwfw_daily' );
check( 'agotadas: avisa y no vuelve a empezar', array( count( $task( $id ) ), false !== strpos( notes( $id ), 'no se pudo confirmar el pago' ) ), array( 0, true ) );
$bank[601] = array( 'id' => 601, 'site_transaction_id' => fresh( $id )->get_meta( Payments::META_PENDING )['reference'], 'status' => 'accredited', 'amount' => 10010, 'payment_method_id' => 1 );
Payments::reconcile( $id );
check( 'acreditado también es cobrado', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'processing', 'captured' ) );

// El proceso se corta con el pago ya anotado y el pedido sin cambiar de estado.
$id  = order();
$cut = static function () {
	throw new Error( 'corte' );
};
add_action( 'woocommerce_pre_payment_complete', $cut );
try {
	pay( $id );
} catch ( Error $e ) {
	unset( $e );
}
remove_action( 'woocommerce_pre_payment_complete', $cut );
$before = array( fresh( $id )->get_status(), count( $task( $id ) ) );
$start  = count( $requests );
Payments::reconcile( $id );
check( 'corte después de cobrar: la tarea completa el pedido', array( $before, fresh( $id )->get_status(), calls( $start ) ), array( array( 'pending', 1 ), 'processing', array() ) );

// Lo mismo, con el pedido ya pagado y el intento sin cerrar.
$id = order();
add_action( 'woocommerce_payment_complete', $cut );
try {
	pay( $id );
} catch ( Error $e ) {
	unset( $e );
}
remove_action( 'woocommerce_payment_complete', $cut );
$before = array( Payments::is_pending( fresh( $id ) ), details( $id )['state'] ?? '', fresh( $id )->get_status() );
$count = count( $bank );
check( 'corte al anotar el cobro: no se pierde ni se repite', array( $before, pay( $id ), Payments::is_pending( fresh( $id ) ), fresh( $id )->get_status(), count( $bank ) - $count ), array( array( true, 'captured', 'processing' ), 'success', false, 'processing', 0 ) );

// Una autorización que no se pudo anular, porque otra operación tenía el pedido o porque Payway no respondió.
$id = $two();
$wpdb->insert( $wpdb->options, array( 'option_name' => "pwfw_lock_$id", 'option_value' => time(), 'autoload' => 'no' ) );
fresh( $id )->update_status( 'cancelled' );
$before = array( details( $id )['state'], count( $task( $id ) ) );
$wpdb->delete( $wpdb->options, array( 'option_name' => "pwfw_lock_$id" ) );
$offline = true;
Payments::reconcile( $id );
$offline  = false;
$before[] = count( $task( $id ) );
Payments::reconcile( $id );
check( 'cancelado con el pedido en uso: se anula después', array( $before, details( $id )['state'], count( $task( $id ) ) ), array( array( 'authorized', 1, 1 ), 'voided', 0 ) );
$id = $two();
fresh( $id )->update_meta_data( 'x', 1 );
Payments::reconcile( $id );
check( 'una autorización sin nada pendiente no se toca', details( $id )['state'], 'authorized' );

$id = order();
pay( $id );
gateway()->process_refund( $id, '50' );
fresh( $id )->update_status( 'pending' );
check( 'devuelto en parte y reabierto: no dice que está pago', 0 === strpos( pay( $id ), 'Este pedido ya tiene un pago' ) );

// Lo cancelan mientras se espera la respuesta.
foreach ( array( 'pre_approved' => array( 'cancelled', 'voided', 'annulled' ), 'approved' => array( 'processing', 'captured', 'approved' ) ) as $status => $expected ) {
	$id = $unknown();
	fresh( $id )->update_status( 'cancelled' );
	$number          = 610 + count( $bank );
	$bank[ $number ] = array( 'id' => $number, 'site_transaction_id' => fresh( $id )->get_meta( Payments::META_PENDING )['reference'], 'status' => $status, 'amount' => 10010, 'payment_method_id' => 1 );
	Payments::reconcile( $id );
	check( "cancelado y después $status", array( fresh( $id )->get_status(), details( $id )['state'], $bank[ $number ]['status'] ), $expected );
}
check( 'si ya se cobró, lo avisa', false !== strpos( notes( $id ), 'ATENCIÓN, el pedido estaba cancelado' ) );

// La anulación de un pedido fallido no se pudo hacer y el cliente vuelve a pagar.
$id      = $two();
$offline = true;
fresh( $id )->update_status( 'failed' );
$offline = false;
$count   = count( $bank );
$result  = pay( $id );
Payments::reconcile( $id );
check( 'fallido con la tarjeta autorizada: usa esa autorización', array( $result, fresh( $id )->get_status(), details( $id )['state'], count( $bank ) - $count ), array( 'success', 'on-hold', 'authorized', 0 ) );

// El proceso se corta mientras se cobra una autorización.
$id  = $two();
$cut = static function ( $pre, $args ) {
	if ( 'PUT' === $args['method'] ) {
		throw new Error( 'corte' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $cut, 1, 2 );
try {
	fresh( $id )->update_status( 'processing' );
} catch ( Error $e ) {
	unset( $e );
}
remove_filter( 'pre_http_request', $cut, 1 );
$before    = array( fresh( $id )->get_status(), details( $id )['state'], count( $task( $id ) ) );
$replies[] = $refused;
Payments::reconcile( $id );
$before[] = fresh( $id )->get_status();
fresh( $id )->update_status( 'processing' );
check( 'corte al cobrar la autorización: no queda como pagado sin cobrar', array( $before, details( $id )['state'], count( $task( $id ) ) ), array( array( 'processing', 'authorized', 1, 'on-hold' ), 'captured', 0 ) );

// WooCommerce rehace el pedido cuando el cliente reintenta: se pierde el recargo del intento que sí se cobró.
$lose = static function ( $status ) use ( &$bank, &$offline ) {
	$id      = order();
	$offline = true;
	pay( $id, array( 'pwfw_plan' => '6' ) );
	$offline = false;
	$order   = fresh( $id );
	$pending = $order->get_meta( Payments::META_PENDING );
	$order->remove_order_items( 'fee' );
	$order->set_total( '100.10' );
	$order->set_status( 'pending' );
	$order->save();
	$bank[ 700 + $id ] = array( 'id' => 700 + $id, 'site_transaction_id' => $pending['reference'], 'status' => $status, 'amount' => 11512, 'payment_method_id' => 1 );
	return $id;
};
$id     = $lose( 'approved' );
$result = pay( $id );
check( 'el recargo cobrado vuelve al pedido', array( $result, fresh( $id )->get_total(), count( fresh( $id )->get_fees() ), details( $id )['cents'] ), array( 'success', '115.12', 1, 11512 ) );
check( 'y se puede devolver completo', gateway()->process_refund( $id, '115.12' ) );
$id = $lose( 'pre_approved' );
pay( $id );
fresh( $id )->update_status( 'processing' );
check( 'en dos pasos se cobra con el recargo', $bank[ 700 + $id ]['amount'], 11512 );
$id    = order();
$order = fresh( $id );
$fee   = new WC_Order_Item_Fee();
$fee->set_total( '15.02' );
$fee->add_meta_data( Payments::META_FEE, 'yes', true );
$order->add_item( $fee );
$order->set_total( '115.12' );
$order->save();
$_POST = array( 'payment_method' => 'bacs' );
do_action( 'woocommerce_before_pay_action', fresh( $id ) );
check( 'con otro medio de pago no se cobra el recargo', array( fresh( $id )->get_total(), count( fresh( $id )->get_fees() ) ), array( '100.10', 0 ) );

// Otro intento cobra justo antes de que la consulta tome el bloqueo.
$id    = $unknown();
$order = fresh( $id );
$order->update_meta_data( '_pwfw_tries', 2 );
$order->save();
$done  = false;
$other = static function ( $query ) use ( &$done, $id ) {
	if ( ! $done && 0 === strpos( $query, 'DELETE FROM' ) && strpos( $query, "pwfw_lock_$id" ) ) {
		$done            = true;
		$order           = fresh( $id );
		$pending         = $order->get_meta( Payments::META_PENDING );
		$pending['time'] -= 500;
		$order->update_meta_data( Payments::META_PENDING, $pending );
		$order->save();
		pay( $id );
	}
	return $query;
};
add_filter( 'query', $other );
Payments::reconcile( $id );
remove_filter( 'query', $other );
check( 'otro intento cobró: no lo marca como fallido', array( fresh( $id )->get_status(), details( $id )['state'] ?? '' ), array( 'processing', 'captured' ) );

$id = order();
pay( $id );
gateway()->process_refund( $id, '100.10' );
fresh( $id )->update_status( 'pending' );
$start = count( $requests );
check( 'devuelto y reabierto: no dice que está pago', array( 0 === strpos( pay( $id ), 'El pago de este pedido ya fue devuelto' ), calls( $start ) ), array( true, array() ) );

$id    = $unknown();
$order = fresh( $id );
$order->set_payment_method( 'cod' );
$order->set_status( 'processing' );
$order->save();
$bank[602] = array( 'id' => 602, 'site_transaction_id' => $order->get_meta( Payments::META_PENDING )['reference'], 'status' => 'approved', 'amount' => 10010, 'payment_method_id' => 1 );
Payments::reconcile( $id );
check( 'contra entrega y además cobrado: avisa', array( false !== strpos( notes( $id ), 'ATENCIÓN' ), Payments::details( fresh( $id ) ) ), array( true, array() ) );

// Mientras Payway responde, el cliente paga en otra pestaña con otra pasarela.
$id     = order();
$during = static function () use ( $id ) {
	$order = fresh( $id );
	$order->set_payment_method( 'mobbex' );
	$order->payment_complete( 'MBX-2' );
};
pay( $id );
$during = null;
check( 'dos pagos a la vez: avisa y conserva el otro', array( fresh( $id )->get_payment_method(), fresh( $id )->get_transaction_id(), false !== strpos( notes( $id ), 'ATENCIÓN' ) ), array( 'mobbex', 'MBX-2', true ) );

// Reintentos y pagos anulados.
$cancelled = static function () use ( $two ) {
	$id = $two();
	fresh( $id )->update_status( 'cancelled' );
	fresh( $id )->update_status( 'pending' );
	return $id;
};
$confirm = static function ( $id, $status ) use ( &$bank ) {
	$number          = 800000 + $id;
	$bank[ $number ] = array( 'id' => $number, 'site_transaction_id' => fresh( $id )->get_meta( Payments::META_PENDING )['reference'], 'status' => $status, 'amount' => 10010, 'payment_method_id' => 1 );
	Payments::reconcile( $id );
};
$id        = $two();
$replies[] = array( 500, array( 'x' => 1 ) );
fresh( $id )->update_status( 'processing' );
fresh( $id )->update_status( 'cancelled' );
fresh( $id )->update_status( 'pending' );
$offline = true;
pay( $id );
$offline = false;
$confirm( $id, 'approved' );
check( 'cobro posterior a uno anulado: no parece de otro medio', array( fresh( $id )->get_status(), details( $id )['state'] ?? '', false !== strpos( notes( $id ), 'ATENCIÓN' ) ), array( 'processing', 'captured', false ) );

$id      = $two();
$payment = details( $id )['id'];
$offline = true;
fresh( $id )->update_status( 'failed' );
$offline                    = false;
$bank[ $payment ]['status'] = 'annulled';
check( 'la autorización ya no existe en Payway: se cobra de nuevo', array( pay( $id ), details( $id )['state'], $payment !== details( $id )['id'] ), array( 'success', 'captured', true ) );

$id        = order();
$replies[] = 'pre_approved';
$during    = static function () use ( $id ) {
	fresh( $id )->update_status( 'cancelled' );
};
pay( $id );
$during = null;
$before = array( details( $id )['state'], count( $task( $id ) ) );
Payments::reconcile( $id );
check( 'cancelado durante la autorización: se anula sola', array( $before, details( $id )['state'], fresh( $id )->get_status() ), array( array( 'authorized', 1 ), 'voided', 'cancelled' ) );

$id      = $two();
$offline = true;
fresh( $id )->update_status( 'cancelled' );
$offline = false;
as_unschedule_all_actions( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' );
$wpdb->insert( $wpdb->options, array( 'option_name' => "pwfw_lock_$id", 'option_value' => time(), 'autoload' => 'no' ) );
Payments::reconcile( $id );
$wpdb->delete( $wpdb->options, array( 'option_name' => "pwfw_lock_$id" ) );
check( 'la tarea encuentra el pedido en uso: se reprograma', count( $task( $id ) ), 1 );

$id        = $two();
$replies[] = $refused;
fresh( $id )->update_status( 'cancelled' );
for ( $i = 0; $i < 12; $i++ ) {
	do_action( 'pwfw_daily' );
	if ( $task( $id ) ) {
		$replies[] = $refused;
		ActionScheduler::runner()->process_action( $task( $id )[0] );
	}
}
$replies = array();
check( 'Payway no deja anular: dos avisos y no sigue', array( substr_count( notes( $id ), 'no se pudo anular' ), count( $task( $id ) ) ), array( 2, 0 ) );

$id        = order();
$replies[] = 'pre_approved';
pay( $id, array( 'pwfw_plan' => '6' ) );
fresh( $id )->update_status( 'failed' );
$_POST = array( 'payment_method' => 'bacs' );
do_action( 'woocommerce_before_pay_action', fresh( $id ) );
check( 'anulado y pagado con otro medio: sin recargo', fresh( $id )->get_total(), '100.10' );

// Un pedido que ya tuvo otro pago vuelve a pagarse, y la respuesta se pierde.
foreach ( array( 'pre_approved' => array( 'on-hold', 'authorized' ), 'approved' => array( 'processing', 'captured' ) ) as $status => $expected ) {
	$id    = order();
	$order = fresh( $id );
	$order->payment_complete( 'MBX-9' );
	fresh( $id )->update_status( 'failed' );
	$offline = true;
	pay( $id );
	$offline = false;
	$confirm( $id, $status );
	check( "pago anterior fallido y uno nuevo $status: vale el nuevo", array( fresh( $id )->get_status(), details( $id )['state'] ?? '', $bank[ 800000 + $id ]['status'], false !== strpos( notes( $id ), 'MBX-9' ) ), array( $expected[0], $expected[1], $status, true ) );
}
$id = $two();
wc_create_refund( array( 'order_id' => $id, 'amount' => '100.10', 'refund_payment' => true ) );
fresh( $id )->update_status( 'pending' );
$replies[] = 'pre_approved';
pay( $id );
fresh( $id )->update_status( 'processing' );
check( 'devuelto entero, reabierto y pagado: se cobra el total, sin avisos falsos', array( details( $id )['cents'], fresh( $id )->get_status(), false !== strpos( notes( $id ), 'no coincide' ) ), array( 10010, 'processing', false ) );
// Otra pasarela registra su cobro justo después de esta autorización.
$id    = $two();
$order = fresh( $id );
$order->set_payment_method( 'mobbex' );
$order->set_transaction_id( 'MBX-3' );
$order->set_status( 'processing' );
$order->save();
check( 'autorizado aquí y cobrado por otra pasarela: se anula', array( end( $bank )['status'], fresh( $id )->get_transaction_id(), fresh( $id )->get_status() ), array( 'annulled', 'MBX-3', 'processing' ) );

$id    = order();
pay( $id );
$order = fresh( $id );
$order->update_meta_data( Payments::META_PENDING, array( 'reference' => 'x', 'mode' => 'test', 'time' => time() ) );
$order->set_transaction_id( 'MBX-4' );
$order->save();
Payments::reconcile( $id );
check( 'dos cobros a la vez y un corte: avisa', array( false !== strpos( notes( $id ), 'ATENCIÓN' ), Payments::is_pending( fresh( $id ) ), fresh( $id )->get_transaction_id() ), array( true, false, 'MBX-4' ) );

// El proceso se corta al guardar la línea del recargo: el total ya lo incluye.
foreach ( array( 'pay' => '115.12', 'other' => '100.10' ) as $next => $expected ) {
	$id  = order();
	$cut = static function ( $query ) {
		if ( false !== strpos( $query, 'Costo de financiación' ) && false !== strpos( $query, 'order_items' ) ) {
			throw new Error( 'corte' );
		}
		return $query;
	};
	add_filter( 'query', $cut );
	try {
		pay( $id, array( 'pwfw_plan' => '6' ) );
	} catch ( Error $e ) {
		unset( $e );
	}
	remove_filter( 'query', $cut );
	$wpdb->delete( $wpdb->options, array( 'option_name' => "pwfw_lock_$id" ) );
	$order  = fresh( $id );
	$before = array( $order->get_total(), count( $order->get_fees() ) );
	if ( Payments::is_pending( $order ) ) {
		$pending         = $order->get_meta( Payments::META_PENDING );
		$pending['time'] -= 500;
		$order->update_meta_data( Payments::META_PENDING, $pending );
		$order->save_meta_data();
	}
	if ( 'pay' === $next ) {
		pay( $id, array( 'pwfw_plan' => '6' ) );
	} else {
		$_POST = array( 'payment_method' => 'bacs' );
		do_action( 'woocommerce_before_pay_action', fresh( $id ) );
	}
	check( "corte al guardar el recargo ($next): no se suma dos veces", array( $before, fresh( $id )->get_total() ), array( array( '115.12', 0 ), $expected ) );
}

$id  = $two();
$cut = static function ( $pre, $args ) use ( $id, &$cut ) {
	if ( 'PUT' === $args['method'] ) {
		remove_filter( 'pre_http_request', $cut, 5 );
		fresh( $id )->update_status( 'cancelled' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $cut, 5, 2 );
Payments::capture( $id );
check( 'cancelado mientras se cobraba: avisa', array( details( $id )['state'], false !== strpos( notes( $id ), 'ATENCIÓN, el pedido estaba cancelado' ) ), array( 'captured', true ) );

$id    = $two();
$order = fresh( $id );
$order->set_status( 'pending' );
$order->save();
Payments::reconcile( $id );
check( 'autorizado y pendiente, sin intento abierto: pasa a espera', fresh( $id )->get_status(), 'on-hold' );

echo "ClearSale\n";
if ( $has_clearsale ) {
	$analysis = static function ( $id ) {
		return (string) fresh( $id )->get_meta( \CSFW\Analysis::META_STATE );
	};
	clearsale( array( 'status_approved' => 'processing' ) );
	$id = $unknown();
	check( 'pago sin confirmar: no se analiza', array( fresh( $id )->get_status(), $analysis( $id ) ), array( 'on-hold', '' ) );
	// Alguien lo envía a mano y ClearSale lo aprueba.
	\CSFW\Analysis::enqueue( fresh( $id ) );
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'aprobado sin pago: no se da por pagado', array( fresh( $id )->get_status(), fresh( $id )->is_paid() ), array( 'on-hold', false ) );
	$id = $unknown();
	\CSFW\Analysis::enqueue( fresh( $id ) );
	\CSFW\Analysis::submit( $id );
	foreach ( array( 1, 2, 3 ) as $try ) {
		Payments::reconcile( $id );
	}
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'retenido y sin pago: queda fallido', array( fresh( $id )->get_status(), fresh( $id )->needs_payment() ), array( 'failed', true ) );
	foreach ( array( 'pre_approved' => 'authorized', 'approved' => 'captured' ) as $status => $state ) {
		$id        = order();
		$replies[] = 'review';
		pay( $id );
		$bank[ array_key_last( $bank ) ]['status'] = $status;
		Payments::reconcile( $id );
		check( "se confirma $state: ahora sí se analiza", array( details( $id )['state'], $analysis( $id ) ), array( $state, 'queued' ) );
		\CSFW\Analysis::submit( $id );
		\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
		check( 'aprobado: cobrado y en proceso', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'processing', 'captured' ) );
	}
	$id        = order();
	$replies[] = 'review';
	pay( $id );
	$payment = array_key_last( $bank );
	\CSFW\Analysis::enqueue( fresh( $id ) );
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'RPA', '99' );
	$bank[ $payment ]['status'] = 'pre_approved';
	Payments::reconcile( $id );
	check( 'rechazado antes de confirmar: se anula', array( fresh( $id )->get_status(), details( $id )['state'], $bank[ $payment ]['status'] ), array( 'csfw-rejected', 'voided', 'annulled' ) );
	clearsale();
	$id = order();
	pay( $id, array( 'pwfw_plan' => '18', 'pwfw_holder' => 'OTRO NOMBRE', 'pwfw_document' => '11111111', 'pwfw_last4' => '0000' ) );
	\CSFW\Analysis::submit( $id );
	$sent    = end( $antifraud )['Orders'][0];
	$payment = $sent['Payments'][0];
	unset( $payment['Date'] );
	ksort( $payment );
	check(
		'pago completo, con los datos confirmados por Payway',
		$payment,
		array(
			'Amount'             => 130.13,
			'CardBin'            => '450799',
			'CardEndNumber'      => '4905',
			'CardExpirationDate' => '12/2034',
			'CardHolderName'     => 'JOSE PEREZ',
			'CardType'           => 3,
			'Nsu'                => '6157',
			'QtyInstallments'    => 12,
			'Type'               => 1,
		)
	);
	check( 'documento', $sent['BillingData']['LegalDocument'], '25123456' );
	check( 'total con recargo', $sent['TotalOrder'], 130.13 );
	check( 'datos personales borrados', fresh( $id )->meta_exists( CardData::META ), false );
	check( 'retenido', fresh( $id )->get_status(), 'csfw-review' );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'aprobado', fresh( $id )->get_status(), 'processing' );

	$id      = $cancelled();
	$offline = true;
	pay( $id );
	$offline = false;
	$count   = count( $antifraud );
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::hold_new();
	\CSFW\Analysis::submit( $id );
	$before = array( fresh( $id )->get_status(), count( $antifraud ) - $count );
	$confirm( $id, 'pre_approved' );
	check( 'segundo intento sin confirmar: no se analiza hasta confirmarse', array( $before, details( $id )['state'], $analysis( $id ) ), array( array( 'on-hold', 0 ), 'authorized', 'queued' ) );
	clearsale( array( 'send_statuses' => array( 'on-hold', 'processing' ), 'status_approved' => '' ) );
	$id = $unknown();
	\CSFW\Analysis::enqueue( fresh( $id ) );
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	$confirm( $id, 'pre_approved' );
	check( 'aprobado antes de confirmar una autorización: no se anula', array( details( $id )['state'], $bank[ 800000 + $id ]['status'] ), array( 'authorized', 'pre_approved' ) );
	clearsale();
	$id        = $two();
	\CSFW\Analysis::submit( $id );
	$replies[] = $refused;
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	$replies[] = $refused;
	fresh( $id )->update_status( 'processing' );
	$before = fresh( $id )->get_status();
	Payments::reconcile( $id );
	check( 'aprobado y dos cobros fallidos: se sigue reintentando', array( $before, fresh( $id )->get_status(), details( $id )['state'] ), array( 'on-hold', 'processing', 'captured' ) );
	$id        = order();
	$replies[] = 'review';
	pay( $id );
	$bank[ array_key_last( $bank ) ]['status'] = 'pre_approved';
	$cut = static function ( $order ) use ( $id ) {
		if ( $order->get_id() === $id && Payments::details( $order ) ) {
			throw new Error( 'corte' );
		}
	};
	add_action( 'woocommerce_after_order_object_save', $cut );
	try {
		Payments::reconcile( $id );
	} catch ( Error $e ) {
		unset( $e );
	}
	remove_action( 'woocommerce_after_order_object_save', $cut );
	Payments::reconcile( $id );
	check( 'corte al anotar la autorización: igual se analiza', array( fresh( $id )->get_status(), details( $id )['state'], $analysis( $id ) ), array( 'on-hold', 'authorized', 'queued' ) );

	$id = $two();
	\CSFW\Analysis::submit( $id );
	check( 'dos pasos: se analiza antes de cobrar', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'csfw-review', 'authorized' ) );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'dos pasos: aprobado se cobra', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'processing', 'captured' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'RPA', '99' );
	check( 'dos pasos: rechazado se anula', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'csfw-rejected', 'voided' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	$offline = true;
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	$offline = false;
	$before  = array( fresh( $id )->get_status(), details( $id )['state'], count( $task( $id ) ) );
	Payments::reconcile( $id );
	check( 'aprobado con Payway caído: se cobra después', array( $before, fresh( $id )->get_status(), details( $id )['state'] ), array( array( 'on-hold', 'authorized', 1 ), 'processing', 'captured' ) );
	\CSFW\Analysis::apply( fresh( $id ), 'FRD', '99' );
	check( 'fraude confirmado después de cobrar: se retiene', fresh( $id )->get_status(), 'csfw-rejected' );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	remove_action( 'csfw_status_received', array( 'PWFW\\ClearSale', 'on_decision' ), 10 );
	\CSFW\Analysis::apply( fresh( $id ), 'RPA', '99' );
	add_action( 'csfw_status_received', array( 'PWFW\\ClearSale', 'on_decision' ), 10, 2 );
	as_unschedule_all_actions( Payments::HOOK_RECONCILE, array( $id ), 'pwfw' );
	do_action( 'pwfw_daily' );
	Payments::reconcile( $id );
	check( 'corte antes de anular un rechazado: la revisión diaria lo anula', details( $id )['state'], 'voided' );
	foreach ( array( 'cancelled', 'failed', 'refunded' ) as $status ) {
		$id = $two();
		\CSFW\Analysis::submit( $id );
		$offline = true;
		fresh( $id )->update_status( $status );
		$offline = false;
		\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
		check( "aprobado después de quedar $status: no se cobra", array( fresh( $id )->get_status(), details( $id )['state'], $bank[ details( $id )['id'] ]['status'] ), array( $status, 'voided', 'annulled' ) );
	}
	$id = $two();
	\CSFW\Analysis::submit( $id );
	$GLOBALS['current_screen'] = new class() {
		public function in_admin() {
			return true;
		}
	};
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) )[0] );
	fresh( $id )->update_status( 'on-hold' );
	wp_set_current_user( 0 );
	unset( $GLOBALS['current_screen'] );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'alguien lo pasó a espera: no se cobra solo y avisa', array( details( $id )['state'], false !== strpos( notes( $id ), 'la autorización no se cobró ni se anuló' ) ), array( 'authorized', true ) );
	clearsale( array( 'status_approved' => 'processing' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	array_push( $replies, $refused, $refused );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	$before = array( fresh( $id )->get_status(), details( $id )['state'] );
	Payments::reconcile( $id );
	check( 'con estado propio, el cobro que falló también se repite', array( $before, fresh( $id )->get_status(), details( $id )['state'] ), array( array( 'on-hold', 'authorized' ), 'processing', 'captured' ) );
	clearsale();
	// El cliente pagó con otra pasarela y ese pago está retenido.
	$id    = $unknown();
	$order = fresh( $id );
	$order->set_payment_method( 'mobbex' );
	$order->set_transaction_id( 'MBX-1' );
	$order->set_date_paid( time() );
	$order->set_status( 'csfw-review' );
	$order->save();
	$bank[603] = array( 'id' => 603, 'site_transaction_id' => $order->get_meta( Payments::META_PENDING )['reference'], 'status' => 'approved', 'amount' => 10010, 'payment_method_id' => 1 );
	Payments::reconcile( $id );
	check( 'dos cobros, uno retenido: avisa y conserva el otro', array( fresh( $id )->get_payment_method(), fresh( $id )->get_transaction_id(), false !== strpos( notes( $id ), 'ATENCIÓN' ) ), array( 'mobbex', 'MBX-1', true ) );
	settings( array( 'clearsale_capture' => 'no' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'opción apagada: espera a una persona', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'on-hold', 'authorized' ) );
	settings();
	clearsale( array( 'passive' => 'yes' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	\CSFW\Analysis::apply( fresh( $id ), 'RPA', '99' );
	check( 'modo pasivo: no toca el pago', array( fresh( $id )->get_status(), details( $id )['state'] ), array( 'on-hold', 'authorized' ) );
	clearsale( array( 'status_approved' => 'completed' ) );
	$id = $two();
	\CSFW\Analysis::submit( $id );
	$start = count( $requests );
	\CSFW\Analysis::apply( fresh( $id ), 'APA', '5' );
	check( 'estado propio: un solo cobro', array( fresh( $id )->get_status(), details( $id )['state'], count( preg_grep( '/^PUT/', calls( $start ) ) ) ), array( 'completed', 'captured', 1 ) );
	clearsale( array( 'methods' => array( 'otro' ) ) );
}
$id    = order();
$start = count( $requests );
if ( $has_clearsale ) {
	pay( $id );
	check( 'sin ClearSale no guarda datos personales ni los pide', array( fresh( $id )->meta_exists( CardData::META ), calls( $start ) ), array( false, array( 'POST /payments' ) ) );
	clearsale();
}

echo "Datos y ajustes\n";
$id    = order();
pay( $id );
$dump  = wp_json_encode( array_map( static function ( $meta ) {
	return $meta->get_data();
}, fresh( $id )->get_meta_data() ) ) . notes( $id );
check( 'ni token ni número completo', array( false !== strpos( $dump, $_POST['pwfw_token'] ), 1 === preg_match( '/\d{13,19}/', $dump ) ), array( false, false ) );
$order = fresh( $id );
$order->set_date_created( time() - 8 * DAY_IN_SECONDS );
$order->update_meta_data( CardData::META, array( 'holder' => 'X' ) );
$order->save();
$trashed = order();
$order   = fresh( $trashed );
$order->set_date_created( time() - 8 * DAY_IN_SECONDS );
$order->update_meta_data( CardData::META, array( 'holder' => 'X' ) );
$order->save();
$order->delete();
CardData::forget_old();
check( 'se borran a los siete días, también en la papelera', array( fresh( $id )->meta_exists( CardData::META ), fresh( $trashed )->get_status(), fresh( $trashed )->meta_exists( CardData::META ) ), array( false, 'trash', false ) );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
$gateway = gateway();
$gateway->init_form_fields();
$gateway->init_settings();
$html = $gateway->generate_settings_html( array(), false );
check( 'la clave privada no se imprime', array( false !== strpos( $html, 'PRIVADA' ), false !== strpos( $html, 'PUBLICA-PRUEBA' ) ), array( false, true ) );
check( 'la clave privada no llega al navegador', false !== strpos( wp_json_encode( PWFW\Gateway::script_data() ), 'PRIVADA' ), false );
check( 'clave vacía conserva la anterior', $gateway->validate_pwfw_secret_field( 'private_key_test', '' ), 'PRIVADA-PRUEBA' );
check( 'plan inválido conserva el anterior', $gateway->validate_pwfw_cards_field( 'cards', array( 1 => '3, x', 65 => '1, 3', 31 => '' ) ), array( 1 => '1, 3, 6:1.15, 12=18:1,3', 65 => '1, 3' ) );
$user = wp_insert_user( array( 'user_login' => 'pwfw' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ) );
wp_set_current_user( $user );
$rest = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payment_gateways/pwfw' ) );
check( 'la API de WooCommerce no muestra la clave privada', array( $rest->get_status(), false !== strpos( wp_json_encode( $rest->get_data() ), 'PRIVADA' ), $rest->get_data()['settings']['public_key_test']['value'] ), array( 200, false, 'PUBLICA-PRUEBA' ) );
$rest = new WP_REST_Request( 'PUT', '/wc/v3/payment_gateways/pwfw' );
$rest->set_body_params( array( 'settings' => array( 'private_key_test' => '', 'title' => 'Tarjeta' ) ) );
$rest = rest_do_request( $rest )->get_status();
check( 'guardar por la API con la clave vacía conserva la anterior', array( $rest, get_option( 'woocommerce_pwfw_settings' )['private_key_test'], get_option( 'woocommerce_pwfw_settings' )['title'] ), array( 200, 'PRIVADA-PRUEBA', 'Tarjeta' ) );
$order = fresh( $id );
$order->update_meta_data( CardData::META, array( 'holder' => 'TITULAR-SECRETO' ) );
$order->save();
$rest = wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', "/wc/v3/orders/$id" ) )->get_data() );
check( 'la API de WooCommerce no muestra los datos del titular', array( false !== strpos( $rest, 'TITULAR-SECRETO' ), false !== strpos( $rest, '_pwfw_payment' ) ), array( false, true ) );
wp_set_current_user( 0 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user );
settings( array( 'cards' => array() ) );
check( 'sin tarjetas no se ofrece', (bool) gateway()->is_available(), false );
settings( array( 'private_key_test' => '' ) );
check( 'sin claves no se ofrece', (bool) gateway()->is_available(), false );
settings();

echo $failures ? "\n$failures fallas\n" : "\nTodo correcto\n";
exit( $failures ? 1 : 0 );
