<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Holidays;

use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Domain\Holiday\GhanaHolidays;
use CetechDeliveryEngine\Domain\Holiday\Holiday;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;

/** Delivery Engine → Holidays, and the same list as a part of the setup. */
final class HolidaysPage {

	public const SLUG = 'cetech-delivery-engine-holidays';

	public const CAPABILITY = 'manage_delivery_settings';

	/** Step of the setup that shows the list. */
	public const SETUP_STEP = 4;

	private const ACTION = 'cetech_de_save_holidays';

	private const EMPTY_ROWS = 3;

	private \Closure $country;
	private \Closure $today;
	private \Closure $notes;
	private \Closure $areas;

	/**
	 * @param callable(): string                         $country The store's country code.
	 * @param (callable(): string)|null                  $today   Only for tests; Y-m-d in the shop's time zone.
	 * @param (callable(list<string>): array{warnings: list<string>, closed: array<string, string>})|null $notes What staff should know about promised dates, and for each of these dates the date rule that closes it too.
	 * @param (callable(): array<int, string>)|null $areas The Delivery Areas in use, by id.
	 * @param CompanyDaysSection|null $company Only in a shop that follows its company's days.
	 */
	public function __construct(
		private readonly HolidayStore $store,
		private readonly AdminActionHandler $actions,
		private readonly ConfigurationAuditLogger $audit,
		callable $country,
		?callable $notes = null,
		?callable $today = null,
		?callable $areas = null,
		private readonly ?CompanyDaysSection $company = null
	) {
		$this->areas   = \Closure::fromCallable( $areas ?? static fn (): array => [] );
		$this->country = \Closure::fromCallable( $country );
		$this->notes   = \Closure::fromCallable( $notes ?? static fn ( array $dates ): array => [ 'warnings' => [], 'closed' => [] ] );
		$this->today   = \Closure::fromCallable( $today ?? static fn (): string => (string) wp_date( 'Y-m-d' ) );
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
	}

