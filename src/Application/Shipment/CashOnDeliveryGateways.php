<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

/**
 * Knows which WooCommerce payment methods collect the money at the door.
 *
 * A method counts when it is WooCommerce's own `cod`, when its gateway extends
 * WC_Gateway_COD, when an administrator ticked it in Settings, or when the
 * filter adds it. A method is never guessed from its name.
 */
final class CashOnDeliveryGateways {

	public const CORE_ID = 'cod';

	public const OPTION_NAME = 'cetech_de_cash_on_delivery_gateways';

	public const FILTER = 'cetech_de_cash_on_delivery_gateway_ids';

	public function is_core( string $gateway_id ): bool {
		return self::CORE_ID === $this->normalize( $gateway_id );
	}

	public function includes( string $gateway_id ): bool {
		$id = $this->normalize( $gateway_id );

		if ( '' === $id ) {
			return false;
		}

		return self::CORE_ID === $id
			|| in_array( $id, $this->chosen_ids(), true )
			|| in_array( $id, $this->filtered_ids(), true )
			|| $this->extends_core_gateway( $id );
	}

	/**
	 * Installed payment methods for the Settings checkboxes.
	 *
	 * @return list<array{id: string, label: string, recognised: bool, automatic: bool}>
	 */
	public function installed(): array {
		$rows = [];

		foreach ( $this->gateways() as $id => $gateway ) {
			$automatic = self::CORE_ID === $id
				|| $gateway instanceof \WC_Gateway_COD
				|| in_array( $id, $this->filtered_ids(), true );

			$rows[] = [
				'id'         => $id,
				'label'      => $this->label( $id, $gateway ),
				'recognised' => $automatic || in_array( $id, $this->chosen_ids(), true ),
				'automatic'  => $automatic,
			];
		}

		return $rows;
	}

	/**
	 * Save the administrator's choice. A chosen method whose plugin is switched
	 * off is not on the form, so it is kept rather than silently forgotten.
	 *
	 * @param array<int|string, mixed> $submitted
	 */
	public function save_chosen( array $submitted ): void {
		$installed = array_keys( $this->gateways() );
		$chosen    = array_diff( $this->chosen_ids(), $installed );

		foreach ( $this->normalize_list( $submitted ) as $id ) {
			if ( self::CORE_ID !== $id && in_array( $id, $installed, true ) ) {
				$chosen[] = $id;
			}
		}

		update_option( self::OPTION_NAME, array_values( array_unique( $chosen ) ), false );
	}

	/**
	 * @return list<string>
	 */
	private function chosen_ids(): array {
		return $this->normalize_list( get_option( self::OPTION_NAME, [] ) );
	}

	/**
	 * @return list<string>
	 */
	private function filtered_ids(): array {
		/**
		 * Adds payment methods that collect the money at the door.
		 *
		 * @param list<string> $gateway_ids WooCommerce payment gateway ids.
		 */
		return $this->normalize_list( apply_filters( self::FILTER, [] ) );
	}

	private function extends_core_gateway( string $id ): bool {
		return ( $this->gateways()[ $id ] ?? null ) instanceof \WC_Gateway_COD;
	}

	/**
	 * @return array<string, object>
	 */
	private function gateways(): array {
		$wc = function_exists( 'WC' ) ? WC() : null;

		if ( ! is_object( $wc ) || ! is_callable( [ $wc, 'payment_gateways' ] ) ) {
			return [];
		}

		$registry = $wc->payment_gateways();

		if ( ! is_object( $registry ) || ! is_callable( [ $registry, 'payment_gateways' ] ) ) {
			return [];
		}

		$gateways = [];

		foreach ( (array) $registry->payment_gateways() as $gateway ) {
			$id = is_object( $gateway ) ? $this->normalize( $gateway->id ?? '' ) : '';

			if ( '' !== $id ) {
				$gateways[ $id ] = $gateway;
			}
		}

		return $gateways;
	}

	private function label( string $id, object $gateway ): string {
		foreach ( [ 'get_method_title', 'get_title' ] as $method ) {
			if ( ! is_callable( [ $gateway, $method ] ) ) {
				continue;
			}

			$title = trim( wp_strip_all_tags( (string) $gateway->{$method}() ) );

			if ( '' !== $title ) {
				return $title;
			}
		}

		return $id;
	}

	/**
	 * @return list<string>
	 */
	private function normalize_list( mixed $ids ): array {
		if ( ! is_array( $ids ) ) {
			return [];
		}

		return array_values( array_unique( array_filter( array_map( $this->normalize( ... ), $ids ) ) ) );
	}

	private function normalize( mixed $id ): string {
		return is_scalar( $id ) ? strtolower( trim( (string) $id ) ) : '';
	}
}
