<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * One saved version of a guided promise rule, as the version list shows it.
 *
 * `key` and `revision` are opaque gateway values. The screen echoes them back unchanged so the
 * gateway can open the exact version and refuse a change made against an older revision
 * (compare-and-swap).
 */
final readonly class PromiseRuleVersionSummary {

	public const DRAFT     = 'draft';
	public const SCHEDULED = 'scheduled';
	public const PUBLISHED = 'published';
	public const RETIRED   = 'retired';
	public const STATES    = [ self::DRAFT, self::SCHEDULED, self::PUBLISHED, self::RETIRED ];

	/**
	 * @param string                  $effective_from  `Y-m-d H:i` in the site time zone.
	 * @param string|null             $effective_until `Y-m-d H:i` in the site time zone, or null for no end.
	 * @param int                     $author_user_id  The WordPress user who made this version (0 when unknown).
	 * @param \DateTimeImmutable|null $changed_at      When the version was last changed, when the engine records it.
	 */
	public function __construct(
		public string $key,
		public int $version,
		public string $state,
		public string $name,
		public PromiseRuleScope $scope,
		public string $effective_from,
		public ?string $effective_until,
		public int $author_user_id,
		public ?\DateTimeImmutable $changed_at,
		public string $revision,
		public string $change_note = ''
	) {
		if ( ! self::is_token( $key ) || $version < 1 || ! in_array( $state, self::STATES, true ) || $author_user_id < 0 || ! self::is_token( $revision ) ) {
			throw new \InvalidArgumentException( 'Invalid promise rule version summary.' );
		}
		if ( ! PromiseRuleDraft::is_local_datetime( $effective_from ) || ( null !== $effective_until && ! PromiseRuleDraft::is_local_datetime( $effective_until ) ) ) {
			throw new \InvalidArgumentException( 'Invalid effective dates in a version summary.' );
		}
	}

	public function is_draft(): bool {
		return self::DRAFT === $this->state;
	}

	public function is_live(): bool {
		return self::PUBLISHED === $this->state || self::SCHEDULED === $this->state;
	}

	/** Opaque printable gateway token: version keys and revisions. */
	public static function is_token( string $value ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9:._\-]{0,190}\z/D', $value );
	}
}
