/**
 * Formulario de tarjeta común a las dos páginas de pago.
 *
 * Los campos no tienen atributo name: el número y el código de seguridad van directo del
 * navegador a Payway y nunca se envían a la tienda.
 */
( function () {
	'use strict';

	// Redes con numeración inconfundible. Las demás tarjetas se muestran siempre.
	const NETWORKS = {
		visa: /^4/,
		mastercard: /^(5[1-5]|222[1-9]|22[3-9]|2[3-6]|27[01]|2720)/,
		amex: /^3[47]/,
		diners: /^3(0[0-5]|6|8)/,
	};
	const FIELDS = [
		[ 'number', 'cc-number', 'numeric', 23 ],
		[ 'holder', 'cc-name', 'text', 60 ],
		[ 'expiry', 'cc-exp', 'numeric', 7 ],
		[ 'cvv', 'cc-csc', 'numeric', 4 ],
		[ 'document', 'off', 'numeric', 14 ],
	];
	let count = 0;

	const digits = ( value ) => value.replace( /\D/g, '' );

	function luhn( number ) {
		let sum = 0;
		for ( let i = 0; i < number.length; i++ ) {
			let digit = +number[ number.length - 1 - i ];
			if ( i % 2 ) {
				digit = digit > 4 ? digit * 2 - 9 : digit * 2;
			}
			sum += digit;
		}
		return sum % 10 === 0;
	}

	class PWFWForm {
		/**
		 * @param {Object}   data  Datos de Gateway::script_data().
		 * @param {Function} total Devuelve el total actual.
		 */
		constructor( data, total ) {
			this.data = data;
			this.total = total;
			this.id = 'pwfw-' + ++count;
			this.inputs = {};
			this.node = document.createElement( 'div' );
			this.node.className = 'pwfw-form';
			if ( data.test ) {
				this.node.append( this.text( 'p', 'pwfw-test', data.text.testmode ) );
			}
			for ( const [ key, autocomplete, mode, max ] of FIELDS ) {
				const input = document.createElement( 'input' );
				input.type = 'text';
				input.autocomplete = autocomplete;
				input.inputMode = mode;
				input.maxLength = max;
				input.className = 'input-text';
				this.field( key, input );
			}
			this.field( 'card', document.createElement( 'select' ) );
			this.field( 'plan', document.createElement( 'select' ) );
			this.error = this.text( 'p', 'pwfw-error', '' );
			this.error.setAttribute( 'role', 'alert' );
			this.node.append( this.error );

			this.inputs.number.addEventListener( 'input', () => this.onNumber() );
			this.inputs.expiry.addEventListener( 'input', () => {
				const value = digits( this.inputs.expiry.value );
				this.inputs.expiry.value = value.length > 2 ? value.slice( 0, 2 ) + '/' + value.slice( 2 ) : value;
			} );
			this.inputs.card.addEventListener( 'change', () => this.showPlans() );
			this.showCards();
		}

		text( tag, name, value ) {
			const node = document.createElement( tag );
			node.className = name;
			node.textContent = value;
			return node;
		}

		field( key, input ) {
			const box = this.text( 'p', 'pwfw-field pwfw-' + key, '' );
			const label = this.text( 'label', '', this.data.text[ key ] );
			input.id = label.htmlFor = this.id + '-' + key;
			input.addEventListener( 'input', () => this.fail( '' ) );
			box.append( label, input );
			this.inputs[ key ] = input;
			this.node.append( box );
		}

		network() {
			const number = digits( this.inputs.number.value );
			return Object.keys( NETWORKS ).find( ( name ) => NETWORKS[ name ].test( number ) ) || '';
		}

		onNumber() {
			const input = this.inputs.number;
			const number = digits( input.value ).slice( 0, 19 );
			const atEnd = input.selectionStart === input.value.length;
			if ( atEnd ) {
				input.value = this.network() === 'amex'
					? number.replace( /^(\d{4})(\d{1,6})?(\d+)?/, ( all, a, b, c ) => [ a, b, c ].filter( Boolean ).join( ' ' ) )
					: number.replace( /(\d{4})(?=\d)/g, '$1 ' );
			}
			if ( this.network() !== this.shown ) {
				this.showCards();
			}
		}

		options( select, items ) {
			const previous = select.value;
			select.textContent = '';
			if ( items.length !== 1 ) {
				select.append( new Option( this.data.text.choose, '' ) );
			}
			items.forEach( ( [ value, label ] ) => select.append( new Option( label, value ) ) );
			if ( items.some( ( [ value ] ) => String( value ) === previous ) ) {
				select.value = previous;
			}
		}

		/** Muestra las tarjetas compatibles con el número escrito. */
		showCards() {
			this.shown = this.network();
			const cards = this.data.cards.filter( ( card ) => ( this.shown ? card.network === this.shown : true ) || ! NETWORKS[ card.network ] );
			this.options( this.inputs.card, cards.map( ( card ) => [ card.id, card.name ] ) );
			this.showPlans();
		}

		money( amount ) {
			return new Intl.NumberFormat( this.data.locale, { style: 'currency', currency: this.data.currency } ).format( amount );
		}

		/** El importe es informativo: la tienda lo calcula de nuevo al cobrar. */
		showPlans() {
			const card = this.data.cards.find( ( item ) => String( item.id ) === this.inputs.card.value );
			const base = +this.total() || 0;
			const factor = 10 ** this.data.decimals;
			this.options( this.inputs.plan, ( card ? card.plans : [] ).map( ( plan ) => {
				const total = base + Math.round( ( base * ( plan.rate - 1 ) + 1e-9 ) * factor ) / factor;
				const text = ( plan.count === 1 && plan.rate === 1 ? this.data.text.one : this.data.text.many )
					.replace( '{count}', plan.count )
					.replace( '{amount}', this.money( total / plan.count ) )
					.replace( '{total}', this.money( total ) );
				return [ plan.code, text ];
			} ) );
		}

		fail( message, key ) {
			this.error.textContent = message;
			Object.values( this.inputs ).forEach( ( input ) => input.removeAttribute( 'aria-invalid' ) );
			if ( key ) {
				this.inputs[ key ].setAttribute( 'aria-invalid', 'true' );
			}
		}

		/** Primer dato inválido, o vacío. */
		invalid() {
			const number = digits( this.inputs.number.value );
			const network = this.network();
			const [ month, year ] = [ digits( this.inputs.expiry.value ).slice( 0, 2 ), digits( this.inputs.expiry.value ).slice( -2 ) ];
			const now = new Date();
			if ( number.length < 13 || ( network && ! luhn( number ) ) ) {
				return 'number';
			}
			if ( ! this.data.cards.some( ( card ) => ( network ? card.network === network : true ) || ! NETWORKS[ card.network ] ) ) {
				return 'network';
			}
			if ( this.inputs.holder.value.trim().length < 2 || digits( this.inputs.holder.value ).length > 6 ) {
				return 'holder';
			}
			if ( ! /^(\d{4}|\d{6})$/.test( digits( this.inputs.expiry.value ) ) || +month < 1 || +month > 12 || new Date( 2000 + +year, +month, 1 ) <= now ) {
				return 'expiry';
			}
			if ( ! /^\d{3,4}$/.test( this.inputs.cvv.value.trim() ) ) {
				return 'cvv';
			}
			if ( ! /^\d{6,11}$/.test( digits( this.inputs.document.value ) ) ) {
				return 'document';
			}
			return this.inputs.card.value ? ( this.inputs.plan.value ? '' : 'plan' ) : 'card';
		}

		/**
		 * Cambia los datos de la tarjeta por un token de un solo uso.
		 *
		 * @return {Promise<Object>} Campos que recibe la tienda. Si falla, rechaza con el mensaje.
		 */
		async tokenize() {
			const text = this.data.text;
			const reject = ( key ) => {
				const message = text[ 'e_' + key ];
				this.fail( message, this.inputs[ key ] ? key : 'number' );
				throw new Error( message );
			};
			const key = this.invalid();
			if ( key ) {
				reject( key );
			}
			const month = digits( this.inputs.expiry.value ).slice( 0, 2 );
			const year = digits( this.inputs.expiry.value ).slice( -2 );
			const documentNumber = digits( this.inputs.document.value );
			const holder = this.inputs.holder.value.trim();
			let response, token;
			const abort = new AbortController();
			const timer = setTimeout( () => abort.abort(), 30000 );
			try {
				response = await fetch( this.data.url, {
					method: 'POST',
					credentials: 'omit',
					referrerPolicy: 'no-referrer',
					signal: abort.signal,
					headers: { apikey: this.data.key, 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						card_number: digits( this.inputs.number.value ),
						card_expiration_month: month,
						card_expiration_year: year,
						security_code: this.inputs.cvv.value.trim(),
						card_holder_name: holder,
						card_holder_identification: { type: 'dni', number: documentNumber },
					} ),
				} );
				token = await response.json();
			} catch ( e ) {
				reject( 'connect' );
			} finally {
				clearTimeout( timer );
			}
			if ( ! response.ok || ! token.id ) {
				reject( response.status === 400 || response.status === 422 ? 'data' : 'connect' );
			}
			return {
				pwfw_token: token.id,
				pwfw_bin: token.bin,
				pwfw_last4: token.last_four_digits,
				pwfw_holder: holder,
				pwfw_document: documentNumber,
				pwfw_month: month,
				pwfw_year: year,
				pwfw_card: this.inputs.card.value,
				pwfw_plan: this.inputs.plan.value,
			};
		}
	}

	window.PWFWForm = PWFWForm;
} )();
