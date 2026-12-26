<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * One row for each order that is paid by manual MoMo. Every change of status is one UPDATE that
 * names the status it starts from, so two people (or a person and the clock) can't both win.
 *
 * Statuses: awaiting (the customer has to pay), submitted (staff have to check), confirmed,
 * rejected (by staff, with a reason), expired (no details in time), cancelled (on the order itself).
 *
 * claimed_id holds the transaction ID while it counts, and the database keeps it unique. A rejected
 * or cancelled payment gives its ID free again: the money may be real and belong to the next order.
 *
 * @phpstan-type Payment array{order_id: int, status: string, created_at: int, expires_at: int, extended: bool, payer_number: string, whatsapp: string, transaction_id: string, picture_type: string, submitted_at: int, decided_at: int, decided_by: int, by_hand: bool, reason: string}
 */
final class Payments {

	private const SCHEMA  = '1';
	private const COLUMNS = 'order_id, status, created_at, expires_at, extended, payer_number, whatsapp, transaction_id, picture_type, submitted_at, decided_at, decided_by, by_hand, reason';

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'cetech_momo_payments';
	}

	public static function install(): void {
		if ( self::SCHEMA === get_option( 'cetech_momo_schema' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE $table (
			order_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
			extended tinyint(1) NOT NULL DEFAULT 0,
			payer_number varchar(20) NOT NULL DEFAULT '',
			whatsapp varchar(20) NOT NULL DEFAULT '',
			transaction_id varchar(40) NOT NULL DEFAULT '',
			claimed_id varchar(40) DEFAULT NULL,
			picture mediumblob DEFAULT NULL,
			picture_type varchar(20) NOT NULL DEFAULT '',
			submitted_at bigint(20) unsigned NOT NULL DEFAULT 0,
			decided_at bigint(20) unsigned NOT NULL DEFAULT 0,
			decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
			by_hand tinyint(1) NOT NULL DEFAULT 0,
			reason varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (order_id),
			UNIQUE KEY claimed_id (claimed_id),
			KEY status_time (status,submitted_at)
			) {$wpdb->get_charset_collate()};"
		);
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'cetech_momo_schema', self::SCHEMA );
		}
	}

	/** @return Payment|null */
	public static function get( int $order_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE order_id = %d', self::table(), $order_id ), ARRAY_A );

		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * Starts the wait for an order, or starts it again after it ended without money. A payment that staff
	 * still have to check, or have confirmed, is left alone.
	 */
	public static function start( int $order_id, int $expires_at ): bool {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (order_id, status, created_at, expires_at) VALUES (%d, 'awaiting', %d, %d)
				ON DUPLICATE KEY UPDATE
					extended = IF(status IN ('expired','rejected','cancelled'), 0, extended),
					expires_at = IF(status IN ('expired','rejected','cancelled'), VALUES(expires_at), expires_at),
					decided_at = IF(status IN ('expired','rejected','cancelled'), 0, decided_at),
					decided_by = IF(status IN ('expired','rejected','cancelled'), 0, decided_by),
					by_hand = IF(status IN ('expired','rejected','cancelled'), 0, by_hand),
					reason = IF(status IN ('expired','rejected','cancelled'), '', reason),
					status = IF(status IN ('expired','rejected','cancelled'), 'awaiting', status)",
				self::table(),
				$order_id,
				time(),
				$expires_at
			)
		);
		$payment = self::get( $order_id );

		return null !== $payment && in_array( $payment['status'], [ 'awaiting', 'submitted' ], true );
	}

	/** @return 'ok'|'used'|'closed' */
	public static function submit( int $order_id, string $transaction_id, string $payer_number, string $whatsapp, ?string $picture, string $picture_type ): string {
		global $wpdb;
		$quiet = $wpdb->suppress_errors();
		$done  = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'submitted', transaction_id = %s, claimed_id = %s, payer_number = %s, whatsapp = %s, picture = " . ( null === $picture ? 'NULL' : 'FROM_BASE64(%s)' ) . ", picture_type = %s, submitted_at = %d
				WHERE order_id = %d AND status = 'awaiting' AND (expires_at = 0 OR expires_at > %d)",
				...array_filter(
					[ self::table(), $transaction_id, $transaction_id, $payer_number, $whatsapp, null === $picture ? null : base64_encode( $picture ), $picture_type, time(), $order_id, time() ],
					static fn( $value ): bool => null !== $value
				)
			)
		);
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		if ( false === $done ) {
			if ( self::is_claimed( $transaction_id, $order_id ) ) {
				return 'used';
			}
			throw new \RuntimeException( 'The MoMo payment could not be saved: ' . $error );
		}

		return $done > 0 ? 'ok' : 'closed';
	}

	public static function is_claimed( string $transaction_id, int $except_order ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT order_id FROM %i WHERE claimed_id = %s AND order_id <> %d', self::table(), $transaction_id, $except_order ) );
	}

	/** Staff read the ID in the wallet and correct a typing mistake. False when another order has it. */
	public static function correct_id( int $order_id, string $transaction_id ): bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors();
		$done  = $wpdb->query( $wpdb->prepare( "UPDATE %i SET transaction_id = %s, claimed_id = %s WHERE order_id = %d AND status = 'submitted'", self::table(), $transaction_id, $transaction_id, $order_id ) );
		$wpdb->suppress_errors( $quiet );

		return false !== $done;
	}

	/** Uses the one extension. The time is added to the end, not to now. */
	public static function extend( int $order_id ): bool {
		global $wpdb;

		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET expires_at = expires_at + %d, extended = 1 WHERE order_id = %d AND status = 'awaiting' AND extended = 0 AND expires_at > %d AND expires_at <= %d",
				self::table(),
				Rules::EXTEND_MINUTES * 60,
				$order_id,
				time(),
				time() + Rules::EXTEND_WHEN_LEFT_MINUTES * 60
			)
		);
	}

	/**
	 * Moves a payment on. Only one caller gets true.
	 *
	 * @param list<string> $from
	 */
	public static function decide( int $order_id, array $from, string $to, int $by, string $reason = '', bool $by_hand = false ): bool {
		global $wpdb;
		$late = 'expired' === $to ? $wpdb->prepare( ' AND expires_at > 0 AND expires_at <= %d', time() ) : '';

		return 1 === $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, decided_at = %d, decided_by = %d, reason = %s, by_hand = %d'
				. ( 'confirmed' === $to ? '' : ', claimed_id = NULL' )
				. ' WHERE order_id = %d AND status IN (' . implode( ', ', array_fill( 0, count( $from ), '%s' ) ) . ')',
				self::table(),
				$to,
				time(),
				$by,
				mb_substr( $reason, 0, 500 ),
				(int) $by_hand,
				$order_id,
				...$from
			) . $late
		);
	}

	/**
	 * Takes a decision back, when the order could not follow it.
	 *
	 * @param Payment $before
	 */
	public static function undo( array $before, string $from ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			[
				'status'     => $before['status'],
				'claimed_id' => 'submitted' === $before['status'] ? $before['transaction_id'] : null,
				'decided_at' => 0,
				'decided_by' => 0,
				'by_hand'    => 0,
				'reason'     => '',
			],
			[
				'order_id' => $before['order_id'],
				'status'   => $from,
			]
		);
	}

	/** @return list<int> Orders whose time ran out. */
	public static function overdue(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM %i WHERE status = 'awaiting' AND expires_at > 0 AND expires_at <= %d ORDER BY expires_at LIMIT 50", self::table(), time() ) ) );
	}

	/** @return list<int> Orders that hold goods and have no confirmed money. */
	public static function open_orders(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM %i WHERE status IN ('awaiting','submitted')", self::table() ) ) );
	}

	/**
	 * Those to check come oldest first, all others newest first.
	 *
	 * @param list<string> $statuses
	 * @return list<Payment>
	 */
	public static function page( array $statuses, int $page, int $per_page ): array {
		global $wpdb;
		$order = [ 'submitted' ] === $statuses ? 'submitted_at ASC, order_id ASC' : 'created_at DESC, order_id DESC';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . self::COLUMNS . ' FROM %i WHERE status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ") ORDER BY $order LIMIT %d OFFSET %d",
				self::table(),
				...[ ...$statuses, $per_page, ( $page - 1 ) * $per_page ]
			),
			ARRAY_A
		);

		return array_map( [ self::class, 'typed' ], array_values( (array) $rows ) );
	}

	/** @return array<string, int> */
	public static function counts(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS orders FROM %i GROUP BY status', self::table() ), ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'orders', 'status' ) );
	}

	public static function picture( int $order_id ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SELECT picture FROM %i WHERE order_id = %d', self::table(), $order_id ) );
	}

	/** Pictures are only needed until the payment is settled and a dispute is unlikely. */
	public static function delete_old_pictures( int $days ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET picture = NULL, picture_type = '' WHERE picture_type <> '' AND decided_at > 0 AND decided_at < %d", self::table(), time() - $days * DAY_IN_SECONDS ) );
	}

	/** Removes what says who paid. The transaction ID stays: it is the shop's proof of payment. */
	public static function anonymize( int $order_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET payer_number = '', whatsapp = '', picture = NULL, picture_type = '' WHERE order_id = %d", self::table(), $order_id ) );
	}

	public static function delete( int $order_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'order_id' => $order_id ] );
	}

	/** For a shop whose orders were deleted in the database, past WooCommerce. Returns how many payments went. */
	public static function delete_without_order(): int {
		global $wpdb;
		$gone = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT order_id FROM %i', self::table() ) ) as $order_id ) {
			if ( '' === (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_type( (int) $order_id ) ) {
				self::delete( (int) $order_id );
				++$gone;
			}
		}

		return $gone;
	}

	/**
	 * @param array<string, string|null> $row
	 * @return Payment
	 */
	private static function typed( array $row ): array {
		foreach ( [ 'order_id', 'created_at', 'expires_at', 'submitted_at', 'decided_at', 'decided_by' ] as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		$row['extended'] = '1' === $row['extended'];
		$row['by_hand']  = '1' === $row['by_hand'];

		/** @var Payment $row */
		return $row;
	}
}
