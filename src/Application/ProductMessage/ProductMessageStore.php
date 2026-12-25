<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;

/** The shop's messages, in the order they are shown. One option row holds them all, so a page needs one read. */
final class ProductMessageStore {

	public const OPTION = 'cetech_de_product_messages';

	/** Told after every change, so page caches and translations can follow. */
	public const CHANGED_ACTION = 'cetech_de_product_messages_changed';

	public const MAX = 50;

	/** @var array<string, ProductMessage>|null */
	private ?array $messages = null;

	/** @return array<string, ProductMessage> By id. */
	public function all(): array {
		if ( null === $this->messages ) {
			$this->messages = [];
			$saved          = get_option( self::OPTION, [] );
			foreach ( is_array( $saved ) ? $saved : [] as $row ) {
				$message = ProductMessage::from_array( $row );
				if ( null !== $message ) {
					$this->messages[ $message->id ] = $message;
				}
			}
		}

		return $this->messages;
	}

	public function find( string $id ): ?ProductMessage {
		return $this->all()[ $id ] ?? null;
	}

	public function is_full(): bool {
		return count( $this->all() ) >= self::MAX;
	}

	public static function new_id(): string {
		return bin2hex( random_bytes( 4 ) );
	}

	/** False when someone else changed or deleted it since version $message->version - 1, or nothing could be saved. */
	public function save( ProductMessage $message ): bool {
		$this->forget();
		$messages = $this->all();
		$before   = isset( $messages[ $message->id ] ) ? $messages[ $message->id ]->version : 0;
		if ( $message->version !== $before + 1 || ( 0 === $before && $this->is_full() ) ) {
			return false;
		}
		$messages[ $message->id ] = $message;

		return $this->write( $messages );
	}

	public function delete( string $id ): bool {
		$this->forget();
		$messages = $this->all();
		if ( ! isset( $messages[ $id ] ) ) {
			return false;
		}
		unset( $messages[ $id ] );

		return $this->write( $messages );
	}

	/** @param array<string, ProductMessage> $messages */
	private function write( array $messages ): bool {
		$saved = update_option( self::OPTION, array_values( array_map( static fn ( ProductMessage $message ): array => $message->to_array(), $messages ) ), false );
		$this->forget();
		if ( $saved ) {
			do_action( self::CHANGED_ACTION );
		}

		return $saved;
	}

	private function forget(): void {
		$this->messages = null;
	}
}
