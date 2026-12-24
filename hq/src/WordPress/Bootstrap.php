<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryHq\Api\HqApi;
use CetechDeliveryHq\Master\MasterSets;
use CetechDeliveryHq\Quote\QuoteService;
use CetechDeliveryHq\Record\RecordService;

/** Puts HQ together on a WordPress site. */
final class Bootstrap {

	public const SWITCH = 'cetech_hq_switched_on';

	public const CLEAN_UP = 'cetech_hq_clean_up';

	public static function boot(): void {
		if ( ! class_exists( RateQuoteEngine::class ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>CETECH Delivery HQ needs the CETECH WooCommerce Delivery Engine plugin. It answers nothing until that plugin is active.</p></div>';
				}
			);

			return;
		}
		$database = new Database();
		$front    = new WebFront( static fn (): HqApi => self::api( $database ), static fn (): bool => is_ssl() || in_array( wp_get_environment_type(), [ 'local', 'development' ], true ) );
		add_filter( 'rest_pre_dispatch', [ $front, 'answer' ], 10, 3 );

		add_action( self::CLEAN_UP, static fn () => ( new QuoteTable( $database ) )->remove_unused( new \DateTimeImmutable( '-30 days' ) ) );
		if ( self::switched_on() && ! wp_next_scheduled( self::CLEAN_UP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEAN_UP );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'cetech-hq', new Commands( new RuleSetTable( $database ), new ClientTable( $database, SecretBox::from_site() ) ) );
		}
	}

	public static function switched_on(): bool {
		return '1' === (string) get_option( self::SWITCH, '0' );
	}

	private static function api( Database $database ): HqApi {
		$quotes  = new QuoteTable( $database );
		$masters = new MasterTable( $database );
		$new_id  = static fn ( string $kind ): \Closure => static fn (): string => $kind . '_' . bin2hex( random_bytes( 16 ) );

		return new HqApi(
			self::switched_on(),
			new ClientTable( $database, SecretBox::from_site() ),
			new QuoteService( new RuleSetTable( $database ), $masters, $quotes, $new_id( 'hqq' ) ),
			new RecordService( $quotes, new RecordTable( $database ), $new_id( 'hqr' ) ),
			new MasterSets( $masters ),
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ),
			static function ( \Throwable $fault ): void {
				// The kind and place only: a message can hold a customer's or a client's data.
				error_log( sprintf( 'CETECH Delivery HQ: %s at %s:%d', $fault::class, basename( $fault->getFile() ), $fault->getLine() ) );
			}
		);
	}
}
