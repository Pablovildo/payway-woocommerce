/** Página de pago de bloques. */
( function () {
	'use strict';

	const { createElement, useEffect, useRef } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const data = window.wc.wcSettings.getPaymentMethodData
		? window.wc.wcSettings.getPaymentMethodData( 'pwfw', {} )
		: window.wc.wcSettings.getSetting( 'pwfw_data', {} );
	const title = decodeEntities( data.title || '' );

	function Content( { billing, eventRegistration, emitResponse } ) {
		const box = useRef( null );
		const form = useRef( null );
		const total = useRef( 0 );
		total.current = billing.cartTotal.value / 10 ** billing.currency.minorUnit;

		useEffect( () => {
			form.current = form.current || new window.PWFWForm( data, () => total.current );
			box.current.append( form.current.node );
		}, [] );
		useEffect( () => form.current.showPlans(), [ billing.cartTotal.value ] );
		useEffect( () => eventRegistration.onPaymentSetup( () => form.current.tokenize().then(
			( paymentMethodData ) => ( { type: emitResponse.responseTypes.SUCCESS, meta: { paymentMethodData } } ),
			( error ) => ( { type: emitResponse.responseTypes.ERROR, message: error.message } )
		) ), [ eventRegistration.onPaymentSetup ] );

		return createElement( 'div', null, data.description ? createElement( 'p', null, decodeEntities( data.description ) ) : null, createElement( 'div', { ref: box } ) );
	}

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'pwfw',
		label: title,
		ariaLabel: title,
		content: createElement( Content ),
		edit: createElement( 'p', null, title ),
		canMakePayment: () => true,
		supports: { features: data.supports || [ 'products' ] },
	} );
} )();
