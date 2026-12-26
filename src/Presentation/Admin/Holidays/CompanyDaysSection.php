<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Holidays;

use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysConnection;
use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysReader;
use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysStore;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;

/** On the Holidays page of a shop that follows its company: the company's days, and the connection to its ERPNext. */
final class CompanyDaysSection {

	/** Staff read a warning when the days are older than this. */
	public const OLD_AFTER = 172800;

	private const ACTION = 'cetech_de_company_days';

	private \Closure $now;

	/** @param (callable(): int)|null $now Only for tests; Unix time. */
	public function __construct(
		private readonly CompanyDaysConnection $connection,
		private readonly CompanyDaysStore $store,
		private readonly CompanyDaysReader $reader,
		private readonly AdminActionHandler $actions,
		private readonly ConfigurationAuditLogger $audit,
		?callable $now = null
	) {
		$this->now = \Closure::fromCallable( $now ?? time( ... ) );
	}

	public function register(): void {
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
	}

	public function handle_actions(): void {
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, HolidaysPage::CAPABILITY, HolidaysPage::SLUG ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$post = wp_unslash( $_POST );
		$text = static fn ( string $key ): string => is_string( $post[ $key ] ?? null ) ? sanitize_text_field( $post[ $key ] ) : '';
		if ( 'remove' === $text( 'do' ) ) {
			$this->connection->remove();
			$this->store->forget();
			$this->log( 'disconnect' );
			$this->actions->notices()->flash_success( __( 'The shop no longer follows ERPNext. Its own holidays decide alone.', 'cetech-woocommerce-delivery-engine' ) );
			$this->actions->redirect( HolidaysPage::SLUG );
		}
		if ( 'save' === $text( 'do' ) ) {
			$before = $this->connection->address();
			if ( ! $this->connection->save( $text( 'erp_address' ), $text( 'erp_key' ), $text( 'erp_secret' ) ) ) {
				$this->actions->notices()->flash_error( __( 'Not saved. The address must look like https://erp.example.com, with nothing after it. The API key and the API secret are both needed for a new address, and have only letters and numbers.', 'cetech-woocommerce-delivery-engine' ) );
				$this->actions->redirect( HolidaysPage::SLUG );
			}
			if ( $before !== $this->connection->address() || '' !== $text( 'erp_key' ) ) {
				$this->store->accept_any_age();
			}
			$this->log( 'connect' );
		}
		$result = $this->reader->read();
		if ( CompanyDaysReader::OK === $result ) {
			$this->actions->notices()->flash_success( __( 'The days were read from ERPNext. They count for new orders.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->actions->notices()->flash_error( self::explain( $result ) );
		}
		$this->actions->redirect( HolidaysPage::SLUG );
	}

	/** What staff should know beside their own line for a date, or '' when that line decides. */
	public function note( string $date ): string {
		return match ( $this->store->days()?->delivers( $date ) ) {
			true    => __( 'ERPNext keeps this day open, so there are deliveries whatever you choose here.', 'cetech-woocommerce-delivery-engine' ),
			false   => __( 'ERPNext closes this day, so there are no deliveries whatever you choose here.', 'cetech-woocommerce-delivery-engine' ),
			default => '',
		};
	}

	public function render( string $today ): void {
		AdminPageLayout::open_section( __( 'Days from ERPNext', 'cetech-woocommerce-delivery-engine' ), __( 'This shop follows its company. A day that ERPNext closes or keeps open is final here. Your own list above decides all other days. Cut-off times and days of the week are still set in this shop.', 'cetech-woocommerce-delivery-engine' ) );
		if ( $this->connection->exists() ) {
			$this->render_state();
			$this->render_days( $today );
		}
		$this->render_connection();
		AdminPageLayout::close_section();
	}

	private function render_state(): void {
		$result = $this->store->result();
		$read   = $this->store->read_at();
		if ( ! in_array( $result, [ '', CompanyDaysReader::OK ], true ) ) {
			AdminPageLayout::render_info_notice( self::explain( $result ), 'warning' );
		}
		if ( 0 === $read ) {
			AdminPageLayout::render_info_notice( __( 'Nothing has been read from ERPNext yet, so only your own holidays count.', 'cetech-woocommerce-delivery-engine' ), 'warning' );

			return;
		}
		/* translators: %s: date and time */
		$text = sprintf( __( 'Last read on %s. The shop reads every hour, and keeps the last days when ERPNext does not answer.', 'cetech-woocommerce-delivery-engine' ), (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $read ) );
		$old  = ( $this->now )() - $read > self::OLD_AFTER;
		AdminPageLayout::render_info_notice( $text, $old ? 'warning' : 'info' );

		$days = $this->store->days();
		if ( null !== $days && '' !== $days->timezone && ! $this->same_clock( $days->timezone ) ) {
			/* translators: 1: time zone of the company, 2: time zone of the shop */
			AdminPageLayout::render_info_notice( sprintf( __( 'ERPNext uses the time zone %1$s and this shop %2$s, so a day can begin at another moment.', 'cetech-woocommerce-delivery-engine' ), $days->timezone, wp_timezone_string() ), 'warning' );
		}
		if ( true === $days?->countries ) {
			AdminPageLayout::render_info_notice( __( 'ERPNext has other days for some countries. This shop does not read those yet and uses the same days everywhere.', 'cetech-woocommerce-delivery-engine' ), 'warning' );
		}
	}

	/** Now and half a year later, so that summer time counts. A name that PHP doesn't know is not the same. */
	private function same_clock( string $timezone ): bool {
		try {
			$theirs = new \DateTimeZone( $timezone );
		} catch ( \Exception ) {
			return false;
		}
		foreach ( [ 0, 15778800 ] as $later ) {
			$moment = new \DateTimeImmutable( '@' . ( ( $this->now )() + $later ) );
			if ( $theirs->getOffset( $moment ) !== wp_timezone()->getOffset( $moment ) ) {
				return false;
			}
		}

		return true;
	}

	private function render_days( string $today ): void {
		$days = $this->store->days();
		$list = array_filter( ( $days?->open ?? [] ) + ( $days?->closed ?? [] ), static fn ( string $date ): bool => $date >= $today, ARRAY_FILTER_USE_KEY );
		if ( null === $days || [] === $list ) {
			if ( null !== $days ) {
				echo '<p>' . esc_html__( 'ERPNext closes no day and keeps no special day open in the coming weeks.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			}

			return;
		}
		ksort( $list, SORT_STRING );
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table"><thead><tr>';
		foreach ( [ __( 'Date', 'cetech-woocommerce-delivery-engine' ), __( 'Name in ERPNext', 'cetech-woocommerce-delivery-engine' ), __( 'Deliveries', 'cetech-woocommerce-delivery-engine' ) ] as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $list as $date => $name ) {
			echo '<tr><td>' . esc_html( (string) wp_date( get_option( 'date_format', 'Y-m-d' ), (int) strtotime( $date . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) ) ) . '</td><td>' . esc_html( $name ) . '</td><td>' . esc_html( true === $days->delivers( $date ) ? __( 'Deliveries available', 'cetech-woocommerce-delivery-engine' ) : __( 'No deliveries', 'cetech-woocommerce-delivery-engine' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function render_connection(): void {
		$connected = $this->connection->exists();
		if ( $connected ) {
			$this->open_form();
			echo '<p><button type="submit" name="do" value="read" class="button">' . esc_html__( 'Read now', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		}
		echo '<details' . ( $connected ? '' : ' open' ) . '><summary>' . esc_html__( 'Connection to ERPNext', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		$this->open_form();
		foreach ( [
			'erp_address' => [ __( 'Address of ERPNext', 'cetech-woocommerce-delivery-engine' ), 'url', $this->connection->address(), 'https://erp.example.com' ],
			'erp_key'     => [ __( 'API key', 'cetech-woocommerce-delivery-engine' ), 'text', '', '' ],
			'erp_secret'  => [ __( 'API secret', 'cetech-woocommerce-delivery-engine' ), 'password', '', '' ],
		] as $name => [ $label, $type, $value, $example ] ) {
			echo '<p><label for="' . esc_attr( 'cetech-de-' . $name ) . '">' . esc_html( $label ) . '</label><br /><input class="regular-text" type="' . esc_attr( $type ) . '" id="' . esc_attr( 'cetech-de-' . $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $example ) . '" autocomplete="off" /></p>';
		}
		echo '<p class="description">' . esc_html__( 'The people who manage your ERPNext give you an API key and secret for this shop only. They are stored encrypted and never shown again. Leave both empty to keep the saved ones.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><button type="submit" name="do" value="save" class="button">' . esc_html__( 'Save and read', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		if ( $connected ) {
			echo ' <button type="submit" name="do" value="remove" class="button button-link-delete" formnovalidate>' . esc_html__( 'Stop following ERPNext', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		}
		echo '</p></form></details>';
	}

	private function open_form(): void {
		echo '<form method="post"><input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION ) . '" />';
		AdminFormHelper::nonce_field( self::ACTION );
	}

	private function log( string $what ): void {
		$this->audit->log( $what, 'company_days_connection', 0, null, [ 'address' => $this->connection->address() ] );
	}

	private static function explain( string $result ): string {
		$why = match ( $result ) {
			CompanyDaysReader::KEY_LOST    => __( 'The saved API key can’t be used on this site. Enter the key and the secret again.', 'cetech-woocommerce-delivery-engine' ),
			CompanyDaysReader::KEY_REFUSED => __( 'ERPNext refused the API key. It may be wrong or withdrawn.', 'cetech-woocommerce-delivery-engine' ),
			CompanyDaysReader::NOT_ALLOWED => __( 'ERPNext knows the key, but this shop may not read the days yet. Ask the people who manage ERPNext to allow it on the shop’s connection.', 'cetech-woocommerce-delivery-engine' ),
			CompanyDaysReader::NOT_FOUND   => __( 'ERPNext answered, but doesn’t offer the days at this address. Check the address, or ask for the newest version of the Commerce Bridge app.', 'cetech-woocommerce-delivery-engine' ),
			CompanyDaysReader::UNREADABLE  => __( 'ERPNext answered with something this shop can’t read, so it was left out.', 'cetech-woocommerce-delivery-engine' ),
			CompanyDaysReader::NOT_CONNECTED => __( 'Enter the address and the API key of ERPNext first.', 'cetech-woocommerce-delivery-engine' ),
			default                        => __( 'ERPNext did not answer. It must have a public address.', 'cetech-woocommerce-delivery-engine' ),
		};

		return $why . ' ' . __( 'Customers can go on ordering.', 'cetech-woocommerce-delivery-engine' );
	}
}
