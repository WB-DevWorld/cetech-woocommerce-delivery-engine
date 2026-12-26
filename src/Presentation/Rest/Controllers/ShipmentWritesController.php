<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\ApiWriteResult;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotentWrites;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentWriteModel;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingInput;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Application\Shipment\TrackingUrl;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `POST /cetech-de/v1/shipments/{id}/status`, `POST /cetech-de/v1/shipments/{id}/tracking` and
 * `POST /cetech-de/v1/orders/{id}/shipments`.
 *
 * All need an `Idempotency-Key` header; a repeated request gets the first answer again, with
 * `Idempotency-Replayed: true`.
 */
final class ShipmentWritesController extends RestReadController {

	public const STATUS_ROUTE = '/shipments/(?P<id>[\d]+)/status';

	public const TRACKING_ROUTE = '/shipments/(?P<id>[\d]+)/tracking';

	/** Request field => its description and longest value. */
	private const TRACKING_FIELDS = [
		'carrier'         => [ 'The carrier\'s name as customers see it.', ShipmentTrackingService::CARRIER_MAX ],
		'tracking_number' => [ 'The carrier\'s tracking number.', ShipmentTrackingService::TRACKING_NUMBER_MAX ],
		'tracking_url'    => [ 'The page where the customer can follow the parcel: a full http or https address.', TrackingUrl::MAX_LENGTH ],
	];

	public const CREATE_ROUTE = '/orders/(?P<id>[\d]+)/shipments';

	public const KEY_HEADER = 'Idempotency-Key';

	public const REPLAYED_HEADER = 'Idempotency-Replayed';

	public function __construct(
		RestAuthorization $authorization,
		private readonly ShipmentWriteModel $writes,
		private readonly IdempotentWrites $idempotent
	) {
		parent::__construct( $authorization );
	}

	public function register_routes(): void {
		$this->register(
			RestApi::CREATABLE,
			self::STATUS_ROUTE,
			[ $this, 'change_status' ],
			[ $this->authorization, 'shipment_status_write' ],
			[ $this, 'get_public_item_schema' ],
			array_merge(
				self::id_arg(),
				[
					'status'          => [
						'description' => 'The new status.',
						'type'        => 'string',
						'enum'        => ShipmentStatus::values(),
						'required'    => true,
					],
					'expected_status' => [
						'description' => 'The status the caller believes the shipment has now. When it differs, the change is refused.',
						'type'        => 'string',
						'enum'        => ShipmentStatus::values(),
					],
					'reason'          => [
						'description' => 'Staff-only reason kept in the shipment history. Needed to move a shipment to delayed, failed_attempt, returned_to_store or cancelled, or out of delayed.',
						'type'        => 'string',
						'maxLength'   => ShipmentStatusService::REASON_MAX,
					],
					'occurred_at'     => [
						'description' => 'When it really happened, as an RFC 3339 date-time with an offset. Only with the status dispatched, where it becomes dispatched_at, or delivered, where it becomes delivered_at. Without it, the time of this request is stored; a dispatch date that staff typed before stays. Not in the future (5 minutes of clock difference are allowed) and not more than 30 days ago.',
						'type'        => 'string',
					],
				]
			)
		);
		$this->register(
			RestApi::CREATABLE,
			self::TRACKING_ROUTE,
			[ $this, 'set_tracking' ],
			[ $this->authorization, 'shipment_tracking_write' ],
			[ $this, 'get_public_item_schema' ],
			array_merge( self::id_arg(), self::tracking_args() )
		);
		$this->register(
			RestApi::CREATABLE,
			self::CREATE_ROUTE,
			[ $this, 'create_for_order' ],
			[ $this->authorization, 'shipment_create' ],
			static fn (): array => array_merge(
				[
					'$schema' => RestSchemas::DRAFT,
					'title'   => 'cetech_de_order_shipments',
				],
				RestSchemas::order_shipments()
			),
			self::id_arg()
		);
	}

