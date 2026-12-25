<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\DeliveryLabelQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\DeliveryLabelsModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\DeliveryLabelPage;
use CetechDeliveryEngine\Presentation\Admin\Rider\RidersPage;
use CetechDeliveryEngine\Tests\Unit\Rider\RiderTestCase;

final class DeliveryLabelPageTest extends RiderTestCase {

	private DeliveryLabelPage $page;

	protected function setUp(): void {
		parent::setUp();
		defined( 'CETECH_DE_URL' ) || define( 'CETECH_DE_URL', 'https://example.test/wp-content/plugins/cetech/' );
		defined( 'CETECH_DE_VERSION' ) || define( 'CETECH_DE_VERSION', 'test' );
		$GLOBALS['cetech_de_test_caps']      = [ 'manage_shipments' => true ];
		$GLOBALS['cetech_de_test_is_admin']  = true;
		$GLOBALS['cetech_de_test_logged_in'] = true;
		$_COOKIE                             = [];
		$this->page                          = new DeliveryLabelPage( new DeliveryLabelQuery( $this->shipments, $this->workspace ), new ContactNumber() );
	}

	protected function tearDown(): void {
		$_COOKIE = [];
		parent::tearDown();
	}

	/**
	 * @param list<Shipment>        $shipments
	 * @param array<string, string> $fields
	 */
	private function render( array $shipments, array $fields = [] ): string {
		$_GET = $fields + [ 'shipments' => implode( ',', array_map( static fn ( Shipment $shipment ): int => $shipment->id, $shipments ) ) ];
		ob_start();
		try {
			$this->page->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	public function test_a_label_says_where_it_goes_whom_to_call_and_what_is_unpaid(): void {
		$html = $this->render( [ $this->delivery( 41, null ) ] );

		self::assertStringContainsString( '<strong class="name">Ama Test</strong><span class="address">41 Example Road<br />Osu</span>', $html );
		self::assertStringContainsString( 'Phone: 024 412 3456', $html );
		self::assertStringContainsString( 'Not paid yet:', $html );
		self::assertStringContainsString( '<strong class="order">41</strong>', $html );
		self::assertStringContainsString( '<svg', $html );
		self::assertStringNotContainsString( 'Widget', $html, 'What is inside is printed only when staff ask for it.' );
		self::assertStringNotContainsString( 'Blue gate', $html, 'So is the customer’s note.' );
	}

	public function test_contents_and_note_are_printed_when_asked_for(): void {
		$html = $this->render( [ $this->delivery( 41, null ) ], [ 'inside' => '1', 'note' => '1' ] );

		self::assertStringContainsString( '2 × Widget', $html );
		self::assertStringContainsString( 'Customer: Blue gate', $html );
	}

	public function test_a_paid_order_shows_nothing_to_pay(): void {
		self::assertStringNotContainsString( 'Not paid yet', $this->render( [ $this->delivery( 41, null, order: [ 'date_paid' => new \DateTimeImmutable( '2026-12-24' ) ] ) ] ) );
	}

	public function test_a_pickup_names_the_customer_without_an_address(): void {
		$html = $this->render( [ $this->delivery( 41, null, ShipmentStatus::ReadyForCollection, choice: 'store_pickup' ) ] );

		self::assertStringContainsString( 'Store pickup', $html );
		self::assertStringContainsString( '<strong class="name">Ama Test</strong><span class="address"></span>', $html );
	}

	public function test_nothing_is_printed_for_cancelled_goods_or_orders(): void {
		$html = $this->render(
			[
				$this->delivery( 41, null, ShipmentStatus::Cancelled ),
				$this->delivery( 42, null, order: [ 'status' => 'refunded' ] ),
				$this->delivery( 43, null ),
			]
		);

		self::assertSame( 1, substr_count( $html, '<article' ) );
		self::assertStringContainsString( '43 Example Road', $html );
		self::assertStringContainsString( 'No label for ', $html );
	}

	public function test_several_parcels_are_numbered_only_for_one_delivery(): void {
		$one = $this->delivery( 41, null );
		$two = $this->delivery( 42, null );

		$html = $this->render( [ $one ], [ 'parcels' => '3' ] );
		self::assertSame( 3, substr_count( $html, '<article' ) );
		self::assertStringContainsString( 'Parcel 3 of 3', $html );
		self::assertSame( 20, substr_count( $this->render( [ $one ], [ 'parcels' => '5000' ] ), '<article' ) );
		self::assertSame( 2, substr_count( $this->render( [ $one, $two ], [ 'parcels' => '3' ] ), '<article' ) );
	}

	public function test_four_labels_share_a_sheet_and_the_paper_is_remembered(): void {
		$all = array_map( fn ( int $order ): Shipment => $this->delivery( $order, null ), range( 41, 45 ) );

		self::assertSame( 2, substr_count( $this->render( $all ), 'class="sheet"' ) );
		$_COOKIE[ DeliveryLabelPage::PAPER_COOKIE ] = '100x150';
		$html                                       = $this->render( $all );
		self::assertSame( 5, substr_count( $html, 'class="sheet"' ) );
		self::assertStringContainsString( '@page{size:100mm 150mm', $html );
		self::assertSame( 2, substr_count( $this->render( $all, [ 'paper' => 'a4' ] ), 'class="sheet"' ) );
	}

	public function test_a_long_list_is_cut_at_the_limit_and_says_so(): void {
		$one = $this->delivery( 41, null );
		self::assertStringNotContainsString( 'Only the first', $this->render( [ $one ] ) );

		$_GET = [ 'shipments' => implode( ',', range( 1, DeliveryLabelQuery::LIMIT + 1 ) ) ];
		ob_start();
		$this->page->render();
		self::assertStringContainsString( 'Only the first 100', (string) ob_get_clean() );
	}

	public function test_customer_text_is_escaped(): void {
		$shipment = $this->delivery( 41, null, order: [ 'shipping_address' => 'A &lt;script&gt;x<br/>&lt;img src=x&gt;', 'shipping_phone' => '"><img src=x>', 'customer_note' => '<script>alert(1)</script>' ] );
		$html     = $this->render( [ $shipment ], [ 'note' => '1' ] );

		self::assertStringNotContainsString( '<img', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	public function test_only_staff_who_may_see_shipments_get_a_label(): void {
		$shipment                       = $this->delivery( 41, null );
		$GLOBALS['cetech_de_test_caps'] = [ 'view_delivery_engine' => true ];

		$this->expectException( \RuntimeException::class );
		$this->render( [ $shipment ] );
	}

	public function test_a_rider_page_offers_labels_only_when_they_are_on(): void {
		$this->delivery( 41, $this->kofi );
		foreach ( [ false, true ] as $on ) {
			$_GET = [ 'rider' => (string) $this->kofi ];
			ob_start();
			( new RidersPage( $this->riders, $this->links, $this->service, $this->shipments, $this->workspace, new AdminActionHandler( new AdminNoticeService() ), $on ) )->render();
			self::assertSame( $on, str_contains( (string) ob_get_clean(), 'data-cetech-de-labels' ) );
		}
	}

	public function test_the_page_exists_only_when_switched_on_with_shipment_records(): void {
		self::assertSame( [], $this->boot( false, true ) );
		self::assertSame( [], $this->boot( true, false ) );
		self::assertContains( 'admin_post_' . DeliveryLabelPage::ACTION, $this->boot( true, true ) );
	}

	/** @return list<string> Hooks it added. */
	private function boot( bool $labels, bool $shipments ): array {
		$flags = new FeatureFlags();
		$flags->set( DeliveryLabelsModule::SWITCH, $labels );
		$flags->set( 'enable_shipment_records', $shipments );
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		$container->singleton( ShipmentRepositoryInterface::class, fn (): ShipmentRepositoryInterface => $this->shipments );
		$container->singleton( ShipmentWorkspaceQuery::class, fn (): ShipmentWorkspaceQuery => $this->workspace );
		$GLOBALS['cetech_de_test_actions'] = [];
		PluginModules::register_all( $container, [ new DeliveryLabelsModule() ] );
		PluginModules::boot_all( $container, [ new DeliveryLabelsModule() ] );
		self::assertSame( [], PluginModules::failures( $container )->all() );

		return array_keys( $GLOBALS['cetech_de_test_actions'] );
	}
}
