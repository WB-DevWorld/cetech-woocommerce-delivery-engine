<?php

declare(strict_types=1);
namespace CetechDeliveryEngine\Application\ServicePromise\Persistence;
use CetechDeliveryEngine\Application\Operation\OperationReadiness;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\Persistence\PromiseStorageReadiness;
/** For customers' date reads, which write nothing. Everything that writes or publishes keeps PromiseOperationReadiness. */
final class PromiseReadReadiness implements OperationReadiness {
	public function assert_ready( OperationSession $session ): void { ( new PromiseStorageReadiness( $session ) )->assert_recorded(); }
}
