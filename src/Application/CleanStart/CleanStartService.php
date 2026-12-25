<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CleanStart;

use CetechDeliveryEngine\Domain\CleanStart\CleanStartPolicy;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartRefused;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;
use CetechDeliveryEngine\Infrastructure\CleanStart\LocationFiles;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Support\Logger;

/**
 * Empties the Delivery Engine and keeps installed locations (issue #50, docs/operations/CLEAN_START.md).
 *
 * Everything happens in one database transaction: copy the rows to a file, check the file, delete, check
 * that nothing kept has changed, commit. If any step fails, the database takes everything back.
 * Callers check who is asking; this class checks everything else.
 */
final class CleanStartService {

	/** No order may have been placed, paid or changed for this long: a checkout under way would save old choices afterwards. */
	private const QUIET_SECONDS = 60;

	/** @param CleanStartSite $site WordPress, WooCommerce and Action Scheduler, seen from here. */
	public function __construct(
		private CleanStartStore $store,
		private CleanStartBackup $backup,
		private LocationFiles $location_files,
		private CleanStartSite $site,
		private Logger $logger
	) {
	}

	/**
	 * What a clean start would do now. Reads only.
	 *
	 * @return array{blockers: list<string>, counts: array<string, int>, open_orders: int, packs: list<array<string, mixed>>}
	 */
	public function preflight(): array {
		$blockers = [];
		if ( $this->site->is_network() ) {
			$blockers[] = 'network';
		}
		if ( [] !== CleanStartPolicy::undecided() ) {
			$blockers[] = 'undecided_data';
		}
		if ( [] !== $this->store->missing_tables() || ! $this->site->database_is_current() ) {
			return [ 'blockers' => [ ...$blockers, 'database_not_current' ], 'counts' => [], 'open_orders' => 0, 'packs' => [] ];
		}
		if ( [] !== $this->store->tables_without_rollback() ) {
			$blockers[] = 'no_rollback';
		}
		if ( $this->store->unfinished_packs() > 0 ) {
			$blockers[] = 'locations_importing';
		}
		if ( $this->store->active_bulk_jobs() > 0 || $this->site->bulk_worker_is_running() ) {
			$blockers[] = 'bulk_running';
		}
		if ( $this->site->coverage_update_is_running() ) {
			$blockers[] = 'update_running';
		}
		if ( $this->site->event_worker_is_running() ) {
			$blockers[] = 'events_running';
		}
		if ( $this->store->orders_changed_since( time() - self::QUIET_SECONDS ) > 0 ) {
			$blockers[] = 'recent_order';
		}
		if ( ! $this->backup->ready() ) {
			$blockers[] = 'backup_folder';
		}

		return [ 'blockers' => $blockers, 'counts' => $this->store->counts_to_show(), 'open_orders' => $this->store->open_orders(), 'packs' => $this->store->packs() ];
	}

	/**
	 * @param int $accepted_open_orders The number of unfinished orders the administrator was shown and accepted.
	 * @return array<string, mixed> The receipt.
	 * @throws CleanStartRefused When nothing was removed.
	 */
	public function run( string $mode, string $confirmation, int $accepted_open_orders, int $user_id ): array {
		if ( CleanStartPolicy::MODE !== $mode ) {
			throw new CleanStartRefused( [ 'mode' ] );
		}
		if ( CleanStartPolicy::CONFIRMATION !== trim( $confirmation ) ) {
			throw new CleanStartRefused( [ 'confirmation' ] );
		}
		if ( ! $this->store->lock() ) {
			throw new CleanStartRefused( [ 'already_running' ] );
		}
		try {
			return $this->run_locked( $accepted_open_orders, $user_id );
		} finally {
			try {
				$this->store->unlock();
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the lock ends with the connection.
			}
		}
	}

