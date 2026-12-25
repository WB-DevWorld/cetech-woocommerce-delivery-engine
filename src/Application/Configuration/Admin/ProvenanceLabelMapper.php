<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration\Admin;

use CetechDeliveryEngine\Domain\Configuration\FieldProvenance;

/**
 * Maps internal provenance labels to administrator-facing language.
 */
final class ProvenanceLabelMapper {

	public static function map( string $source_label ): string {
		return match ( $source_label ) {
			'global' => __( 'Site-wide default', 'cetech-woocommerce-delivery-engine' ),
			'product' => __( 'Product-specific', 'cetech-woocommerce-delivery-engine' ),
			'variation' => __( 'Variation-specific', 'cetech-woocommerce-delivery-engine' ),
			'explicit_disable' => __( 'Turned off for this item', 'cetech-woocommerce-delivery-engine' ),
			'system_default' => __( 'Built-in default', 'cetech-woocommerce-delivery-engine' ),
			'hard_constraint' => __( 'Required fulfilment rule', 'cetech-woocommerce-delivery-engine' ),
			default => $source_label,
		};
	}

	/**
	 * COR-012 (D3a): the staff label for a field's provenance, naming an ignored inactive scope.
	 */
	public static function describe( FieldProvenance $provenance ): string {
		$label = self::map( $provenance->source_label );

		if ( null === $provenance->ignored_inactive_scope ) {
			return $label;
		}

		return match ( $provenance->ignored_inactive_scope->value ) {
			/* translators: %s: where the setting comes from */
			'variation' => sprintf( __( '%s (variation setting is inactive and ignored)', 'cetech-woocommerce-delivery-engine' ), $label ),
			/* translators: %s: where the setting comes from */
			'product'   => sprintf( __( '%s (product setting is inactive and ignored)', 'cetech-woocommerce-delivery-engine' ), $label ),
			/* translators: %s: where the setting comes from */
			default     => sprintf( __( '%s (inactive setting ignored)', 'cetech-woocommerce-delivery-engine' ), $label ),
		};
	}

	public static function currently_using( string $source_label ): string {
		/* translators: %s: where the setting comes from */
		return sprintf( __( 'Currently using: %s', 'cetech-woocommerce-delivery-engine' ), self::map( $source_label ) );
	}

	/**
	 * @param list<\CetechDeliveryEngine\Domain\Configuration\CollectionMutationStep> $steps
	 * @param callable(int): string|null                                              $member_labeler
	 *
	 * @return list<string>
	 */
	public static function mutation_summaries( array $steps, ?callable $member_labeler = null ): array {
		$lines = [];

		foreach ( $steps as $step ) {
			$scope = match ( $step->scope->value ) {
				'global' => __( 'Site-wide default', 'cetech-woocommerce-delivery-engine' ),
				'product' => __( 'Product-specific', 'cetech-woocommerce-delivery-engine' ),
				'variation' => __( 'Variation-specific', 'cetech-woocommerce-delivery-engine' ),
				default => $step->scope->value,
			};

			$members = self::format_members( $step->members, $member_labeler );

			$lines[] = match ( $step->mode->value ) {
				'replace' => sprintf(
					/* translators: %1$s: where the setting comes from, %2$s: list of delivery options */
					__( '%1$s: Use only %2$s', 'cetech-woocommerce-delivery-engine' ),
					$scope,
					'' === $members ? __( 'no delivery options for this setup', 'cetech-woocommerce-delivery-engine' ) : $members
				),
				/* translators: %1$s: where the setting comes from, %2$s: list of delivery options */
				'add' => sprintf( __( '%1$s: Add %2$s', 'cetech-woocommerce-delivery-engine' ), $scope, $members ),
				/* translators: %1$s: where the setting comes from, %2$s: list of delivery options */
				'remove' => sprintf( __( '%1$s: Remove %2$s', 'cetech-woocommerce-delivery-engine' ), $scope, $members ),
				default => sprintf( '%s: %s (%s)', $scope, $step->mode->value, $members ),
			};
		}

		return $lines;
	}

	/**
	 * @param list<int>                  $members
	 * @param callable(int): string|null $member_labeler
	 */
	private static function format_members( array $members, ?callable $member_labeler ): string {
		if ( [] === $members ) {
			return '';
		}

		$labels = [];

		foreach ( $members as $member ) {
			$labels[] = null !== $member_labeler ? $member_labeler( $member ) : (string) $member;
		}

		return implode( ', ', $labels );
	}
}
