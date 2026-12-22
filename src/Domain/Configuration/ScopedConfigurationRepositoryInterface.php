<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Configuration;

use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;

/**
 * Persistence API for scoped configuration storage (no effective resolution).
 */
interface ScopedConfigurationRepositoryInterface {

	public function getGlobalConfiguration(): ?ScopedConfiguration;

	public function ensureGlobalScope(): ScopedConfiguration;

	/**
	 * @return list<ScopedConfiguration>
	 */
	public function findByScope( ConfigurationScopeType $scope_type, int $scope_id ): array;

	public function findByScopeAndSlice( ConfigurationScopeType $scope_type, int $scope_id, string $slice_key ): ?ScopedConfiguration;

	public function findByLegacyRuleId( int $legacy_rule_id ): ?ScopedConfiguration;

	/**
	 * @return list<ScopedConfiguration>
	 */
	public function findByParentProductId( int $parent_product_id ): array;

	/**
	 * Persist a full scope instruction set.
	 *
	 * Identical semantic content does not increment config_version.
	 */
	public function saveScopedConfiguration( ScopedConfiguration $configuration, bool $publish_revision = true ): ScopedConfiguration;

	/**
	 * Run one local completion. A thrown exception restores the last accepted scoped state.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public function completeLocalUnit( callable $work ): mixed;

	public function publishAcceptedRevision( ScopedConfiguration $configuration ): bool;

	/**
	 * Lock the scope row when a transaction is open. Null means the scope is absent.
	 *
	 * @return array{id: int, version: int}|null
	 */
	public function lockScopeIdentity( ConfigurationScopeType $scope_type, int $scope_id, string $slice_key ): ?array;

	/**
	 * Remove all field/collection instructions of a scope and delete the scope row. The site-wide root cannot be deleted; a fulfilment type's defaults can.
	 */
	public function deleteScope( ConfigurationScopeType $scope_type, int $scope_id, string $slice_key = ConfigurationScope::DEFAULT_SLICE_KEY ): bool;

	public function getVersionInfo( ConfigurationScopeType $scope_type, int $scope_id, string $slice_key = ConfigurationScope::DEFAULT_SLICE_KEY ): ?ConfigurationVersionInfo;

	public function getGlobalVersion(): int;
}
