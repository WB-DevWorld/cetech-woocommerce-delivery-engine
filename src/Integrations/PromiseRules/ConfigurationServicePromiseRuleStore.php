<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Domain\Operation\OperationAttemptResult;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;

/** PromiseRuleStore over the existing PromiseConfigurationService; adds no authority of its own. */
final readonly class ConfigurationServicePromiseRuleStore implements PromiseRuleStore {

	public function __construct( private PromiseConfigurationService $service ) {}

	public function adoption_status(): array { return $this->service->adoption_status(); }
	public function binding( string $site_key ): PromiseSiteBinding { return $this->service->binding( $site_key ); }
	public function inspect_version( PromiseSiteBinding $binding, string $kind, string $logical_id, int $version, array $scope ): array { return $this->service->inspect_version( $binding, $kind, $logical_id, $version, $scope ); }
	public function inspect_versions( PromiseSiteBinding $binding, string $kind, string $logical_id, array $scope ): array { return $this->service->inspect_versions( $binding, $kind, $logical_id, $scope ); }
	public function inspect_assignment( PromiseSiteBinding $binding, array $key ): array { return $this->service->inspect_assignment( $binding, $key ); }
	public function version( PromiseSiteBinding $binding, string $operation, string $token, array $payload ): string { return self::state( $this->service->version( $binding, $operation, $token, $payload ) ); }
	public function assignment( PromiseSiteBinding $binding, string $token, array $payload ): string { return self::state( $this->service->assignment( $binding, $token, $payload ) ); }

	public static function state( OperationAttemptResult $result ): string {
		return match ( $result->outcome->state ) { 'accepted' => 'accepted', 'rejected' => $result->outcome->error?->code ?? 'rejected', default => 'unconfirmed' };
	}
}
