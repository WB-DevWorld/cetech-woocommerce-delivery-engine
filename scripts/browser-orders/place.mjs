/**
 * Chooses Delivery on a product page and gives the place, as a shopper does once. The page shows a
 * delivery price only for a complete place. It remembers the place and the choice, so a later
 * product opens with its price in one line, and there is nothing left to choose.
 * This shop has no town list, so there is no region to pick: town and area are typed.
 */
export async function chooseDelivery( page ) {
	const choice = page.getByRole( 'radio', { name: 'Delivery' } );
	const remembered = page.locator( 'form.cart' ).getByRole( 'button', { name: 'Change', exact: true } );
	await choice.or( remembered ).first().waitFor();
	const field = ( name ) => page.locator( `form.cart [name="cetech_de_matching_${ name }"]` );
	if ( await field( 'area' ).inputValue() ) {
		return;
	}
	await choice.check();
	await field( 'city' ).fill( 'Accra' );
	await field( 'city' ).press( 'Tab' );
	await field( 'area' ).fill( 'Osu' );
	await field( 'area' ).press( 'Tab' );
}
