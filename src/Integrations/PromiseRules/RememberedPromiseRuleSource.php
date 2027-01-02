<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleSource;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, ServicePromisePolicy};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding, PromiseStoredAssignment};
use CetechDeliveryEngine\Infrastructure\Persistence\PromiseStorageSchema;

/**
 * Remembers the checked date rules between requests, so that a shopper doesn't wait for the full
 * check of every rule on every page.
 *
 * Never an old rule: each request first asks the database, in one question, for the state of every
 * rule (its "mark"), and the remembered rules count only while the mark is the same. The mark has
 * the revision, state and digest of each row, and whether each rule is in force at this moment. So
 * publishing, retiring, switching off, or a rule's own start or end is seen by the very next request.
 *
 * - The day itself is never remembered: cut-offs, holidays and pauses are worked out each time.
 * - The mark is read before the rules. If staff publish in between, the next request sees another
 *   mark and reads again.
 * - The mark also names this PHP's time zone data: the command line can have other data than the website.
 * - After KEEP_SECONDS the full check runs again, whatever the mark says.
 * - Anything unexpected (no database answer, damaged content) means: read as if nothing was
 *   remembered. A failed read is never remembered.
 */
final class RememberedPromiseRuleSource implements PromiseRuleSource {

	public const TRANSIENT    = 'cetech_de_date_rules';
	public const KEEP_SECONDS = 600;
	private const FORMAT      = 1;
	private const MAX_ROWS    = 2000;

	private \Closure $mark_rows;
	private \Closure $read;
	private \Closure $write;

	/**
	 * @param (callable(PromiseSiteBinding, RuleTime): ?list<array>)|null $mark_rows Only for tests.
	 * @param (callable(): mixed)|null                                    $read      Only for tests.
	 * @param (callable(array): void)|null                                $write     Only for tests.
	 */
	public function __construct( private PromiseRuleSource $source, ?callable $mark_rows = null, ?callable $read = null, ?callable $write = null ) {
		$this->mark_rows = \Closure::fromCallable( $mark_rows ?? self::rows( ... ) );
		$this->read      = \Closure::fromCallable( $read ?? static fn (): mixed => function_exists( 'get_transient' ) ? get_transient( self::TRANSIENT ) : false );
		$this->write     = \Closure::fromCallable( $write ?? static function ( array $kept ): void {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( self::TRANSIENT, $kept, self::KEEP_SECONDS );
			}
		} );
	}

	public function configuration(): ?array {
		return $this->source->configuration();
	}

	public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
		$mark = $this->mark( $binding, $at );
		if ( null === $mark ) {
			return $this->source->capture_all( $binding, $keys, $at );
		}

		$kept  = ( $this->read )();
		$known = is_array( $kept ) && self::FORMAT === ( $kept['format'] ?? null ) && $mark === ( $kept['mark'] ?? null ) && is_array( $kept['rules'] ?? null ) ? $kept['rules'] : [];
		$found = [];
		$new   = [];
		foreach ( $keys as $place => $key ) {
			$rule = $known[ self::name( $key ) ] ?? null;
			$rule = is_array( $rule ) ? self::restore( $rule, $binding, $at ) : null;
			if ( null === $rule ) {
				$new[ $place ] = $key;
			} else {
				$found[ $place ] = $rule;
			}
		}

		if ( [] !== $new ) {
			$fresh = array_combine( array_keys( $new ), $this->source->capture_all( $binding, array_values( $new ), $at ) );
			foreach ( $fresh as $place => $rule ) {
				$found[ $place ]                     = $rule;
				$known[ self::name( $keys[ $place ] ) ] = self::plain( $rule );
			}
			( $this->write )( [ 'format' => self::FORMAT, 'mark' => $mark, 'rules' => $known ] );
		}

		ksort( $found );

		return array_values( $found );
	}

	private function mark( PromiseSiteBinding $binding, RuleTime $at ): ?string {
		try {
			$rows = ( $this->mark_rows )( $binding, $at );
			if ( ! is_array( $rows ) || count( $rows ) > self::MAX_ROWS ) {
				return null;
			}
			$lines = array_map( static fn ( array $row ): string => json_encode( array_values( $row ), JSON_THROW_ON_ERROR ), $rows );
			sort( $lines, SORT_STRING );

			return hash( 'sha256', implode( "\n", [ defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : '', timezone_version_get(), (string) $binding->native_site_id(), $binding->site_key(), ...$lines ] ) );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** One question for all three tables. It reads no rule text, only what changes with every change. */
	private static function rows( PromiseSiteBinding $binding, RuleTime $at ): ?array {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		[ $objects, $versions, $assignments ] = PromiseStorageSchema::tables( $wpdb->prefix );
		$site = [ $binding->native_site_id(), $binding->site_key() ];
		$now  = $at->sql();
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT 'assignment' AS kind, id, revision AS a, generation AS b, state AS c, policy_version_id AS d, source_receipt_digest AS e, NULL AS f, NULL AS g, NULL AS h, NULL AS i FROM `{$assignments}` WHERE site_id=%d AND site_key=%s"
				. " UNION ALL SELECT 'object', id, revision, last_sequence, kind, published_version_id, latest_source_receipt_digest, NULL, NULL, NULL, NULL FROM `{$objects}` WHERE site_id=%d AND site_key=%s"
				. " UNION ALL SELECT 'version', id, row_revision, object_id, state, domain_version, source_receipt_digest, publication_receipt_digest, body_digest, (declared_from<=%s AND published_at<=%s), (declared_until IS NULL OR declared_until>%s) FROM `{$versions}` WHERE site_id=%d AND site_key=%s"
				. ' LIMIT ' . ( self::MAX_ROWS + 1 ),
				[ ...$site, ...$site, $now, $now, $now, ...$site ]
			),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	private static function name( array $key ): string {
		ksort( $key );

		return hash( 'sha256', json_encode( $key, JSON_THROW_ON_ERROR ) );
	}

	/** @return array{state: string, row: ?array, policy: ?string, calendars: list<string>, version: ?string} */
	private static function plain( PromiseEffectiveAssignment $rule ): array {
		return [
			'state'     => $rule->state(),
			'row'       => $rule->assignment()?->row(),
			'policy'    => $rule->policy()?->to_private_json(),
			'calendars' => array_map( static fn ( BusinessCalendarVersion $calendar ): string => $calendar->to_private_json(), $rule->calendars() ),
			'version'   => $rule->version_uuid(),
		];
	}

	/** The usual checks of each part run again here. Null: read it from the database. */
	private static function restore( array $rule, PromiseSiteBinding $binding, RuleTime $at ): ?PromiseEffectiveAssignment {
		try {
			return new PromiseEffectiveAssignment(
				$rule['state'],
				null === $rule['row'] ? null : PromiseStoredAssignment::from_row( $rule['row'], $binding ),
				null === $rule['policy'] ? null : ServicePromisePolicy::from_json( $rule['policy'] ),
				array_map( BusinessCalendarVersion::from_json( ... ), $rule['calendars'] ),
				$at,
				$rule['version']
			);
		} catch ( \Throwable ) {
			return null;
		}
	}
}
