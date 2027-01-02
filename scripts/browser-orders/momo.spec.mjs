/**
 * The separate plugin in manual-momo/: a guest pays by Mobile Money from their own phone, sends the
 * transaction ID, and staff confirm or reject. The Delivery Engine runs beside it, as in a shop.
 */
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';

const PASSWORD = 'throwaway-shop-only';
const NAME = 'Send MoMo yourself';
const WAITING = 'form[data-momo-form]';

function wp( code ) {
	const { work } = test.info().config.metadata;
	const out = execFileSync(
		'php',
		[ join( work, 'downloads', 'wp-cli.phar' ), '--allow-root', `--path=${ join( work, 'site' ) }`, 'eval', code ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'inherit' ] }
	);
	return out ? JSON.parse( out ) : null;
}

const ORDER = ( id ) => wp( `
	$o = wc_get_order( ${ id } ); $p = CetechManualMomo\\Payments::get( ${ id } );
	$notes = wc_get_order_notes( [ 'order_id' => ${ id }, 'type' => 'customer' ] );
	global $wpdb;
	echo wp_json_encode( [
		'order' => $o->get_status(), 'payment' => $p['status'], 'id' => $o->get_transaction_id(), 'paid' => null !== $o->get_date_paid(),
		'by' => $p['decided_by'] ? get_userdata( $p['decided_by'] )->user_login : '', 'by_hand' => $p['by_hand'],
		'stock' => wc_get_product( get_page_by_path( 'test-blanket', OBJECT, 'product' )->ID )->get_stock_quantity(),
		'told' => array_map( static fn( $n ) => $n->content, $notes ),
		'shipments' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cetech_de_shipments WHERE order_id = %d', ${ id } ) ),
	] );` );

const endsIn = ( id, seconds ) => wp( `global $wpdb; $wpdb->update( CetechManualMomo\\Payments::table(), [ 'expires_at' => time() + ${ seconds } ], [ 'order_id' => ${ id } ] );` );

/** Every shopper is somebody else, because one person may have one unpaid MoMo order. */
let shopper = 0;
const run = Date.now().toString().slice( -6 );
const newId = () => `${ run }${ String( ++shopper ).padStart( 5, '0' ) }`;

async function order( page, slug = 'classic-checkout', person = ++shopper, pieces = 1 ) {
	wp( `update_option( 'woocommerce_checkout_page_id', get_page_by_path( '${ slug }' )->ID );` );
	await page.goto( '/product/test-blanket/' );
	await page.getByRole( 'radio', { name: 'Delivery' } ).check();
	await expect( page.locator( 'form.cart' ).getByText( /Standard Delivery.*50\.00/ ).first() ).toBeVisible();
	if ( pieces > 1 ) {
		await page.getByRole( 'spinbutton' ).first().fill( String( pieces ) );
	}
	await page.getByRole( 'button', { name: 'Add to cart', exact: true } ).click();
	await expect( page.getByText( /ha(s|ve) been added to your cart/ ).first() ).toBeVisible();
	await page.goto( `/${ slug }/` );
	await expect( page.getByRole( 'button', { name: 'Place order' } ) ).toBeEnabled();
	await page.waitForLoadState( 'networkidle' );
	const phone = `024${ run.slice( -4 ) }${ String( person ).padStart( 3, '0' ) }`;
	const email = `momo-${ run }-${ person }@example.com`;
	if ( slug === 'checkout' ) {
		await page.getByLabel( 'Email address' ).fill( email );
		await page.getByLabel( 'First name' ).fill( 'Test' );
		await page.getByLabel( 'Last name' ).fill( 'Shopper' );
		await page.getByLabel( 'Address', { exact: true } ).fill( '12 Example Road' );
		await page.getByLabel( 'City' ).fill( 'Accra' );
		await page.getByLabel( 'Region', { exact: true } ).selectOption( { label: 'Greater Accra' } );
		await page.getByLabel( 'Phone (optional)' ).fill( phone );
	} else {
		await page.locator( '#billing_first_name' ).fill( 'Test' );
		await page.locator( '#billing_last_name' ).fill( 'Shopper' );
		await page.locator( '#billing_address_1' ).fill( '12 Example Road' );
		await page.locator( '#billing_city' ).fill( 'Accra' );
		await page.locator( '#billing_state' ).selectOption( { label: 'Greater Accra' } );
		await page.locator( '#billing_phone' ).fill( phone );
		await page.locator( '#billing_email' ).fill( email );
	}
	await page.waitForLoadState( 'networkidle' );
	// Storefront hides the round button behind its label, so the shopper presses the name.
	await page.locator( 'label', { hasText: NAME } ).click();
	await expect( page.getByText( 'Place the order first.' ) ).toBeVisible();
	await page.waitForLoadState( 'networkidle' );
	await page.getByRole( 'button', { name: 'Place order' } ).click();
	return { phone, person };
}

