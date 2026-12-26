<?php

declare(strict_types=1);

if ( ! class_exists( 'WC_Shipping_Method' ) ) {
	class WC_Shipping_Method {
	}
}

if ( ! class_exists( 'WC_Shipping_Rate' ) ) {
	class WC_Shipping_Rate {
		public function __construct( private string $id, private string $method_id, private mixed $cost ) {
		}

		public function get_id(): string {
			return $this->id;
		}

		public function get_method_id(): string {
			return $this->method_id;
		}

		public function get_cost(): mixed {
			return $this->cost;
		}

		public function set_cost( mixed $cost ): void {
			$this->cost = $cost;
		}

		public function get_taxes(): array {
			return [];
		}

		public function set_taxes( mixed $taxes ): void {
		}
	}
}
