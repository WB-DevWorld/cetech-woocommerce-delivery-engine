<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;

/**
 * Every pause action in the existing audit log: who, when, the state before and after, the reason.
 *
 * Rows use entity type `emergency_pause`, the site id as entity id and actions
 * `emergency_pause.pause`, `.update`, `.resume` and `.auto_resume` (no human actor).
 */
final class EmergencyPauseAuditTrail {

	public const ENTITY_TYPE = 'emergency_pause';
	public const ACTION_PREFIX = 'emergency_pause.';
	public const HISTORY_LIMIT = 20;

	/** @var \Closure(): ?string */
	private \Closure $site_context;

	public function __construct( private AuditLogRepositoryInterface $audit, ?callable $site_context = null ) {
		$this->site_context = null === $site_context
			? static fn (): ?string => function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ? ( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?: null ) : null
			: \Closure::fromCallable( $site_context );
	}

	/** True only when the audit log confirmed the new row. */
	public function record( string $action, ?int $actor, EmergencyPauseRecord $before, EmergencyPauseRecord $after, int $at ): bool {
		if ( ! in_array( $action, EmergencyPauseRecord::ACTIONS, true ) ) {
			throw new \LogicException( 'Unknown emergency pause audit action.' );
		}
		try {
			$id = $this->audit->append(
				[
					'actor_user_id'  => null !== $actor && $actor > 0 ? $actor : null,
					'action'         => self::ACTION_PREFIX . $action,
					'entity_type'    => self::ENTITY_TYPE,
					'entity_id'      => $after->site_id,
					'previous_value' => $before->audit_facts(),
					'new_value'      => [ 'action' => $action, 'at' => $at ] + $after->audit_facts(),
					'site_context'   => ( $this->site_context )(),
				]
			);
		} catch ( \Throwable ) {
			return false;
		}

		return $id > 0;
	}

	/**
	 * Newest first, for the control screen.
	 *
	 * @return list<EmergencyPauseHistoryEntry>
	 */
	public function recent( int $site, int $limit = self::HISTORY_LIMIT ): array {
		$rows    = $this->audit->list( [ 'entity_type' => self::ENTITY_TYPE, 'entity_id' => $site, 'limit' => max( 1, min( 100, $limit ) ) ] );
		$entries = [];
		foreach ( $rows as $row ) {
			$entry = EmergencyPauseHistoryEntry::from_row( is_array( $row ) ? $row : [] );
			if ( null !== $entry && $entry->site_id === $site ) {
				$entries[] = $entry;
			}
		}
		usort( $entries, static fn ( EmergencyPauseHistoryEntry $a, EmergencyPauseHistoryEntry $b ): int => [ $b->at, $b->revision_after ] <=> [ $a->at, $a->revision_after ] );

		return array_slice( $entries, 0, max( 1, $limit ) );
	}
}
