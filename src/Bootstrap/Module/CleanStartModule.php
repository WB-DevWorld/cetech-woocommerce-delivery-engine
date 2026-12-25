<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\CleanStart\CleanStartService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;
use CetechDeliveryEngine\Infrastructure\CleanStart\LocationFiles;
use CetechDeliveryEngine\Infrastructure\CleanStart\WordPressCleanStartSite;
use CetechDeliveryEngine\Integrations\CleanStart\CleanStartCheckoutHold;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\CleanStart\CleanStartPage;
use CetechDeliveryEngine\Support\Logger;

/**
 * Clean start that keeps installed locations (issue #50); see docs/operations/CLEAN_START.md.
 *
 * With `enable_clean_start` off (the default) there is no page and no form handler, so nothing can be removed.
 * Only the deletion of old backup files goes on, once a day with WordPress's own daily clean-up.
 */
final class CleanStartModule implements PluginModule {

	public const SWITCH = 'enable_clean_start';

	public function id(): string {
		return 'clean_start';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( CleanStartBackup::class, static fn (): CleanStartBackup => new CleanStartBackup( self::folder( 'clean-start' ) ) );
		$container->singleton(
			CleanStartService::class,
			static fn ( ServiceContainer $c ): CleanStartService => new CleanStartService( new CleanStartStore(), $c->get( CleanStartBackup::class ), new LocationFiles( self::folder( 'geography' ) ), new WordPressCleanStartSite(), $c->get( Logger::class ) )
		);
		$container->singleton(
			CleanStartPage::class,
			static fn ( ServiceContainer $c ): CleanStartPage => new CleanStartPage( $c->get( CleanStartService::class ), new CleanStartStore(), $c->get( CleanStartBackup::class ), $c->get( AdminActionHandler::class ) )
		);
	}

	public function boot( ServiceContainer $container ): void {
		add_action( 'wp_scheduled_delete', static fn () => $container->get( CleanStartService::class )->delete_expired_backups(), 10, 0 );
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) ) {
			return;
		}
		( new CleanStartCheckoutHold( new CleanStartStore() ) )->register();
		if ( is_admin() ) {
			$container->get( CleanStartPage::class )->register();
		}
	}

	/** Empty when WordPress has no usable uploads folder; the clean start then refuses to run. */
	private static function folder( string $name ): string {
		$uploads = wp_upload_dir( null, false );

		return empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ? $uploads['basedir'] . '/cetech-delivery-engine/' . $name : '';
	}
}
