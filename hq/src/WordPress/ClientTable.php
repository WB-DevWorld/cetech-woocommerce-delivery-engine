<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Api\Client;
use CetechDeliveryHq\Store\ClientStore;

final class ClientTable implements ClientStore {

	public function __construct( private readonly Database $database, private readonly SecretBox $box ) {
	}

	public function find_by_key_hash( string $key_hash ): ?Client {
		$row = $this->database->rows( 'SELECT client_id, role, channels, secret FROM ' . $this->table() . ' WHERE key_hash = %s AND revoked = 0', $key_hash )[0] ?? null;

		return null === $row ? null : new Client( $row['client_id'], $row['role'], Database::unpack( $row['channels'] ), $this->box->open( $row['secret'] ) );
	}

	/**
	 * Adds a client and returns its key and signing secret. They cannot be read again afterwards.
	 *
	 * @param list<string> $channels
	 *
	 * @return array{key: string, secret: string}
	 */
	public function add( string $client_id, string $role, array $channels ): array {
		$key    = 'hqk_' . bin2hex( random_bytes( 32 ) );
		$secret = 'hqs_' . bin2hex( random_bytes( 32 ) );
		new Client( $client_id, $role, $channels, $secret );
		$this->database->run(
			'INSERT INTO ' . $this->table() . ' (client_id, key_hash, role, channels, secret, created_at) VALUES (%s, %s, %s, %s, %s, UTC_TIMESTAMP())',
			$client_id,
			hash( 'sha256', $key ),
			$role,
			Database::pack( $channels ),
			$this->box->lock( $secret )
		);

		return [ 'key' => $key, 'secret' => $secret ];
	}

	public function revoke( string $client_id ): bool {
		return 1 === $this->database->run( 'UPDATE ' . $this->table() . ' SET revoked = 1 WHERE client_id = %s AND revoked = 0', $client_id );
	}

	/**
	 * @return list<array<string, string|null>>
	 */
	public function listed(): array {
		return $this->database->rows( 'SELECT client_id, role, channels, revoked, created_at FROM ' . $this->table() . ' ORDER BY client_id' );
	}

	private function table(): string {
		return $this->database->table( 'clients' );
	}
}
