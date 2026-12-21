<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationPrivacy;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

final class ShoppingDestinationPrivacyTest extends TestCase {

	private const EMAIL = 'shopper@example.test';

	protected function setUp(): void {
		new EmbedTestKit();
		$GLOBALS['cetech_de_test_users_by_email'] = [
			self::EMAIL          => 7,
			'other@example.test' => 8,
		];
		// The get_user_meta() stub returns element 0 of an array value, so the value is wrapped.
		$GLOBALS['cetech_de_test_user_meta'] = [
			7 => [
				EmbedNames::DESTINATION_USER_META_KEY => [ [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Tema', 'postcode' => '', 'canonical_location_key' => 'gh:tema' ] ],
				'first_name'                          => 'Ama',
			],
		];
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
		$GLOBALS['cetech_de_test_user_meta'] = [];
		unset( $GLOBALS['cetech_de_test_users_by_email'], $GLOBALS['cetech_de_test_user_meta_delete_fails'] );
	}

	public function test_export_returns_the_filled_fields_of_the_requested_person(): void {
		$result = ( new ShoppingDestinationPrivacy() )->export( self::EMAIL );

		self::assertTrue( $result['done'] );
		self::assertCount( 1, $result['data'] );
		self::assertSame( [ 'GH', 'AA', 'Tema' ], array_column( $result['data'][0]['data'], 'value' ) );
	}

	public function test_export_is_empty_for_a_person_without_a_destination_or_an_account(): void {
		$privacy = new ShoppingDestinationPrivacy();

		foreach ( [ 'other@example.test', 'nobody@example.test', '' ] as $email ) {
			self::assertSame( [ 'data' => [], 'done' => true ], $privacy->export( $email ), $email );
		}
	}

	public function test_erase_removes_only_the_destination_and_a_second_run_finds_nothing(): void {
		$privacy = new ShoppingDestinationPrivacy();

		$first = $privacy->erase( self::EMAIL );
		self::assertTrue( $first['items_removed'] );
		self::assertFalse( $first['items_retained'] );
		self::assertSame( [ 'first_name' => 'Ama' ], $GLOBALS['cetech_de_test_user_meta'][7] );

		$second = $privacy->erase( self::EMAIL );
		self::assertFalse( $second['items_removed'] );
		self::assertFalse( $second['items_retained'] );
		self::assertTrue( $second['done'] );
	}

	public function test_a_failed_erase_is_reported_as_kept(): void {
		$GLOBALS['cetech_de_test_user_meta_delete_fails'] = true;

		$result = ( new ShoppingDestinationPrivacy() )->erase( self::EMAIL );

		self::assertFalse( $result['items_removed'] );
		self::assertTrue( $result['items_retained'] );
		self::assertCount( 1, $result['messages'] );
	}
}
