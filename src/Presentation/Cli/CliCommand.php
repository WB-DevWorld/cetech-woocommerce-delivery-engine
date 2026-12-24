<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;

/**
 * Shared behaviour of the `wp cetech-de` command groups.
 *
 * Services are taken from the container when a command runs, not when it is registered, so one
 * broken service cannot stop `status` or `doctor` from reporting it. Commands reuse the
 * application services behind the admin screens and the API and hold no business rules
 * (DE-CLI-002).
 */
abstract class CliCommand {

	public function __construct( protected ServiceContainer $services, protected CliOutput $out ) {
	}

	/**
	 * Command name after `cetech-de` => public method.
	 *
	 * @return array<string, string>
	 */
	abstract public static function commands(): array;

	/**
	 * Runs a command body and turns its result into an exit code: 0 for success, 1 for a refused
	 * or failed command.
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 * @param callable(CliArguments): int $work Returns the exit code.
	 */
	protected function run( array $args, array $assoc, callable $work ): void {
		try {
			$code    = $work( new CliArguments( $args, $assoc ) );
			$message = null;
		} catch ( CliFailure $failure ) {
			$code    = 1;
			$message = $failure->getMessage();
		} catch ( \Throwable $error ) {
			// The class only: a service's own message can carry private configuration.
			$code    = 1;
			$message = sprintf( 'The command could not finish (%s). Run "wp cetech-de doctor" and check the PHP error log.', $error::class );
			if ( function_exists( 'error_log' ) ) {
				error_log( sprintf( 'CETECH Delivery Engine: command failed (%s at %s:%d).', $error::class, basename( $error->getFile() ), $error->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		// Ending the command stays outside the try block: WP-CLI may end it with an exception.
		if ( null !== $message ) {
			$this->out->error( $message );
			return;
		}
		if ( 0 !== $code ) {
			$this->out->halt( $code );
		}
	}

	/**
	 * @template T of object
	 *
	 * @param class-string<T> $id
	 *
	 * @return T
	 */
	protected function service( string $id ): object {
		return $this->services->get( $id );
	}

	/**
	 * The person a change is recorded for. A change needs `--user` and the capability that the
	 * same change needs in wp-admin, so history always names someone who may make it.
	 */
	protected function actor_or_fail( string $capability ): int {
		$user = $this->user_or_fail();
		if ( AdminPageAccess::current_user_is_restricted() || ! current_user_can( $capability ) ) {
			throw new CliFailure( sprintf( 'This user may not make this change. It needs the "%s" permission.', $capability ) );
		}

		return $user;
	}

	/** The person given with `--user`, before any permission is checked. */
	protected function user_or_fail(): int {
		$user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user < 1 ) {
			throw new CliFailure( 'Add --user=<login> so that the change is recorded under a person.' );
		}

		return $user;
	}

	/**
	 * Continues only with `--yes` or an explicit yes at the terminal.
	 *
	 * @param string $look_first How to see the change first; empty for a command without a dry run.
	 */
	protected function confirm_or_fail( CliArguments $input, string $question, string $look_first = ', or --dry-run to look first' ): void {
		if ( $input->flag( 'yes' ) ) {
			return;
		}
		if ( ! $this->out->interactive() ) {
			throw new CliFailure( 'Nothing was changed. Add --yes to confirm' . $look_first . '.' );
		}
		if ( ! $this->out->ask( $question ) ) {
			throw new CliFailure( 'Nothing was changed.' );
		}
	}

	protected function product_or_fail( int $id ): object {
		if ( ! function_exists( 'wc_get_product' ) ) {
			throw new CliFailure( 'WooCommerce is not active, so products cannot be read.' );
		}
		$product = wc_get_product( $id );
		if ( ! is_object( $product ) ) {
			throw new CliFailure( sprintf( 'Product %d was not found.', $id ) );
		}

		return $product;
	}
}
