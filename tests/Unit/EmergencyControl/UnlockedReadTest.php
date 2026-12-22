<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyControl;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\Persistence\EmergencyControlStore;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\RecordingOptionsWpdb;
use PHPUnit\Framework\TestCase;

/** The production wiring: cart and product requests read the state without a second connection. */
final class UnlockedReadTest extends TestCase {

	private mixed $previous;
	private RecordingOptionsWpdb $db;
	private object $factory;
	private EmergencyControlService $service;

	protected function setUp(): void {
		$this->previous = $GLOBALS['wpdb'] ?? null;
		$this->db = $GLOBALS['wpdb'] = new RecordingOptionsWpdb();
		$this->factory = new class() implements OperationConnectionFactory {
			public int $opens = 0;
			public function open(): OperationSession {
				++$this->opens;
				throw new \RuntimeException( 'Operation connection is unavailable.' );
			}
		};
		$this->service = new EmergencyControlService( $this->factory, static fn (): bool => false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous;
	}

	public function test_an_absent_state_is_open_without_a_connection_or_a_lock(): void {
		$read = $this->service->read( 1 );
		self::assertTrue( $read->available );
		self::assertTrue( $read->state->enabled() );
		self::assertSame( 1, $read->state->revision );
		self::assertSame( 0, $this->factory->opens );
		self::assertSame( [ 'SELECT option_id, option_value FROM `wp_options` WHERE option_name = %s LIMIT 1' ], $this->db->templates );
	}

	public function test_a_stored_pause_keeps_its_exact_facts_for_the_admin_form(): void {
		$json = EmergencyControlState::record_json( 1, 'checkout_suspended', 2, 'operator_pause', 7, 1791300000 );
		$this->db->rows[ EmergencyControlStore::OPTION_NAME ] = [ 'id' => 41, 'value' => $json ];
		$state = $this->service->read( 1 )->state;
		self::assertFalse( $state->enabled() );
		self::assertSame( [ 'opened_row_id' => 41, 'opened_revision' => 2, 'opened_bytes' => $json ], $state->opened_preconditions() );
		self::assertSame( 0, $this->factory->opens );
	}

	public function test_a_failed_read_corrupt_bytes_or_another_site_never_become_open(): void {
		$this->db->fail_next = 'read';
		self::assertSame( 'temporarily_unavailable', $this->service->read( 1 )->code );
		$this->db->rows[ EmergencyControlStore::OPTION_NAME ] = [ 'id' => 41, 'value' => '{"unknown":1}' ];
		self::assertFalse( $this->service->read( 1 )->available );
		self::assertSame( 'not_authorized', $this->service->read( 2 )->code );
		self::assertSame( 'not_authorized', $this->service->read( 0 )->code );
	}

	public function test_the_final_confirmation_still_uses_the_locked_session(): void {
		self::assertFalse( $this->service->confirm_enabled( 1, 1 )->available );
		self::assertSame( 1, $this->factory->opens );
		self::assertSame( [], $this->db->templates );
	}
}