async function received( page ) {
	await page.waitForURL( /\/order-received\/\d+/, { timeout: 25_000 } );
	await expect( page.getByRole( 'heading', { name: 'Send your payment' } ) ).toBeVisible();
	return Number( page.url().match( /order-received\/(\d+)/ )[ 1 ] );
}

async function sendDetails( page, transaction, picture ) {
	await page.getByLabel( 'MoMo number you paid from' ).fill( '020 000 0000' );
	await page.getByLabel( 'Transaction ID' ).fill( transaction );
	if ( picture ) {
		await page.getByLabel( /Picture of the payment/ ).setInputFiles( picture );
	}
	const button = page.getByRole( 'button', { name: 'I have made payment' } );
	// Storefront's fixed bar at the bottom of a phone can lie over the button. Without JavaScript the click then never gets through.
	await button.evaluate( ( element ) => element.scrollIntoView( { block: 'center', behavior: 'instant' } ) );
	await button.click();
}

async function staff( browser, login ) {
	const page = await ( await browser.newContext( { viewport: { width: 1366, height: 900 } } ) ).newPage();
	await page.goto( '/wp-login.php' );
	await page.locator( '#user_login' ).fill( login );
	await page.locator( '#user_pass' ).fill( PASSWORD );
	await page.locator( '#wp-submit' ).click();
	await page.waitForURL( ( url ) => ! url.pathname.includes( 'wp-login' ) );
	return page;
}

const rowOf = ( page, transaction ) => page.locator( 'tr', { hasText: transaction } );

