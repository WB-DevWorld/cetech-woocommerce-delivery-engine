/*
 * The countdown, the copy buttons, and sending the payment details without loading the page again.
 * Without this script the form still works: it is an ordinary form.
 */
( function () {
	const PICTURE_SIDE = 1600;

	function clock( seconds ) {
		return Math.floor( seconds / 60 ) + ':' + String( seconds % 60 ).padStart( 2, '0' );
	}

	/** Phone pictures are large and slow to send, so they are made smaller here. The shop checks them again. */
	async function smaller( file ) {
		try {
			const picture = await createImageBitmap( file );
			const scale = Math.min( 1, PICTURE_SIDE / Math.max( picture.width, picture.height ) );
			const canvas = document.createElement( 'canvas' );
			canvas.width = Math.round( picture.width * scale );
			canvas.height = Math.round( picture.height * scale );
			canvas.getContext( '2d' ).drawImage( picture, 0, 0, canvas.width, canvas.height );
			const blob = await new Promise( ( done ) => canvas.toBlob( done, 'image/jpeg', 0.8 ) );
			return blob || file;
		} catch {
			return file;
		}
	}

	function start( root ) {
		let ends = 0;
		let asked = 0;
		let busy = false;
		const one = ( selector ) => root.querySelector( selector );
		const kept = () => 'cetech-momo-' + one( '[name="order"]' )?.value;

		/** What was typed survives a phone that loads the page again. It stays in this tab only. */
		function remember() {
			const form = one( '[data-momo-form]' );
			if ( ! form ) {
				return;
			}
			try {
				const typed = {};
				for ( const name of [ 'payer_number', 'transaction_id', 'whatsapp' ] ) {
					typed[ name ] = form.elements[ name ].value;
				}
				sessionStorage.setItem( kept(), JSON.stringify( typed ) );
			} catch {}
		}

		function recall() {
			const form = one( '[data-momo-form]' );
			if ( ! form ) {
				return;
			}
			try {
				for ( const [ name, value ] of Object.entries( JSON.parse( sessionStorage.getItem( kept() ) ) || {} ) ) {
					form.elements[ name ].value = value;
				}
			} catch {}
		}

		function setClock() {
			const left = one( '[data-momo-left]' );
			ends = left ? Date.now() + Number( left.dataset.momoLeft ) * 1000 : 0;
			tick();
		}

		function tick() {
			const left = one( '[data-momo-left]' );
			if ( ! left ) {
				return;
			}
			left.textContent = '(' + clock( Math.max( 0, Math.ceil( ( ends - Date.now() ) / 1000 ) ) ) + ')';
		}

		function show( answer ) {
			if ( answer.status === 'awaiting' ) {
				const time = one( '[data-momo-time]' );
				if ( time ) {
					time.innerHTML = answer.time;
					setClock();
				}
				return;
			}
			if ( one( '[data-momo-poll="' + answer.status + '"]' ) ) {
				return;
			}
			const typing = Boolean( one( '[data-momo-form]' ) );
			try {
				sessionStorage.removeItem( kept() );
			} catch {}
			root.innerHTML = answer.html;
			if ( typing ) {
				one( 'h2' )?.focus();
				root.scrollIntoView( { block: 'start' } );
			}
		}

		async function ask( data, url ) {
			data.append( 'json', '1' );
			const reply = await fetch( url, { method: 'POST', body: data, credentials: 'same-origin' } );
			const answer = await reply.json();
			if ( ! answer.status ) {
				throw new Error( answer.message );
			}
			asked = Date.now();
			return answer;
		}

		function complain( form, message, field ) {
			const line = one( '[data-momo-error]' );
			for ( const input of form.elements ) {
				input.removeAttribute( 'aria-invalid' );
			}
			line.textContent = message;
			const name = { used: 'transaction_id', picture_large: 'picture', picture_missing: 'picture' }[ field ] || field;
			const input = name && form.elements[ name ];
			if ( input ) {
				input.setAttribute( 'aria-invalid', 'true' );
				input.focus();
			} else {
				line.focus();
			}
		}

		root.addEventListener( 'submit', async ( event ) => {
			if ( event.target.matches( '[data-momo-plain]' ) ) {
				return;
			}
			event.preventDefault();
			if ( busy ) {
				return;
			}
			busy = true;
			const form = event.target;
			const button = form.querySelector( 'button[type="submit"]' );
			const label = button.textContent;
			const details = form.matches( '[data-momo-form]' );
			button.disabled = true;
			if ( details ) {
				one( '[data-momo-error]' ).textContent = '';
				button.textContent = button.dataset.busy;
			}
			try {
				const data = new FormData( form );
				const picture = details && form.elements.picture.files[ 0 ];
				if ( picture ) {
					const sent = await smaller( picture );
					data.set( 'picture', sent, sent === picture ? picture.name : 'payment.jpg' );
				}
				const answer = await ask( data, form.action );
				show( answer );
				if ( answer.message && details && form.isConnected ) {
					complain( form, answer.message, answer.field );
				}
			} catch {
				if ( details ) {
					complain( form, button.dataset.offline );
				}
			}
			button.disabled = false;
			button.textContent = label;
			busy = false;
		} );

		root.addEventListener( 'input', remember );

		root.addEventListener( 'click', async ( event ) => {
			const button = event.target.closest( '[data-momo-copy]' );
			if ( ! button ) {
				return;
			}
			const line = one( '[data-momo-copied]' );
			line.textContent = '';
			await navigator.clipboard.writeText( button.dataset.momoCopy );
			line.textContent = line.dataset.text;
		} );

		/** Asks when the time runs out, when the extension becomes possible, every half minute, and when the page is looked at again. */
		async function refresh( now ) {
			const form = one( '[data-momo-form]' );
			const state = one( '[data-momo-poll]' );
			if ( busy || document.hidden || ( ! now && Date.now() - asked < 30000 ) || ( ! form && state?.dataset.momoPoll !== 'submitted' ) ) {
				return;
			}
			asked = Date.now();
			const data = new FormData();
			data.set( 'order', form ? form.elements.order.value : state.dataset.order );
			data.set( 'key', form ? form.elements.key.value : state.dataset.key );
			try {
				const answer = await ask( data, form ? form.action : state.dataset.url );
				if ( ! busy ) {
					show( answer );
				}
			} catch {}
		}

		if ( navigator.clipboard ) {
			root.querySelectorAll( '[data-momo-copy]' ).forEach( ( button ) => ( button.hidden = false ) );
		}
		recall();
		setClock();
		asked = Date.now();
		setInterval( () => {
			tick();
			const left = Math.ceil( ( ends - Date.now() ) / 1000 );
			refresh( ends > 0 && ( left === 299 || left === 0 ) && Date.now() - asked > 2000 );
		}, 1000 );
		document.addEventListener( 'visibilitychange', () => refresh( true ) );
	}

	document.querySelectorAll( '[data-momo]' ).forEach( start );
} )();
