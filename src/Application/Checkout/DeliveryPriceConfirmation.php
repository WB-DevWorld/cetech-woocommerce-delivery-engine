<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;
use WP_Error;

/**
 * Shows a changed delivery price or promised date before the customer orders (Classic and Blocks checkout).
 *
 * The session remembers the delivery prices the customer was shown: the earlier price of the same
 * selection, and the price on screen now. Placing an order works the prices out again, ignoring
 * WooCommerce's saved rates. If one differs from either, the order is refused once, the new price
 * is shown, and placing the order again confirms it. No price is held.
 *
 * A promised date is treated the same way, with one difference: opening the checkout page counts as
 * seeing its dates. Dates move every day, so a customer who comes back tomorrow is not stopped for
 * the date of today. A date that moves while the page is open still has to be confirmed.
 *
 * Paying for an existing order does not pass through here.
 */
final class DeliveryPriceConfirmation {

	public const SESSION_KEY = 'cetech_de_delivery_prices_shown';

	/** The prices on screen now. SESSION_KEY can hold older ones that still need confirming. */
	public const ON_SCREEN_SESSION_KEY = 'cetech_de_delivery_prices_on_screen';

	/** The currency the remembered prices are in. */
	public const CURRENCY_SESSION_KEY = 'cetech_de_delivery_prices_currency';

	public const ERROR_CODE = 'cetech_de_delivery_price_changed';

	private const STORE_CHECKOUT_ROUTES = [ '/wc/store/v1/checkout', '/wc/store/checkout' ];

	private \Closure $price_hold_active;

	private ?bool $held = null;

	private bool $placing_store_order = false;

	private \Closure $opens_checkout_page;

	/**
	 * @param callable(): bool        $price_hold_active   Whether the separate price hold owns checkout prices.
	 * @param (callable(): bool)|null $opens_checkout_page Whether this request opens the checkout page. Only for tests.
	 */
	public function __construct( private ShippingRateCalculationGate $gate, callable $price_hold_active, ?callable $opens_checkout_page = null ) {
		$this->price_hold_active   = \Closure::fromCallable( $price_hold_active );
		$this->opens_checkout_page = \Closure::fromCallable( $opens_checkout_page ?? self::is_checkout_page_view( ... ) );
	}

