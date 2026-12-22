<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Application\Webhooks\WebhookSender;
use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Infrastructure\Persistence\EventOutboxSchema;
use CetechDeliveryEngine\Support\Logger;

/** One background run: read the logs, queue the deliveries, send what is due. */
final class EventWorker {

	private const FAN_OUT_LIMIT = 500;

	public function __construct(
		private readonly EventCollector $collector,
		private readonly WebhookStore $webhooks,
		private readonly WebhookSender $sender,
		private readonly Logger $logger
	) {
	}

	/**
	 * @return array{recorded: int, queued: int, delivered: int}|null Null when the run could not finish; the next run continues.
	 */
	public function run(): ?array {
		if ( version_compare( SchemaVersion::get(), EventOutboxSchema::VERSION, '<' ) ) {
			return null;
		}
		try {
			return [
				'recorded'  => $this->collector->collect(),
				'queued'    => $this->webhooks->fan_out( self::FAN_OUT_LIMIT ),
				'delivered' => $this->sender->send_due(),
			];
		} catch ( \Throwable $error ) {
			$this->logger->error( 'The delivery events run did not finish and will be tried again.', [ 'error' => get_class( $error ) ] );

			return null;
		}
	}
}
