<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Domain\Contracts\OperationIdentity;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseAssignmentCommand, PromisePersistenceAuthorizer, PromiseSiteBinding};

/**
 * Public read grant for promised dates: an exact set of site-wide (`global`) assignment keys, read
 * only. It never authorizes a write, an author, another key or a product/variation scope.
 */
final readonly class PromiseRulesReadAuthorizer implements PromisePersistenceAuthorizer {

	public const AUTHORITY = 'service_promise.rules.public.v1';
	public const OPERATION = 'promise.assignment.read';

	/** @var array<string, true> Target keys granted. */
	private array $targets;

	/** @param list<array> $keys Exact global assignment keys. */
	public function __construct( private PromiseSiteBinding $binding, array $keys, private string $principal ) {
		$targets = [];
		foreach ( $keys as $key ) {
			$key = PromiseAssignmentCommand::key( $key );
			if ( 'global' === $key['scope_kind'] && 0 === $key['scope_id'] ) { $targets[ PromiseAssignmentCommand::target_key( $binding, $key ) ] = true; }
		}
		$this->targets = $targets;
	}

	public function authorize( OperationIdentity $identity, PromiseSiteBinding $binding, array $scope, int $author_user_id ): bool {
		try {
			return 0 === $author_user_id && self::AUTHORITY === $identity->authority && self::OPERATION === $identity->operation && 1 === $identity->operation_version
				&& $identity->site_id === $this->binding->site_id() && $binding->digest() === $this->binding->digest() && $identity->principal === $this->principal
				&& [ 'kind' => 'global', 'target_id' => 0 ] === $scope && isset( $this->targets[ $identity->target_key ] );
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function authorize_author( PromiseSiteBinding $binding, int $author_user_id, array $scope ): bool {
		return false;
	}
}
