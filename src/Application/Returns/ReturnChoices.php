<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnChoice;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;

/**
 * The reasons for a return and the ways goods come back, as the shop edited them.
 *
 * The plugin's own entries can be renamed and taken out of use. The shop's entries each work like one of
 * the plugin's, which decides who pays, what the customer reads and which rules apply. No entry is ever
 * deleted, because earlier returns still name it.
 */
final class ReturnChoices {

	public const OPTION = 'cetech_de_return_choices';

	public const REASONS = 'reasons';
	public const METHODS = 'methods';

	public const NAME_MAX     = 100;
	public const SENTENCE_MAX = 300;
	public const OWN_MAX      = 30;

	private const OWN_KEY = '/\Aown_([1-9][0-9]{0,5})\z/D';

	/** @return array<string, ReturnChoice> By key. "Other reason" stays last. */
	public function reasons(): array {
		return $this->all( self::REASONS );
	}

	/** @return array<string, ReturnChoice> By key. */
	public function methods(): array {
		return $this->all( self::METHODS );
	}

	/** @return array<string, string> Key => name, for a new return. */
	public function offered( string $list ): array {
		$out = [];
		foreach ( $this->all( $list ) as $key => $choice ) {
			if ( $choice->offered ) {
				$out[ $key ] = self::name( $list, $choice );
			}
		}

		return $out;
	}

	/** @return array<string, string> Key of a reason => the words a customer chooses. Undelivered goods are for staff. */
	public function for_customers( bool $change_of_mind ): array {
		$out = [];
		foreach ( $this->reasons() as $key => $choice ) {
			$kind  = ReturnReason::from( $choice->kind );
			$words = '' !== $choice->customer_words ? StorefrontLanguage::return_text( $choice->customer_words ) : ( $choice->is_own() ? '' : $kind->customer_label() );
			if ( $choice->offered && '' !== $words && ! $kind->is_undelivered() && ( $change_of_mind || ReturnReason::ChangedMind !== $kind ) ) {
				$out[ $key ] = $words;
			}
		}

		return $out;
	}

	/** What the reason works like. A reason that is gone, for example with the saved list, counts as "other". */
	public function reason_kind( string $key ): ReturnReason {
		return ReturnReason::tryFrom( $this->reasons()[ $key ]->kind ?? '' ) ?? ReturnReason::Other;
	}

	/** What the way back works like. For one that is gone, the customer is asked to do nothing. */
	public function method_kind( string $key ): ReturnMethod {
		return ReturnMethod::tryFrom( $this->methods()[ $key ]->kind ?? '' ) ?? ReturnMethod::Undelivered;
	}

	public function reason_name( GoodsReturn $return ): string {
		$choice = $this->reasons()[ $return->reason_key ] ?? null;

		return null === $choice ? $return->reason->label() : self::name( self::REASONS, $choice );
	}

	public function method_name( GoodsReturn $return ): string {
		if ( GoodsReturn::NOT_AGREED === $return->method_key ) {
			return '';
		}
		$choice = $this->methods()[ $return->method_key ] ?? null;

		return null === $choice ? $return->method->label() : self::name( self::METHODS, $choice );
	}

	/** The shop's own sentence for the customer while it waits for the goods, or ''. */
	public function customer_sentence( GoodsReturn $return ): string {
		return StorefrontLanguage::return_text( $this->methods()[ $return->method_key ]->customer_words ?? '' );
	}

	/** @return list<string> What the shop itself wrote for customers. */
	public function texts(): array {
		return array_values( array_filter( array_map( static fn ( ReturnChoice $choice ): string => $choice->customer_words, [ ...array_values( $this->methods() ), ...array_values( $this->reasons() ) ] ), static fn ( string $text ): bool => '' !== $text ) );
	}

	public static function name( string $list, ReturnChoice $choice ): string {
		return '' !== $choice->words ? $choice->words : self::kinds( $list )[ $choice->kind ];
	}

	/** @return array<string, string> Kind => the plugin's own name for it. */
	public static function kinds( string $list ): array {
		$out = [];
		foreach ( self::REASONS === $list ? ReturnReason::cases() : ReturnMethod::cases() as $case ) {
			$out[ $case->value ] = $case->label();
		}

		return $out;
	}

