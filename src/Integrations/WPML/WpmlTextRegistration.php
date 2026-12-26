<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\WPML;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;
use CetechDeliveryEngine\Domain\Configuration\CatalogReadinessSignal;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;

/**
 * Lists the texts that staff type for customers in WPML's String Translation, where they are translated.
 *
 * A save, import or bulk change only marks the list as out of date. The next admin page brings it up
 * to date, and only when a text really changed.
 */
final class WpmlTextRegistration {

	/** What was last listed, or 'changed'. Missing: never listed. */
	public const OPTION = 'cetech_de_wpml_texts';

	private const CHANGED = 'changed';

	/** Another word than the last release's makes every shop list its texts again, with the kinds added since. */
	private const LISTED = 'listed with returns';

	private \Closure $estimates;
	private \Closure $returns;
	private bool $marked = false;

	/**
	 * @param callable(): list<string> $estimates The different "Estimated delivery" texts in use.
	 * @param callable(): list<string> $returns   What the shop wrote for customers about returns.
	 */
	public function __construct(
		private DeliveryOfferRepositoryInterface $offers,
		private PickupLocationRepositoryInterface $pickups,
		callable $estimates,
		callable $returns
	) {
		$this->estimates = \Closure::fromCallable( $estimates );
		$this->returns   = \Closure::fromCallable( $returns );
	}

	public function register(): void {
		add_action( CatalogReadinessSignal::ACTION, [ $this, 'mark_changed' ] );
		add_action( StorefrontLanguage::CHANGED_ACTION, [ $this, 'mark_changed' ] );
		foreach ( [ 'add_option_', 'update_option_' ] as $saved ) {
			add_action( $saved . OrderConfirmationSettings::OPTION, [ $this, 'mark_changed' ], 10, 0 );
		}
		add_action( ProductMessageStore::CHANGED_ACTION, [ $this, 'mark_changed' ] );
		add_action( 'admin_init', [ $this, 'update_when_changed' ], 20 );
	}

	/** Also without WPML, when it was used before: it may be switched on again. */
	public function mark_changed(): void {
		if ( $this->marked ) {
			return;
		}
		$this->marked = true;
		if ( ! in_array( get_option( self::OPTION, false ), [ false, self::CHANGED ], true ) ) {
			update_option( self::OPTION, self::CHANGED, false );
		}
	}

	public function update_when_changed(): void {
		if ( ! WpmlLanguage::translates_texts() || self::LISTED === get_option( self::OPTION, false ) ) {
			return;
		}
		$language = WpmlLanguage::default_language();
		foreach ( $this->texts() as $name => $text ) {
			do_action( 'wpml_register_single_string', WpmlLanguage::DOMAIN, $name, $text, false, $language );
		}
		update_option( self::OPTION, self::LISTED, false );
		$this->marked = false;
	}

	/** @return array<string, string> Name => text. */
	public function texts(): array {
		$texts = [];
		foreach ( $this->offers->list( [ 'limit' => 500 ] ) as $offer ) {
			$id = (int) ( $offer['id'] ?? 0 );
			$texts[ StorefrontLanguage::offer_name( $id, StorefrontLanguage::OFFER_LABEL ) ]       = $offer['public_label'] ?? '';
			$texts[ StorefrontLanguage::offer_name( $id, StorefrontLanguage::OFFER_DESCRIPTION ) ] = $offer['public_description'] ?? '';
		}
		foreach ( $this->pickups->list( [ 'limit' => 500 ] ) as $place ) {
			$id = (int) ( $place['id'] ?? 0 );
			$texts[ StorefrontLanguage::pickup_name( $id, StorefrontLanguage::PICKUP_NAME ) ]         = $place['location_name'] ?? '';
			$texts[ StorefrontLanguage::pickup_name( $id, StorefrontLanguage::PICKUP_INSTRUCTIONS ) ] = $place['public_pickup_instructions'] ?? '';
			$texts[ StorefrontLanguage::pickup_name( $id, StorefrontLanguage::PICKUP_READINESS ) ]    = $place['readiness_estimate'] ?? '';
		}
		foreach ( ( $this->estimates )() as $estimate ) {
			$texts[ StorefrontLanguage::estimate_name( $estimate ) ] = $estimate;
		}
		foreach ( ( $this->returns )() as $text ) {
			$texts[ StorefrontLanguage::return_name( $text ) ] = $text;
		}
		foreach ( ( new ProductMessageStore() )->all() as $message ) {
			$texts[ StorefrontLanguage::product_message_name( $message->id ) ] = $message->text;
		}

		$whatsapp = new OrderConfirmationSettings();
		foreach ( array_keys( OrderConfirmationSettings::TEXTS ) as $field ) {
			$texts[ StorefrontLanguage::whatsapp_name( $field ) ] = $whatsapp->own_text( $field );
		}

		return array_filter( array_map( static fn ( mixed $text ): string => trim( (string) $text ), $texts ), static fn ( string $text ): bool => '' !== $text );
	}
}
