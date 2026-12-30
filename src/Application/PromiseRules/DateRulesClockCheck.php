<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;

/**
 * Finds published date rules that were made with other time zone data than this website uses.
 *
 * A published calendar names the time zone data it was made with (`tzdata_version`), and the
 * calculator refuses it when the website's data is another version. Customers then see no date,
 * only the Delivery Option's usual text, and nothing else goes wrong. That happens when the host
 * updates PHP, or when rules were published with the server's command line and its PHP differs
 * from the website's. This check says so to staff. It changes nothing.
 */
final class DateRulesClockCheck {

	private \Closure $in_use;
	private \Closure $installed;

	/**
	 * @param callable(): list<int>        $in_use    Delivery Options that are switched on.
	 * @param (callable(): string)|null    $installed Only for tests; the time zone data of this PHP.
	 */
	public function __construct( private PromiseRuleSource $source, callable $in_use, ?callable $installed = null ) {
		$this->in_use    = \Closure::fromCallable( $in_use );
		$this->installed = \Closure::fromCallable( $installed ?? static fn (): string => timezone_version_get() );
	}

	/** How many rules in use give customers no date for this reason. */
	public function outdated( \DateTimeImmutable $at ): int {
		$configuration = $this->source->configuration();
		if ( null === $configuration ) {
			return 0;
		}

		$installed = ( $this->installed )();
		$versions  = [];
		$keys      = PromiseRuleKeys::in_use( $configuration['registry'], ( $this->in_use )() );
		foreach ( $this->source->capture_all( $configuration['binding'], $keys, RuleTime::from_epoch_microseconds( $at->getTimestamp() * 1000000 ) ) as $effective ) {
			if ( 'assigned' !== $effective->state() ) {
				continue;
			}
			foreach ( $effective->calendars() as $calendar ) {
				if ( $calendar->tzdata_version() !== $installed ) {
					$versions[ (string) $effective->version_uuid() ] = true;
				}
			}
		}

		return count( $versions );
	}
}
