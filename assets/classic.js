/** Página de pago clásica y página "Pagar pedido". */
jQuery( function ( $ ) {
	'use strict';

	let slot = null;
	let sending = false;
	let ready = false;
	const form = new window.PWFWForm( window.pwfwData, () => ( slot ? slot.dataset.total : 0 ) );
	const values = document.createElement( 'div' );

	/** WooCommerce rehace esta zona al actualizar el total: el mismo formulario vuelve a su lugar. */
	function place() {
		slot = document.querySelector( '.pwfw-slot' );
		if ( slot && ! slot.contains( form.node ) ) {
			slot.append( form.node, values );
		}
		form.showPlans();
	}

	function clear() {
		values.textContent = '';
		ready = false;
	}

	function start( submit ) {
		if ( sending ) {
			return;
		}
		sending = true;
		clear();
		form.tokenize()
			.then( ( data ) => {
				Object.entries( data ).forEach( ( [ name, value ] ) => {
					const input = document.createElement( 'input' );
					input.type = 'hidden';
					input.name = name;
					input.value = value;
					values.append( input );
				} );
				ready = true;
				sending = false;
				submit();
				ready = false; // Si otro plugin frenó el envío, el cliente puede cambiar los datos.
			} )
			.catch( () => {
				sending = false;
				clear();
				form.error.scrollIntoView( { block: 'center' } );
			} );
	}

	const $checkout = $( 'form.checkout' );
	$checkout.on( 'checkout_place_order_pwfw', () => {
		if ( ready ) {
			return true;
		}
		start( () => $checkout.trigger( 'submit' ) );
		return false;
	} );

	// Un token sirve para un solo intento.
	$( document.body ).on( 'checkout_error', clear );
	$( document.body ).on( 'updated_checkout', place );

	$( '#order_review' ).on( 'submit', function ( event ) {
		if ( $( this ).find( 'input[name=payment_method]:checked' ).val() !== 'pwfw' || ready ) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		$( this ).unblock?.();
		start( () => $( this ).trigger( 'submit' ) );
	} );

	place();
} );
