/**
 * Places real orders as a guest, the way a shopper does: choose on the product, type the address
 * once in WooCommerce's own checkout form, press Place Order once. No other link is pressed.
 * If one of these fails, shoppers are being refused. Fix the plugin, never the test.
 */
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';
import { chooseDelivery } from './place.mjs';

const STREET = '12 Example Road';
const BLOCKS = 'checkout';
const CLASSIC = 'classic-checkout';

/** The red messages of WooCommerce and of this plugin, and WooCommerce's messages under a field. */
const RED_MESSAGES = '.woocommerce-error, .wc-block-components-notice-banner.is-error, .cetech-de-blocks-notice--incomplete_delivery';
const FIELD_MESSAGES = '.wc-block-components-validation-error';

function visibleTexts( page, selector ) {
	return page.locator( selector ).filter( { visible: true } ).allInnerTexts();
}

function wp( ...args ) {
	const { work } = test.info().config.metadata;
	return execFileSync(
		'php',
		[ join( work, 'downloads', 'wp-cli.phar' ), '--allow-root', `--path=${ join( work, 'site' ) }`, ...args ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	);
}

/** Makes one page the shop's checkout, as the shop owner does in WooCommerce's settings. */
function useCheckout( slug ) {
	wp( 'eval', `update_option( 'woocommerce_checkout_page_id', get_page_by_path( '${ slug }' )->ID );` );
}

async function addToCart( page, { product = 'test-blanket', size, choice, price = '50.00' } ) {
	await page.goto( `/product/${ product }/` );
	if ( size ) {
		await page.getByLabel( 'Size', { exact: true } ).selectOption( size );
	}
	await ( choice === 'Delivery' ? chooseDelivery( page ) : page.getByRole( 'radio', { name: choice } ).check() );
	// The panel closes into one line once the choice is saved.
	const line = choice === 'Delivery' ? new RegExp( `Standard Delivery.*${ price.replace( '.', '\\.' ) }` ) : /Store Pickup.*Test Pickup Point/;
	await expect( page.locator( 'form.cart' ).getByText( line ).first() ).toBeVisible();
	// WooCommerce keeps the button off for a moment after a size is chosen.
	const button = page.getByRole( 'button', { name: 'Add to cart', exact: true } );
	await expect( button ).not.toHaveClass( /\bdisabled\b/ );
	await button.click();
	await expect( page.getByText( 'has been added to your cart' ).first() ).toBeVisible();
}

async function openCheckout( page, slug ) {
	await page.goto( `/${ slug }/` );
	await expect( page.getByRole( 'button', { name: 'Place order' } ) ).toBeEnabled();
	await expect( page.getByRole( 'heading', { name: 'Your deliveries' } ) ).toBeVisible();
	// Both checkouts ask the server once more after opening. Messages may come with that answer.
	await page.waitForLoadState( 'networkidle' );
}

async function typeAddress( page, slug ) {
	if ( slug === BLOCKS ) {
		await page.getByLabel( 'Email address' ).fill( 'shopper@example.com' );
		await page.getByLabel( 'First name' ).fill( 'Test' );
		await page.getByLabel( 'Last name' ).fill( 'Shopper' );
		await page.getByLabel( 'Address', { exact: true } ).fill( STREET );
		await page.getByLabel( 'City' ).fill( 'Accra' );
		await page.getByLabel( 'Region', { exact: true } ).selectOption( { label: 'Greater Accra' } );
		await page.getByLabel( 'Phone (optional)' ).fill( '0200000000' );
		return;
	}
	await page.locator( '#billing_first_name' ).fill( 'Test' );
	await page.locator( '#billing_last_name' ).fill( 'Shopper' );
	await page.locator( '#billing_address_1' ).fill( STREET );
	await page.locator( '#billing_city' ).fill( 'Accra' );
	await page.locator( '#billing_state' ).selectOption( { label: 'Greater Accra' } );
	await page.locator( '#billing_phone' ).fill( '0200000000' );
	await page.locator( '#billing_email' ).fill( 'shopper@example.com' );
}

/** Presses Place Order once and returns the order as the shop saved it. */
async function placeOrder( page ) {
	await page.getByRole( 'button', { name: 'Place order' } ).click();
	try {
		await page.waitForURL( /\/order-received\/\d+/, { timeout: 25_000 } );
	} catch {
		const messages = await visibleTexts( page, `${ RED_MESSAGES }, ${ FIELD_MESSAGES }` );
		throw new Error( `The checkout refused a correct order. It said: ${ messages.join( ' | ' ) || '(nothing)' }` );
	}
	await expect( page.getByText( 'Thank you. Your order has been received.' ) ).toBeVisible();
	return JSON.parse( wp( 'eval-file', join( import.meta.dirname, 'read-order.php' ), page.url().match( /order-received\/(\d+)/ )[ 1 ] ) );
}

for ( const [ name, slug ] of [ [ 'Blocks', BLOCKS ], [ 'Classic', CLASSIC ] ] ) {
	test.describe( `${ name } checkout`, () => {
		test.beforeAll( () => useCheckout( slug ) );

		test( 'delivery, address typed only at checkout', async ( { page } ) => {
			await addToCart( page, { choice: 'Delivery' } );
			await openCheckout( page, slug );
			await typeAddress( page, slug );
			expect( await placeOrder( page ) ).toMatchObject( {
				guest: true,
				payment: 'cod',
				products: [ 'Test Blanket' ],
				total: 150,
				delivery: 50,
				shipping: STREET,
			} );
		} );

		test( 'store pickup', async ( { page } ) => {
			await addToCart( page, { choice: 'Store Pickup' } );
			await openCheckout( page, slug );
			await typeAddress( page, slug );
			expect( await placeOrder( page ) ).toMatchObject( {
				guest: true,
				payment: 'cod',
				products: [ 'Test Blanket' ],
				total: 100,
				delivery: 0,
				method: 'Store Pickup',
				billing: STREET,
			} );
		} );

		test( 'a heavy product has its own delivery price', async ( { page } ) => {
			await addToCart( page, { product: 'test-generator', choice: 'Delivery', price: '150.00' } );
			await openCheckout( page, slug );
			await typeAddress( page, slug );
			expect( await placeOrder( page ) ).toMatchObject( { products: [ 'Test Generator' ], total: 250, delivery: 150, shipping: STREET } );
		} );

		test( 'light products that are heavy together', async ( { page } ) => {
			await addToCart( page, { product: 'test-toolbox', choice: 'Delivery' } );
			await addToCart( page, { product: 'test-toolbox', choice: 'Delivery' } );
			await addToCart( page, { choice: 'Delivery' } );
			await openCheckout( page, slug );
			await typeAddress( page, slug );
			expect( await placeOrder( page ) ).toMatchObject( { total: 450, delivery: 150, shipping: STREET } );
		} );

		test( 'opening the checkout shows no delivery error', async ( { page } ) => {
			await addToCart( page, { choice: 'Delivery' } );
			await openCheckout( page, slug );
			expect( await visibleTexts( page, RED_MESSAGES ) ).toEqual( [] );
		} );

		// A field that shows is not a field that saves (LESSONS_LEARNED.md, lesson 69).
		test( 'the message to the fulfilment team reaches the order and the WhatsApp button', async ( { page } ) => {
			wp( 'option', 'update', 'cetech_de_whatsapp_order_confirmation', '{"number":"447700900123"}', '--format=json' );
			wp( 'option', 'update', 'cetech_de_enable_whatsapp_order_confirmation', '1' );
			try {
				await addToCart( page, { choice: 'Delivery' } );
				await openCheckout( page, slug );
				await typeAddress( page, slug );
				await page.getByLabel( 'Anything to add?' ).fill( 'Call at the gate' );
				expect( await placeOrder( page ) ).toMatchObject( { total: 150, note: 'Call at the gate' } );
				const link = page.getByRole( 'link', { name: 'Send Order Confirmation to Fulfilment via WhatsApp' } );
				await expect( link ).toHaveCount( 1 );
				await expect( link ).toHaveAttribute( 'href', /^https:\/\/wa\.me\/447700900123\?text=.*Test%20Blanket.*Call%20at%20the%20gate$/ );
			} finally {
				wp( 'option', 'update', 'cetech_de_enable_whatsapp_order_confirmation', '0' );
			}
		} );

		if ( slug === BLOCKS ) {
			test( 'delivery of a product with sizes', async ( { page } ) => {
				await addToCart( page, { product: 'test-shirt', size: 'Large', choice: 'Delivery' } );
				await openCheckout( page, slug );
				await typeAddress( page, slug );
				expect( await placeOrder( page ) ).toMatchObject( {
					guest: true,
					payment: 'cod',
					products: [ 'Test Shirt - Large' ],
					total: 140,
					delivery: 50,
					shipping: STREET,
				} );
			} );

			// Payment plugins such as Paystack and Stripe listen while every order is paid, also a cash one.
			test( 'delivery, paid in cash while a payment plugin is active', async ( { page } ) => {
				wp( 'option', 'update', 'browser_orders_payment_plugin', 'yes' );
				try {
					await addToCart( page, { choice: 'Delivery' } );
					await openCheckout( page, slug );
					await typeAddress( page, slug );
					expect( await placeOrder( page ) ).toMatchObject( { payment: 'cod', total: 150, delivery: 50, shipping: STREET } );
					expect( wp( 'option', 'get', 'browser_orders_payment_plugin' ).trim() ).toBe( 'heard cod' );
				} finally {
					wp( 'option', 'delete', 'browser_orders_payment_plugin' );
				}
			} );
		}
	} );
}

/** The server refuses an empty choice at the top of the page, out of sight. The page must say it at the button. */
test( 'Add to cart with nothing chosen says so at the button', async ( { page } ) => {
	for ( const [ product, size ] of [ [ 'test-blanket' ], [ 'test-shirt', 'Large' ] ] ) {
		await page.goto( `/product/${ product }/` );
		if ( size ) {
			await page.getByLabel( 'Size', { exact: true } ).selectOption( size );
			await expect( page.getByRole( 'radio', { name: 'Delivery' } ) ).toBeVisible();
		}
		const button = page.getByRole( 'button', { name: 'Add to cart', exact: true } );
		await expect( button ).not.toHaveClass( /\bdisabled\b/ );
		await button.click();
		const message = page.locator( 'form.cart' ).getByRole( 'alert' ).getByText( 'Please select a delivery option for this product.' );
		await expect( message ).toBeInViewport();
		await expect( button ).toBeInViewport();
		await expect( page.getByRole( 'radio', { name: 'Delivery' } ) ).toBeFocused();
		await expect( page.locator( '.woocommerce-error' ) ).toHaveCount( 0 );

		await chooseDelivery( page );
		await expect( message ).toHaveCount( 0 );
		await expect( page.locator( 'form.cart' ).getByText( /Standard Delivery.*50\.00/ ).first() ).toBeVisible();
		await button.click();
		await expect( page.getByText( 'has been added to your cart' ).first() ).toBeVisible();

		// The next product is opened by somebody new, for whom nothing is remembered.
		await page.context().clearCookies();
		await page.evaluate( () => window.localStorage.clear() );
	}
} );

/**
 * A theme made only of blocks, whose product page uses WooCommerce's "Add to Cart + Options" block.
 * That block sends none of the browser events of the classic form.
 */
test.describe( 'Add to Cart + Options block', () => {
	const template = ( action ) => wp( 'eval-file', join( import.meta.dirname, 'block-product-page.php' ), action );

	test.beforeAll( () => {
		useCheckout( BLOCKS );
		template( 'on' );
	} );
	test.afterAll( () => template( 'off' ) );

	test( 'a product with sizes, opened from the shop list', async ( { page } ) => {
		await page.goto( '/shop/' );
		// Products that need a delivery choice open from the list, they are not refused there.
		await page.getByRole( 'link', { name: 'Select options for “Test Blanket”' } ).click();
		await expect( page ).toHaveURL( /\/product\/test-blanket\// );

		await page.goto( '/product/test-shirt/' );
		await page.getByText( 'Large', { exact: true } ).first().click();
		await chooseDelivery( page );
		await expect( page.locator( 'form.cart' ).getByText( /Standard Delivery.*50\.00/ ).first() ).toBeVisible();
		await page.locator( 'form.cart button[type="submit"]' ).click();
		await expect( page.getByText( 'has been added to your cart' ).first() ).toBeVisible();

		await openCheckout( page, BLOCKS );
		await typeAddress( page, BLOCKS );
		expect( await placeOrder( page ) ).toMatchObject( { products: [ 'Test Shirt - Large' ], total: 140, delivery: 50, shipping: STREET } );
	} );
} );

/** The one place where a refusal is right: the plugin's own check is broken on purpose. */
test.describe( 'a checkout that refuses', () => {
	const CONTROL = 'cetech_de_checkout_control_v1';

	test.beforeAll( () => {
		useCheckout( CLASSIC );
		wp( 'eval', `
			delete_option( 'cetech_de_checkout_refusal_alerts' );
			delete_option( 'cetech_de_refused_checkout_email_state' );
			update_option( 'cetech_de_refused_checkout_email_receivers', [ 'staff@example.com' ], false );
			update_option( 'cetech_de_enable_refused_checkout_emails', 1, false );
			update_option( 'qa_control', get_option( '${ CONTROL }', null ), false );` );
	} );

	test.afterAll( () => {
		wp( 'eval', `
			$before = get_option( 'qa_control', null );
			null === $before || '' === $before ? delete_option( '${ CONTROL }' ) : update_option( '${ CONTROL }', $before, false );
			update_option( 'cetech_de_enable_refused_checkout_emails', 0, false );` );
	} );

	test( 'staff get one email, without customer details', async ( { page } ) => {
		await addToCart( page, { choice: 'Delivery' } );
		await openCheckout( page, CLASSIC );
		await typeAddress( page, CLASSIC );
		await page.waitForLoadState( 'networkidle' );
		wp( 'eval', `update_option( '${ CONTROL }', 'broken', false );` );
		await page.getByRole( 'button', { name: 'Place order' } ).click();
		await expect( page.locator( RED_MESSAGES ).getByText( /Reference: [0-9a-f-]{36}/ ).first() ).toBeVisible();

		wp( 'action-scheduler', 'run', '--hooks=cetech_de_refused_checkout_email' );
		await expect.poll( () => wp( 'eval', `echo (int) ( get_option( 'cetech_de_refused_checkout_email_state' )['last']['sent'] ?? 0 );` ) ).toBe( '1' );
		const email = wp( 'eval', `echo get_option( 'cetech_de_refused_checkout_email_state' )['last']['body'];` );
		expect( email ).toContain( 'This is a technical fault' );
		expect( email ).not.toMatch( /Shopper|shopper@example\.com|0200000000|Example Road/ );
	} );
} );
