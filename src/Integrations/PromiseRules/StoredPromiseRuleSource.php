<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleSource;
use CetechDeliveryEngine\Application\ServicePromise\Persistence\PromiseVersionReadService;
use CetechDeliveryEngine\Domain\Contracts\OperationIdentity;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseAssignmentCommand, PromiseSiteBinding};

/**
 * The published promise rules in the schema-10 promise tables, read for promised dates.
 *
 * - The site binding and Delivery Option registry come from the stored promise configuration
 *   option, read with `get_option()`; quote adoption, its switches and its `enabled` flag are not
 *   consulted (PromiseQuotePlacementActivation::stored_rules_configuration()).
 * - All keys a request may need are read through PromiseVersionReadService::read_assignments(), in
 *   one owned, validated and retired read-only operation session with plain consistent reads (no
 *   row locks), reauthorizing every exact key before and after SQL.
 */
final class StoredPromiseRuleSource implements PromiseRuleSource {

	public const PRINCIPAL = 'promise-rules:public-dates';

	private \Closure $read_option;
	private \Closure $site_id;

	/**
	 * @param (callable(): mixed)|null $read_option Only for tests; defaults to get_option().
	 * @param (callable(): int)|null   $site_id     Only for tests; defaults to get_current_blog_id().
	 */
	public function __construct( private OperationConnectionFactory $connections, ?callable $read_option = null, ?callable $site_id = null ) {
		$this->read_option = \Closure::fromCallable( $read_option ?? static fn(): mixed => ( function_exists( 'get_option' ) ? get_option( PromiseQuotePlacementActivation::OPTION, null ) : null ) );
		$this->site_id = \Closure::fromCallable( $site_id ?? static fn(): int => ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 ) );
	}

	public function configuration(): ?array {
		try {
			$stored = PromiseQuotePlacementActivation::stored_rules_configuration( ( $this->read_option )(), ( $this->site_id )() );
		} catch ( \Throwable ) {
			return null;
		}

		return null === $stored ? null : [ 'binding' => $stored['binding'], 'registry' => $stored['registry'] ];
	}

	public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
		$keys = array_map( static fn( mixed $key ): array => PromiseAssignmentCommand::key( (array) $key ), $keys );
		$authority = new PromiseRulesReadAuthorizer( $binding, $keys, self::PRINCIPAL ); $requests = [];
		foreach ( $keys as $key ) { $requests[] = [ 'identity' => new OperationIdentity( $binding->site_id(), PromiseRulesReadAuthorizer::AUTHORITY, self::PRINCIPAL, PromiseRulesReadAuthorizer::OPERATION, 1, PromiseAssignmentCommand::target_key( $binding, $key ), 'promise-rules-date' ), 'key' => $key ]; }

		return ( new PromiseVersionReadService( $binding, $this->connections, $authority ) )->read_assignments( $requests, $at );
	}
}