	public function register(): void {
		if ( ! $this->gate->is_runtime_active() ) {
			return;
		}

		// Classic: the refresh the checkout page makes, the prices it prints, then placing the order.
		add_action( 'woocommerce_checkout_update_order_review', [ $this, 'forget_saved_rates' ], 10, 0 );
		add_action( 'woocommerce_review_order_before_cart_contents', [ $this, 'remember_shown' ], 10, 0 );
		add_action( 'woocommerce_checkout_process', [ $this, 'forget_saved_rates' ], 100, 0 );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'check_classic' ], 20, 2 );

		// Blocks: every cart response runs the cart_errors hook, and so does placing the order.
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'begin_store_order' ], 5, 2 );
		add_action( 'woocommerce_store_api_cart_errors', [ $this, 'check_store_api' ], 1000, 1 );

		add_action( 'woocommerce_cart_emptied', [ $this, 'forget_shown' ], 10, 0 );
	}

	/** WooCommerce keeps each package's rates in the session and does not notice a new rate card. */
	public function forget_saved_rates(): void {
		$session = $this->session();
		$cart    = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->cart ?? null ) : null;

		if ( null === $session || ! is_object( $cart ) || ! $this->applies() ) {
			return;
		}

		// At most one package for each cart line, plus one for lines the plugin does not manage.
		for ( $index = 0, $last = count( $cart->get_cart() ); $index <= $last; ++$index ) {
			if ( null !== $session->get( 'shipping_for_package_' . $index ) ) {
				$session->set( 'shipping_for_package_' . $index, null );
			}
		}
	}

	/**
	 * Keeps the earlier price of an unchanged selection, so a price that moved in the background is
	 * still confirmed. The same goes for a price that moved because the typed address is more exact
	 * than the place chosen on the product.
	 */
	public function remember_shown(): void {
		$session = $this->session();
		$current = $this->current_prices();

		if ( null === $session || null === $current || [] === $current ) {
			return;
		}

		// Prices in another currency can't be compared, and the customer now sees the new ones.
		if ( null !== $this->earlier_currency() ) {
			$this->forget_shown();
		}
		if ( ShopCurrency::of_cart() !== $session->get( self::CURRENCY_SESSION_KEY ) ) {
			$session->set( self::CURRENCY_SESSION_KEY, ShopCurrency::of_cart() );
		}

		$shown     = $this->remembered( self::SESSION_KEY );
		$shown     = ( $this->opens_checkout_page )() ? $this->with_dates_of( $current, $shown ) : $shown;
		$on_screen = $this->remembered( self::ON_SCREEN_SESSION_KEY );

		if ( $current !== $on_screen ) {
			$session->set( self::ON_SCREEN_SESSION_KEY, $current );
		}

		if ( $this->moved_with_typed_address( $shown, $on_screen, $current ) ) {
			$session->set( self::SESSION_KEY, $shown );
			return;
		}

		$kept = [];

		foreach ( $current as $key => $line ) {
			$earlier      = $this->earlier_dates( $key, $shown, $current );
			$kept[ $key ] = $shown[ $key ] ?? ( [] === $earlier ? $line : array_merge( $line, [ 'dates' => $earlier ] ) );
		}

		if ( $kept !== $this->remembered( self::SESSION_KEY ) ) {
			$session->set( self::SESSION_KEY, $kept );
		}
	}

	/** A page view, not one of the background requests that an open checkout page makes. */
	private static function is_checkout_page_view(): bool {
		return function_exists( 'is_checkout' ) && is_checkout() && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * The earlier prices with the dates of now. A selection that is no longer in the cart has none.
	 *
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $shown
	 * @return array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}>
	 */
	private function with_dates_of( array $current, array $shown ): array {
		foreach ( $shown as $key => $line ) {
			$shown[ $key ]['dates'] = $current[ $key ]['dates'] ?? [];
		}

		return $shown;
	}

	public function forget_shown(): void {
		$this->session()?->set( self::SESSION_KEY, null );
		$this->session()?->set( self::ON_SCREEN_SESSION_KEY, null );
		$this->session()?->set( self::CURRENCY_SESSION_KEY, null );
	}

	public function check_classic( mixed $data, mixed $errors ): void {
		unset( $data );

		$message = $errors instanceof WP_Error ? $this->confirm_or_explain() : null;

		if ( null === $message ) {
			return;
		}

		$errors->add( self::ERROR_CODE, esc_html( $message ) );
		// Makes the checkout page reload its totals, so the new price is on screen.
		$this->session()?->set( 'refresh_totals', true );
	}

	public function begin_store_order( mixed $customer, mixed $request ): void {
		unset( $customer );

		if ( ! self::is_placing_store_order( $request ) ) {
			return;
		}

		$this->placing_store_order = true;
		$this->forget_saved_rates();
	}

	/** The checkout block also sends the form as it is filled in; only a POST places the order. */
	public static function is_placing_store_order( mixed $request ): bool {
		return $request instanceof \WP_REST_Request && 'POST' === $request->get_method() && in_array( $request->get_route(), self::STORE_CHECKOUT_ROUTES, true );
	}

	/** The 409 that WooCommerce sends for a cart error carries the new cart, so the block updates its totals. */
	public function check_store_api( mixed $errors ): void {
		if ( ! $this->placing_store_order ) {
			$this->remember_shown();
			return;
		}

		// Once per order: the refusal itself is answered with a cart, which runs this hook again.
		$this->placing_store_order = false;
		// The block shows only the first error, so behind another one the new price would go unseen.
		$message = $errors instanceof WP_Error && [] === $errors->get_error_codes() ? $this->confirm_or_explain() : null;

		if ( null !== $message ) {
			$errors->add( self::ERROR_CODE, $message );
		}
	}

	/** @return string|null What to tell the customer, or null when every price is the one they were shown. */
	private function confirm_or_explain(): ?string {
		$session = $this->session();
		$current = $this->current_prices();
		$shown   = $this->remembered( self::SESSION_KEY );

		// Without a current price the other checkout checks refuse the order. Without an earlier one nothing changed.
		if ( null === $session || null === $current || [] === $current || [] === $shown ) {
			return null;
		}

		$earlier_currency = $this->earlier_currency();

		if ( null !== $earlier_currency ) {
			$session->set( self::ON_SCREEN_SESSION_KEY, $current );
			$session->set( self::SESSION_KEY, $current );
			$session->set( self::CURRENCY_SESSION_KEY, ShopCurrency::of_cart() );

			/* translators: 1: earlier currency, such as "GHS", 2: new currency */
			return sprintf( __( 'The currency has changed from %1$s to %2$s.', 'cetech-woocommerce-delivery-engine' ), $earlier_currency, ShopCurrency::of_cart() )
				. ' ' . __( 'Your order has not been placed. Check the new total, then place your order again to confirm.', 'cetech-woocommerce-delivery-engine' );
		}

		// The price on screen comes first: a price that moved away and back equals the earlier one.
		$on_screen = $this->remembered( self::ON_SCREEN_SESSION_KEY );
		$changes   = $this->changes( $on_screen, $current );
		$changes   = [] === $changes ? $this->changes( $shown, $current ) : $changes;
		$dates     = $this->date_changes( $shown, $current );
		$dates     = [] === $dates ? $this->date_changes( $on_screen, $current ) : $dates;

		$session->set( self::ON_SCREEN_SESSION_KEY, $current );
		$session->set( self::SESSION_KEY, $current );

		if ( [] === $changes && [] === $dates ) {
			return null;
		}

		$ending = match ( true ) {
			[] === $dates   => __( 'Your order has not been placed. Check the new total, then place your order again to confirm.', 'cetech-woocommerce-delivery-engine' ),
			[] === $changes => __( 'Your order has not been placed. Check the new date, then place your order again to confirm.', 'cetech-woocommerce-delivery-engine' ),
			default         => __( 'Your order has not been placed. Check the new total and the new date, then place your order again to confirm.', 'cetech-woocommerce-delivery-engine' ),
		};

		if ( [] !== $dates ) {
			// An option for today that now arrives later may cost more than the one meant for that day.
			$ending .= ' ' . __( 'You can also choose another delivery option in your cart.', 'cetech-woocommerce-delivery-engine' );
		}

		return implode( ' ', [ ...$changes, ...$dates, $ending ] );
	}

	/**
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $before
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 * @return list<string> One sentence for each price that differs.
	 */
	private function changes( array $before, array $current ): array {
		if ( [] === $before ) {
			return [];
		}

		// A cart or address edited just before the click was never priced on screen: compare the whole.
		if ( [] !== array_diff_key( $current, $before ) ) {
			return $this->same_terms( $before, $current ) ? [] : $this->changed_terms( $before, $current );
		}

		$changes = [];

		foreach ( $current as $key => $line ) {
			if ( $before[ $key ]['fee_later'] !== $line['fee_later'] ) {
				$changes[] = $line['fee_later'] ? $this->fee_later_text( $before[ $key ]['label'] ) : $this->has_price_text( $line );
			} elseif ( $before[ $key ]['cost'] !== $line['cost'] ) {
				$changes[] = sprintf(
					/* translators: 1: delivery name, such as "Delivery to Accra", 2: old price, 3: new price */
					__( 'The price of “%1$s” has changed from %2$s to %3$s.', 'cetech-woocommerce-delivery-engine' ),
					$line['label'],
					$this->price_text( $before[ $key ]['display'] ),
					$this->price_text( $line['display'] )
				);
			}
		}

		return $changes;
	}

	/**
	 * What was shown for a line of now. A typed address or another quantity gives the line a new key,
	 * so then the line with the same delivery option that has gone is asked. A customer who picked
	 * another option has no earlier date.
	 *
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $before
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 * @return array<string, string>
	 */
	private function earlier_dates( string $key, array $before, array $current ): array {
		if ( isset( $before[ $key ] ) ) {
			return $before[ $key ]['dates'];
		}

		$option = $current[ $key ]['option'];
		$gone   = array_filter( array_diff_key( $before, $current ), static fn ( array $line ): bool => $option === $line['option'] );
		$dates  = array_unique( array_column( $gone, 'dates' ), SORT_REGULAR );

		return 1 === count( $dates ) ? reset( $dates ) : [];
	}

	/**
	 * A line without an earlier date is not compared: nobody was shown another day.
	 *
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $before
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 * @return list<string> One sentence for each delivery whose promised date differs.
	 */
	private function date_changes( array $before, array $current ): array {
		$changes = [];

		foreach ( $current as $key => $line ) {
			$earlier = $this->earlier_dates( $key, $before, $current );

			// No date was shown, but the option was still open for today.
			if ( [] === $earlier && isset( $before[ $key ], $line['dates'][ PromiseDateSurfaces::LATER ] ) ) {
				/* translators: 1: delivery name, such as "Delivery to Accra", 2: "Next delivery day after Fri 8 Jan" */
				$changes[] = sprintf( __( 'It is too late today for “%1$s”. New delivery day: %2$s.', 'cetech-woocommerce-delivery-engine' ), $line['label'], implode( ', ', $line['dates'] ) );
				continue;
			}

			if ( [] === $earlier || array_keys( $earlier ) === array_keys( $line['dates'] ) ) {
				continue;
			}

			$changes[] = [] === $line['dates']
				? sprintf(
					/* translators: 1: delivery name, such as "Delivery to Accra", 2: earlier promise, such as "Delivery on Fri 15 Jan" */
					__( 'The date shown for “%1$s” no longer applies: %2$s.', 'cetech-woocommerce-delivery-engine' ),
					$line['label'],
					implode( ', ', $earlier )
				)
				: sprintf(
					/* translators: 1: delivery name, such as "Delivery to Accra", 2: earlier promise, such as "Delivery on Fri 15 Jan", 3: new promise */
					__( 'The date of “%1$s” has changed. Before: %2$s. Now: %3$s.', 'cetech-woocommerce-delivery-engine' ),
					$line['label'],
					implode( ', ', $earlier ),
					implode( ', ', $line['dates'] )
				);
		}

		return $changes;
	}

	/**
	 * Whether the typed address moved the price. If the price was already on screen before the
	 * address changed, something else moved it, such as a coupon.
	 *
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $shown
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $on_screen
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 */
	private function moved_with_typed_address( array $shown, array $on_screen, array $current ): bool {
		if ( [] === $shown || [] === array_diff_key( $current, $shown ) || ! $this->follows_checkout_address() ) {
			return false;
		}

		$moved_before = [] !== $on_screen && [] === array_diff_key( $on_screen, $shown ) && $this->same_terms( $on_screen, $current );

		return ! $moved_before && ! $this->same_terms( $shown, $current );
	}

	/**
	 * A fee that is agreed after the order also costs 0 here, but it is not the same as free.
	 *
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $shown
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 */
	private function same_terms( array $shown, array $current ): bool {
		return $this->total( $shown, 'cost' ) === $this->total( $current, 'cost' )
			&& count( array_filter( array_column( $shown, 'fee_later' ) ) ) === count( array_filter( array_column( $current, 'fee_later' ) ) );
	}

	/**
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $shown
	 * @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $current
	 *
	 * @return list<string>
	 */
	private function changed_terms( array $shown, array $current ): array {
		$later_before = array_filter( $shown, static fn ( array $line ): bool => $line['fee_later'] );
		$later_now    = array_filter( $current, static fn ( array $line ): bool => $line['fee_later'] );

		if ( count( $later_now ) > count( $later_before ) ) {
			return [ $this->fee_later_text( (string) reset( $later_now )['label'] ) ];
		}

		if ( count( $later_now ) < count( $later_before ) ) {
			return array_values( array_map( fn ( array $line ): string => $this->has_price_text( $line ), array_diff_key( $current, $shown, $later_now ) ) );
		}

		return [
			sprintf(
				/* translators: 1: old price, 2: new price */
				__( 'The delivery price has changed from %1$s to %2$s.', 'cetech-woocommerce-delivery-engine' ),
				$this->price_text( $this->total( $shown, 'display' ) ),
				$this->price_text( $this->total( $current, 'display' ) )
			),
		];
	}

	private function fee_later_text( string $label ): string {
		/* translators: %s: delivery name, such as "Delivery to Tamale" */
		return sprintf( __( 'There is no delivery price yet for “%s”.', 'cetech-woocommerce-delivery-engine' ), $label ) . ' ' . FeeAfterOrder::explanation();
	}

	/** @param array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>} $line */
	private function has_price_text( array $line ): string {
		/* translators: 1: delivery name, such as "Delivery to Accra", 2: price */
		return sprintf( __( '“%1$s” now has a price: %2$s.', 'cetech-woocommerce-delivery-engine' ), $line['label'], $this->price_text( $line['display'] ) );
	}

	/**
	 * The delivery prices WooCommerce has just worked out, one for each delivery group.
	 *
	 * @return array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}>|null Null when a group has no price.
	 */
	private function current_prices(): ?array {
		if ( null === $this->session() || ! $this->applies() ) {
			return null;
		}

		$chosen   = $this->session()->get( 'chosen_shipping_methods' );
		$packages = WC()->shipping()->get_packages();
		$with_tax = is_object( WC()->cart ?? null ) && WC()->cart->display_prices_including_tax();
		$prices   = [];

		foreach ( is_array( $packages ) ? $packages : [] as $index => $package ) {
			if ( ! is_array( $package ) || ! DeliveryGroupIdentity::is_managed_package( $package ) ) {
				continue;
			}

			$rate = $this->chosen_rate( is_array( $package['rates'] ?? null ) ? $package['rates'] : [], is_array( $chosen ) ? ( $chosen[ $index ] ?? null ) : null );

			if ( null === $rate ) {
				return null;
			}

			$cost    = (float) $rate->get_cost();
			$display = $with_tax ? $cost + (float) $rate->get_shipping_tax() : $cost;

			$prices[ $this->selection_key( $package ) ] = [
				'label'     => $this->label( $rate, $package ),
				'cost'      => $this->amount( $cost ),
				'display'   => $this->amount( $display ),
				'fee_later' => FeeAfterOrder::is_marked_rate( $rate ),
				'option'    => trim( (string) ( DeliveryGroupIdentity::package_meta( $package )['offer_public_label'] ?? '' ) ),
				'dates'     => PromiseDateSurfaces::dates_for_cart_items( is_array( $package['contents'] ?? null ) ? $package['contents'] : [] ),
			];
		}

		return $prices;
	}

	/** Two deliveries to one place share a rate label, so the delivery option is named as well. */
	private function label( object $rate, array $package ): string {
		$label  = trim( (string) $rate->get_label() );
		$option = trim( (string) ( DeliveryGroupIdentity::package_meta( $package )['offer_public_label'] ?? '' ) );

		return '' === $option || str_contains( $label, $option ) ? $label : $label . ' (' . $option . ')';
	}

	/** @param array<string, mixed> $rates */
	private function chosen_rate( array $rates, mixed $chosen ): ?object {
		$rate = is_string( $chosen ) && isset( $rates[ $chosen ] ) ? $rates[ $chosen ] : reset( $rates );

		return is_object( $rate ) && SelectedOfferShippingMethod::METHOD_ID === $rate->get_method_id() ? $rate : null;
	}

	/**
	 * What the customer chose, apart from its price: the same key with another price means the price changed.
	 *
	 * @param array<string, mixed> $package
	 */
	private function selection_key( array $package ): string {
		$lines = [];

		foreach ( is_array( $package['contents'] ?? null ) ? $package['contents'] : [] as $key => $item ) {
			$lines[ (string) $key ] = (string) ( $item['quantity'] ?? '' );
		}

		ksort( $lines, SORT_STRING );
		$destination = is_array( $package['destination'] ?? null ) ? $package['destination'] : [];
		ksort( $destination, SORT_STRING );

		return hash(
			'sha256',
			(string) wp_json_encode(
				[
					DeliveryGroupIdentity::package_meta( $package )['group_id'] ?? '',
					$destination,
					$lines,
					ShopCurrency::of_cart(),
				]
			)
		);
	}

	/** @return array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> */
	private function remembered( string $session_key ): array {
		$stored = $this->session()?->get( $session_key );
		$shown  = [];

		foreach ( is_array( $stored ) ? $stored : [] as $key => $line ) {
			if ( is_array( $line ) && is_string( $line['label'] ?? null ) && is_string( $line['cost'] ?? null ) && is_string( $line['display'] ?? null ) ) {
				$shown[ (string) $key ] = [ 'label' => $line['label'], 'cost' => $line['cost'], 'display' => $line['display'], 'fee_later' => true === ( $line['fee_later'] ?? false ), 'option' => is_string( $line['option'] ?? null ) ? $line['option'] : '', 'dates' => array_filter( is_array( $line['dates'] ?? null ) ? $line['dates'] : [], 'is_string' ) ];
			}
		}

		return $shown;
	}

	/** @param array<string, array{label: string, cost: string, display: string, fee_later: bool, option: string, dates: array<string, string>}> $lines */
	private function total( array $lines, string $field ): string {
		return $this->amount( array_sum( array_map( 'floatval', array_column( $lines, $field ) ) ) );
	}

	/** Prices are compared as the shop prints them. A difference nobody can see is not a change. */
	private function amount( float $value ): string {
		return number_format( $value, function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2, '.', '' );
	}

	private function price_text( string $amount ): string {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/** The currency of the remembered prices, when the shopper has changed it since. */
	private function earlier_currency(): ?string {
		$earlier = $this->session()?->get( self::CURRENCY_SESSION_KEY );

		return is_string( $earlier ) && '' !== $earlier && ShopCurrency::of_cart() !== $earlier ? $earlier : null;
	}

	private function follows_checkout_address(): bool {
		$cart = WC()->cart ?? null;

		return is_object( $cart ) && [] !== array_filter( $cart->get_cart(), static fn ( mixed $item ): bool => is_array( $item ) && isset( $item[ CustomerCartContext::FOLLOWS_CHECKOUT_KEY ] ) );
	}

	/** The price hold, when a shop has adopted it, has its own confirmation. */
	private function applies(): bool {
		$this->held ??= ( $this->price_hold_active )();

		return ! $this->held;
	}

	private function session(): ?object {
		$session = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->session ?? null ) : null;

		return is_object( $session ) && method_exists( $session, 'get' ) && method_exists( $session, 'set' ) ? $session : null;
	}
}
