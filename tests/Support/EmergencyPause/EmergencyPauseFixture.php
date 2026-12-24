<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;

/**
 * A pause service over an in-memory store and audit log, with a settable clock, the set of
 * administrator ids, and a unit of work that rolls the store and audit log back on failure
 * (as the production database transaction does).
 */
final class EmergencyPauseFixture {

	/** 2027-01-15 08:00:00 UTC. */
	public const NOW = 1800000000;
	public const ADMIN = 7;
	public const OTHER_ADMIN = 8;
	public const EDITOR = 12;

	public InMemoryEmergencyPauseStore $store;
	/** @var AuditLogRepositoryInterface&object{inner: InMemoryAuditLogRepository} */
	public object $audit;
	public int $now = self::NOW;
	/** @var array<int, true> */
	public array $admins = [ self::ADMIN => true, self::OTHER_ADMIN => true ];
	public bool $audit_fails = false;
	public int $authorizations = 0;

	public function __construct( public bool $writer = true, public string $timezone = 'UTC' ) {
		$this->store = new InMemoryEmergencyPauseStore();
		$this->audit = new class( $this ) implements AuditLogRepositoryInterface {
			public InMemoryAuditLogRepository $inner;
			public function __construct( private EmergencyPauseFixture $fixture ) { $this->inner = new InMemoryAuditLogRepository(); }
			public function findById( int $id ): ?array { return $this->inner->findById( $id ); }
			public function append( array $data ): int { return $this->fixture->audit_fails ? 0 : $this->inner->append( $data ); }
			public function list( array $criteria = [] ): array {
				return array_values( array_filter( $this->inner->entries, static fn ( array $row ): bool => ( $criteria['entity_type'] ?? $row['entity_type'] ) === $row['entity_type'] && ( $criteria['entity_id'] ?? $row['entity_id'] ) === $row['entity_id'] ) );
			}
		};
	}

	public function service(): EmergencyPauseService {
		return new EmergencyPauseService(
			$this->store,
			new EmergencyPauseAuditTrail( $this->audit, static fn (): string => 'shop.example' ),
			function ( int $actor ): bool {
				++$this->authorizations;

				return isset( $this->admins[ $actor ] );
			},
			fn (): int => $this->now,
			function ( callable $work ): mixed {
				// Like a database transaction: a rollback undoes only this unit's own write,
				// never a write another administrator committed meanwhile.
				$unit                 = random_int( 1, PHP_INT_MAX );
				$value                = $this->store->value;
				$entries              = $this->entries();
				$this->store->units[] = $unit;
				try {
					return $work();
				} catch ( \Throwable $error ) {
					if ( $unit === $this->store->last_write_unit ) {
						$this->store->value          = $value;
						$this->audit->inner->entries = $entries;
					}
					throw $error;
				} finally {
					array_pop( $this->store->units );
				}
			},
			$this->writer,
			static fn (): int => 1,
			fn (): \DateTimeZone => new \DateTimeZone( $this->timezone )
		);
	}

	/** @return list<array<string, mixed>> */
	public function entries(): array {
		return $this->audit->inner->entries;
	}

	/** @return list<string> */
	public function actions(): array {
		return array_map( static fn ( array $row ): string => (string) $row['action'], $this->entries() );
	}

	/** A format 1 row as the earlier control wrote it. */
	public static function legacy( string $state, int $revision, string $reason_code, int $actor = 4, int $at = 1790000000 ): string {
		return EmergencyControlState::record_json( 1, $state, $revision, $reason_code, $actor, $at );
	}

	/** `datetime-local` text for a time relative to NOW, in the fixture time zone. */
	public function local( int $offset_seconds ): string {
		return ( new \DateTimeImmutable( '@' . ( $this->now + $offset_seconds ) ) )->setTimezone( new \DateTimeZone( $this->timezone ) )->format( 'Y-m-d\TH:i' );
	}
}
