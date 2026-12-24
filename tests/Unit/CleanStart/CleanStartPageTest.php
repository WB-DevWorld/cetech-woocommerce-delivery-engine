<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CleanStart;

use CetechDeliveryEngine\Application\CleanStart\CleanStartService;
use CetechDeliveryEngine\Application\CleanStart\CleanStartSite;
use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\CleanStartModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;
use CetechDeliveryEngine\Infrastructure\CleanStart\LocationFiles;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\CleanStart\CleanStartPage;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\TestCase;

/** Who can reach the clean start. The run itself is proved in CleanStartRealDatabaseTest. */
final class CleanStartPageTest extends TestCase {

	/** @var array<string, mixed> */
	private array $before;

	/** @var list<string> */
	private array $queries = [];

	protected function setUp(): void {
		parent::setUp();
		$this->before = $GLOBALS;
		foreach ( [ 'actions', 'submenus', 'redirects', 'options', 'caps' ] as $name ) {
			$GLOBALS[ 'cetech_de_test_' . $name ] = [];
		}
		$GLOBALS['cetech_de_test_is_admin'] = true;
		$queries         = &$this->queries;
		$GLOBALS['wpdb'] = new class( $queries ) {
			public string $prefix     = 'wp_';
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @param list<string> $queries */
			public function __construct( private array &$queries ) {}
			public function __call( string $name, array $arguments ): mixed {
				$this->queries[] = $name;
				throw new \RuntimeException( 'The database must not be used.' );
			}
		};
		$_POST = [];
	}

	protected function tearDown(): void {
		foreach ( [ 'actions', 'submenus', 'redirects', 'options', 'caps', 'is_admin' ] as $name ) {
			$key = 'cetech_de_test_' . $name;
			if ( array_key_exists( $key, $this->before ) ) {
				$GLOBALS[ $key ] = $this->before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		if ( array_key_exists( 'wpdb', $this->before ) ) {
			$GLOBALS['wpdb'] = $this->before['wpdb'];
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$_POST = [];
		parent::tearDown();
	}

	public function test_switched_off_even_an_administrator_cannot_run_it(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_options' => true, 'manage_delivery_settings' => true ];
		$module    = new CleanStartModule();
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => new FeatureFlags() );
		$module->register( $container );
		$module->boot( $container );
		// Nothing listens to a posted form, whoever sends it and however good the request is. Only the
		// daily deletion of old backup files goes on.
		self::assertSame( [ 'wp_scheduled_delete' ], array_keys( $GLOBALS['cetech_de_test_actions'] ) );
		self::assertNotContains( CleanStartModule::SWITCH, [ ...ClassicCheckoutRuntimeActivation::CHAIN, ...ClassicCheckoutRuntimeActivation::FEATURES ], 'Going live must not switch it on.' );
	}

	/** @return array<string, array{0: array<string, bool>, 1: bool}> */
	public static function people(): array {
		return [
			'administrator'                    => [ [ 'manage_options' => true, 'manage_delivery_settings' => true ], true ],
			'shop manager'                     => [ [ 'manage_options' => false, 'manage_delivery_settings' => true ], false ],
			'administrator without our rights' => [ [ 'manage_options' => true, 'manage_delivery_settings' => false ], false ],
		];
	}

	/**
	 * @dataProvider people
	 * @param array<string, bool> $rights
	 */
	public function test_only_an_administrator_sees_the_page_and_can_post_to_it( array $rights, bool $allowed ): void {
		$GLOBALS['cetech_de_test_caps'] = $rights;
		$this->page()->add_menu();
		self::assertCount( $allowed ? 1 : 0, $GLOBALS['cetech_de_test_submenus'] );
		if ( $allowed ) {
			return;
		}
		$this->post( 'test-nonce-' . CleanStartPage::ACTION_RUN );
		self::assertSame( [], $this->queries );
	}

	public function test_a_wrong_nonce_stops_before_the_database(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_options' => true, 'manage_delivery_settings' => true ];
		$this->post( 'something-else' );
		self::assertSame( [], $this->queries );
		self::assertCount( 1, $GLOBALS['cetech_de_test_redirects'] );
	}

	private function post( string $nonce ): void {
		$_POST = [ 'cetech_de_action' => CleanStartPage::ACTION_RUN, 'cetech_de_nonce' => $nonce, '_wpnonce' => $nonce, 'mode' => 'keep_location_packs', 'confirmation' => 'CLEAN START' ];
		try {
			$this->page()->handle_actions();
			self::fail( 'The request was accepted.' );
		} catch ( \RuntimeException $stopped ) {
			self::assertContains( $stopped->getMessage(), [ 'wp_die', 'cetech_de_test_redirect' ] );
		}
	}

	private function page(): CleanStartPage {
		$store   = new CleanStartStore();
		$backup  = new CleanStartBackup( '' );
		$service = new CleanStartService( $store, $backup, new LocationFiles( '' ), $this->createStub( CleanStartSite::class ), new Logger() );

		return new CleanStartPage( $service, $store, $backup, new AdminActionHandler( new AdminNoticeService() ) );
	}
}
