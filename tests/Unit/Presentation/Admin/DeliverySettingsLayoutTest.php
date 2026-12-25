<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/Support/delivery-status-wordpress-stubs.php';

/**
 * The Settings page opens on the few settings most shops need, and every box says what it is.
 */
final class DeliverySettingsLayoutTest extends TestCase {

	private DOMXPath $page;

	protected function setUp(): void {
		parent::setUp();
		$_POST                                = [];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = 7;
		$GLOBALS['cetech_de_test_options']    = [];
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_caps']       = array_fill_keys( [ ...Capabilities::ALL, 'manage_options' ], true );
		$GLOBALS['cetech_de_test_roles']      = [];
		$GLOBALS['cetech_de_test_wp_roles']   = new class() {
			/** @var array<string, array<string, mixed>> */
			public array $roles = [];
		};
		foreach ( [ 'administrator' => 'Administrator', 'shop_manager' => 'Shop manager', 'editor' => 'Editor' ] as $slug => $name ) {
			$GLOBALS['cetech_de_test_roles'][ $slug ] = new class() {
				public function has_cap( string $cap ): bool {
					return false;
				}
			};
			$GLOBALS['cetech_de_test_wp_roles']->roles[ $slug ] = [ 'name' => $name, 'capabilities' => [] ];
		}

		$flags        = new FeatureFlags();
		$requirements = new Requirements();
		$settings     = new DeliverySettingsPage(
			$flags,
			$requirements,
			$this->createStub( RateCardRepositoryInterface::class ),
			new ShippingRateCalculationGate( $flags, $requirements ),
			new AdminActionHandler( new AdminNoticeService() )
		);
		ob_start();
		$settings->render();
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . ob_get_clean() );
		libxml_clear_errors();
		$this->page = new DOMXPath( $document );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_roles'], $GLOBALS['cetech_de_test_wp_roles'], $GLOBALS['cetech_de_test_caps'], $GLOBALS['cetech_de_test_is_admin'], $GLOBALS['cetech_de_test_logged_in'], $GLOBALS['cetech_de_test_user_id'] );
		parent::tearDown();
	}

	public function test_at_most_ten_settings_show_before_the_advanced_view(): void {
		$open = $this->names( '//form[@id="cetech-de-settings-form"]//input[not(@type="hidden") and not(@type="submit") and not(ancestor::details)]' );

		self::assertSame(
			[
				'flags[enable_customer_order_delivery_summary]',
				'flags[enable_customer_email_delivery_summary]',
				'flags[enable_shipment_status_emails]',
				'flags[enable_tracking_links]',
				'contact_number',
				'flags[enable_shipment_records]',
				'flags[enable_pickup_collection]',
				'flags[enable_pickup_schedule]',
			],
			$open,
			'With the pay-on-delivery methods and the price review, these are the ten basic settings.'
		);
	}

	public function test_the_advanced_view_is_closed_and_saves_with_the_same_button(): void {
		$advanced = $this->page->query( '//form[@id="cetech-de-settings-form"]//details[@id="cetech-de-advanced-settings"]' );
		self::assertSame( 1, $advanced->length );
		self::assertInstanceOf( DOMElement::class, $advanced->item( 0 ) );
		self::assertFalse( $advanced->item( 0 )->hasAttribute( 'open' ) );

		$inside = $this->names( '//details[@id="cetech-de-advanced-settings"]//input[@type="checkbox"]' );
		foreach ( [ 'flags[enable_order_delivery_snapshot_persistence]', 'flags[enable_complete_order_on_delivery]', 'flags[enable_clean_start]', 'delete_data_on_uninstall' ] as $name ) {
			self::assertContains( $name, $inside );
		}
		self::assertNotEmpty( array_filter( $inside, static fn ( string $name ): bool => str_starts_with( $name, 'access[' ) ) );
	}

	public function test_every_checkbox_has_a_name_a_screen_reader_can_say(): void {
		$boxes   = $this->page->query( '//input[@type="checkbox"]' );
		$checked = 0;
		foreach ( $boxes as $box ) {
			self::assertInstanceOf( DOMElement::class, $box );
			$name = trim( $box->getAttribute( 'aria-label' ) );
			$id   = $box->getAttribute( 'id' );
			if ( '' === $name && '' !== $id ) {
				$name = trim( (string) $this->page->evaluate( 'string(//label[@for="' . $id . '"])' ) );
			}
			if ( '' === $name ) {
				$name = trim( (string) $this->page->evaluate( 'string(ancestor::label)', $box ) );
			}
			self::assertNotSame( '', $name, $box->getAttribute( 'name' ) );
			++$checked;
		}
		self::assertGreaterThan( 20, $checked );
	}

	/**
	 * @return list<string>
	 */
	private function names( string $query ): array {
		$names = [];
		foreach ( $this->page->query( $query ) as $node ) {
			self::assertInstanceOf( DOMElement::class, $node );
			$names[] = $node->getAttribute( 'name' );
		}

		return $names;
	}
}
