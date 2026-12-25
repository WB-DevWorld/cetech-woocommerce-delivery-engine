<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ProductMessage;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessageFactsReader;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeResolution;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageWait;
use CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;
use PHPUnit\Framework\TestCase;
use WC_Product;

abstract class ProductMessageTestCase extends TestCase {

	use RestoresWordPressFixtureGlobals;

	/** 10 January 2027, 12:00 in Accra. */
	protected const NOW = 1799582400;

	protected int $now = self::NOW;

	/** How often the delivery settings were asked for an availability type. */
	protected int $type_reads = 0;

	/** @var array<int, list<string>> Availability types by product id. */
	protected array $types = [];

	protected function setUp(): void {
		parent::setUp();
		// Not at the top of the file: PHPUnit would load them while it collects the tests, before the doubles of other tests.
		require_once dirname( __DIR__, 2 ) . '/Support/Rider/wordpress-page-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/Support/product-message-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/Support/Embeds/embed-wordpress-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/stubs/woocommerce-order-stub.php';
		$this->remember_fixture_globals();
		foreach ( [ 'options', 'actions', 'filters', 'transients', 'cron', 'wc_products', 'ancestors', 'post_meta' ] as $kind ) {
			$GLOBALS[ 'cetech_de_test_' . $kind ] = [];
		}
	}

	protected function tearDown(): void {
		$this->restore_fixture_globals();
		parent::tearDown();
	}

	/** @param array<string, mixed> $change */
	protected static function message( string $letter, array $change = [] ): ProductMessage {
		$data = $change + [
			'version'    => 1,
			'kind'       => ProductMessageKind::Notice,
			'text'       => 'Message ' . $letter,
			'wait'       => null,
			'active'     => true,
			'starts_at'  => null,
			'ends_at'    => null,
			'places'     => ProductMessage::PLACES,
			'automatic'  => true,
			'types'      => [],
			'categories' => [],
			'stock'      => [],
		];

		return new ProductMessage( str_repeat( $letter, 8 ), $data['version'], $data['kind'], $data['text'], $data['wait'], $data['active'], $data['starts_at'], $data['ends_at'], $data['places'], $data['automatic'], $data['types'], $data['categories'], $data['stock'] );
	}

	protected static function pre_order( string $letter = 'p' ): ProductMessage {
		return self::message( $letter, [ 'kind' => ProductMessageKind::PreOrder, 'text' => '', 'wait' => ProductMessageWait::between( 2, 3, ProductMessageWait::WEEKS ) ] );
	}

	protected static function save( ProductMessage ...$messages ): ProductMessageStore {
		$store = new ProductMessageStore();
		foreach ( $messages as $message ) {
			self::assertTrue( $store->save( $message ) );
		}

		return $store;
	}

	protected function reader(): ProductMessageFactsReader {
		$source = new class( function ( int $id ): array {
			++$this->type_reads;

			return $this->types[ $id ] ?? [];
		} ) implements ProductDeliveryConfigurationSourceInterface {
			public function __construct( private \Closure $types ) {
			}

			public function resolve( string $target_type, int $target_id ): ProductDeliveryRuntimeResolution {
				$rules = array_fill_keys( ( $this->types )( $target_id ), [ 'rule_id' => 1 ] );

				return new ProductDeliveryRuntimeResolution( new ProductRuleResolutionResult( true, null, $target_type, $target_id, null, [], '', [], $rules, [], [], [], null ), 'test' );
			}
		};

		return new ProductMessageFactsReader( static fn (): ProductDeliveryConfigurationSourceInterface => $source, static fn (): ProductDeliveryConfigurationSourceInterface => $source, new FeatureFlags() );
	}

	protected function messages( ProductMessage ...$messages ): ProductMessages {
		return new ProductMessages( self::save( ...$messages ), $this->reader(), fn (): int => $this->now );
	}

	/** @param array<string, mixed> $data */
	protected static function product( int $id, array $data = [] ): WC_Product {
		$product = new class( $data + [ 'id' => $id, 'type' => 'simple' ] ) extends WC_Product {
			/** @param array<string, mixed> $more */
			public function __construct( private array $more ) {
				parent::__construct( $more );
			}

			public function is_type( string|array $type ): bool {
				return in_array( $this->more['type'], (array) $type, true );
			}

			public function is_in_stock(): bool {
				return $this->more['in_stock'] ?? true;
			}

			public function is_on_backorder( int $quantity = 0 ): bool {
				return $this->more['backorder'] ?? false;
			}

			public function is_virtual(): bool {
				return $this->more['virtual'] ?? false;
			}

			public function get_status(): string {
				return 'publish';
			}
		};
		$GLOBALS['cetech_de_test_wc_products'][ $id ] = $product;
		$GLOBALS['cetech_de_test_post_meta'][ $id ]   = $data['meta'] ?? [];

		return $product;
	}

	/** @return array{meta: array<string, mixed>} */
	protected static function chosen( string $mode, string ...$letters ): array {
		return [ 'meta' => [ ProductMessages::CHOICE_META => [ 'mode' => $mode, 'ids' => array_map( static fn ( string $letter ): string => str_repeat( $letter, 8 ), $letters ) ] ] ];
	}

	/**
	 * @param list<\CetechDeliveryEngine\Application\ProductMessage\ShownProductMessage> $shown
	 *
	 * @return list<string>
	 */
	protected static function lines( array $shown ): array {
		return array_map( static fn ( $one ): string => $one->line(), $shown );
	}
}