	/** @return array<string, mixed> */
	private function run_locked( int $accepted_open_orders, int $user_id ): array {
		$quiet_since = time() - self::QUIET_SECONDS;
		$plan        = $this->preflight();
		if ( [] !== $plan['blockers'] ) {
			throw new CleanStartRefused( $plan['blockers'] );
		}
		if ( $plan['open_orders'] > $accepted_open_orders ) {
			throw new CleanStartRefused( [ 'open_orders' ] );
		}
		$this->delete_expired_backups();
		$this->backup->delete_others( array_filter( array_map( static fn ( array $known ): string => (string) ( $known['backup']['file'] ?? '' ), $this->store->receipts() ) ) );

		$receipt = [
			'run_id'         => bin2hex( random_bytes( 8 ) ),
			'user_id'        => $user_id,
			'started_at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'mode'           => CleanStartPolicy::MODE,
			'policy_version' => CleanStartPolicy::VERSION,
			'site'           => $this->site->identity(),
			'open_orders'    => $plan['open_orders'],
			'packs'          => $plan['packs'],
		];
		$touched = [];
		$file    = '';
		try {
			$this->store->see_and_spare_others();
			$receipt = AbstractWpdbRepository::run_shared_unit( function () use ( $receipt, $quiet_since, &$touched, &$file ): array {
				$this->store->bind_connection();
				$kept    = $this->kept();
				$backup  = $this->backup->write( array_diff_key( $receipt, [ 'packs' => 1 ] ), $this->store->rows_to_back_up() );
				$file    = $backup['file'];
				$touched = $this->store->touched();
				$removed = $this->store->remove_data();
				$this->assert_no_order_changed( $quiet_since );
				if ( array_intersect_key( $removed, $backup['rows'] ) !== $backup['rows'] ) {
					throw new CleanStartRefused( [ 'data_changed' ] );
				}
				$this->store->create_empty_site_scope();
				if ( $this->kept() !== $kept ) {
					throw new CleanStartRefused( [ 'kept_data_changed' ] );
				}
				$this->assert_no_order_changed( $quiet_since );
				// Sessions and carts are left out: a customer may be shopping right now. finish() reports them.
				if ( [] !== array_intersect_key( $this->store->leftovers(), $backup['rows'] ) ) {
					throw new CleanStartRefused( [ 'not_empty' ] );
				}
				$removed += $this->store->remove_visits();
				$receipt += [ 'result' => 'done', 'removed' => $removed, 'kept' => $kept, 'backup' => $backup, 'leftovers' => null ];
				$this->store->save_receipt( $receipt );
				$this->store->assert_same_connection();

				return $receipt;
			} );
		} catch ( \Throwable $error ) {
			$stored = $this->receipt_after_lost_answer( $receipt['run_id'] );
			if ( null === $stored ) {
				$this->backup->delete( $file );
				$refused = $error instanceof CleanStartRefused ? $error : new CleanStartRefused( [ 'failed' ], $error->getMessage() );
				$this->record_failure( $receipt, $refused );
				throw $refused;
			}
			// The database said nothing, but the receipt is there: the clean start did happen.
			$receipt = $stored;
		}

		return $this->finish( $receipt, $touched );
	}

	/** Delete a backup file and the key that opens it, so that no copy of the file elsewhere can be read either. */
	public function delete_backup( string $name ): bool {
		if ( ! $this->backup->delete( $name ) ) {
			return false;
		}
		foreach ( $this->store->receipts() as $receipt ) {
			if ( $name === ( $receipt['backup']['file'] ?? '' ) ) {
				unset( $receipt['backup']['key'] );
				$this->store->save_receipt( $receipt );
				$this->site->forget( [ 'options' => [ CleanStartPolicy::RECEIPTS_OPTION ] ] );
			}
		}

		return true;
	}

	/** Runs once a day, also while the tool is switched off, and whenever its page is opened. */
	public function delete_expired_backups(): void {
		foreach ( $this->backup->expired() as $name ) {
			$this->delete_backup( $name );
		}
	}

	private function assert_no_order_changed( int $since ): void {
		if ( $this->store->orders_changed_since( $since ) > 0 ) {
			throw new CleanStartRefused( [ 'order_arrived' ] );
		}
	}

	/** After the commit: forget cached copies and queued work, then look once more. @param array<string, mixed> $receipt */
	private function finish( array $receipt, array $touched ): array {
		try {
			$this->site->forget( $touched );
			$receipt['leftovers']   = $this->store->leftovers();
			// Without the options: background work of the plugin writes its own progress there.
			$receipt['kept_intact'] = array_diff_key( $this->kept(), [ 'options' => 1 ] ) === array_diff_key( $receipt['kept'], [ 'options' => 1 ] );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Clean start: the check after it could not finish.', [ 'error' => $error->getMessage() ] );
		}
		$receipt['finished_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		try {
			$this->store->save_receipt( $receipt );
			$this->site->forget( [ 'options' => [ CleanStartPolicy::RECEIPTS_OPTION ] ] );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Clean start: the receipt could not be completed.', [ 'error' => $error->getMessage() ] );
		}
		$this->logger->warning( 'Clean start done.', [ 'run_id' => $receipt['run_id'], 'user_id' => $receipt['user_id'] ] );

		return $receipt;
	}

	/** @return array<string, mixed> */
	private function kept(): array {
		return $this->store->kept_fingerprint() + [ 'location_files' => $this->location_files->fingerprint() ];
	}

	/** The receipt is written inside the transaction, so finding it proves the commit. @return array<string, mixed>|null */
	private function receipt_after_lost_answer( string $run_id ): ?array {
		try {
			AbstractWpdbRepository::replace_closed_connection();
			foreach ( $this->store->receipts() as $receipt ) {
				if ( $receipt['run_id'] === $run_id ) {
					return $receipt;
				}
			}
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Clean start: the outcome could not be read.', [ 'error' => $error->getMessage() ] );
			throw new \RuntimeException( 'The database did not answer, so it is not known whether the clean start happened. Open the page again to see.', 0, $error );
		}

		return null;
	}

	/** @param array<string, mixed> $receipt */
	private function record_failure( array $receipt, CleanStartRefused $refused ): void {
		$this->logger->error( 'Clean start did not happen; nothing was removed.', [ 'run_id' => $receipt['run_id'], 'reason' => $refused->getMessage() ] );
		try {
			$this->store->save_receipt( $receipt + [ 'result' => 'failed', 'reasons' => $refused->reasons, 'finished_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ] );
			$this->site->forget( [ 'options' => [ CleanStartPolicy::RECEIPTS_OPTION ] ] );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Clean start: the failure could not be recorded.', [ 'error' => $error->getMessage() ] );
		}
	}
}
