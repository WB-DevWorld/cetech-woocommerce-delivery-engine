<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WordPress;

/**
 * Native MariaDB or MySQL owner transport over mysqli. No wpdb, retries, reconnect or query log.
 * Unsupported transaction-state introspection refuses this new feature only.
 */
final class OperationConnectionMysqliTransport implements OperationConnectionTransport {

	/** ER_UNKNOWN_SYSTEM_VARIABLE. */
	private const VARIABLE_MISSING = 1193;

	/** ER_SP_DOES_NOT_EXIST. */
	private const SAVEPOINT_MISSING = 1305;

	private bool $closed = false;

	private function __construct( private \mysqli $handle ) {
	}

	public static function connect(
		string $host,
		string $user,
		string $password,
		string $database,
		int $port = 3306,
		?string $socket = null,
		string $charset = 'utf8mb4',
		int $flags = 0
	): self {
		if ( ! class_exists( \mysqli::class ) || str_starts_with( $host, 'p:' ) || $port < 1 || $port > 65535 || 1 !== preg_match( '/^[a-zA-Z0-9_]+$/D', $charset ) ) {
			throw new \RuntimeException( 'Operation connection is unavailable.' );
		}
		$handle = null;
		try {
			$handle = mysqli_init();
			if ( false === $handle || ! $handle->options( MYSQLI_OPT_CONNECT_TIMEOUT, 5 ) || ! $handle->options( MYSQLI_OPT_READ_TIMEOUT, 5 ) || ! @$handle->real_connect( $host, $user, $password, $database, $port, $socket, $flags ) || ! @$handle->set_charset( $charset ) ) {
				throw new \RuntimeException( 'Operation connection is unavailable.' );
			}
			$transport = new self( $handle );
			// Connection-local budgets; no global driver/reporting/session policy.
			$result = $transport->execute( 'SET SESSION innodb_lock_wait_timeout=2, lock_wait_timeout=2' );
			if ( ! $result->acknowledged || ! $transport->read_latest_rows_when_locking() || null === $transport->transaction_state() ) {
				$transport->close();
				throw new \RuntimeException( 'Operation connection is unavailable.' );
			}
			return $transport;
		} catch ( \Throwable ) {
			if ( $handle instanceof \mysqli ) {
				try {
					@$handle->close();
				} catch ( \Throwable ) {
					// A failed connection is never exposed or reused.
				}
			}
			throw new \RuntimeException( 'Operation connection is unavailable.' );
		}
	}

	public function execute( string $sql ): OperationConnectionResult {
		if ( $this->closed ) {
			return new OperationConnectionResult( false, false );
		}
		try {
			// A failure after invoking query is possibly sent. Error text cannot
			// establish otherwise, and this method never invokes a retry path.
			$result = @$this->handle->query( $sql );
			if ( false === $result ) {
				return new OperationConnectionResult( false, true, errno: $this->handle->errno );
			}
			$rows = [];
			if ( $result instanceof \mysqli_result ) {
				$rows = $result->fetch_all( MYSQLI_ASSOC );
				$result->free();
			}
			return new OperationConnectionResult( true, true, $rows, (int) $this->handle->affected_rows, (int) $this->handle->insert_id );
		} catch ( \Throwable $error ) {
			$errno = (int) $error->getCode();
			return new OperationConnectionResult( false, true, errno: max( 0, $errno ) );
		}
	}

	public function connection_id(): int {
		if ( $this->closed ) {
			return 0;
		}
		try {
			return (int) $this->handle->thread_id;
		} catch ( \Throwable ) {
			return 0;
		}
	}

	public function transaction_state(): ?array {
		$mariadb = $this->is_mariadb();
		$result = $this->execute( 'SELECT CONNECTION_ID() AS connection_id, ' . ( $mariadb ? '@@in_transaction AS in_transaction, ' : '' ) . '@@autocommit AS autocommit, @@sql_mode AS sql_mode' );
		$row = $result->rows[0] ?? null;
		if ( ! $result->acknowledged || ! is_array( $row ) || ! isset( $row['connection_id'], $row['autocommit'], $row['sql_mode'] ) || (int) $row['connection_id'] < 1 ) {
			return null;
		}
		// The owned literal lexer requires backslash escapes and double-quoted
		// strings. Identifier-quote modes would hide callable names from it.
		if ( [] !== array_intersect( [ 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES' ], explode( ',', strtoupper( (string) $row['sql_mode'] ) ) ) ) { return null; }
		$in_transaction = $mariadb
			? ( isset( $row['in_transaction'] ) ? 1 === (int) $row['in_transaction'] : null )
			: $this->savepoint_survives();
		if ( null === $in_transaction ) {
			return null;
		}
		return [
			'connection_id'  => (int) $row['connection_id'],
			'in_transaction' => $in_transaction,
			'autocommit'     => 1 === (int) $row['autocommit'],
		];
	}

	/**
	 * MariaDB 11.8 turns `innodb_snapshot_isolation` on by default. A locking read then fails with
	 * error 1020 when another writer committed first, instead of returning the row whose newer
	 * revision the caller must refuse as stale. MySQL and older MariaDB do not have the variable.
	 */
	private function read_latest_rows_when_locking(): bool {
		if ( ! $this->is_mariadb() ) {
			return true;
		}
		$result = $this->execute( 'SET SESSION innodb_snapshot_isolation=0' );
		return $result->acknowledged || self::VARIABLE_MISSING === $result->errno;
	}

	private function is_mariadb(): bool {
		try {
			return false !== stripos( (string) $this->handle->server_info, 'mariadb' );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * MySQL has no `@@in_transaction`. With autocommit on, a savepoint outlives its own
	 * statement only inside an open transaction; otherwise releasing it fails with error 1305.
	 * Any other failure leaves the state unknown, which the owner refuses.
	 */
	private function savepoint_survives(): ?bool {
		if ( ! $this->execute( 'SAVEPOINT cetech_de_transaction_probe' )->acknowledged ) {
			return null;
		}
		$release = $this->execute( 'RELEASE SAVEPOINT cetech_de_transaction_probe' );
		if ( $release->acknowledged ) {
			return true;
		}
		return self::SAVEPOINT_MISSING === $release->errno ? false : null;
	}

	public function escape( string $value ): string {
		if ( $this->closed ) {
			throw new \RuntimeException( 'Operation connection is unavailable.' );
		}
		try {
			return $this->handle->real_escape_string( $value );
		} catch ( \Throwable ) {
			throw new \RuntimeException( 'Operation connection is unavailable.' );
		}
	}

	public function close(): bool {
		if ( $this->closed ) {
			return true;
		}
		$this->closed = true;
		try {
			return @$this->handle->close();
		} catch ( \Throwable ) {
			return false;
		}
	}
}
