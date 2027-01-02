<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Presentation\Rest\RequestIds;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Presentation\Rest\RestResponseDecorator;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * DE-API-006 and DE-API-010: one request id per request, echoed in `X-Request-ID`; every error in
 * the namespace shaped `{ code, message, data: { status, request_id } }`, WordPress's own included.
 */
final class RestRequestIdAndErrorShapeTest extends RestTestCase {

	public function test_a_safe_incoming_request_id_is_kept(): void {
		$request = self::request( '/cetech-de/v1/shipments', [], [ 'X-Request-ID' => 'bridge-run.2026-11-28:0042' ] );

		self::assertSame( 'bridge-run.2026-11-28:0042', ( new RequestIds() )->for_request( $request ) );
	}

	/**
	 * @return iterable<string, array{0: string}>
	 */
	public static function unsafe_ids(): iterable {
		yield 'too short' => [ 'abc' ];
		yield 'html' => [ '<script>alert(1)</script>' ];
		yield 'header injection' => [ "abcdefgh\r\nSet-Cookie: x=1" ];
		yield 'spaces' => [ 'abcd efgh ijkl' ];
		yield 'too long' => [ str_repeat( 'a', 129 ) ];
		yield 'leading dash' => [ '-abcdefghij' ];
	}

	#[DataProvider( 'unsafe_ids' )]
	public function test_an_unsafe_incoming_id_is_replaced_by_a_uuid( string $incoming ): void {
		$id = ( new RequestIds() )->for_request( self::request( '/cetech-de/v1/shipments', [], [ 'X-Request-ID' => $incoming ] ) );

		self::assertMatchesRegularExpression( '/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $id );
	}

	public function test_one_id_per_request_object(): void {
		$ids     = new RequestIds();
		$first   = self::request( '/cetech-de/v1/shipments' );
		$second  = self::request( '/cetech-de/v1/shipments' );

		self::assertSame( $ids->for_request( $first ), $ids->for_request( $first ) );
		self::assertNotSame( $ids->for_request( $first ), $ids->for_request( $second ) );
	}

	public function test_success_responses_echo_the_request_id_header_only(): void {
		$response = new \WP_REST_Response( [ 'shipments' => [] ], 200 );
		$this->decorator()->decorate( $response, null, self::request( '/cetech-de/v1/shipments' ) );

		self::assertSame( 'fixed-request-id-01', $response->get_headers()['X-Request-ID'] ?? null );
		self::assertSame( [ 'shipments' => [] ], $response->get_data() );
	}

	public function test_own_errors_get_status_and_request_id(): void {
		$error    = RestErrors::invalid( new ApiRequestError( ApiRequestError::INVALID_CURSOR ) );
		$response = $this->error_response( $error );
		$this->decorator()->decorate( $response, null, self::request( '/cetech-de/v1/shipments' ) );

		self::assertSame(
			[
				'code'    => ApiRequestError::INVALID_CURSOR,
				'message' => $error->get_error_message(),
				'data'    => [ 'status' => 400, 'request_id' => 'fixed-request-id-01' ],
			],
			$response->get_data()
		);
	}

	public function test_wordpress_errors_in_the_namespace_get_the_same_shape(): void {
		$response = new \WP_REST_Response( [ 'code' => 'rest_no_route', 'message' => 'No route was found matching the URL and request method.', 'data' => [ 'status' => 404 ] ], 404 );
		$this->decorator()->decorate( $response, null, self::request( '/cetech-de/v1/nothing' ) );

		self::assertSame( [ 'status' => 404, 'request_id' => 'fixed-request-id-01' ], $response->get_data()['data'] );
		$invalid = new \WP_REST_Response( [ 'code' => 'rest_invalid_param', 'message' => 'Invalid parameter(s): per_page', 'data' => [ 'status' => 400, 'params' => [ 'per_page' => 'x' ] ] ], 400 );
		$this->decorator()->decorate( $invalid, null, self::request( '/cetech-de/v1/shipments' ) );
		self::assertSame( [ 'status' => 400, 'params' => [ 'per_page' => 'x' ], 'request_id' => 'fixed-request-id-01' ], $invalid->get_data()['data'] );
	}

	public function test_rate_limit_error_sends_retry_after(): void {
		$response = $this->error_response( RestErrors::rate_limited( 17 ) );
		$this->decorator()->decorate( $response, null, self::request( '/cetech-de/v1/delivery-options' ) );

		self::assertSame( 429, $response->get_status() );
		self::assertSame( '17', $response->get_headers()['Retry-After'] ?? null );
		self::assertSame( [ 'status' => 429, 'retry_after' => 17, 'request_id' => 'fixed-request-id-01' ], $response->get_data()['data'] );
	}

	public function test_every_case_spelling_of_the_namespace_gets_the_contract(): void {
		foreach ( [ '/CETECH-DE/v1/shipments', '/Cetech-De/V1/Delivery-Options', '/cetech-de/V1' ] as $route ) {
			$response = new \WP_REST_Response( [ 'code' => 'rest_forbidden', 'message' => 'x', 'data' => [ 'status' => 401 ] ], 401 );
			$this->decorator()->decorate( $response, null, self::request( $route ) );

			self::assertSame( 'fixed-request-id-01', $response->get_headers()['X-Request-ID'] ?? null, $route );
			self::assertSame( 'fixed-request-id-01', $response->get_data()['data']['request_id'] ?? null, $route );
		}
	}

	public function test_other_namespaces_are_untouched(): void {
		foreach ( [ '/wc/v3/orders', '/cetech-de-other/v1/x', '/CETECH-DE-OTHER/v1/x', '/wp/v2/users' ] as $route ) {
			$response = new \WP_REST_Response( [ 'code' => 'x', 'message' => 'y', 'data' => [ 'status' => 400 ] ], 400 );
			$this->decorator()->decorate( $response, null, self::request( $route ) );

			self::assertSame( [], $response->get_headers(), $route );
			self::assertSame( [ 'status' => 400 ], $response->get_data()['data'], $route );
		}
	}

	public function test_every_own_error_is_structured_and_translatable(): void {
		$errors = [ RestErrors::unauthenticated(), RestErrors::forbidden(), RestErrors::order_not_found(), RestErrors::shipment_not_found(), RestErrors::product_not_found(), RestErrors::rate_limited( 1 ), RestErrors::unavailable(), RestErrors::write_failed(), RestErrors::currency_not_taken() ];
		foreach ( ApiRequestError::CODES as $code ) {
			$errors[] = RestErrors::invalid( new ApiRequestError( $code ) );
		}
		foreach ( ApiWriteRefusal::CODES as $code ) {
			$errors[] = RestErrors::refused( new ApiWriteRefusal( $code ) );
		}
		$codes = [];
		foreach ( $errors as $error ) {
			$codes[] = $error->get_error_code();
			self::assertMatchesRegularExpression( '/\Acetech_de_rest_[a-z_]+\z/', $error->get_error_code() );
			self::assertNotSame( '', $error->get_error_message() );
			self::assertIsInt( $error->get_error_data()['status'] ?? null );
		}
		self::assertSame( RestErrors::CODES, array_values( array_unique( $codes ) ) );
	}

	private function decorator(): RestResponseDecorator {
		return new RestResponseDecorator( new RequestIds( static fn (): string => 'fixed-request-id-01' ) );
	}

	/** What WP_REST_Server::error_to_response() makes of a WP_Error. */
	private function error_response( \WP_Error $error ): \WP_REST_Response {
		$data = $error->get_error_data();

		return new \WP_REST_Response( [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $data ], (int) $data['status'] );
	}
}
