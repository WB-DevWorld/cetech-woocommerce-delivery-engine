<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Domain\Contracts\OperationIdentity;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseAssignmentCommand, PromisePersistenceAuthorizer, PromiseSiteBinding};

/**
 * Public read grant for promised dates: one exact site-wide (`global`) assignment key, read only.
 * It never authorizes a write, an author, another key or a product/variation scope.
 */
final readonly class PromiseRulesReadAuthorizer implements PromisePersistenceAuthorizer {

	public const AUTHORITY = 'service_promise.rules.public.v1';
	public const OPERATION = 'promise.assignment.read';

	public function __construct( private PromiseSiteBinding $binding, private array $key, private string $principal ) {}

	public function authorize( OperationIdentity $identity, PromiseSiteBinding $binding, array $scope, int $author_user_id ): bool {
		try {
			return 0 === $author_user_id && self::AUTHORITY === $identity->authority && self::OPERATION === $identity->operation && 1 === $identity->operation_version
				&& $identity->site_id === $this->binding->site_id() && $binding->digest() === $this->binding->digest() && $identity->principal === $this->principal
				&& [ 'kind' => 'global', 'target_id' => 0 ] === $scope && 'global' === $this->key['scope_kind'] && 0 === $this->key['scope_id']
				&& $identity->target_key === PromiseAssignmentCommand::target_key( $binding, $this->key );
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function authorize_author( PromiseSiteBinding $binding, int $author_user_id, array $scope ): bool {
		return false;
	}
}
