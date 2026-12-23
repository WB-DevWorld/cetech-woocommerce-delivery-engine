<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ServicePromise\Shipment;

use CetechDeliveryEngine\Application\Operation\OperationStorageException;
use CetechDeliveryEngine\Domain\Operation\{OperationCommitResult, OperationSession};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentPromiseRepository;
use PHPUnit\Framework\TestCase;

/** An ETA revision bumps the parent shipment's updated_at, so changed_since cursors see it (L2a, lead's request). */
final class ShipmentPromiseTouchTest extends TestCase {
	private function session( int|false $affected = 1, bool $in_transaction = true ): OperationSession {
		return new class( $affected, $in_transaction ) implements OperationSession {
			/** @var list<string> */
			public array $sql = [];
			/** @var list<string> */
			public array $reads = [];
			public function __construct( private int|false $affected, private bool $open ) {}
			public function site_id(): int { return 1; }
			public function table_prefix(): string { return 'wp_'; }
			public function charset_collate(): string { return 'utf8mb4_unicode_ci'; }
			public function begin(): bool { return true; }
			public function commit(): OperationCommitResult { return OperationCommitResult::Acknowledged; }
			public function rollback(): bool { return true; }
			public function retire(): bool { return true; }
			public function is_retired(): bool { return false; }
			public function in_transaction(): bool { return $this->open; }
			public function validate_tables( array $table_names ): bool { return true; }
			public function query( string $sql ): int|false { $this->sql[] = $sql; return $this->affected; }
			public function get_row( string $sql ): array|null|false { return null; }
			public function get_results( string $sql ): array|false { $this->reads[] = $sql; return []; }
			public function prepare( string $sql, mixed ...$args ): string { return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $sql ), $args ); }
			public function errno(): int { return 0; }
			public function insert_id(): int { return 0; }
		};
	}

	public function test_revision_bumps_the_parent_shipment_in_the_same_session(): void {
		$session = $this->session(); $repository = new WpdbShipmentPromiseRepository( $session, PromiseSiteBinding::bind( 1, 'site-1' ) );
		$repository->touch_shipment( 31, '2026-11-30 10:15:42.123456' );
		self::assertSame( [ "UPDATE `wp_delivery_engine_shipments` SET updated_at='2026-11-30 10:15:42' WHERE id=31 AND updated_at<'2026-11-30 10:15:42'" ], $session->sql );
		// OperationConnection refuses SQL function calls outside its allowlist, so the bump uses none.
		self::assertSame( 0, preg_match( '/[A-Za-z_]+\s*\(/', $session->sql[0] ) );
		// The same second leaves the row unchanged (0 affected rows): accepted.
		( new WpdbShipmentPromiseRepository( $this->session( 0 ), PromiseSiteBinding::bind( 1, 'site-1' ) ) )->touch_shipment( 31, '2026-11-30 10:15:42.000000' );
		self::addToAssertionCount( 1 );
	}

	public function test_a_failed_bump_refuses_the_revision(): void {
		foreach ( [ [ false, true, 31, '2026-11-30 10:15:42.000000' ], [ 2, true, 31, '2026-11-30 10:15:42.000000' ], [ 1, false, 31, '2026-11-30 10:15:42.000000' ], [ 1, true, 0, '2026-11-30 10:15:42.000000' ], [ 1, true, 31, 'yesterday' ] ] as [ $affected, $open, $id, $at ] ) {
			try { ( new WpdbShipmentPromiseRepository( $this->session( $affected, $open ), PromiseSiteBinding::bind( 1, 'site-1' ) ) )->touch_shipment( $id, $at ); self::fail( 'A failed shipment bump escaped.' ); }
			catch ( OperationStorageException ) { self::addToAssertionCount( 1 ); }
		}
	}

	public function test_a_revision_locks_the_shipment_before_its_promise_like_create_does(): void {
		$session = $this->session(); $repository = new WpdbShipmentPromiseRepository( $session, PromiseSiteBinding::bind( 1, 'site-1' ) );
		self::assertFalse( $repository->lock_shipment( 31 ), 'A shipment that is gone cannot be revised.' );
		self::assertSame( [ 'SELECT id FROM `wp_delivery_engine_shipments` WHERE id=31 LIMIT 2 FOR UPDATE' ], $session->reads );
		$profile = (string) file_get_contents( dirname( __DIR__, 4 ) . '/src/Application/ServicePromise/Shipment/ShipmentPromiseOperationProfile.php' );
		self::assertLessThan( strpos( $profile, '$repo->load($this->command->shipment->id,true)' ), (int) strpos( $profile, '$repo->lock_shipment($this->command->shipment->id)' ) );
		$this->expectException( OperationStorageException::class ); ( new WpdbShipmentPromiseRepository( $this->session( 1, false ), PromiseSiteBinding::bind( 1, 'site-1' ) ) )->lock_shipment( 31 );
	}

	public function test_update_bumps_after_the_promise_revision_and_its_event(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 4 ) . '/src/Infrastructure/Persistence/WpdbShipmentPromiseRepository.php' );
		$update = substr( $source, (int) strpos( $source, 'public function update(' ) );
		$update = substr( $update, 0, (int) strpos( $update, 'public function touch_shipment(' ) );
		self::assertGreaterThan( strpos( $update, "'event_type'=>'eta_updated'" ), strpos( $update, "\$this->touch_shipment(\$row['shipment_id'],\$at);" ) );
		self::assertLessThan( strpos( $update, 'return ShipmentPromiseStored::from_row' ), strpos( $update, '$this->touch_shipment(' ) );
	}
}
