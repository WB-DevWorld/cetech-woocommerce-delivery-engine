<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;

/**
 * What the guided-rules gateway needs from the promise configuration services. The production
 * adapter (ConfigurationServicePromiseRuleStore) delegates every call to
 * PromiseConfigurationService, which owns permission checks, locking and compare-and-swap.
 */
interface PromiseRuleStore {

	/** @return array<string, mixed> PromiseConfigurationService::adoption_status(). */
	public function adoption_status(): array;

	public function binding( string $site_key ): PromiseSiteBinding;

	/** @return array<string, mixed> PromiseConfigurationService::inspect_version(). */
	public function inspect_version( PromiseSiteBinding $binding, string $kind, string $logical_id, int $version, array $scope ): array;

	/** @return array<string, mixed> PromiseConfigurationService::inspect_versions(). */
	public function inspect_versions( PromiseSiteBinding $binding, string $kind, string $logical_id, array $scope ): array;

	/** @return array<string, mixed> PromiseConfigurationService::inspect_assignment(). */
	public function inspect_assignment( PromiseSiteBinding $binding, array $key ): array;

	/** @return string `accepted`, a refusal code (`stale_revision`, `not_authorized`, `invalid_input`, ...) or `unconfirmed`. */
	public function version( PromiseSiteBinding $binding, string $operation, string $token, array $payload ): string;

	/** @return string As version(). */
	public function assignment( PromiseSiteBinding $binding, string $token, array $payload ): string;
}
