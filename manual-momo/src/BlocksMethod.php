<?php

declare(strict_types=1);

namespace CetechManualMomo;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** Shows the payment method in WooCommerce's block checkout. */
final class BlocksMethod extends AbstractPaymentMethodType {

	/** @var string */
	protected $name = Gateway::ID;

	public function initialize(): void {
		$this->settings = (array) get_option( Gateway::SETTINGS, [] );
	}

	public function is_active(): bool {
		return Gateway::is_ready();
	}

	/** @return list<string> */
	public function get_payment_method_script_handles(): array {
		wp_register_script( 'cetech-momo-blocks', plugins_url( 'assets/blocks.js', FILE ), [ 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ], VERSION, true );

		return [ 'cetech-momo-blocks' ];
	}

	/** @return array<string, mixed> */
	public function get_payment_method_data(): array {
		return [
			'title'       => Gateway::option( 'title' ),
			'description' => Gateway::option( 'description' ),
			'supports'    => [ 'products' ],
		];
	}
}
