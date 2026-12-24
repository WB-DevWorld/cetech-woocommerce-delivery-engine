<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Rules\RuleSet;

/**
 * Runs Delivery HQ from the server's command line. There are no admin screens yet.
 */
final class Commands {

	public function __construct( private readonly RuleSetTable $rules, private readonly ClientTable $clients ) {
	}

	/**
	 * Shows whether HQ is on, which rules are in force and who may call.
	 */
	public function status(): void {
		\WP_CLI::log( 'Switch: ' . ( Bootstrap::switched_on() ? 'on' : 'off' ) );
		\WP_CLI::log( 'Rules: ' . ( $this->rules->current()?->version ?? 'none published' ) );
		foreach ( $this->clients->listed() as $row ) {
			\WP_CLI::log( sprintf( 'Client: %s (%s) %s%s', $row['client_id'], $row['role'], $row['channels'], '1' === $row['revoked'] ? ' REVOKED' : '' ) );
		}
	}

	/**
	 * Checks or publishes a rule set.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : check changes nothing. publish puts the rules in force at once.
	 * ---
	 * options:
	 *   - check
	 *   - publish
	 * ---
	 *
	 * <file>
	 * : A JSON file in the form cetech-hq-rules/1.
	 *
	 * @param list<string> $args
	 */
	public function rules( array $args ): void {
		[ $action, $file ] = $args;
		$text = is_readable( $file ) ? file_get_contents( $file ) : false;
		if ( false === $text ) {
			\WP_CLI::error( 'The file cannot be read.' );
		}
		try {
			$document = json_decode( $text, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $document ) ) {
				throw HqProblem::invalid( 'The file must hold a JSON object.' );
			}
			$rules = 'publish' === $action ? $this->rules->publish( $document ) : RuleSet::from_array( $document );
		} catch ( \JsonException | HqProblem $error ) {
			\WP_CLI::error( $error->getMessage() );
		}
		foreach ( $rules->warnings() as $warning ) {
			\WP_CLI::warning( $warning );
		}
		\WP_CLI::success( sprintf( 'publish' === $action ? 'Version %s is in force.' : 'Version %s has no mistakes. Nothing was changed.', $rules->version ) );
	}

	/**
	 * Adds or revokes a client.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : add shows the key and signing secret once.
	 * ---
	 * options:
	 *   - add
	 *   - revoke
	 * ---
	 *
	 * <client>
	 * : A short name, such as the shop's.
	 *
	 * [--role=<role>]
	 * : shop or bridge.
	 *
	 * [--channels=<channels>]
	 * : The channel codes it may speak for, separated by commas.
	 *
	 * @param list<string>          $args
	 * @param array<string, string> $options
	 */
	public function client( array $args, array $options ): void {
		[ $action, $client ] = $args;
		if ( 'revoke' === $action ) {
			$this->clients->revoke( $client ) ? \WP_CLI::success( 'The key no longer works.' ) : \WP_CLI::error( 'There is no such working client.' );

			return;
		}
		$channels = array_values( array_filter( array_map( 'trim', explode( ',', $options['channels'] ?? '' ) ) ) );
		if ( [] === $channels || 1 !== preg_match( '/\A[a-z0-9_-]{1,64}\z/', $client ) ) {
			\WP_CLI::error( 'Give --channels, and a name of small letters, digits, - and _.' );
		}
		try {
			$made = $this->clients->add( $client, $options['role'] ?? '', $channels );
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			\WP_CLI::error( $error->getMessage() );
		}
		\WP_CLI::log( 'Key: ' . $made['key'] );
		\WP_CLI::log( 'Signing secret: ' . $made['secret'] );
		\WP_CLI::success( 'Keep both now. They cannot be shown again.' );
	}

	/**
	 * Switches the whole service on or off.
	 *
	 * ## OPTIONS
	 *
	 * <state>
	 * : on or off.
	 * ---
	 * options:
	 *   - on
	 *   - off
	 * ---
	 *
	 * @param list<string> $args
	 */
	public function switch( array $args ): void {
		update_option( Bootstrap::SWITCH, 'on' === $args[0] ? '1' : '0' );
		\WP_CLI::success( 'Delivery HQ is ' . $args[0] . '.' );
	}
}
