<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliveryFix;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;

/**
 * The admin page where staff put a delivery setup right, and who may open it.
 */
final class DeliveryFixLinks {

	/**
	 * @param array{setup?: string|null, product_id?: int, variation_id?: int} $about
	 *
	 * @return array{task: string, label: string, who: list<string>, url: string}
	 */
	public static function fix( DeliveryFix $fix, array $about ): array {
		return [
			'task'  => $fix->value,
			'label' => $fix->label(),
			'who'   => self::roles( $fix->capability() ),
			'url'   => self::url( $fix, $about ),
		];
	}

	/** @param array{setup?: string|null, product_id?: int, variation_id?: int} $about */
	private static function url( DeliveryFix $fix, array $about ): string {
		$product   = (int) ( $about['product_id'] ?? 0 );
		$variation = (int) ( $about['variation_id'] ?? 0 );
		if ( DeliveryFix::AddVariations === $fix ) {
			return add_query_arg( [ 'post' => $product, 'action' => 'edit' ], admin_url( 'post.php' ) );
		}

		return add_query_arg(
			match ( $fix ) {
				DeliveryFix::FinishSetup      => [ 'page' => SetupWizardPage::SLUG ],
				DeliveryFix::EditDefaultSetup => [ 'page' => DeliverySettingsHomePage::SLUG, 'profile' => (string) ( $about['setup'] ?? '' ) ],
				DeliveryFix::SwitchOn         => [ 'page' => DeliverySettingsPage::SLUG ],
				DeliveryFix::OlderSettings    => [ 'page' => ProductDeliveryRulesPage::SLUG ],
				DeliveryFix::DeliveryAreas    => [ 'page' => DestinationZonesPage::SLUG ],
				DeliveryFix::DeliveryCharges  => [ 'page' => RateCardsPage::SLUG ],
				DeliveryFix::ProductSettings  => [
					'page'       => ScopedConfigurationPage::SLUG,
					'scope_type' => $variation > 0 ? ConfigurationScopeType::Variation->value : ConfigurationScopeType::Product->value,
					'scope_id'   => $variation > 0 ? $variation : $product,
					'slice_key'  => ConfigurationScope::DEFAULT_SLICE_KEY,
					'customize'  => 1,
				] + ( $variation > 0 ? [ 'parent_product_id' => $product ] : [] ),
			},
			admin_url( 'admin.php' )
		);
	}

	/** @return list<string> The names of the shop's roles that may do it. */
	private static function roles( string $capability ): array {
		$found = [];
		foreach ( function_exists( 'wp_roles' ) ? wp_roles()->roles : [] as $role ) {
			if ( ! empty( $role['capabilities'][ $capability ] ) ) {
				$found[] = function_exists( 'translate_user_role' ) ? translate_user_role( (string) $role['name'] ) : (string) $role['name'];
			}
		}

		return $found;
	}
}
