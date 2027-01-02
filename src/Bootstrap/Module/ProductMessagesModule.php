<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationResolver;
use CetechDeliveryEngine\Application\ProductMessage\OrderProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageFactsReader;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\Runtime\EcrProductDeliveryConfigurationSource;
use CetechDeliveryEngine\Application\Runtime\EcrToRuntimeConfigurationAdapter;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Integrations\ProductMessages\PageCacheRefresh;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\ProductMessages\ProductMessageChoiceFields;
use CetechDeliveryEngine\Presentation\Admin\ProductMessages\ProductMessagesPage;
use CetechDeliveryEngine\Presentation\Frontend\OutsideProductPage;
use CetechDeliveryEngine\Presentation\Frontend\ProductMessages\ProductMessageHooks;
use CetechDeliveryEngine\Presentation\Frontend\ProductMessages\ProductMessageView;
use CetechDeliveryEngine\Support\Logger;

/**
 * Short messages with a product, such as "Pre-order"; see docs/operations/PRODUCT_MESSAGES.md.
 *
 * With `enable_product_messages` off (the default) nothing is shown or kept, and the shortcode prints
 * nothing. An order placed while it was on goes on showing what its customer was told.
 */
final class ProductMessagesModule implements PluginModule {

	public const SWITCH = 'enable_product_messages';

	public function id(): string {
		return 'product_messages';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( ProductMessageStore::class, static fn (): ProductMessageStore => new ProductMessageStore() );
		$container->singleton(
			ProductMessageFactsReader::class,
			static fn ( ServiceContainer $c ): ProductMessageFactsReader => new ProductMessageFactsReader(
				static fn (): ProductDeliveryConfigurationSourceInterface => $c->get( ProductDeliveryConfigurationSourceInterface::class ),
				static fn (): ProductDeliveryConfigurationSourceInterface => new EcrProductDeliveryConfigurationSource( $c->get( EffectiveConfigurationResolver::class ), $c->get( EcrToRuntimeConfigurationAdapter::class ) ),
				$c->get( FeatureFlags::class )
			)
		);
		$container->singleton( ProductMessages::class, static fn ( ServiceContainer $c ): ProductMessages => new ProductMessages( $c->get( ProductMessageStore::class ), $c->get( ProductMessageFactsReader::class ), null, $c->get( Logger::class ) ) );
		$container->singleton( ProductMessageHooks::class, static fn ( ServiceContainer $c ): ProductMessageHooks => new ProductMessageHooks( $c->get( ProductMessages::class ), new OutsideProductPage( $c->get( FeatureFlags::class ) ) ) );
	}

	public function boot( ServiceContainer $container ): void {
		add_action( 'woocommerce_order_item_meta_end', static fn ( mixed $item_id, mixed $item, mixed $order = null, mixed $plain_text = false ) => ProductMessageView::print_order_lines( $item, true, (bool) $plain_text ), 10, 4 );
		add_action( 'woocommerce_after_order_itemmeta', static fn ( mixed $item_id, mixed $item ) => ProductMessageView::print_order_lines( $item, false ), 10, 2 );

		foreach ( [ 'add_option_', 'update_option_' ] as $written ) {
			foreach ( [ self::SWITCH, OutsideProductPage::SWITCH ] as $switch ) {
				add_action( $written . FeatureFlags::OPTION_PREFIX . $switch, [ PageCacheRefresh::class, 'empty_page_caches' ], 10, 0 );
			}
		}

		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) ) {
			add_shortcode( ProductMessageHooks::SHORTCODE, static fn (): string => '' );

			return;
		}

		$hooks = $container->get( ProductMessageHooks::class );
		add_shortcode( ProductMessageHooks::SHORTCODE, [ $hooks, 'shortcode' ] );
		$hooks->register();
		$container->get( ProductMessageFactsReader::class )->register();
		( new OrderProductMessages( $container->get( ProductMessages::class ) ) )->register();
		( new PageCacheRefresh( static fn (): ProductMessages => new ProductMessages( new ProductMessageStore(), $container->get( ProductMessageFactsReader::class ) ) ) )->register();

		if ( is_admin() ) {
			( new ProductMessagesPage( $container->get( ProductMessageStore::class ), $container->get( ProductMessages::class ), $container->get( AdminActionHandler::class ), $container->get( ConfigurationAuditLogger::class ), ( new OutsideProductPage( $flags ) )->is_on() ) )->register();
			( new ProductMessageChoiceFields( $container->get( ProductMessageStore::class ) ) )->register();
		}
	}
}