	public function change_status( mixed $request ): \WP_REST_Response|\WP_Error {
		$id       = self::url_id( $request );
		$status   = (string) self::string_param( $request, 'status' );
		$expected = self::string_param( $request, 'expected_status' );
		$reason   = (string) self::string_param( $request, 'reason' );
		$occurred = self::string_param( $request, 'occurred_at' );
		$actor    = $this->authorization->actor();
		$input    = [
			'id'       => $id,
			'status'   => $status,
			'expected' => $expected,
			'reason'   => $reason,
		];
		if ( null !== $occurred ) {
			// Only when sent: a request without it keeps the fingerprint it had before the field existed.
			$input['occurred_at'] = $occurred;
		}

		return $this->run(
			$request,
			'shipment.status',
			$input,
			fn (): ApiWriteResult => $this->writes->change_status( $id, $status, $expected, $reason, $actor, $occurred )
		);
	}

	public function set_tracking( mixed $request ): \WP_REST_Response|\WP_Error {
		$id     = self::url_id( $request );
		$actor  = $this->authorization->actor();
		$values = [];
		foreach ( array_keys( self::TRACKING_FIELDS ) as $field ) {
			$values[ $field ]               = self::sent_text( $request, $field );
			$values[ 'expected_' . $field ] = self::sent_text( $request, 'expected_' . $field );
		}

		return $this->run(
			$request,
			'shipment.tracking',
			[ 'id' => $id ] + $values,
			fn (): ApiWriteResult => $this->writes->set_tracking(
				$id,
				new ShipmentTrackingInput( $values['carrier'], $values['tracking_number'], $values['tracking_url'] ),
				new ShipmentTrackingInput( $values['expected_carrier'], $values['expected_tracking_number'], $values['expected_tracking_url'] ),
				$actor
			)
		);
	}

	public function create_for_order( mixed $request ): \WP_REST_Response|\WP_Error {
		$id    = self::url_id( $request );
		$actor = $this->authorization->actor();

		return $this->run( $request, 'order.shipments', [ 'id' => $id ], fn (): ApiWriteResult => $this->writes->create_for_order( $id, $actor ) );
	}

	protected function schema_title(): string {
		return 'cetech_de_shipment';
	}

	protected function item_schema(): array {
		return RestSchemas::shipment();
	}

	/**
	 * @param array<string, mixed>       $input
	 * @param callable(): ApiWriteResult $write
	 */
	private function run( mixed $request, string $operation, array $input, callable $write ): \WP_REST_Response|\WP_Error {
		$key = $request instanceof \WP_REST_Request ? $request->get_header( self::KEY_HEADER ) : null;
		try {
			$result = $this->idempotent->run( $this->authorization->actor(), $operation, $key, $input, $write );
		} catch ( ApiWriteRefusal $refusal ) {
			return RestErrors::refused( $refusal );
		} catch ( \Throwable ) {
			return RestErrors::write_failed();
		}
		$response = self::respond( $result->body, $result->status );
		if ( $result->replayed && $response instanceof \WP_REST_Response ) {
			$response->header( self::REPLAYED_HEADER, 'true' );
		}

		return $response;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function tracking_args(): array {
		$args = [];
		foreach ( self::TRACKING_FIELDS as $field => [ $description, $max ] ) {
			$args[ $field ] = [
				'description' => $description . ' Leave it out to keep the stored value; send null or an empty text to clear it.',
				'type'        => [ 'string', 'null' ],
				'maxLength'   => $max,
			];
		}
		foreach ( self::TRACKING_FIELDS as $field => [ , $max ] ) {
			$args[ 'expected_' . $field ] = [
				'description' => sprintf( 'The %s the caller believes the shipment has now; null or an empty text means none. When it differs, the change is refused.', $field ),
				'type'        => [ 'string', 'null' ],
				'maxLength'   => $max,
			];
		}

		return $args;
	}

	/** Null when the field was not sent; an empty string when it was sent as null. */
	private static function sent_text( mixed $request, string $name ): ?string {
		if ( ! $request instanceof \WP_REST_Request || ! $request->has_param( $name ) ) {
			return null;
		}
		$value = $request->get_param( $name );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The id in the URL. WordPress lets a body or query parameter of the same name override it in
	 * get_param(), which must never redirect a write to another record. It is an int here, because
	 * WordPress casts typed arguments before the callback runs.
	 */
	private static function url_id( mixed $request ): int {
		$id = $request instanceof \WP_REST_Request ? ( $request->get_url_params()['id'] ?? null ) : null;

		if ( is_int( $id ) ) {
			return max( 0, $id );
		}

		return is_string( $id ) && 1 === preg_match( '/\A[0-9]{1,18}\z/D', $id ) ? (int) $id : 0;
	}
}
