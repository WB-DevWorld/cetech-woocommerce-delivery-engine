<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\EmergencyControl;

use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

/** Always-live Woo boundaries, deliberately independent of storefront feature flags. */
final class EmergencyCheckoutHooks {
	/** Set while a Store API request that places an order is answered; its refusal is logged once, under one reference. */
	private ?RequestContext $submission = null;
	private bool $submission_logged = false;
	public function __construct( private EmergencyControlRuntime $runtime, private ?EmergencyControlResponse $response = null ) { $this->response ??= new EmergencyControlResponse(); }
	public function register(): void {
		add_filter( 'woocommerce_get_cart_item_from_session', [ $this, 'latch_restored_line' ], -100, 3 );
		add_action( 'woocommerce_add_to_cart', [ $this, 'latch_added_line' ], PHP_INT_MAX, 6 );
		add_action( 'woocommerce_cart_item_removed', [ $this->runtime, 'forget_removed_line' ], PHP_INT_MAX, 2 );
		add_action( 'woocommerce_cart_item_restored', [ $this, 'latch_restored_cart_item' ], PHP_INT_MAX, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'bind_order_line' ], PHP_INT_MAX, 4 );
		add_action( 'woocommerce_checkout_order_created', [ $this->runtime, 'freeze_saved_order' ], PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'validate_add_to_cart' ], -100, 6 );
		add_filter( 'woocommerce_add_cart_item_data', [ $this, 'guard_item_data' ], PHP_INT_MAX, 3 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', [ $this, 'validate_store_add_to_cart' ], -100, 2 );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'early_classic' ], -100, 2 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'note_store_api_request' ], 10, 3 );
		add_action( 'woocommerce_store_api_cart_errors', [ $this, 'append_store_cart_errors' ], -100, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'early_store_api' ], -100, 2 );
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'final_classic' ], PHP_INT_MAX, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'final_store_api' ], PHP_INT_MAX, 1 );
		add_action( 'woocommerce_before_pay_action', [ $this, 'before_pay' ], PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_cart_shipping_packages', [ $this->runtime, 'decorate_packages' ], PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_package_rates', [ $this, 'package_rates' ], PHP_INT_MAX, 2 );
	}
	public function latch_restored_line( array $line, array $values, string $key ): array { $this->runtime->latch_line( $key, array_replace( $line, $values ) ); return $line; }
	public function latch_added_line( string $key, mixed $product_id, mixed $quantity, mixed $variation_id = 0, mixed $variation = [], mixed $data = [] ): void {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		$line = is_object( $cart ) && method_exists( $cart, 'get_cart_item' ) ? $cart->get_cart_item( $key ) : null;
		if ( is_array( $line ) ) { $this->runtime->latch_line( $key, $line ); }
	}
	public function bind_order_line( mixed $item, string $key, array $values, mixed $order ): void {
		$this->runtime->latch_line( $key, $values );
		if ( $item instanceof \WC_Order_Item_Product ) { $this->runtime->bind_order_line( $key, $item ); }
	}
	public function latch_restored_cart_item( string $key, mixed $cart ): void {
		$line = is_object( $cart ) && method_exists( $cart, 'get_cart_item' ) ? $cart->get_cart_item( $key ) : null;
		if ( is_array( $line ) ) { $this->runtime->latch_line( $key, $line ); }
	}
	/** Untyped on purpose: WooCommerce passes '' as the variation when a shopper chose none, and other plugins filter $passed. */
	public function validate_add_to_cart( mixed $passed, mixed $product_id, mixed $quantity, mixed $variation_id = 0, mixed $variations = [], mixed $data = [] ): bool {
		if ( ! $passed ) { return false; }
		$product_id = is_numeric( $product_id ) ? (int) $product_id : 0; $variation_id = is_numeric( $variation_id ) ? (int) $variation_id : 0;
		$decision = $this->runtime->product_decision( $product_id, $variation_id > 0 ? $variation_id : null );
		if ( $decision->allowed ) { return true; }
		if ( function_exists( 'wc_add_notice' ) ) { wc_add_notice( EmergencyControlResponse::refusal_message( $decision ), 'error' ); } return false;
	}
	public function validate_store_add_to_cart( mixed $product, mixed $request ): void {
		if ( ! $product instanceof \WC_Product ) { EmergencyControlResponse::reject_store_api( EmergencyControlRuntime::unavailable() ); }
		$variation = $product->is_type( 'variation' ) ? $product->get_id() : null;
		$id = null !== $variation ? $product->get_parent_id() : $product->get_id();
		$decision = $this->runtime->product_decision( $id, $variation );
		if ( ! $decision->allowed ) { EmergencyControlResponse::reject_store_api( $decision ); }
	}
	public function guard_item_data( array $data, int $product_id, int $variation_id ): array {
		$decision = $this->runtime->product_decision( $product_id, $variation_id > 0 ? $variation_id : null );
		if ( ! $decision->allowed ) { EmergencyControlResponse::reject_classic( $decision ); }
		return $data;
	}
	public function early_classic( array $data, \WP_Error $errors ): void { $decision = $this->runtime->cart_decision(); if ( ! $decision->allowed ) { $context = RequestContext::create(); EmergencyControlResponse::log_refusal( $decision, $context ); $view = EmergencyControlResponse::shopper_projection( $decision, $context ); $errors->add( 'cetech_de_checkout_control', $view['message'] . ' Reference: ' . $view['correlation_id'], $view ); } }
	/** Remembers whether the Store API request being answered places an order. The response is never changed. */
	public function note_store_api_request( mixed $response, mixed $handler = null, mixed $request = null ): mixed {
		$submits = $request instanceof \WP_REST_Request && 'POST' === $request->get_method()
			&& 1 === preg_match( '#\A/wc/store(?:/v\d+)?/checkout(?:/\d+)?/?\z#', (string) $request->get_route() );
		$this->submission = $submits ? RequestContext::create() : null; $this->submission_logged = false;
		return $response;
	}
	/** Woo validates cart errors before draft-order hooks; reads/editing must not throw. */
	public function append_store_cart_errors( mixed $errors, mixed $cart ): void {
		unset( $cart );
		if ( ! $errors instanceof \WP_Error ) { return; }
		$decision = $this->runtime->cart_decision();
		if ( ! $decision->allowed ) {
			// Every cart read runs this check too, also the one that builds the refusal's own response.
			$context = $this->submission ?? RequestContext::create();
			if ( null !== $this->submission && ! $this->submission_logged ) { EmergencyControlResponse::log_refusal( $decision, $context ); $this->submission_logged = true; }
			$view = EmergencyControlResponse::shopper_projection( $decision, $context );
			$errors->add( 'cetech_de_checkout_control', $view['message'] . ' Reference: ' . $view['correlation_id'], $view );
		}
	}
	public function early_store_api( mixed $order, mixed $request ): void { $decision = $this->runtime->cart_decision(); if ( ! $decision->allowed ) { $this->submission_logged = true; EmergencyControlResponse::reject_store_api( $decision ); } }
	public function final_classic( int $order_id, array $posted, mixed $order ): void { $decision = $order instanceof \WC_Order ? $this->runtime->final_order_decision( $order, 'classic' ) : EmergencyControlRuntime::unavailable(); if ( ! $decision->allowed ) { EmergencyControlResponse::reject_classic( $decision ); } }
	public function final_store_api( mixed $order ): void { $decision = $order instanceof \WC_Order ? $this->runtime->final_order_decision( $order, 'store_api' ) : EmergencyControlRuntime::unavailable(); if ( ! $decision->allowed ) { $this->submission_logged = true; EmergencyControlResponse::reject_store_api( $decision ); } }
	public function before_pay( mixed $order ): void { $decision = $order instanceof \WC_Order ? $this->runtime->final_order_decision( $order, 'order_pay' ) : EmergencyControlRuntime::unavailable(); if ( ! $decision->allowed ) { $this->response->refuse_order_pay( $decision ); } }
	public function package_rates( array $rates, array $package ): array {
		if ( ! $this->runtime->package_owned( $package ) ) { return $rates; }
		if ( ! $this->runtime->package_allowed( $package ) ) { return []; }
		return array_filter( $rates, static function ( mixed $rate, mixed $key ): bool {
			$method = is_object( $rate ) && method_exists( $rate, 'get_method_id' ) ? $rate->get_method_id() : ( is_string( $key ) && str_starts_with( $key, SelectedOfferShippingMethod::METHOD_ID . ':' ) ? SelectedOfferShippingMethod::METHOD_ID : null );
			return SelectedOfferShippingMethod::METHOD_ID === $method;
		}, ARRAY_FILTER_USE_BOTH );
	}
}
