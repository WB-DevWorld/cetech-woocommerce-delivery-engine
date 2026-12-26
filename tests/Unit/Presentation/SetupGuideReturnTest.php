<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation;

use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\DestinationZonesPage;
use CetechDeliveryEngine\Presentation\Admin\RateCardsPage;
use CetechDeliveryEngine\Presentation\Admin\SetupGuideReturn;
use PHPUnit\Framework\TestCase;

/**
 * The Setup Guide sends staff to full pages. They must find the way back.
 */
final class SetupGuideReturnTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_caps']    = [ 'manage_delivery_settings' => true ];
	}

	protected function tearDown(): void {
		$_GET = [];
		$GLOBALS['cetech_de_test_options'] = [];
		parent::tearDown();
	}

	private function shown( string $page ): string {
		$_GET['page'] = $page;
		ob_start();
		( new SetupGuideReturn( new SetupWizardProgress( new SiteWideDefaultsSettings() ) ) )->render();

		return (string) ob_get_clean();
	}

	private function state( string $status, int $step = 4, bool $review = false ): void {
		update_option( SetupWizardProgress::OPTION_NAME, [ 'status' => $status, 'step' => $step, 'review_mode' => $review ] );
	}

	public function test_it_shows_the_saved_step_only_while_the_set_up_is_open(): void {
		$this->state( SetupWizardProgress::STATUS_IN_PROGRESS );
		self::assertStringContainsString( 'step 4 of 6', $this->shown( DestinationZonesPage::SLUG ) );
		self::assertStringContainsString( 'page=cetech-delivery-engine-setup', $this->shown( RateCardsPage::SLUG ) );
		self::assertSame( '', $this->shown( 'cetech-delivery-engine' ) );

		$this->state( SetupWizardProgress::STATUS_COMPLETE, 6 );
		self::assertSame( '', $this->shown( DestinationZonesPage::SLUG ) );
		$this->state( SetupWizardProgress::STATUS_COMPLETE, 2, true );
		self::assertStringContainsString( 'step 2 of 6', $this->shown( DestinationZonesPage::SLUG ) );
	}

	public function test_it_is_not_shown_to_somebody_who_cannot_open_the_guide(): void {
		$this->state( SetupWizardProgress::STATUS_IN_PROGRESS );
		$GLOBALS['cetech_de_test_caps'] = [];
		self::assertSame( '', $this->shown( DestinationZonesPage::SLUG ) );
	}

	public function test_a_finished_step_says_so_in_words_and_can_be_opened_again(): void {
		ob_start();
		AdminPageLayout::render_step_indicator( [ [ 'number' => 1, 'label' => 'One', 'url' => 'https://example.test/1' ], [ 'number' => 2, 'label' => 'Two', 'url' => 'https://example.test/2' ], [ 'number' => 3, 'label' => 'Three', 'url' => 'https://example.test/3' ] ], 2 );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Done:', $html );
		self::assertStringContainsString( 'https://example.test/1', $html );
		self::assertStringNotContainsString( 'https://example.test/2', $html );
		self::assertStringNotContainsString( 'https://example.test/3', $html );
	}
}
