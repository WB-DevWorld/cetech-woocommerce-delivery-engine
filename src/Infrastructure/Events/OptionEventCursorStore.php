<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Events;

use CetechDeliveryEngine\Application\Events\EventCursorStore;

/**
 * Cursors in one option. Losing a race between two workers only moves a cursor back, and rows read
 * twice are recognised by their source key.
 */
final class OptionEventCursorStore implements EventCursorStore {

	public const OPTION = 'cetech_de_event_cursors';

	public function get( string $source ): ?int {
		$cursors = get_option( self::OPTION, [] );

		return is_array( $cursors ) && isset( $cursors[ $source ] ) ? max( 0, (int) $cursors[ $source ] ) : null;
	}

	public function set( string $source, int $id ): void {
		$cursors            = get_option( self::OPTION, [] );
		$cursors            = is_array( $cursors ) ? $cursors : [];
		$cursors[ $source ] = $id;
		update_option( self::OPTION, $cursors, false );
	}
}
