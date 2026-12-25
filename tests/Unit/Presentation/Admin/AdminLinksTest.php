<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin;

use PHPUnit\Framework\TestCase;

/** A page can disappear while a button to it stays, and a page can stay while nothing leads to it. */
final class AdminLinksTest extends TestCase {

	private const FOLDER = __DIR__ . '/../../../../src/Presentation/Admin/';

	public function test_every_linked_page_is_registered(): void {
		$menu   = (string) file_get_contents( self::FOLDER . 'AdminMenu.php' );
		$linked = [];
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::FOLDER, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			preg_match_all( '/(?:list_url|create_url|edit_url)\(\s*(\w+Page)::SLUG/', (string) file_get_contents( (string) $file ), $found );
			foreach ( $found[1] as $page ) {
				$linked[ $page ] = basename( (string) $file );
			}
		}
		self::assertGreaterThan( 10, count( $linked ) );
		foreach ( $linked as $page => $file ) {
			// Pages in a folder of their own register themselves.
			if ( is_file( self::FOLDER . $page . '.php' ) && 'OverviewPage' !== $page ) {
				self::assertStringContainsString( $page . '::SLUG', $menu, "{$file} links to {$page}, which is not registered in the menu." );
			}
		}
	}

	public function test_the_overview_leads_to_the_pages_without_a_menu_entry(): void {
		$overview = (string) file_get_contents( self::FOLDER . 'OverviewPage.php' );
		foreach ( [ 'manage_logistics_profiles' => 'LogisticsProfilesPage', 'manage_private_sources' => 'SuppliersOriginsPage' ] as $capability => $page ) {
			self::assertMatchesRegularExpression( "/current_user_can\( '{$capability}' \) \) \{[^}]+{$page}::SLUG/", $overview );
		}
	}
}
