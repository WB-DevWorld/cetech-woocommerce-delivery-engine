/* The manual MoMo method in WooCommerce's block checkout. */
( function () {
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const settings = window.wc.wcSettings.getSetting( 'cetech_momo_data', {} );
	const title = decodeEntities( settings.title || '' );
	const Text = () => createElement( 'p', null, decodeEntities( settings.description || '' ) );

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'cetech_momo',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content: createElement( Text ),
		edit: createElement( Text ),
		canMakePayment: ( { billingAddress } = {} ) =>
			! billingAddress?.country || billingAddress.country === 'GH',
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
