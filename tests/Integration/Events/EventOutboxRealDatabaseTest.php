<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Events;

use CetechDeliveryEngine\Application\Events\AuditEventMapper;
use CetechDeliveryEngine\Application\Events\EventCollector;
use CetechDeliveryEngine\Application\Events\EventWorker;
use CetechDeliveryEngine\Application\Webhooks\WebhookResponse;
use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Application\Webhooks\WebhookSender;
use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscription;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscriptionService;
use CetechDeliveryEngine\Application\Webhooks\WebhookTransport;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;
use CetechDeliveryEngine\Infrastructure\Events\OptionEventCursorStore;
use CetechDeliveryEngine\Infrastructure\Events\WpdbEventOutbox;
use CetechDeliveryEngine\Infrastructure\Events\WpdbEventSource;
use CetechDeliveryEngine\Infrastructure\Persistence\EventOutboxSchema;
use CetechDeliveryEngine\Infrastructure\Webhooks\WpdbWebhookStore;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Migration 13, the outbox and the delivery queue on a real database, and signed requests over a
 * real connection to a local receiver (webhook-receiver.php).
 *
 * @group events-real-db
 */
final class EventOutboxRealDatabaseTest extends TestCase implements WebhookTransport {

	private const PREFIX = 'l8evt_';
	private const TABLE  = self::PREFIX . 'delivery_engine_';

	private RealMysqliWpdb $wpdb;

	private RealMysqliWpdb $second;

	private WpdbWebhookStore $store;

	private WebhookSubscriptionService $service;

	private int $now;

	/** @var resource|null */
	private $receiver = null;

	private string $dir = '';

	private string $url = '';

	/** @var array{headers: array<string, string>, body: string}|null */
	private ?array $last_request = null;

