<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Pickup;

use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleTexts;
use CetechDeliveryEngine\Domain\Pickup\PickupAvailability;
use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;

/**
 * The "Collection days" part of the Pickup Location form. An empty field stays "not set": it is
 * never saved as closed, zero or full.
 */
final class PickupScheduleSection {

	public const FIELD = 'pickup_schedule';

	private const EMPTY_CLOSURE_ROWS = 3;

	private const UPCOMING_DAYS = 14;

	private \Closure $ready;
	private \Closure $switched_on;

	/**
	 * @param callable(): bool $ready       The schedule tables exist.
	 * @param callable(): bool $switched_on Customers see schedules.
	 */
	public function __construct( private readonly PickupScheduleStore $store, private readonly PickupScheduleService $service, callable $ready, callable $switched_on ) {
		$this->ready       = \Closure::fromCallable( $ready );
		$this->switched_on = \Closure::fromCallable( $switched_on );
	}

	/** @return array<string, mixed>|null Null when the form had no schedule part, so nothing is changed. */
	public static function read_post(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- the page verified the nonce; every value is checked in parse().
		$raw = $_POST[ self::FIELD ] ?? null;

		return is_array( $raw ) ? map_deep( wp_unslash( $raw ), 'sanitize_text_field' ) : null;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return list<string>
	 */
	public function errors( array $input ): array {
		return $this->parse( 1, $input )['errors'];
	}

	/**
	 * @param array<string, mixed> $input Values that errors() accepted.
	 * @return string|null What staff should know, or null when there is nothing to add.
	 */
	public function save( int $location_id, array $input, ConfigurationAuditLogger $audit ): ?string {
		$schedule = $this->parse( $location_id, $input )['schedule'];
		if ( null === $schedule || ! ( $this->ready )() ) {
			return null;
		}

		try {
			$before = $this->store->schedules()[ $location_id ] ?? null;
			$this->store->save( $schedule );
		} catch ( \Throwable ) {
			return __( 'The location was saved, but its collection days were not. Please save again.', 'cetech-woocommerce-delivery-engine' );
		}
		$row    = static fn ( ?PickupSchedule $value ): ?array => null === $value || $value->is_empty() ? null : get_object_vars( $value );
		$logged = $row( $before ) === $row( $schedule ) || $audit->log( 'updated', 'pickup_schedule', $location_id, $row( $before ), $row( $schedule ) );

		try {
			$affected = array_sum( array_filter( $this->service->upcoming( $location_id ), static fn ( int $orders, string $date ): bool => null === $schedule->hours_on( $date ), ARRAY_FILTER_USE_BOTH ) );
		} catch ( \Throwable ) {
			$affected = 0;
		}
		if ( $affected > 0 ) {
			return sprintf(
				/* translators: %d: number of orders. */
				_n( 'Saved. %d order is already planned for a day that is now closed. Its day has not changed, so please contact the customer.', 'Saved. %d orders are already planned for days that are now closed. Their days have not changed, so please contact the customers.', $affected, 'cetech-woocommerce-delivery-engine' ),
				$affected
			);
		}

		return $logged ? null : __( 'Collection days were saved, but the change could not be written to the change history.', 'cetech-woocommerce-delivery-engine' );
	}

	/** Short text for the list of locations; null when nothing is set. */
	public function summary( int $location_id ): ?string {
		try {
			$schedule = ( $this->ready )() ? ( $this->store->schedules()[ $location_id ] ?? null ) : null;
		} catch ( \Throwable ) {
			return __( 'Could not be read', 'cetech-woocommerce-delivery-engine' );
		}
		if ( null === $schedule ) {
			return null;
		}
		$parts = [];
		if ( null !== $schedule->weekly ) {
			$open = count( array_filter( $schedule->weekly ) );
			/* translators: %d: number of days. */
			$parts[] = sprintf( _n( 'Open %d day a week', 'Open %d days a week', $open, 'cetech-woocommerce-delivery-engine' ), $open );
		}
		$parts[] = null === $schedule->daily_capacity
			? __( 'No daily limit', 'cetech-woocommerce-delivery-engine' )
			/* translators: %d: number of orders. */
			: sprintf( _n( '%d order a day', '%d orders a day', $schedule->daily_capacity, 'cetech-woocommerce-delivery-engine' ), $schedule->daily_capacity );

		return implode( ' · ', $parts );
	}

	public function delete_blocker( int $location_id ): ?string {
		if ( ! ( $this->ready )() ) {
			return null;
		}
		try {
			$orders = array_sum( $this->service->upcoming( $location_id ) );
		} catch ( \Throwable ) {
			return __( 'Planned collections at this location could not be checked. Please try again.', 'cetech-woocommerce-delivery-engine' );
		}

		return 0 === $orders ? null : sprintf(
			/* translators: %d: number of orders. */
			_n( '%d order is still planned for collection here. Deactivate the location instead.', '%d orders are still planned for collection here. Deactivate the location instead.', $orders, 'cetech-woocommerce-delivery-engine' ),
			$orders
		);
	}

	public function forget( int $location_id ): void {
		try {
			if ( ( $this->ready )() ) {
				$this->store->delete_schedule( $location_id );
			}
		} catch ( \Throwable ) {
			// Ids are never used again, so a schedule left behind affects nothing.
			return;
		}
	}

	/** @param array<string, mixed>|null $draft Submitted values to show again after an error. */
	public function render( int $location_id, ?array $draft ): void {
		if ( ! ( $this->ready )() ) {
			return;
		}
		$schedule = null;
		try {
			$schedule = $location_id > 0 ? ( $this->store->schedules()[ $location_id ] ?? null ) : null;
		} catch ( \Throwable ) {
			// Without the saved values the form would overwrite them with blanks, so it is left out.
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Collection days could not be read. Saving this page will not change them.', 'cetech-woocommerce-delivery-engine' ) . '</p></div>';

			return;
		}
		$values = $draft ?? self::values( $schedule );

		AdminPageLayout::open_form_panel(
			__( 'Collection days', 'cetech-woocommerce-delivery-engine' ),
			__( 'Opening hours, closed days and how many orders you can hand over in a day. Leave anything you do not know empty: an empty field never closes the location or limits it.', 'cetech-woocommerce-delivery-engine' )
		);
		$this->render_effect( $location_id, $schedule );
		$this->render_week( $values );
		$this->render_closures( $values );
		$this->number( 'preparation_days', __( 'Preparation time (open days)', 'cetech-woocommerce-delivery-engine' ), $values, 0, PickupSchedule::MAX_PREPARATION_DAYS, __( 'How many open days you need before an order can be collected. 0 means the same day while the location is open. Customers see a planned day only when this is filled in.', 'cetech-woocommerce-delivery-engine' ) );
		$this->number( 'daily_capacity', __( 'Orders per day', 'cetech-woocommerce-delivery-engine' ), $values, 1, PickupSchedule::MAX_CAPACITY, __( 'The most orders customers can collect in one day, whatever their size. When a day is taken, the next customer gets the next open day. Empty means no limit. Needs the preparation time.', 'cetech-woocommerce-delivery-engine' ) );
		$this->number( 'booking_window_days', __( 'How far ahead (days)', 'cetech-woocommerce-delivery-engine' ), $values, 1, PickupSchedule::SEARCH_DAYS, __( 'If there is no free day within this many days, customers cannot choose this location. Empty means they are given the next free day, however far away.', 'cetech-woocommerce-delivery-engine' ) );
		$this->render_timezone( $values );
		AdminPageLayout::close_form_panel();
	}

	/** Says what customers get today from the saved values, and what is already planned. */
	private function render_effect( int $location_id, ?PickupSchedule $schedule ): void {
		if ( null === $schedule ) {
			return;
		}
		try {
			$now      = $this->service->availability( $location_id );
			$upcoming = array_slice( $this->service->upcoming( $location_id ), 0, self::UPCOMING_DAYS, true );
		} catch ( \Throwable ) {
			return;
		}
		$text = match ( true ) {
			PickupAvailability::FULL === $now->state   => __( 'Every collection day is taken, so customers cannot choose this location.', 'cetech-woocommerce-delivery-engine' ),
			PickupAvailability::CLOSED === $now->state => __( 'There is no open collection day, so customers cannot choose this location.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: a day and opening hours, such as "Tue 2 Dec, 09:00–17:00". */
			null !== $now->day                         => sprintf( __( 'An order placed now is planned for %s.', 'cetech-woocommerce-delivery-engine' ), PickupScheduleTexts::day( $now->day ) ),
			default                                    => __( 'Customers can choose this location. No planned day is shown, because the preparation time is not set.', 'cetech-woocommerce-delivery-engine' ),
		};
		if ( ! ( $this->switched_on )() ) {
			$text .= ' ' . __( 'Customers do not see this yet: “Use pickup hours, closed days and daily limits” is off in Settings.', 'cetech-woocommerce-delivery-engine' );
		}

		echo '<tr><th scope="row">' . esc_html__( 'With the saved settings', 'cetech-woocommerce-delivery-engine' ) . '</th><td><p>' . esc_html( $text ) . '</p>';
		if ( [] !== $upcoming ) {
			echo '<p><strong>' . esc_html__( 'Planned collections', 'cetech-woocommerce-delivery-engine' ) . '</strong></p><ul>';
			foreach ( $upcoming as $date => $orders ) {
				$day = PickupScheduleTexts::day( new PickupCollectionDay( $date, $schedule->zone( wp_timezone() )->getName() ) );
				echo '<li>' . esc_html(
					null === $schedule->daily_capacity
						/* translators: 1: day, 2: number of orders. */
						? sprintf( _n( '%1$s: %2$d order', '%1$s: %2$d orders', $orders, 'cetech-woocommerce-delivery-engine' ), $day, $orders )
						/* translators: 1: day, 2: number of orders, 3: the daily limit. */
						: sprintf( __( '%1$s: %2$d of %3$d', 'cetech-woocommerce-delivery-engine' ), $day, $orders, $schedule->daily_capacity )
				) . '</li>';
			}
			echo '</ul>';
		}
		echo '</td></tr>';
	}

	/** @param array<string, mixed> $values */
	private function render_week( array $values ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Weekly opening hours', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		foreach ( self::day_names() as $key => $name ) {
			$day   = is_array( $values['week'][ $key ] ?? null ) ? $values['week'][ $key ] : [];
			$field = self::FIELD . '[week][' . $key . ']';
			$id    = 'cetech-de-pickup-' . $key;
			echo '<fieldset class="cetech-de-pickup-day"><legend>' . esc_html( $name ) . '</legend>';
			echo '<select name="' . esc_attr( $field . '[state]' ) . '" id="' . esc_attr( $id . '-state' ) . '" aria-label="' . esc_attr( $name ) . '">';
			foreach ( [ '' => __( 'Not set', 'cetech-woocommerce-delivery-engine' ), 'open' => __( 'Open', 'cetech-woocommerce-delivery-engine' ), 'closed' => __( 'Closed', 'cetech-woocommerce-delivery-engine' ) ] as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) ( $day['state'] ?? '' ), $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select> ';
			foreach ( [ 'opens' => __( 'from', 'cetech-woocommerce-delivery-engine' ), 'closes' => __( 'to', 'cetech-woocommerce-delivery-engine' ) ] as $part => $label ) {
				echo '<label for="' . esc_attr( $id . '-' . $part ) . '">' . esc_html( $label ) . '</label> ';
				echo '<input type="time" name="' . esc_attr( $field . '[' . $part . ']' ) . '" id="' . esc_attr( $id . '-' . $part ) . '" value="' . esc_attr( (string) ( $day[ $part ] ?? '' ) ) . '" /> ';
			}
			echo '</fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'Fill in all seven days, or leave all seven as “Not set”.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';
	}

	/** @param array<string, mixed> $values */
	private function render_closures( array $values ): void {
		$rows = array_values( array_filter( is_array( $values['closures'] ?? null ) ? $values['closures'] : [], 'is_array' ) );
		for ( $blank = 0; $blank < self::EMPTY_CLOSURE_ROWS; ++$blank ) {
			$rows[] = [];
		}
		echo '<tr><th scope="row">' . esc_html__( 'Closed days', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		foreach ( $rows as $index => $row ) {
			echo '<fieldset class="cetech-de-pickup-day"><legend class="screen-reader-text">' . esc_html(
				/* translators: %d: row number. */
				sprintf( __( 'Closed days, row %d', 'cetech-woocommerce-delivery-engine' ), $index + 1 )
			) . '</legend>';
			foreach ( [ 'from' => [ 'date', __( 'First day', 'cetech-woocommerce-delivery-engine' ) ], 'to' => [ 'date', __( 'Last day', 'cetech-woocommerce-delivery-engine' ) ], 'note' => [ 'text', __( 'Reason (staff only)', 'cetech-woocommerce-delivery-engine' ) ] ] as $part => [ $type, $label ] ) {
				$id = 'cetech-de-pickup-closure-' . $index . '-' . $part;
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> ';
				echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[closures][' . $index . '][' . $part . ']' ) . '" value="' . esc_attr( (string) ( $row[ $part ] ?? '' ) ) . '" /> ';
			}
			echo '</fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'Holidays, stocktaking and other days nobody can collect. Leave the last day empty for a single day. Clear a row to remove it. Save to get more empty rows.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';
	}

	/** @param array<string, mixed> $values */
	private function number( string $key, string $label, array $values, int $min, int $max, string $help ): void {
		$id = 'cetech-de-pickup-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="' . esc_attr( (string) ( $values[ $key ] ?? '' ) ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" step="1" aria-describedby="' . esc_attr( $id ) . '-help" />';
		echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p></td></tr>';
	}

	/** @param array<string, mixed> $values */
	private function render_timezone( array $values ): void {
		$options = [
			/* translators: %s: time zone name. */
			'' => sprintf( __( 'Same as the shop (%s)', 'cetech-woocommerce-delivery-engine' ), wp_timezone()->getName() ),
		];
		foreach ( \DateTimeZone::listIdentifiers() as $zone ) {
			$options[ $zone ] = str_replace( '_', ' ', $zone );
		}
		AdminFormHelper::select_field( self::FIELD . '[timezone]', __( 'Time zone', 'cetech-woocommerce-delivery-engine' ), $options, (string) ( $values['timezone'] ?? '' ), __( 'Change this only for a location outside the shop’s own time zone.', 'cetech-woocommerce-delivery-engine' ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{schedule: PickupSchedule|null, errors: list<string>}
	 */
	private function parse( int $location_id, array $input ): array {
		$errors = [];
		$weekly = [];
		$unset  = 0;
		foreach ( self::day_names() as $key => $name ) {
			$day   = is_array( $input['week'][ $key ] ?? null ) ? $input['week'][ $key ] : [];
			$opens = self::text( $day['opens'] ?? '' );
			$ends  = self::text( $day['closes'] ?? '' );
			switch ( self::text( $day['state'] ?? '' ) ) {
				case 'open':
					if ( ! PickupSchedule::is_time( $opens ) || ! PickupSchedule::is_time( $ends ) || $opens >= $ends ) {
						/* translators: %s: day of the week. */
						$errors[] = sprintf( __( '%s needs an opening time and a later closing time.', 'cetech-woocommerce-delivery-engine' ), $name );
					}
					$weekly[ $key ] = [ $opens, $ends ];
					break;
				case 'closed':
					$weekly[ $key ] = null;
					break;
				default:
					++$unset;
					if ( '' !== $opens || '' !== $ends ) {
						/* translators: %s: day of the week. */
						$errors[] = sprintf( __( '%s has times but is “Not set”. Choose Open or Closed.', 'cetech-woocommerce-delivery-engine' ), $name );
					}
			}
		}
		if ( $unset > 0 && $unset < 7 ) {
			$errors[] = __( 'Choose Open or Closed for every day of the week, or leave all seven as “Not set”.', 'cetech-woocommerce-delivery-engine' );
		}

		$closures = [];
		foreach ( is_array( $input['closures'] ?? null ) ? $input['closures'] : [] as $row ) {
			$row  = is_array( $row ) ? $row : [];
			$from = self::text( $row['from'] ?? '' );
			$to   = self::text( $row['to'] ?? '' );
			$note = mb_substr( self::text( $row['note'] ?? '' ), 0, 200 );
			if ( '' === $from . $to . $note ) {
				continue;
			}
			$to = '' === $to ? $from : $to;
			if ( ! PickupSchedule::is_date( $from ) || ! PickupSchedule::is_date( $to ) || $from > $to ) {
				$errors[] = __( 'Each closed period needs a first day, and its last day cannot be earlier.', 'cetech-woocommerce-delivery-engine' );
				continue;
			}
			$closures[] = [ 'from' => $from, 'to' => $to, 'note' => $note ];
		}
		usort( $closures, static fn ( array $a, array $b ): int => [ $a['from'], $a['to'] ] <=> [ $b['from'], $b['to'] ] );
		if ( count( $closures ) > PickupSchedule::MAX_CLOSURES ) {
			/* translators: %d: number of rows. */
			$errors[] = sprintf( __( 'Keep at most %d closed periods. Remove past ones.', 'cetech-woocommerce-delivery-engine' ), PickupSchedule::MAX_CLOSURES );
		}

		$numbers = [];
		foreach (
			[
				'daily_capacity'      => [ __( 'Orders per day', 'cetech-woocommerce-delivery-engine' ), 1, PickupSchedule::MAX_CAPACITY ],
				'preparation_days'    => [ __( 'Preparation time', 'cetech-woocommerce-delivery-engine' ), 0, PickupSchedule::MAX_PREPARATION_DAYS ],
				'booking_window_days' => [ __( 'How far ahead', 'cetech-woocommerce-delivery-engine' ), 1, PickupSchedule::SEARCH_DAYS ],
			] as $key => [ $label, $min, $max ]
		) {
			$raw             = self::text( $input[ $key ] ?? '' );
			$value           = '' === $raw ? null : filter_var( $raw, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => $min, 'max_range' => $max ] ] );
			$numbers[ $key ] = false === $value ? null : $value;
			if ( false === $value ) {
				/* translators: 1: field name, 2: smallest number, 3: largest number. */
				$errors[] = sprintf( __( '%1$s must be a whole number from %2$d to %3$d, or empty.', 'cetech-woocommerce-delivery-engine' ), $label, $min, $max );
			}
		}
		if ( null !== $numbers['daily_capacity'] && '' === self::text( $input['preparation_days'] ?? '' ) ) {
			$errors[] = __( 'Fill in the preparation time as well, so each order counts on the right day. Use 0 for same-day collection.', 'cetech-woocommerce-delivery-engine' );
		}

		$zone = self::text( $input['timezone'] ?? '' );
		if ( '' !== $zone && ! in_array( $zone, \DateTimeZone::listIdentifiers(), true ) ) {
			$errors[] = __( 'Choose a time zone from the list.', 'cetech-woocommerce-delivery-engine' );
		}

		return [
			'schedule' => [] !== $errors ? null : new PickupSchedule( $location_id, '' === $zone ? null : $zone, 7 === $unset ? null : $weekly, $closures, $numbers['daily_capacity'], $numbers['preparation_days'], $numbers['booking_window_days'] ),
			'errors'   => array_values( array_unique( $errors ) ),
		];
	}

	/** @return array<string, mixed> The form values of a saved schedule. */
	private static function values( ?PickupSchedule $schedule ): array {
		if ( null === $schedule ) {
			return [];
		}

		return [
			'week'                => null === $schedule->weekly ? [] : array_map( static fn ( ?array $hours ): array => null === $hours ? [ 'state' => 'closed' ] : [ 'state' => 'open', 'opens' => $hours[0], 'closes' => $hours[1] ], $schedule->weekly ),
			'closures'            => $schedule->closures,
			'daily_capacity'      => $schedule->daily_capacity,
			'preparation_days'    => $schedule->preparation_days,
			'booking_window_days' => $schedule->booking_window_days,
			'timezone'            => $schedule->timezone,
		];
	}

	/** @return array<string, string> Keyed by PickupSchedule::DAYS. */
	private static function day_names(): array {
		return array_combine(
			PickupSchedule::DAYS,
			[
				__( 'Monday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Tuesday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Wednesday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Thursday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Friday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Saturday', 'cetech-woocommerce-delivery-engine' ),
				__( 'Sunday', 'cetech-woocommerce-delivery-engine' ),
			]
		);
	}

	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
