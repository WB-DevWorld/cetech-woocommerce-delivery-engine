<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageChoice;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageFacts;
use CetechDeliveryEngine\Support\Logger;
use WC_Product;

/** Which messages belong to a product now. */
final class ProductMessages {

	/** What staff chose on a product or variation. Product data, so it needs no read of its own. */
	public const CHOICE_META = '_cetech_de_product_message_choice';

	/** More would bury the product. The first ones in the staff list win. */
	public const MAX_SHOWN = 4;

	/** @var array<string, ProductMessage>|null */
	private ?array $current = null;

	/** @var array<string, ProductMessageFacts> */
	private array $facts = [];

	private \Closure $clock;

	private bool $failure_logged = false;

	/** @param (callable(): int)|null $clock */
	public function __construct( private ProductMessageStore $store, private ProductMessageFactsReader $reader, ?callable $clock = null, private ?Logger $logger = null ) {
		$this->clock = null === $clock ? time( ... ) : \Closure::fromCallable( $clock );
	}

	/**
	 * Never fails: a message only informs, so a fault here must not stop a page, a cart or an order.
	 *
	 * @param string|null $place One of ProductMessage::PLACES, or null for every message of the product.
	 *
	 * @return list<ShownProductMessage>
	 */
	public function for_product( WC_Product $product, ?string $place = null ): array {
		try {
			return $this->find( $product, $place );
		} catch ( \Throwable $error ) {
			$this->report( $error );

			return [];
		}
	}

	/** Once per page is enough. */
	public function report( \Throwable $error ): void {
		if ( $this->failure_logged ) {
			return;
		}
		$this->failure_logged = true;
		try {
			$this->logger?->warning( 'Product messages were left out because of an error.', [ 'error' => $error::class . ': ' . $error->getMessage(), 'at' => basename( $error->getFile() ) . ':' . $error->getLine() ] );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a full disk must not stop an order either.
		}
	}

	/** @return list<ShownProductMessage> */
	private function find( WC_Product $product, ?string $place ): array {
		$messages = $this->current();
		if ( [] === $messages ) {
			return [];
		}
		$choice = $this->choice( $product );
		$list   = ProductMessage::ON_LISTS === $place;
		$facts  = $this->facts[ $product->get_id() . ( $list ? '.list' : '' ) ] ??= $this->reader->read( $product, $list );
		$shown  = [];
		foreach ( $messages as $message ) {
			if ( ( null === $place || $message->is_shown_on( $place ) ) && $choice->shows( $message, $facts ) ) {
				$shown[] = new ShownProductMessage( $message, ProductMessageTexts::text( $message ), ProductMessageTexts::wait( $message->wait ), self::ends_at( $message ) );
				if ( self::MAX_SHOWN === count( $shown ) ) {
					break;
				}
			}
		}

		return $shown;
	}

	/** Whether variations of one product can have different messages at all. */
	public function can_differ_by_variation(): bool {
		foreach ( $this->current() as $message ) {
			if ( $message->automatic && ( [] !== $message->types || [] !== $message->stock ) ) {
				return true;
			}
		}

		return false;
	}

	public function anything_to_show(): bool {
		return [] !== $this->current();
	}

	public static function saved_choice( WC_Product $product ): ?ProductMessageChoice {
		// Lists have loaded this for all their products at once. WooCommerce's own get_meta() would read again for each product.
		return ProductMessageChoice::from_saved( get_post_meta( $product->get_id(), self::CHOICE_META, true ) );
	}

	/** The next moment at which a message appears or disappears, or null. */
	public function next_change(): ?int {
		$now  = ( $this->clock )();
		$next = [];
		foreach ( $this->store->all() as $message ) {
			if ( $message->active ) {
				$next[] = $message->starts_at;
				$next[] = self::ends_at( $message );
			}
		}
		$next = array_filter( $next, static fn ( ?int $at ): bool => null !== $at && $at > $now );

		return [] === $next ? null : min( $next );
	}

	public function is_shown_now( ProductMessage $message ): bool {
		return $message->is_shown_at( ( $this->clock )(), (string) wp_date( 'Y-m-d', ( $this->clock )() ) );
	}

	/** Its own end, or the start of the day on which the product is available, whichever comes first. */
	public static function ends_at( ProductMessage $message ): ?int {
		$ends = [ $message->ends_at ];
		if ( null !== $message->wait?->available_from ) {
			$day    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $message->wait->available_from, wp_timezone() );
			$ends[] = false === $day ? null : $day->getTimestamp();
		}
		$ends = array_filter( $ends, 'is_int' );

		return [] === $ends ? null : min( $ends );
	}

	private function choice( WC_Product $product ): ProductMessageChoice {
		$type     = $product->is_type( 'variation' ) ? 'variation' : 'product';
		$original = self::original( $product, $type );
		$choice   = self::saved_choice( $original );
		if ( null === $choice && 'variation' === $type ) {
			$parent = wc_get_product( $original->get_parent_id() );
			$choice = $parent instanceof WC_Product ? self::saved_choice( $parent ) : null;
		}

		return $choice ?? ProductMessageChoice::of( ProductMessageChoice::AUTOMATIC, [] );
	}

	/** A translated product follows the product it was translated from, as it does for delivery settings. */
	private static function original( WC_Product $product, string $type ): WC_Product {
		$id       = StorefrontLanguage::settings_id( $type, $product->get_id() );
		$original = $id === $product->get_id() ? $product : wc_get_product( $id );

		return $original instanceof WC_Product ? $original : $product;
	}

	/** @return array<string, ProductMessage> */
	private function current(): array {
		if ( null === $this->current ) {
			$this->current = [];
			try {
				$this->current = array_filter( $this->store->all(), $this->is_shown_now( ... ) );
			} catch ( \Throwable $error ) {
				$this->report( $error );
			}
		}

		return $this->current;
	}
}
