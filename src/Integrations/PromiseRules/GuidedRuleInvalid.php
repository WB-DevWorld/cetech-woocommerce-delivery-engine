<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

/** A guided rule the engine cannot store, with staff reasons keyed by PromiseRuleForm field ids. */
final class GuidedRuleInvalid extends \InvalidArgumentException {

	/** @param array<string, string> $field_errors */
	public function __construct( public readonly array $field_errors ) {
		parent::__construct( 'The guided promise rule cannot be stored.' );
	}
}
