<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Webhooks;

use CetechDeliveryEngine\Application\Events\EventWorker;
use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscription;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscriptionService;

/**
 * Manages Delivery Engine webhooks.
 */
final class WebhookCliCommand {

	public const NAME = 'cetech-de webhook';

	public function __construct(
		private readonly WebhookSubscriptionService $service,
		private readonly WebhookStore $store,
		private readonly EventWorker $worker
	) {
	}

	/**
	 * Adds a webhook and shows its signing secret once.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : The https address that receives the events.
	 *
	 * --name=<name>
	 * : A name staff will recognise.
	 *
	 * [--events=<types>]
	 * : Comma-separated event types. Leave out for all of them.
	 *
	 * @param list<string>          $args
	 * @param array<string, string> $assoc
	 */
	public function add( array $args, array $assoc ): void {
		$this->attempt(
			function () use ( $args, $assoc ): void {
				$events = array_values( array_filter( array_map( 'trim', explode( ',', $assoc['events'] ?? '' ) ) ) );
				$added  = $this->service->add( $assoc['name'] ?? '', $args[0], $events );
				\WP_CLI::log( 'Signing secret (shown only now): ' . $added['secret'] );
				\WP_CLI::success( sprintf( 'Webhook %d was added.', $added['id'] ) );
			}
		);
	}

	/**
	 * Lists webhooks.
	 *
	 * @subcommand list
	 */
	public function list_(): void {
		$this->table(
			array_map(
				fn ( WebhookSubscription $webhook ): array => [
					'id'     => $webhook->id,
					'name'   => $webhook->label,
					'url'    => $webhook->url,
					'events' => [] === $webhook->event_types ? 'all' : implode( ',', $webhook->event_types ),
					'state'  => $this->service->belongs_here( $webhook ) ? $webhook->state : $webhook->state . ' (held: set up on another site address)',
				],
				$this->store->subscriptions()
			),
			[ 'id', 'name', 'url', 'events', 'state' ]
		);
	}

	/**
	 * Holds a webhook's events until it is resumed.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The webhook id.
	 *
	 * @param list<string> $args
	 */
	public function pause( array $args ): void {
		$this->attempt( fn () => $this->service->pause( (int) $args[0] ), 'The webhook is paused. Its events are kept.' );
	}

	/**
	 * Resumes a paused webhook and sends the events it missed.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The webhook id.
	 *
	 * @param list<string> $args
	 */
	public function resume( array $args ): void {
		$this->attempt( fn () => $this->service->resume( (int) $args[0] ), 'The webhook is active.' );
	}

	/**
	 * Disables a webhook for good and gives up on its pending events.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The webhook id.
	 *
	 * @param list<string> $args
	 */
	public function disable( array $args ): void {
		$this->attempt( fn () => $this->service->disable( (int) $args[0] ), 'The webhook is disabled.' );
	}

	/**
	 * Makes a new signing secret. The old one also works for 24 more hours.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The webhook id.
	 *
	 * @subcommand rotate-secret
	 *
	 * @param list<string> $args
	 */
	public function rotate_secret( array $args ): void {
		$this->attempt(
			function () use ( $args ): void {
				\WP_CLI::log( 'New signing secret (shown only now): ' . $this->service->rotate_secret( (int) $args[0] ) );
				\WP_CLI::success( 'The old secret also works for 24 more hours.' );
			}
		);
	}

	/**
	 * Lets a webhook send again after the shop moved to a new address.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The webhook id.
	 *
	 * @subcommand confirm-site
	 *
	 * @param list<string> $args
	 */
	public function confirm_site( array $args ): void {
		$this->attempt( fn () => $this->service->confirm_site( (int) $args[0] ), 'This site may now send for that webhook.' );
	}

	/**
	 * Lists recent deliveries, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<state>]
	 * : Only this state.
	 * ---
	 * options:
	 *   - pending
	 *   - delivered
	 *   - dead
	 * ---
	 *
	 * [--limit=<number>]
	 * : How many to show.
	 * ---
	 * default: 50
	 * ---
	 *
	 * @param list<string>          $args
	 * @param array<string, string> $assoc
	 */
	public function deliveries( array $args, array $assoc ): void {
		$this->table(
			$this->store->deliveries( $assoc['state'] ?? null, max( 1, min( 500, (int) ( $assoc['limit'] ?? 50 ) ) ) ),
			[ 'id', 'webhook_id', 'event_id', 'event_type', 'state', 'attempts', 'response_code', 'last_error', 'next_attempt_at', 'delivered_at' ]
		);
	}

	/**
	 * Queues a dead delivery again.
	 *
	 * ## OPTIONS
	 *
	 * <delivery-id>
	 * : The delivery id.
	 *
	 * @param list<string> $args
	 */
	public function retry( array $args ): void {
		if ( ! $this->store->requeue( (int) $args[0], time() ) ) {
			\WP_CLI::error( 'Only a dead delivery of a webhook that is not disabled can be sent again.' );
		}
		\WP_CLI::success( 'The delivery is queued.' );
	}

	/** Collects and sends events now, without waiting for the background run. */
	public function run(): void {
		$result = $this->worker->run();
		if ( null === $result ) {
			\WP_CLI::error( 'The run did not finish. See the cetech-delivery-engine log.' );
		}
		\WP_CLI::success( sprintf( '%d recorded, %d queued, %d delivered.', $result['recorded'], $result['queued'], $result['delivered'] ) );
	}

	private function attempt( callable $action, string $success = '' ): void {
		try {
			$action();
		} catch ( \InvalidArgumentException $refusal ) {
			\WP_CLI::error( $refusal->getMessage() );
		}
		if ( '' !== $success ) {
			\WP_CLI::success( $success );
		}
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param list<string>               $columns
	 */
	private function table( array $rows, array $columns ): void {
		\WP_CLI\Utils\format_items( 'table', $rows, $columns );
	}
}