	public function add_menu(): void {
		if ( AdminPageAccess::current_user_is_restricted() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$parent = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title  = __( 'Holidays', 'cetech-woocommerce-delivery-engine' );
		add_submenu_page( $parent, $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
	}

	public static function url(): string {
		return add_query_arg( [ 'page' => self::SLUG ], admin_url( 'admin.php' ) );
	}

	public function handle_actions(): void {
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, self::CAPABILITY, self::SLUG ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$post  = wp_unslash( $_POST );
		$setup = '1' === ( $post['in_setup'] ?? '' );
		$rows  = self::typed_rows( $post );
		$read  = self::read( $rows );
		if ( is_string( $read ) ) {
			$this->refuse( $read, $rows, $setup );
		}
		$before   = $this->store->all();
		$oldest   = ( new \DateTimeImmutable( ( $this->today )(), new \DateTimeZone( 'UTC' ) ) )->modify( '-' . HolidayStore::KEEP_DAYS . ' days' )->format( 'Y-m-d' );
		$today    = ( $this->today )();
		$past     = array_filter( $before, static fn ( Holiday $holiday ): bool => $holiday->date < $today && $holiday->date >= $oldest );
		$holidays = [ ...$past, ...$read ];
		if ( count( $holidays ) > HolidayStore::MAX ) {
			/* translators: %d: highest number of holidays */
			$this->refuse( sprintf( __( 'The list can hold at most %d holidays.', 'cetech-woocommerce-delivery-engine' ), HolidayStore::MAX ), $rows, $setup );
		}
		if ( ! $this->store->replace( array_values( $holidays ), absint( $post['revision'] ?? 0 ) ) ) {
			$this->refuse( __( 'Not saved: someone else changed the holidays while you had them open. Your changes are below. Compare them with the list and save again.', 'cetech-woocommerce-delivery-engine' ), $rows, $setup );
		}
		$to_rows = static fn ( array $list ): array => [ 'holidays' => array_values( array_map( static fn ( Holiday $holiday ): array => $holiday->to_array(), $list ) ) ];
		$this->audit->log( 'update', 'holidays', 0, $to_rows( $before ), $to_rows( $this->store->all() ) );
		$this->actions->notices()->flash_success( __( 'The holidays were saved. They count for new orders. Dates already promised to customers stay the same.', 'cetech-woocommerce-delivery-engine' ) );
		$this->back( $setup );
	}

	/**
	 * @param list<array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>}> $rows
	 */
	private function refuse( string $why, array $rows, bool $setup ): never {
		set_transient( self::draft_name(), $rows, 60 );
		$this->actions->notices()->flash_error( $why );
		$this->back( $setup );
	}

	private function back( bool $setup ): never {
		$setup ? $this->actions->redirect( SetupWizardPage::SLUG, [ 'step' => self::SETUP_STEP ] ) : $this->actions->redirect( self::SLUG );
	}

	private static function draft_name(): string {
		return 'cetech_de_admin_draft_holidays_' . get_current_user_id();
	}

	/**
	 * @param array<mixed> $post
	 * @return list<array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>}>
	 */
	private static function typed_rows( array $post ): array {
		$rows = [];
		foreach ( array_slice( is_array( $post['holidays'] ?? null ) ? array_values( $post['holidays'] ) : [], 0, 2 * HolidayStore::MAX ) as $row ) {
			$text   = static fn ( string $key ): string => is_array( $row ) && is_string( $row[ $key ] ?? null ) ? trim( sanitize_text_field( $row[ $key ] ) ) : '';
			$areas  = [];
			foreach ( is_array( $row ) && is_array( $row['areas'] ?? null ) ? $row['areas'] : [] as $area ) {
				if ( is_array( $area ) && is_string( $area['area'] ?? null ) && is_string( $area['deliveries'] ?? null ) && ( absint( $area['area'] ) > 0 || '' !== $area['deliveries'] ) ) {
					$areas[] = [ 'area' => absint( $area['area'] ) > 0 ? (string) absint( $area['area'] ) : '', 'deliveries' => sanitize_key( $area['deliveries'] ) ];
				}
			}
			$rows[] = [ 'date' => $text( 'date' ), 'name' => $text( 'name' ), 'deliveries' => $text( 'deliveries' ), 'pickup' => $text( 'pickup' ), 'remove' => $text( 'remove' ), 'areas' => $areas ];
		}

		return $rows;
	}

	/**
	 * @param list<array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>}> $rows
	 * @return list<Holiday>|string The holidays, or what is wrong with what was typed.
	 */
	public static function read( array $rows ): array|string {
		$holidays = [];
		foreach ( $rows as $row ) {
			if ( '1' === $row['remove'] || ( '' === $row['date'] && '' === $row['name'] ) ) {
				continue;
			}
			$areas = [];
			foreach ( $row['areas'] ?? [] as $area ) {
				if ( '' === $area['area'] ) {
					/* translators: %s: name of a holiday */
					return sprintf( __( 'Nothing was saved. Choose the Delivery Area that is different on %s.', 'cetech-woocommerce-delivery-engine' ), '' === $row['name'] ? $row['date'] : $row['name'] );
				}
				if ( in_array( $area['deliveries'], [ 'yes', 'no' ], true ) ) {
					$areas[ (int) $area['area'] ] = 'yes' === $area['deliveries'];
				}
			}
			try {
				$holiday = new Holiday( $row['date'], $row['name'], match ( $row['deliveries'] ) { 'yes' => true, 'no' => false, default => null }, 'closed' === $row['pickup'], $areas );
			} catch ( \InvalidArgumentException ) {
				return '' === $row['name']
					/* translators: %s: date */
					? sprintf( __( 'Nothing was saved. Type a name for the holiday on %s.', 'cetech-woocommerce-delivery-engine' ), $row['date'] )
					/* translators: 1: name of a holiday, 2: highest number of characters */
					: sprintf( __( 'Nothing was saved. Check “%1$s”: it needs a real date and a name of at most %2$d characters.', 'cetech-woocommerce-delivery-engine' ), $row['name'], Holiday::NAME_MAX );
			}
			if ( isset( $holidays[ $holiday->date ] ) ) {
				/* translators: 1 and 2: names of holidays */
				return sprintf( __( 'Nothing was saved. “%1$s” and “%2$s” are on the same date. Keep one of them.', 'cetech-woocommerce-delivery-engine' ), $holidays[ $holiday->date ]->name, $holiday->name );
			}
			$holidays[ $holiday->date ] = $holiday;
		}

		return array_values( $holidays );
	}

	public function render(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );
		AdminPageLayout::open_page( 'cetech-de-holidays-admin' );
		$this->actions->notices()->render_notices();
		AdminPageLayout::render_page_header( __( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ), __( 'Holidays', 'cetech-woocommerce-delivery-engine' ), self::explanation() );
		AdminPageLayout::open_section( __( 'Coming holidays', 'cetech-woocommerce-delivery-engine' ) );
		$this->render_form( false );
		AdminPageLayout::close_section();
		$this->company?->render( ( $this->today )() );
		$this->render_past();
		AdminPageLayout::close_page();
	}

	/** The same list inside the setup. */
	public function render_in_setup(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="cetech-de-form-panel" id="cetech-de-holidays"><h2>' . esc_html__( 'Holidays', 'cetech-woocommerce-delivery-engine' ) . '</h2><p>' . esc_html( self::explanation() ) . ' ' . esc_html__( 'You can add more later under Delivery Engine → Holidays.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$this->render_form( true );
		echo '</div>';
	}

	private static function explanation(): string {
		return __( 'Say for each holiday whether you deliver that day. On a day without deliveries, the promised date moves to the next delivery day.', 'cetech-woocommerce-delivery-engine' );
	}

	private function render_form( bool $setup ): void {
		$today = ( $this->today )();
		$draft = get_transient( self::draft_name() );
		if ( is_array( $draft ) ) {
			delete_transient( self::draft_name() );
			$rows = $draft;
		} else {
			$rows = [];
			foreach ( $this->store->all() as $holiday ) {
				if ( $holiday->date >= $today ) {
					$rows[] = [ 'date' => $holiday->date, 'name' => $holiday->name, 'deliveries' => match ( $holiday->deliveries ) { true => 'yes', false => 'no', null => '' }, 'pickup' => $holiday->closes_pickup ? 'closed' : '', 'remove' => '', 'areas' => array_map( static fn ( int $area, bool $delivers ): array => [ 'area' => (string) $area, 'deliveries' => $delivers ? 'yes' : 'no' ], array_keys( $holiday->areas ), $holiday->areas ) ];
				}
			}
			$open = count( array_keys( array_column( $rows, 'deliveries' ), '', true ) );
			if ( $open > 0 ) {
				/* translators: %d: number of holidays */
				AdminPageLayout::render_info_notice( sprintf( _n( '%d holiday still needs your choice. Until then there are no deliveries that day.', '%d holidays still need your choice. Until then there are no deliveries on those days.', $open, 'cetech-woocommerce-delivery-engine' ), $open ), 'warning' );
			}
			$rows = $this->with_suggestions( $rows, $today );
		}

		$areas = ( $this->areas )();
		$notes = ( $this->notes )( array_values( array_filter( array_column( $rows, 'date' ) ) ) );
		foreach ( $notes['warnings'] as $warning ) {
			AdminPageLayout::render_info_notice( $warning, 'warning' );
		}
		$this->render_suggestion_link( $setup );

		echo '<form method="post"><input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $this->store->revision() ) . '" />';
		echo $setup ? '<input type="hidden" name="in_setup" value="1" />' : '';
		AdminFormHelper::nonce_field( self::ACTION );
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table"><thead><tr>';
		foreach ( [ __( 'Date', 'cetech-woocommerce-delivery-engine' ), __( 'Holiday', 'cetech-woocommerce-delivery-engine' ), __( 'Deliveries', 'cetech-woocommerce-delivery-engine' ), __( 'Pickup', 'cetech-woocommerce-delivery-engine' ), __( 'Remove', 'cetech-woocommerce-delivery-engine' ) ] as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( [ ...$rows, ...array_fill( 0, self::EMPTY_ROWS, [ 'date' => '', 'name' => '', 'deliveries' => '', 'pickup' => '', 'remove' => '', 'areas' => [] ] ) ] as $index => $row ) {
			self::render_row( $index, $row, $notes['closed'][ $row['date'] ] ?? '', $areas, $this->company?->note( $row['date'] ) ?? '' );
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'Until you choose, a holiday counts as a day without deliveries. “Closed” under Pickup counts at Pickup Locations with opening hours or preparation days. A holiday that comes back next year is a new line, so you choose again.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><button type="submit" class="button ' . ( $setup ? 'button-secondary' : 'button-primary' ) . '">' . esc_html__( 'Save holidays', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
	}

	/**
	 * @param array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>} $row
	 * @param array<int, string> $areas
	 */
	private static function render_row( int $index, array $row, string $closed_by_rule, array $areas, string $company_note ): void {
		$name  = static fn ( string $key ): string => 'holidays[' . $index . '][' . $key . ']';
		$label = static fn ( string $text ): string => ' aria-label="' . esc_attr( '' === $row['name'] ? $text : $text . ': ' . $row['name'] ) . '"';
		echo '<tr><td><input type="date" name="' . esc_attr( $name( 'date' ) ) . '" value="' . esc_attr( $row['date'] ) . '"' . $label( __( 'Date', 'cetech-woocommerce-delivery-engine' ) ) . ' /></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo '<td><input type="text" name="' . esc_attr( $name( 'name' ) ) . '" maxlength="' . esc_attr( (string) Holiday::NAME_MAX ) . '" value="' . esc_attr( $row['name'] ) . '"' . $label( __( 'Holiday', 'cetech-woocommerce-delivery-engine' ) ) . ' /></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		$choices = [
			'deliveries' => [ '' => __( 'Not chosen yet (no deliveries)', 'cetech-woocommerce-delivery-engine' ), 'no' => __( 'No deliveries', 'cetech-woocommerce-delivery-engine' ), 'yes' => __( 'Deliveries available', 'cetech-woocommerce-delivery-engine' ) ],
			'pickup'     => [ '' => __( 'As usual', 'cetech-woocommerce-delivery-engine' ), 'closed' => __( 'Closed', 'cetech-woocommerce-delivery-engine' ) ],
		];
		$titles = [ 'deliveries' => __( 'Deliveries', 'cetech-woocommerce-delivery-engine' ), 'pickup' => __( 'Pickup', 'cetech-woocommerce-delivery-engine' ) ];
		foreach ( $choices as $key => $options ) {
			echo '<td><select name="' . esc_attr( $name( $key ) ) . '"' . $label( $titles[ $key ] ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
			foreach ( $options as $value => $text ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $row[ $key ], $value, false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select>';
			if ( 'deliveries' === $key && '' !== $company_note ) {
				echo '<p class="description"><strong>' . esc_html( $company_note ) . '</strong></p>';
			} elseif ( 'deliveries' === $key && 'yes' === $row['deliveries'] && '' !== $closed_by_rule ) {
				/* translators: %s: name of a date rule */
				echo '<p class="description"><strong>' . esc_html( sprintf( __( 'Still no deliveries: the date rule “%s” closes this day too. Remove it there.', 'cetech-woocommerce-delivery-engine' ), $closed_by_rule ) ) . '</strong></p>';
			}
			if ( 'deliveries' === $key ) {
				self::render_areas( $name( 'areas' ), $row, $areas );
			}
			echo '</td>';
		}
		echo '<td><input type="checkbox" name="' . esc_attr( $name( 'remove' ) ) . '" value="1"' . checked( $row['remove'], '1', false ) . $label( __( 'Remove', 'cetech-woocommerce-delivery-engine' ) ) . ' /></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
	}

	/**
	 * The areas with a choice of their own, and room for one more. An area that is no longer in use stays visible, so nothing is lost by saving.
	 *
	 * @param array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>} $row
	 * @param array<int, string> $areas
	 */
	private static function render_areas( string $field, array $row, array $areas ): void {
		$own = $row['areas'] ?? [];
		if ( [] === $own && ( [] === $areas || '' === $row['date'] ) ) {
			return;
		}
		echo '<details' . ( [] === $own ? '' : ' open' ) . '><summary>' . esc_html__( 'Different for some Delivery Areas', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		foreach ( in_array( '', array_column( $own, 'area' ), true ) ? $own : [ ...$own, [ 'area' => '', 'deliveries' => '' ] ] as $place => $choice ) {
			$names = [ '' => __( 'Choose an area', 'cetech-woocommerce-delivery-engine' ) ] + $areas;
			if ( '' !== $choice['area'] && ! isset( $names[ (int) $choice['area'] ] ) ) {
				/* translators: %s: number of a Delivery Area */
				$names[ (int) $choice['area'] ] = sprintf( __( 'Area %s (not in use)', 'cetech-woocommerce-delivery-engine' ), $choice['area'] );
			}
			$lists = [
				'area'       => [ __( 'Delivery Area', 'cetech-woocommerce-delivery-engine' ), $names ],
				'deliveries' => [ __( 'Deliveries in this area', 'cetech-woocommerce-delivery-engine' ), [ '' => __( 'As above', 'cetech-woocommerce-delivery-engine' ), 'no' => __( 'No deliveries', 'cetech-woocommerce-delivery-engine' ), 'yes' => __( 'Deliveries available', 'cetech-woocommerce-delivery-engine' ) ] ],
			];
			echo '<p>';
			foreach ( $lists as $key => [ $title, $options ] ) {
				echo '<select name="' . esc_attr( $field . '[' . $place . '][' . $key . ']' ) . '" aria-label="' . esc_attr( $title . ': ' . $row['name'] ) . '">';
				foreach ( $options as $value => $text ) {
					echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $choice[ $key ], (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
				}
				echo '</select> ';
			}
			echo '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Areas without a choice of their own follow the choice above. Save to add another area.', 'cetech-woocommerce-delivery-engine' ) . '</p></details>';
	}

	private function render_suggestion_link( bool $setup ): void {
		if ( GhanaHolidays::COUNTRY !== ( $this->country )() ) {
			return;
		}
		$url = add_query_arg( [ 'page' => $setup ? SetupWizardPage::SLUG : self::SLUG, 'suggest_holidays' => '1' ] + ( $setup ? [ 'step' => (string) self::SETUP_STEP ] : [] ), admin_url( 'admin.php' ) ) . ( $setup ? '#cetech-de-holidays' : '' );
		if ( self::suggesting() ) {
			AdminPageLayout::render_info_notice( __( 'Ghana’s public holidays of the next 12 months are filled in below. Nothing is saved yet. Check the dates, choose for each day, then save. The government can move a holiday to a Friday or Monday, and announces Eid-ul-Fitr, Shaqq Day and Eid-ul-Adha each year: add those yourself.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Fill in Ghana’s public holidays', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
	}

	private static function suggesting(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fills in the form only, saves nothing.
		return isset( $_GET['suggest_holidays'] );
	}

	/**
	 * @param list<array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>}> $rows
	 * @return list<array{date: string, name: string, deliveries: string, pickup: string, remove: string, areas: list<array{area: string, deliveries: string}>}>
	 */
	private function with_suggestions( array $rows, string $today ): array {
		if ( ! self::suggesting() || GhanaHolidays::COUNTRY !== ( $this->country )() ) {
			return $rows;
		}
		$last = ( new \DateTimeImmutable( $today, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 year -1 day' )->format( 'Y-m-d' );
		$new  = array_diff_key( GhanaHolidays::between( $today, $last ), array_flip( array_column( $rows, 'date' ) ) );
		foreach ( $new as $date => $name ) {
			$rows[] = [ 'date' => $date, 'name' => $name, 'deliveries' => '', 'pickup' => '', 'remove' => '', 'areas' => [] ];
		}
		usort( $rows, static fn ( array $a, array $b ): int => strcmp( $a['date'], $b['date'] ) );

		return $rows;
	}

	private function render_past(): void {
		$today = ( $this->today )();
		$past  = array_filter( $this->store->all(), static fn ( Holiday $holiday ): bool => $holiday->date < $today );
		if ( [] === $past ) {
			return;
		}
		echo '<details><summary>' . esc_html__( 'Past holidays', 'cetech-woocommerce-delivery-engine' ) . '</summary><ul>';
		foreach ( array_reverse( $past ) as $holiday ) {
			echo '<li>' . esc_html( wp_date( get_option( 'date_format', 'Y-m-d' ), (int) strtotime( $holiday->date . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) ) . ' – ' . $holiday->name . ' – ' . ( true === $holiday->deliveries ? __( 'Deliveries available', 'cetech-woocommerce-delivery-engine' ) : __( 'No deliveries', 'cetech-woocommerce-delivery-engine' ) ) ) . '</li>';
		}
		echo '</ul></details>';
	}
}