	protected function setUp(): void {
		parent::setUp();
		$first  = RealMysqliWpdb::try_connect();
		$second = RealMysqliWpdb::try_connect();
		if ( null === $first || null === $second ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb                        = new RealMysqliWpdb( $first->pdo(), self::PREFIX );
		$this->second                      = new RealMysqliWpdb( $second->pdo(), self::PREFIX );
		$GLOBALS['wpdb']                   = $this->wpdb;
		$GLOBALS['cetech_de_test_options'] = [ SchemaVersion::OPTION_NAME => EventOutboxSchema::VERSION ];
		$this->drop();
		foreach ( EventOutboxSchema::create_table_statements( $this->wpdb->get_charset_collate(), self::TABLE ) as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
		$this->wpdb->query( 'CREATE TABLE `' . self::TABLE . 'audit_log` (id bigint unsigned NOT NULL AUTO_INCREMENT, action varchar(64) NOT NULL, entity_type varchar(64) NOT NULL, new_value longtext DEFAULT NULL, created_at datetime NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
		$this->now     = time();
		$this->store   = new WpdbWebhookStore();
		$this->service = new WebhookSubscriptionService( $this->store, $this->box(), static fn (): bool => true, static fn (): string => str_repeat( 'a', 64 ), fn (): int => $this->now );
	}

	protected function tearDown(): void {
		if ( null !== $this->receiver ) {
			proc_terminate( $this->receiver );
			proc_close( $this->receiver );
			array_map( 'unlink', glob( $this->dir . '/*' ) ?: [] );
			rmdir( $this->dir );
		}
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		$GLOBALS['cetech_de_test_options'] = [];
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function drop(): void {
		foreach ( [ ...EventOutboxSchema::SUFFIXES, 'audit_log' ] as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS `' . self::TABLE . $suffix . '`' );
		}
	}

	private function box(): WebhookSecretBox {
		return new WebhookSecretBox( static fn (): string => str_repeat( 'site-key', 8 ) );
	}

	public function test_the_migration_check_accepts_the_tables_and_notices_a_missing_index(): void {
		$migration = require dirname( __DIR__, 3 ) . '/database/migrations/' . EventOutboxSchema::MIGRATION_ID . '.php';
		$migration->verify();
		$this->wpdb->query( 'ALTER TABLE `' . self::TABLE . 'webhook_deliveries` DROP INDEX `event_subscription`' );
		$this->expectExceptionMessage( 'webhook_deliveries is missing event_subscription' );
		$migration->verify();
	}

	public function test_an_event_is_stored_once_and_fanned_out_once_per_interested_receiver(): void {
		$all      = $this->store->add( 'All', 'https://a.test', [], 'x', 's' );
		$pauses   = $this->store->add( 'Pauses', 'https://b.test', [ 'checkout.paused' ], 'x', 's' );
		$disabled = $this->store->add( 'Old', 'https://c.test', [], 'x', 's' );
		$this->store->set_state( $disabled, WebhookSubscription::DISABLED );
		$outbox = new WpdbEventOutbox();
		$event  = new DomainEvent( DomainEventType::ConfigurationChanged, 'audit_log:1', 'configuration:delivery_areas', 1, '2026-12-20 09:30:00', [ 'area' => 'delivery_areas' ] );

		self::assertTrue( $outbox->record( $event ) );
		self::assertFalse( $outbox->record( $event ) );
		self::assertSame( [ 'audit_log:1' ], $outbox->recorded( [ 'audit_log:1', 'audit_log:2' ] ) );

		self::assertSame( 1, $this->store->fan_out( 10 ) );
		self::assertSame( 0, $this->store->fan_out( 10 ) );
		// A run cut off before it marked the event does the same work again without a second delivery.
		$this->wpdb->query( 'UPDATE `' . self::TABLE . 'event_outbox` SET fanned_out = 0' );
		self::assertSame( 1, $this->store->fan_out( 10 ) );
		self::assertSame( [ $all ], array_map( 'intval', array_column( $this->store->deliveries( null, 10 ), 'webhook_id' ) ) );
		self::assertSame( [], $this->store->due( $pauses, $this->now + 5, 10 ) );
	}

	public function test_a_settings_row_committed_late_by_another_connection_is_not_lost(): void {
		$collector = new EventCollector( [ $this->audit_source() ], new WpdbEventOutbox(), new OptionEventCursorStore() );
		self::assertSame( 0, $collector->collect() );

		$this->second->query( 'START TRANSACTION' );
		$this->audit( $this->second, 'destination_zone' );
		$this->audit( $this->wpdb, 'delivery_offer' );
		self::assertSame( 1, $collector->collect() );
		$this->second->query( 'COMMIT' );
		self::assertSame( 1, $collector->collect() );
		self::assertSame( 0, $collector->collect() );
		self::assertSame( [ 'audit_log:2', 'audit_log:1' ], array_column( $this->wpdb->get_results( 'SELECT source_key FROM `' . self::TABLE . 'event_outbox` ORDER BY id' ), 'source_key' ) );
	}

	public function test_two_workers_never_send_the_same_attempt(): void {
		$subscription = $this->queued();
		$now          = $this->now + 1;
		$delivery     = $this->store->due( $subscription, $now, 10 )[0];

		$GLOBALS['wpdb'] = $this->second;
		self::assertSame( $delivery, $this->store->due( $subscription, $now, 10 )[0], 'Both workers saw it.' );
		$first           = $this->store->claim( $delivery['id'], $now, $now + 120 );
		$GLOBALS['wpdb'] = $this->wpdb;
		self::assertNotNull( $first );
		self::assertNull( $this->store->claim( $delivery['id'], $now, $now + 120 ) );
		self::assertSame( [], $this->store->due( $subscription, $now, 10 ) );

		// The first worker dies; the delivery comes back, and its late report no longer counts.
		$second = $this->store->claim( $delivery['id'], $now + 120, $now + 240 );
		self::assertNotNull( $second );
		$this->store->mark_failed( $delivery['id'], $first, 500, 'http_500', null, $now );
		self::assertSame( 'pending', $this->store->deliveries( null, 1 )[0]['state'] );
		$this->store->mark_delivered( $delivery['id'], $second, 200, $now );
		$row = $this->store->deliveries( null, 1 )[0];
		self::assertSame( [ 'delivered', 2, 200, null ], [ $row['state'], (int) $row['attempts'], (int) $row['response_code'], $row['last_error'] ] );
	}

	public function test_a_dead_delivery_can_be_queued_again_unless_its_webhook_is_disabled(): void {
		$subscription = $this->queued();
		$id           = $this->store->due( $subscription, $this->now + 1, 1 )[0]['id'];
		self::assertFalse( $this->store->requeue( $id, $this->now ), 'It is still waiting.' );
		$lease = (string) $this->store->claim( $id, $this->now + 1, $this->now + 120 );
		$this->store->mark_failed( $id, $lease, null, 'no_answer', null, $this->now );
		self::assertNull( $this->store->deliveries( 'dead', 1 )[0]['response_code'] );
		self::assertTrue( $this->store->requeue( $id, $this->now ) );

		$this->store->set_state( $subscription, WebhookSubscription::DISABLED );
		self::assertSame( 'webhook_disabled', $this->store->deliveries( 'dead', 1 )[0]['last_error'] );
		self::assertFalse( $this->store->requeue( $id, $this->now ) );
	}

	public function test_a_rotation_keeps_the_old_secret_until_it_ends(): void {
		$id     = $this->service->add( 'A', 'https://a.test', [] )['id'];
		$before = $this->store->find( $id );
		$this->service->rotate_secret( $id );
		$after = $this->store->find( $id );

		self::assertSame( $before?->secret, $after?->previous_secret );
		self::assertSame( gmdate( 'Y-m-d H:i:s', $this->now + 86400 ), $after->previous_secret_until );
		$this->store->set_secret( $id, 'new', null, null );
		self::assertNull( $this->store->find( $id )?->previous_secret_until );
	}

	public function test_a_database_failure_ends_the_run_quietly_and_the_next_run_continues(): void {
		$this->start_receiver();
		$worker = $this->worker();
		$worker->run();
		$this->audit( $this->wpdb, 'delivery_offer' );
		$this->wpdb->query( 'RENAME TABLE `' . self::TABLE . 'event_outbox` TO `' . self::TABLE . 'away`' );
		self::assertNull( $worker->run() );
		$this->wpdb->query( 'RENAME TABLE `' . self::TABLE . 'away` TO `' . self::TABLE . 'event_outbox`' );
		self::assertSame( [ 'recorded' => 1, 'queued' => 1, 'delivered' => 1 ], $worker->run() );
	}

	public function test_a_settings_change_reaches_a_local_receiver_signed_and_a_replay_is_refused(): void {
		$this->start_receiver();
		$worker = $this->worker();
		self::assertSame( [ 'recorded' => 0, 'queued' => 0, 'delivered' => 0 ], $worker->run() );
		$this->audit( $this->wpdb, 'rate_card' );
		self::assertSame( [ 'recorded' => 1, 'queued' => 1, 'delivered' => 1 ], $worker->run() );
		self::assertSame( [ 'recorded' => 0, 'queued' => 0, 'delivered' => 0 ], $worker->run() );

		$log = $this->received();
		self::assertSame( [ 'processed' ], array_column( $log, 'result' ) );
		$event = json_decode( $log[0]['body'], true );
		self::assertSame( [ 'configuration.changed', [ 'area' => 'delivery_charges' ], $log[0]['id'] ], [ $event['type'], $event['data'], $event['id'] ] );

		// The same captured request again, then changed ones, then an old one.
		$sent = $this->last_request;
		self::assertNotNull( $sent );
		$this->post( $this->url, $sent['headers'], $sent['body'] );
		self::assertSame( 401, $this->post( $this->url, $sent['headers'], str_replace( 'delivery_charges', 'delivery_areas', $sent['body'] ) )->code );
		self::assertSame( 401, $this->post( $this->url, [ 'webhook-id' => 'evt_other' ] + $sent['headers'], $sent['body'] )->code );
		$old = \CetechDeliveryEngine\Application\Webhooks\WebhookSignature::headers( 'evt_old', time() - 301, '{}', [ trim( (string) file_get_contents( $this->dir . '/secret' ) ) ] );
		self::assertSame( 401, $this->post( $this->url, $old, '{}' )->code );
		self::assertSame( [ 'processed', 'duplicate', 'bad_signature', 'bad_signature', 'too_old' ], array_column( $this->received(), 'result' ) );
	}

	public function test_an_outage_and_a_lost_answer_end_in_one_processed_event(): void {
		$this->start_receiver();
		$worker = $this->worker();
		$worker->run();
		$this->audit( $this->wpdb, 'pickup_location' );

		file_put_contents( $this->dir . '/mode', 'down' );
		self::assertSame( 0, $worker->run()['delivered'] ?? null );
		$row = $this->store->deliveries( null, 1 )[0];
		self::assertSame( [ 'pending', 503, 'http_503' ], [ $row['state'], (int) $row['response_code'], $row['last_error'] ] );
		self::assertSame( gmdate( 'Y-m-d H:i:s', $this->now + 600 ), $row['next_attempt_at'], 'The receiver asked for ten minutes.' );
		self::assertSame( 0, $worker->run()['delivered'] ?? null );
		self::assertCount( 1, $this->received(), 'Not before its time.' );

		file_put_contents( $this->dir . '/mode', 'lose_answer' );
		$this->make_due();
		self::assertSame( 0, $worker->run()['delivered'] ?? null );
		file_put_contents( $this->dir . '/mode', '' );
		$this->make_due();
		self::assertSame( 1, $worker->run()['delivered'] ?? null );

		$log = $this->received();
		self::assertSame( [ 'down', 'processed', 'duplicate' ], array_column( $log, 'result' ) );
		self::assertCount( 1, array_unique( array_column( $log, 'id' ) ) );
		self::assertCount( 1, array_unique( array_column( $log, 'body' ) ) );
		self::assertSame( 3, (int) $this->store->deliveries( null, 1 )[0]['attempts'] );
	}

	/** Real time cannot be moved here: signatures are checked by the receiver against its own clock. */
	private function make_due(): void {
		$this->wpdb->query( 'UPDATE `' . self::TABLE . "webhook_deliveries` SET next_attempt_at = '" . gmdate( 'Y-m-d H:i:s', $this->now ) . "'" );
	}

	private function queued(): int {
		$subscription = $this->store->add( 'A', 'https://a.test', [], 'x', 's' );
		( new WpdbEventOutbox() )->record( new DomainEvent( DomainEventType::CheckoutResumed, 'audit_log:1', 'checkout', 1, '2026-12-20 09:30:00', [ 'automatic' => true ] ) );
		$this->store->fan_out( 10 );

		return $subscription;
	}

	private function audit_source(): WpdbEventSource {
		return new WpdbEventSource( AuditEventMapper::SOURCE, 'audit_log', ( new AuditEventMapper() )->map( ... ) );
	}

	private function audit( RealMysqliWpdb $connection, string $entity ): void {
		self::assertSame( 1, $connection->query( $connection->prepare( 'INSERT INTO `' . self::TABLE . 'audit_log` (action, entity_type, created_at) VALUES (%s, %s, %s)', 'update', $entity, gmdate( 'Y-m-d H:i:s' ) ) ) );
	}

	private function worker(): EventWorker {
		return new EventWorker(
			new EventCollector( [ $this->audit_source() ], new WpdbEventOutbox(), new OptionEventCursorStore() ),
			$this->store,
			new WebhookSender( $this->store, $this, $this->box(), new Logger(), static fn (): string => str_repeat( 'a', 64 ), fn (): int => $this->now = time() ),
			new Logger()
		);
	}

	private function start_receiver(): void {
		$this->dir = sys_get_temp_dir() . '/cetech-de-receiver-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir );
		file_put_contents( $this->dir . '/mode', 'ping' );
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		self::assertNotFalse( $socket );
		$address = (string) stream_socket_get_name( $socket, false );
		fclose( $socket );
		$pipes          = [];
		$this->receiver = proc_open( [ PHP_BINARY, '-S', $address, __DIR__ . '/webhook-receiver.php' ], [ [ 'file', '/dev/null', 'r' ], [ 'file', '/dev/null', 'w' ], [ 'file', '/dev/null', 'w' ] ], $pipes, null, [ 'RECEIVER_DIR' => $this->dir ] );
		$this->url      = 'http://' . $address . '/';
		for ( $try = 0; $try < 100 && 204 !== $this->post( $this->url, [], '' )->code; ++$try ) {
			usleep( 50000 );
		}
		file_put_contents( $this->dir . '/mode', '' );
		file_put_contents( $this->dir . '/secret', $this->service->add( 'Local receiver', $this->url, [] )['secret'] );
	}

	/** @return list<array<string, mixed>> */
	private function received(): array {
		$lines = is_file( $this->dir . '/log' ) ? file( $this->dir . '/log', FILE_IGNORE_NEW_LINES ) : [];

		return array_map( static fn ( string $line ): array => json_decode( $line, true ), $lines ?: [] );
	}

	/** Plain sockets: WordPress refuses loopback addresses, and its HTTP API is not loaded here. */
	public function post( string $url, array $headers, string $body ): WebhookResponse {
		$this->last_request = [ 'headers' => $headers, 'body' => $body ];
		$lines              = [ 'Content-Type: application/json' ];
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		$stream = @fopen( $url, 'rb', false, stream_context_create( [ 'http' => [ 'method' => 'POST', 'header' => $lines, 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10 ] ] ) );
		if ( false === $stream ) {
			return new WebhookResponse( null );
		}
		$answer = stream_get_meta_data( $stream )['wrapper_data'] ?? [];
		fclose( $stream );
		$code  = 1 === preg_match( '#\AHTTP/\S+ (\d{3})#', (string) ( $answer[0] ?? '' ), $match ) ? (int) $match[1] : null;
		$retry = array_values( preg_grep( '/\Aretry-after:/i', $answer ) ?: [] );

		return new WebhookResponse( $code, [] === $retry ? null : (int) trim( substr( $retry[0], 12 ) ) );
	}
}
