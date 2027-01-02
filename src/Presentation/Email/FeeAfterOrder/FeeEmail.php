<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Presentation\Email\FactsEmail;
use WC_Order;

/** What both delivery fee emails share: the order and its agreement. */
abstract class FeeEmail extends FactsEmail {

	protected ?FeeArrangement $arrangement = null;

	public function __construct() {
		$this->placeholders = [
			'{order_date}'   => '',
			'{order_number}' => '',
			'{delivery_fee}' => '',
		];

		parent::__construct();
	}

	/** False when there is nothing (left) to write about. */
	protected function prepare( int $order_id ): bool {
		$order             = $order_id > 0 ? wc_get_order( $order_id ) : null;
		$this->arrangement = $order instanceof WC_Order ? FeeArrangementStore::read( $order ) : null;

		if ( ! $order instanceof WC_Order || null === $this->arrangement ) {
			return false;
		}

		$this->object                         = $order;
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{delivery_fee}'] = $this->fee();

		return true;
	}

	protected function has_facts(): bool {
		return null !== $this->arrangement && $this->object instanceof WC_Order;
	}

	protected function fee(): string {
		if ( ! $this->object instanceof WC_Order || null === $this->arrangement?->amount ) {
			return '';
		}

		return $this->arrangement->is_free() ? __( 'Free', 'cetech-woocommerce-delivery-engine' ) : FeeAfterOrderService::price( $this->object, $this->arrangement->amount );
	}
}
