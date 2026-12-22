<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\ApiWriteResult;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotentWrites;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentWriteModel;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestSchemas;

/**
 * `POST /cetech-de/v1/shipments/{id}/status` and `POST /cetech-de/v1/orders/{id}/shipments`.
 *
 * Both need an `Idempotency-Key` header; a repeated request gets the first answer again, with
 * `Idempotency-Replayed: true`.
 */
final class ShipmentWritesController extends RestReadController {

	public const STATUS_ROUTE = '/shipments/(?P<id>[\d]+)/status';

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
				]
			)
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
		$actor    = $this->authorization->actor();

		return $this->run(
			$request,
			'shipment.status',
			[
				'id'       => $id,
				'status'   => $status,
				'expected' => $expected,
				'reason'   => $reason,
			],
			fn (): ApiWriteResult => $this->writes->change_status( $id, $status, $expected, $reason, $actor )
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
	 * The id in the URL. WordPress lets a body or query parameter of the same name override it in
	 * get_param(), which must never redirect a write to another record.
	 */
	private static function url_id( mixed $request ): int {
		$id = $request instanceof \WP_REST_Request ? ( $request->get_url_params()['id'] ?? null ) : null;

		return is_string( $id ) && 1 === preg_match( '/\A[0-9]{1,18}\z/D', $id ) ? (int) $id : 0;
	}
}