	/**
	 * Entries that are not named stay as they are.
	 *
	 * @param array<string, list<array{key: string, kind: string, words: string, customer_words: string, offered: bool}>> $lists By list. An empty key adds an entry.
	 * @return string '' when saved, otherwise 'name', 'kind', 'none_offered' or 'too_many'. Nothing is saved then.
	 */
	public function save( array $lists ): string {
		$stored = [];
		foreach ( [ self::REASONS, self::METHODS ] as $list ) {
			$changed = $this->changed( $list, $lists[ $list ] ?? [] );
			if ( is_string( $changed ) ) {
				return $changed;
			}
			$stored[ $list ] = array_map( static fn ( ReturnChoice $choice ): array => get_object_vars( $choice ), array_values( $changed ) );
		}
		update_option( self::OPTION, $stored, false );
		do_action( StorefrontLanguage::CHANGED_ACTION );

		return '';
	}

	/**
	 * @param list<array{key: string, kind: string, words: string, customer_words: string, offered: bool}> $rows
	 * @return array<string, ReturnChoice>|string The whole list after the changes, or what is wrong.
	 */
	private function changed( string $list, array $rows ): array|string {
		$all  = $this->all( $list );
		$last = 0;
		foreach ( array_keys( $all ) as $key ) {
			$last = 1 === preg_match( self::OWN_KEY, $key, $match ) ? max( $last, (int) $match[1] ) : $last;
		}
		foreach ( $rows as $row ) {
			$words = self::words( $row['words'], self::NAME_MAX );
			$key   = $row['key'];
			$kind  = $row['kind'];
			if ( '' === $key ) {
				if ( '' === $words ) {
					continue;
				}
				if ( ! isset( self::kinds( $list )[ $kind ] ) ) {
					return 'kind';
				}
				$key = 'own_' . ++$last;
			} elseif ( isset( $all[ $key ] ) ) {
				// What it works like is fixed, or returns made with it would change their meaning.
				$kind = $all[ $key ]->kind;
			} else {
				continue;
			}
			if ( '' === $words && $key !== $kind ) {
				return 'name';
			}
			if ( $key === $kind && $words === self::kinds( $list )[ $kind ] ) {
				$words = '';
			}
			$all[ $key ] = new ReturnChoice( $key, $kind, $words, self::words( $row['customer_words'], self::SENTENCE_MAX ), $row['offered'] );
		}
		if ( [] === array_filter( $all, static fn ( ReturnChoice $choice ): bool => $choice->offered ) ) {
			return 'none_offered';
		}
		if ( count( $all ) - count( self::kinds( $list ) ) > self::OWN_MAX ) {
			return 'too_many';
		}

		return $all;
	}

	/** @return array<string, ReturnChoice> */
	private function all( string $list ): array {
		$kinds = array_map( static fn ( ReturnReason|ReturnMethod $case ): string => $case->value, self::REASONS === $list ? ReturnReason::cases() : ReturnMethod::cases() );
		$out   = [];
		foreach ( $kinds as $kind ) {
			$out[ $kind ] = new ReturnChoice( $kind, $kind );
		}
		$stored = get_option( self::OPTION, [] );
		$rows   = is_array( $stored ) && is_array( $stored[ $list ] ?? null ) ? $stored[ $list ] : [];
		foreach ( $rows as $row ) {
			$key  = is_array( $row ) && is_string( $row['key'] ?? null ) ? $row['key'] : '';
			$kind = is_array( $row ) && is_string( $row['kind'] ?? null ) ? $row['kind'] : '';
			$name = is_array( $row ) ? self::words( $row['words'] ?? '', self::NAME_MAX ) : '';
			if ( ! in_array( $kind, $kinds, true ) || ( $key !== $kind && ( '' === $name || 1 !== preg_match( self::OWN_KEY, $key ) ) ) ) {
				continue;
			}
			$out[ $key ] = new ReturnChoice( $key, $kind, $name, self::words( $row['customer_words'] ?? '', self::SENTENCE_MAX ), ! empty( $row['offered'] ) );
		}
		if ( isset( $out[ ReturnReason::Other->value ] ) ) {
			$other = $out[ ReturnReason::Other->value ];
			unset( $out[ ReturnReason::Other->value ] );
			$out[ ReturnReason::Other->value ] = $other;
		}

		return $out;
	}

	private static function words( mixed $raw, int $max ): string {
		return is_string( $raw ) ? mb_substr( trim( $raw ), 0, $max ) : '';
	}
}
