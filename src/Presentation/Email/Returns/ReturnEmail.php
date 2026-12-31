<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Presentation\Email\FactsEmail;
use WC_Order;

/** What the emails about a return share. WooCommerce fires NOTIFICATION after ReturnService::STEP_ACTION. */
abstract class ReturnEmail extends FactsEmail {

	protected const NOTIFICATION = ReturnService::STEP_ACTION . '_notification';

	protected ?GoodsReturn $return = null;

	public function __construct( private readonly ReturnStore $returns ) {
		$this->placeholders = [
			'{order_date}'    => '',
			'{order_number}'  => '',
			'{return_number}' => '',
		] + $this->placeholders;

		add_action( self::NOTIFICATION, [ $this, 'trigger' ], 10, 2 );

		parent::__construct();
	}

	abstract public function trigger( mixed $return_id = 0, mixed $step = '' ): void;

	protected function prepare( int $return_id ): bool {
		$this->return = $this->returns->find( $return_id );
		$order        = null === $this->return ? null : ReturnService::order( $this->return );

		if ( null === $this->return || null === $order ) {
			return false;
		}

		$this->object                          = $order;
		$this->placeholders['{order_date}']    = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}']  = $order->get_order_number();
		$this->placeholders['{return_number}'] = $this->return->reference();

		return true;
	}

	protected function has_facts(): bool {
		return null !== $this->return && $this->object instanceof WC_Order;
	}

	/**
	 * @param array<string, string> $facts Label => value.
	 * @return list<array{key: string, value: string}> Without the empty ones.
	 */
	protected static function facts( array $facts ): array {
		$rows = [];
		foreach ( array_filter( $facts, static fn ( string $value ): bool => '' !== $value ) as $label => $value ) {
			$rows[] = [ 'key' => $label, 'value' => $value ];
		}

		return $rows;
	}
}
