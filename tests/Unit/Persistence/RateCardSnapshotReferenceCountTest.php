<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Persistence;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbRateCardRepository;
use PHPUnit\Framework\TestCase;

/**
 * The rate-card delete guard counts past orders through their line snapshots, which are order item
 * meta. It used to count wp_postmeta, where those snapshots never are, so it always returned 0.
 */
final class RateCardSnapshotReferenceCountTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/** @param array<string, int> $counts LIKE pattern => rows */
	private function wpdb( array $counts, ?string $order_itemmeta = 'wp_woocommerce_order_itemmeta' ): object {
		return new class( $counts, $order_itemmeta ) {
			public string $prefix = 'wp_';
			public string $postmeta = 'wp_postmeta';
			public ?string $order_itemmeta;
			/** @var list<string> */
			public array $sql = [];

			/** @param array<string, int> $counts */
			public function __construct( private array $counts, ?string $order_itemmeta ) {
				$this->order_itemmeta = $order_itemmeta;
			}

			public function prepare( string $query, mixed ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			public function get_var( string $sql ): ?string {
				$this->sql[] = $sql;
				foreach ( $this->counts as $pattern => $rows ) {
					if ( str_contains( $sql, "'" . $pattern . "'" ) ) {
						return (string) $rows;
					}
				}

				return '0';
			}
		};
	}

	public function test_it_counts_line_snapshots_in_order_item_meta(): void {
		$wpdb = $this->wpdb( [ '%"rate_card_id":7,%' => 2, '%"rate_card_id": 7}' => 1 ] );
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( 3, ( new WpdbRateCardRepository() )->countOrderSnapshotReferences( 7 ) );
		self::assertCount( 4, $wpdb->sql );
		foreach ( $wpdb->sql as $sql ) {
			self::assertStringContainsString( 'FROM `wp_woocommerce_order_itemmeta`', $sql );
			self::assertStringNotContainsString( 'postmeta', $sql );
			self::assertStringContainsString( "meta_key = '" . OrderDeliverySnapshot::META_LINE_SNAPSHOT . "'", $sql );
		}
	}

	public function test_it_falls_back_to_the_prefixed_table_before_woocommerce_registers_it(): void {
		$wpdb = $this->wpdb( [], null );
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( 0, ( new WpdbRateCardRepository() )->countOrderSnapshotReferences( 7 ) );
		self::assertStringContainsString( 'FROM `wp_woocommerce_order_itemmeta`', $wpdb->sql[0] );
	}

	public function test_an_invalid_id_runs_no_query(): void {
		$wpdb = $this->wpdb( [] );
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( 0, ( new WpdbRateCardRepository() )->countOrderSnapshotReferences( 0 ) );
		self::assertSame( [], $wpdb->sql );
	}
}