test.describe( 'Manual MoMo', () => {
	test.beforeAll( () => {
		wp( `
			update_option( 'woocommerce_cetech_momo_settings', [ 'enabled' => 'yes', 'account_name' => 'TEST ACCOUNT', 'account_number' => '0200000000' ] );
			foreach ( [ 'momo-cashier' => 'customer', 'momo-manager' => 'shop_manager', 'momo-administrator' => 'administrator' ] as $login => $role ) {
				if ( ! username_exists( $login ) ) { wp_insert_user( [ 'user_login' => $login, 'user_pass' => '${ PASSWORD }', 'user_email' => "$login@example.com", 'role' => $role ] ); }
			}
			get_user_by( 'login', 'momo-cashier' )->add_cap( 'confirm_cetech_momo' );
			// A shop can give this role more rights than WooCommerce does. It must not matter.
			get_role( 'shop_manager' )->add_cap( 'manage_options' );
			get_role( 'shop_manager' )->add_cap( 'confirm_cetech_momo' );
			$p = wc_get_product( get_page_by_path( 'test-blanket', OBJECT, 'product' )->ID ); $p->set_manage_stock( true ); $p->set_stock_quantity( 100 ); $p->save();` );
	} );
	test.afterAll( () => {
		wp( `
			update_option( 'woocommerce_cetech_momo_settings', [ 'enabled' => 'no' ] );
			get_role( 'shop_manager' )->remove_cap( 'manage_options' );
			get_role( 'shop_manager' )->remove_cap( 'confirm_cetech_momo' );
			$p = wc_get_product( get_page_by_path( 'test-blanket', OBJECT, 'product' )->ID ); $p->set_manage_stock( false ); $p->save();` );
	} );

	for ( const slug of [ 'classic-checkout', 'checkout' ] ) {
		test( `${ slug }: paid, checked and confirmed`, async ( { page, browser } ) => {
			await order( page, slug );
			const id = await received( page );
			const before = ORDER( id );
			expect( before ).toMatchObject( { order: 'on-hold', payment: 'awaiting', paid: false, shipments: 0 } );
			await expect( page.getByRole( 'heading', { name: 'Pay for your order' } ) ).toBeVisible();
			await expect( page.locator( '[data-momo]' ) ).toContainText( 'TEST ACCOUNT' );
			await expect( page.locator( '[data-momo]' ) ).toContainText( '150.00' );
			await expect( page.getByRole( 'timer' ) ).toHaveText( /\(1[45]:\d\d\)/ );

			await sendDetails( page, 'paid it' );
			await expect( page.getByRole( 'alert' ).filter( { hasText: 'Enter the transaction ID' } ) ).toBeVisible();
			const transaction = newId();
			await page.reload();
			await expect( page.getByLabel( 'Transaction ID' ) ).toHaveValue( 'paid it' );
			await sendDetails( page, transaction, { name: 'proof.png', mimeType: 'image/png', buffer: await page.screenshot() } );
			await expect( page.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();
			expect( ORDER( id ) ).toMatchObject( { order: 'on-hold', payment: 'submitted', paid: false, shipments: 0 } );

			const cashier = await staff( browser, 'momo-cashier' );
			await cashier.goto( '/wp-admin/admin.php?page=cetech-momo' );
			const row = rowOf( cashier, transaction );
			await expect( row ).toContainText( '150.00' );
			const picture = await cashier.request.get( await row.getByRole( 'link', { name: 'See the picture' } ).getAttribute( 'href' ) );
			expect( picture.headers()[ 'content-type' ] ).toBe( 'image/jpeg' );
			await row.getByText( 'Confirm', { exact: true } ).click();
			await row.getByRole( 'button', { name: /I saw .*150\.00 in the wallet/ } ).click();
			await expect( cashier.getByText( `Order ${ id } is paid.` ) ).toBeVisible();
			expect( ORDER( id ) ).toMatchObject( { order: 'processing', payment: 'confirmed', id: transaction, paid: true, by: 'momo-cashier', by_hand: false, stock: before.stock } );

			await page.reload();
			await expect( page.getByRole( 'heading', { name: 'Payment confirmed' } ) ).toBeVisible();
		} );
	}

	test( 'only customers with a billing address in Ghana see it', async ( { page } ) => {
		wp( `update_option( 'woocommerce_checkout_page_id', get_page_by_path( 'classic-checkout' )->ID );` );
		await page.goto( '/product/test-blanket/' );
		await page.getByRole( 'radio', { name: 'Delivery' } ).check();
		await expect( page.locator( 'form.cart' ).getByText( /Standard Delivery.*50\.00/ ).first() ).toBeVisible();
		await page.getByRole( 'button', { name: 'Add to cart', exact: true } ).click();
		await expect( page.getByText( /ha(s|ve) been added to your cart/ ).first() ).toBeVisible();
		await page.goto( '/classic-checkout/' );
		const method = page.locator( '#payment label', { hasText: NAME } );
		for ( const [ country, times ] of [ [ 'GH', 1 ], [ 'US', 0 ], [ 'GH', 1 ] ] ) {
			await page.waitForLoadState( 'networkidle' );
			await page.locator( '#billing_country' ).selectOption( country, { force: true } );
			await expect( method ).toHaveCount( times );
		}
	} );

	test( 'rejected with a reason, and a used transaction ID', async ( { page, browser } ) => {
		await order( page );
		const first = await received( page );
		const { stock } = ORDER( first );
		const transaction = newId();
		await sendDetails( page, transaction );
		await expect( page.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();

		const other = await ( await browser.newContext() ).newPage();
		await order( other );
		const second = await received( other );
		await sendDetails( other, transaction.toLowerCase() );
		await expect( other.getByText( 'This transaction ID was already used for another order.' ) ).toBeVisible();
		expect( ORDER( second ) ).toMatchObject( { payment: 'awaiting', stock: stock - 1 } );

		const cashier = await staff( browser, 'momo-cashier' );
		await cashier.goto( '/wp-admin/admin.php?page=cetech-momo' );
		const row = rowOf( cashier, transaction );
		await row.getByText( 'Reject', { exact: true } ).click();
		await row.getByRole( 'textbox', { name: /Reason/ } ).fill( 'Only 100 cedis arrived' );
		await row.getByRole( 'button', { name: 'Reject and cancel the order' } ).click();
		await expect( cashier.getByText( 'is cancelled, and the customer gets your reason' ) ).toBeVisible();
		const after = ORDER( first );
		expect( after ).toMatchObject( { order: 'cancelled', payment: 'rejected', id: '', paid: false, by: 'momo-cashier', stock } );
		expect( after.told.join() ).toContain( 'Only 100 cedis arrived.' );
		await page.reload();
		await expect( page.getByText( 'Only 100 cedis arrived.' ) ).toBeVisible();

		// The money may be real after all, so the ID is free again.
		await sendDetails( other, transaction );
		await expect( other.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();
	} );

	test( 'the time runs out, after one extension', async ( { page } ) => {
		const { person } = await order( page );
		const id = await received( page );
		const { stock } = ORDER( id );
		await expect( page.getByRole( 'button', { name: 'Add 15 minutes' } ) ).toHaveCount( 0 );

		const second = await page.context().newPage();
		await order( second, 'classic-checkout', person );
		await expect( second.getByText( 'You already have a Mobile Money order' ) ).toBeVisible();

		endsIn( id, 240 );
		await page.reload();
		await page.getByRole( 'button', { name: 'Add 15 minutes' } ).click();
		await expect( page.getByText( '15 minutes were added.' ) ).toBeVisible();
		await expect( page.getByRole( 'timer' ) ).toHaveText( /\(1[89]:\d\d\)/ );

		// The page notices the end by itself.
		endsIn( id, 5 );
		await page.reload();
		await expect( page.getByRole( 'heading', { name: 'The time to pay ran out' } ) ).toBeVisible();
		expect( ORDER( id ) ).toMatchObject( { order: 'cancelled', payment: 'expired', paid: false, stock: stock + 1 } );

		// No dead end: the items go back, once.
		// The refused second order left the same line in the cart. It must not count twice.
		const old = page.url();
		await page.getByRole( 'button', { name: 'Put the items back in my cart' } ).click();
		await expect( page.getByText( 'Its items are back in your cart' ) ).toBeVisible();
		await expect( page.getByRole( 'spinbutton' ).first() ).toHaveValue( '1' );
		await page.goto( old );
		await expect( page.getByRole( 'button', { name: 'Put the items back in my cart' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'link', { name: 'Go to the shop' } ) ).toBeVisible();
		await page.goto( '/cart/' );
		await expect( page.getByRole( 'spinbutton' ).first() ).toHaveValue( '1' );
	} );

	for ( const slug of [ 'classic-checkout', 'checkout' ] ) {
		test( `${ slug }: the customer cancels, and orders again from the same cart`, async ( { page } ) => {
			await order( page, slug, undefined, 2 );
			const id = await received( page );
			const { stock } = ORDER( id );
			const old = page.url();
			await page.getByText( 'Cancel this order', { exact: true } ).click();
			await expect( page.getByText( 'Already sent the money? Do not cancel.' ) ).toBeVisible();
			await page.getByRole( 'button', { name: 'Yes, cancel this order' } ).click();
			await expect( page.getByText( `Order ${ id } is cancelled. Its items are back in your cart.` ) ).toBeVisible();
			await expect( page.getByRole( 'spinbutton' ).first() ).toHaveValue( '2' );
			expect( ORDER( id ) ).toMatchObject( { order: 'cancelled', payment: 'cancelled', paid: false, stock: stock + 2 } );

			// WooCommerce empties the cart when "Order received" is opened. Not for an order that was cancelled.
			await page.goto( old );
			await expect( page.getByRole( 'heading', { name: 'This order is not waiting for MoMo any more' } ) ).toBeVisible();
			await page.goto( '/cart/' );
			await expect( page.getByRole( 'spinbutton' ).first() ).toHaveValue( '2' );

			// The delivery that was chosen on the product page came back too, and the same person may order again.
			await page.goto( `/${ slug }/` );
			await expect( page.getByRole( 'button', { name: 'Place order' } ) ).toBeEnabled();
			await page.waitForLoadState( 'networkidle' );
			await page.locator( 'label', { hasText: NAME } ).click();
			await page.waitForLoadState( 'networkidle' );
			await page.getByRole( 'button', { name: 'Place order' } ).click();
			await expect.poll( () => page.url(), { timeout: 25_000 } ).toMatch( /order-received/ );
			const again = await received( page );
			expect( again ).not.toBe( id );
			expect( ORDER( again ) ).toMatchObject( { order: 'on-hold', payment: 'awaiting', stock } );
			const totals = wp( `echo wp_json_encode( [ wc_get_order( ${ id } )->get_total(), wc_get_order( ${ again } )->get_total() ] );` );
			expect( totals[ 1 ] ).toBe( totals[ 0 ] );
		} );
	}

	test( 'an order can\'t be cancelled once the details were sent, nor by a stranger', async ( { page, browser, baseURL } ) => {
		await order( page );
		const id = await received( page );
		const open = await ( await browser.newContext( { javaScriptEnabled: false, baseURL } ) ).newPage();
		const stranger = await open.request.post( '/?wc-ajax=cetech_momo', { form: { order: id, key: 'wc_order_wrong', step: 'cancel' } } );
		expect( stranger.status() ).toBe( 404 );
		// The same link in another browser, without JavaScript: no cart to give back there.
		await open.goto( page.url() );
		await open.getByText( 'Cancel this order', { exact: true } ).click();
		await expect( open.getByText( 'The goods go back on sale.' ) ).toBeVisible();

		await sendDetails( page, newId() );
		await expect( page.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();
		await expect( page.getByText( 'Cancel this order', { exact: true } ) ).toHaveCount( 0 );
		await open.getByRole( 'button', { name: 'Yes, cancel this order' } ).click();
		await expect( open.getByText( 'This order can\'t be cancelled here any more.' ) ).toBeVisible();
		expect( ORDER( id ) ).toMatchObject( { order: 'on-hold', payment: 'submitted' } );
	} );

	test( 'the form works without JavaScript', async ( { page, browser, baseURL } ) => {
		await order( page );
		const id = await received( page );
		const plain = await ( await browser.newContext( { javaScriptEnabled: false, baseURL } ) ).newPage();
		await plain.goto( page.url() );
		await sendDetails( plain, 'nothing' );
		await expect( plain.getByText( 'Enter the transaction ID from your MoMo message' ) ).toBeVisible();
		wp( `update_option( 'woocommerce_cetech_momo_settings', [ 'picture' => 'yes' ] + get_option( 'woocommerce_cetech_momo_settings' ) );` );
		await sendDetails( plain, newId() );
		await expect( plain.getByText( 'Add a picture of the payment message.' ) ).toBeVisible();
		wp( `update_option( 'woocommerce_cetech_momo_settings', [ 'picture' => 'no' ] + get_option( 'woocommerce_cetech_momo_settings' ) );` );
		// The open page still asks for the picture, and the browser holds the form back without it.
		await plain.goto( page.url() );
		await sendDetails( plain, newId() );
		await expect( plain.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();
		expect( ORDER( id ) ).toMatchObject( { order: 'on-hold', payment: 'submitted' } );
	} );

	test( 'only chosen staff see the list, and an order changed by hand says so', async ( { page, browser } ) => {
		await order( page );
		const id = await received( page );
		const transaction = newId();
		await sendDetails( page, transaction, { name: 'proof.png', mimeType: 'image/png', buffer: await page.screenshot() } );
		await expect( page.getByRole( 'heading', { name: 'Payment sent for checking' } ) ).toBeVisible();

		const manager = await staff( browser, 'momo-manager' );
		await manager.goto( '/wp-admin/admin.php?page=cetech-momo' );
		await expect( manager.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		for ( const visitor of [ manager, page ] ) {
			const answer = await visitor.request.get( `/wp-admin/admin-post.php?action=cetech_momo_picture&order=${ id }` );
			expect( answer.headers()[ 'content-type' ] ).not.toContain( 'image' );
		}
		const manager_saves = wp( `
			wp_set_current_user( get_user_by( 'login', 'momo-manager' )->ID );
			$s = get_option( 'woocommerce_cetech_momo_settings' ); update_option( 'woocommerce_cetech_momo_settings', [ 'account_number' => '0249999999', 'title' => $s['title'] ?? '${ NAME }' ] + $s );
			echo wp_json_encode( get_option( 'woocommerce_cetech_momo_settings' )['account_number'] );
			wc_get_order( ${ id } )->update_status( 'processing' );` );
		expect( manager_saves ).toBe( '0200000000' );
		expect( ORDER( id ) ).toMatchObject( { order: 'processing', payment: 'confirmed', by: 'momo-manager', by_hand: true } );
	} );

	test( 'too many pieces are refused, and fewer go through when stock is low', async ( { page } ) => {
		// So many can be bought. Unpaid orders of other tests may hold some more.
		const stock = ( pieces ) => wp( `$p = wc_get_product( get_page_by_path( 'test-blanket', OBJECT, 'product' )->ID ); $p->set_stock_quantity( ${ pieces } + wc_get_held_stock_quantity( $p ) ); $p->save(); echo wp_json_encode( $p->get_stock_quantity() );` );
		const before = stock( 15 );
		try {
			await order( page, 'classic-checkout', undefined, 11 );
			await expect( page.getByText( 'at most 10 pieces of one product' ) ).toBeVisible();
			await page.goto( '/cart/' );
			// The cart saves the number a moment after it was typed.
			const saved = page.waitForResponse( ( response ) => /wc\/store\/v1\/(batch|cart)/.test( decodeURIComponent( response.url() ) ) && response.request().method() === 'POST' );
			await page.getByRole( 'spinbutton' ).first().fill( '10' );
			await saved;
			await expect( page.getByRole( 'spinbutton' ).first() ).toHaveValue( '10' );
			await page.goto( '/classic-checkout/' );
			await page.waitForLoadState( 'networkidle' );
			await page.locator( 'label', { hasText: NAME } ).click();
			await page.waitForLoadState( 'networkidle' );
			await page.getByRole( 'button', { name: 'Place order' } ).click();
			expect( ORDER( await received( page ) ) ).toMatchObject( { order: 'on-hold', payment: 'awaiting', stock: before - 10 } );
		} finally {
			stock( 100 );
		}
	} );

	test( 'only an administrator chooses the staff', async ( { browser } ) => {
		const chooses = async ( visitor, form ) => ( await visitor.request.post( '/wp-admin/admin-post.php', { form: { action: 'cetech_momo_staff', ...form } } ) ).text();
		const manager = await staff( browser, 'momo-manager' );
		expect( await chooses( manager, { add: 'momo-manager' } ) ).toContain( 'You may not do this.' );

		const administrator = await staff( browser, 'momo-administrator' );
		await administrator.goto( '/wp-admin/admin.php?page=cetech-momo' );
		await expect( administrator.getByRole( 'button', { name: 'Remove momo-manager' } ) ).toHaveCount( 0 );
		await administrator.getByLabel( 'Username or email of a staff account' ).fill( 'momo-manager' );
		await administrator.getByRole( 'button', { name: 'Add', exact: true } ).click();
		await expect( administrator.getByText( 'momo-manager can now confirm payments.' ) ).toBeVisible();

		// On the list: the payments, but not the choice of staff.
		await manager.goto( '/wp-admin/admin.php?page=cetech-momo' );
		await expect( manager.getByRole( 'heading', { name: 'MoMo payments' } ) ).toBeVisible();
		await expect( manager.getByText( 'Who may confirm payments' ) ).toHaveCount( 0 );
		expect( await chooses( manager, { add: 'momo-cashier' } ) ).toContain( 'You may not do this.' );

		await administrator.getByRole( 'button', { name: 'Remove momo-manager' } ).click();
		await expect( administrator.getByText( 'momo-manager can\'t confirm payments any more.' ) ).toBeVisible();
		await manager.reload();
		await expect( manager.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
	} );
} );
