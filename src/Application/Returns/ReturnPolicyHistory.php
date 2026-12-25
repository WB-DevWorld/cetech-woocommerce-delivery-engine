<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;

/**
 * Every returns policy the shop has had, with the time from which it applied. An order keeps the policy
 * of the moment it was placed, so a later change takes nothing away from a customer.
 */
final class ReturnPolicyHistory {

	public const OPTION = 'cetech_de_returns_policy';

	public function current(): ReturnPolicy {
		$versions = $this->versions();
		$last     = end( $versions );

		return false === $last ? new ReturnPolicy() : $last['policy'];
	}

	/** The policy an order was placed under. Orders from before the first policy were promised nothing. */
	public function at( int $timestamp ): ReturnPolicy {
		$found = new ReturnPolicy();
		foreach ( $this->versions() as $version ) {
			if ( $version['from'] > $timestamp ) {
				break;
			}
			$found = $version['policy'];
		}

		return $found;
	}

	public function for_order( \WC_Order $order ): ReturnPolicy {
		$placed = $order->get_date_created();

		return $placed instanceof \DateTimeInterface ? $this->at( $placed->getTimestamp() ) : new ReturnPolicy();
	}

	/** @return bool False when nothing changed. */
	public function save( ReturnPolicy $policy, int $now, int $user_id ): bool {
		if ( $policy->to_array() === $this->current()->to_array() ) {
			return false;
		}
		$rows   = array_map( static fn ( array $version ): array => [ 'from' => $version['from'], 'by' => $version['by'] ] + $version['policy']->to_array(), $this->versions() );
		$rows[] = [ 'from' => $now, 'by' => $user_id ] + $policy->to_array();
		update_option( self::OPTION, $rows, false );
		do_action( StorefrontLanguage::CHANGED_ACTION );

		return true;
	}

	/** @return list<string> What the shop itself wrote for customers, in every version that an order may still have. */
	public function texts(): array {
		$out = [];
		foreach ( $this->versions() as $version ) {
			array_push( $out, $version['policy']->excluded, $version['policy']->text );
		}

		return array_values( array_unique( array_filter( $out, static fn ( string $text ): bool => '' !== $text ) ) );
	}

	/** @return list<array{from: int, by: int, policy: ReturnPolicy}> Oldest first. */
	public function versions(): array {
		$stored = get_option( self::OPTION, [] );
		$out    = [];
		foreach ( is_array( $stored ) ? $stored : [] as $row ) {
			if ( is_array( $row ) && is_int( $row['from'] ?? null ) ) {
				$out[] = [ 'from' => $row['from'], 'by' => (int) ( $row['by'] ?? 0 ), 'policy' => ReturnPolicy::from_array( $row ) ];
			}
		}
		usort( $out, static fn ( array $a, array $b ): int => $a['from'] <=> $b['from'] );

		return $out;
	}
}
