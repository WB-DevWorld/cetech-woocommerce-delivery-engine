<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Frontend;

use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * Gate A 2.12 (L5 half of the L1 request): product HTML may be page-cached and keeps the M2
 * card, so with `enable_promised_dates` on the selector script asks for the options once on load
 * (`refreshOnLoad`). With the switch off the script config is exactly what it was.
 */
final class ProductDeliverySelectorRefreshOnLoadTest extends TestCase {

	private const M2_CONFIG_KEYS = [ 'ajaxUrl', 'action', 'nonce', 'productId', 'i18n', 'postField', 'contextField', 'storeNamespace', 'geography' ];

	private EmbedTestKit $kit;

	protected function setUp(): void {
		$this->kit = new EmbedTestKit();
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
	}

	public function test_switch_off_leaves_the_config_exactly_as_before(): void {
		$this->kit->flag( 'enable_promised_dates', false );
		$config = $this->kit->renderer()->matching_location_config( 101 );

		self::assertSame( self::M2_CONFIG_KEYS, array_keys( $config ) );
		self::assertArrayNotHasKey( 'refreshOnLoad', $config );
		self::assertSame( 101, $config['productId'] );
	}

	public function test_switch_unset_is_off(): void {
		unset( $GLOBALS['cetech_de_test_options']['cetech_de_enable_promised_dates'] );

		self::assertArrayNotHasKey( 'refreshOnLoad', $this->kit->renderer()->matching_location_config( 101 ) );
	}

	public function test_promised_dates_on_adds_only_refresh_on_load(): void {
		$this->kit->flag( 'enable_promised_dates', false );
		$off = $this->kit->renderer()->matching_location_config( 101 );
		$this->kit->flag( 'enable_promised_dates', true );
		$on = $this->kit->renderer()->matching_location_config( 101 );

		self::assertTrue( $on['refreshOnLoad'] );
		unset( $on['refreshOnLoad'] );
		self::assertSame( $off, $on, 'nothing else changes' );
	}

	public function test_the_embeds_switch_does_not_change_the_config(): void {
		$this->kit->flag( 'enable_promised_dates', false );
		$off = $this->kit->renderer()->matching_location_config( 101 );
		$this->kit->embeds_on();

		self::assertSame( $off, $this->kit->renderer()->matching_location_config( 101 ) );
	}
}
