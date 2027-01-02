<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\ProductMessages;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageTexts;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageWait;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;

/** Delivery Engine → Product Messages: the messages, when and where they show, and on which products. */
final class ProductMessagesPage {

	public const SLUG = 'cetech-delivery-engine-product-messages';

	public const CAPABILITY = 'manage_product_delivery_rules';

	private const ACTION = 'cetech_de_product_messages';

	private const NEW = 'new';

	public function __construct(
		private readonly ProductMessageStore $store,
		private readonly ProductMessages $messages,
		private readonly AdminActionHandler $actions,
		private readonly ConfigurationAuditLogger $audit,
		private readonly bool $lists_are_on = false
	) {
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
		$title  = __( 'Product Messages', 'cetech-woocommerce-delivery-engine' );
		add_submenu_page( $parent, $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
	}

	public static function url( string $id = '' ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + ( '' === $id ? [] : [ 'message' => $id ] ), admin_url( 'admin.php' ) );
	}

	public function handle_actions(): void {
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, self::CAPABILITY, self::SLUG ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$post = wp_unslash( $_POST );
		$id   = self::text( $post, 'message_id' );
		$old  = '' === $id ? null : $this->store->find( $id );
		if ( '' !== $id && null === $old ) {
			$this->answer( false, __( 'That message no longer exists.', 'cetech-woocommerce-delivery-engine' ) );
		}
		if ( 'delete' === self::text( $post, 'do' ) && null !== $old ) {
			$done = $this->store->delete( $old->id );
			if ( $done ) {
				$this->audit->log( 'delete', 'product_message', 0, $old->to_array(), null );
			}
			$this->answer( $done, $done ? __( 'The message was deleted. Orders keep the messages they were placed with.', 'cetech-woocommerce-delivery-engine' ) : __( 'The message was not deleted. Please try again.', 'cetech-woocommerce-delivery-engine' ) );
		}
		$this->save( $post, $old );
	}

	/** @param array<string, mixed> $post */
	private function save( array $post, ?ProductMessage $old ): never {
		$read = self::read( $post, $old );
		if ( is_string( $read ) ) {
			set_transient( self::draft_name(), array_diff_key( $post, [ 'cetech_de_nonce' => 1 ] ), 60 );
			$this->answer( false, $read, $old->id ?? self::NEW );
		}
		if ( ! $this->store->save( $read ) ) {
			$this->answer( false, null === $old && $this->store->is_full()
				/* translators: %d: highest number of messages */
				? sprintf( __( 'There can be at most %d messages. Delete one you no longer need.', 'cetech-woocommerce-delivery-engine' ), ProductMessageStore::MAX )
				: __( 'Not saved: someone else changed this message while you had it open. Check it and save again.', 'cetech-woocommerce-delivery-engine' ), $old->id ?? '' );
		}
		$this->audit->log( null === $old ? 'create' : 'update', 'product_message', 0, $old?->to_array(), $read->to_array() );
		$this->answer( true, __( 'The message was saved.', 'cetech-woocommerce-delivery-engine' ) );
	}

	/**
	 * @param array<string, mixed> $post
	 *
	 * @return ProductMessage|string The message, or what is wrong with what was typed.
	 */
	public static function read( array $post, ?ProductMessage $old ): ProductMessage|string {
		$kind = ProductMessageKind::tryFrom( self::text( $post, 'kind' ) );
		if ( null === $kind ) {
			return __( 'Choose what the message is about.', 'cetech-woocommerce-delivery-engine' );
		}
		$text = sanitize_text_field( self::text( $post, 'text' ) );
		if ( mb_strlen( $text ) > ProductMessage::TEXT_MAX ) {
			/* translators: %d: number of characters */
			return sprintf( __( 'Keep the message under %d characters.', 'cetech-woocommerce-delivery-engine' ), ProductMessage::TEXT_MAX + 1 );
		}
		if ( '' === $text && ! $kind->needs_wait() ) {
			return __( 'Type the message.', 'cetech-woocommerce-delivery-engine' );
		}
		try {
			$wait = match ( self::text( $post, 'wait' ) ) {
				'between' => ProductMessageWait::between( absint( self::text( $post, 'wait_min' ) ), max( absint( self::text( $post, 'wait_min' ) ), absint( self::text( $post, 'wait_max' ) ) ), self::text( $post, 'wait_unit' ) ),
				'from'    => ProductMessageWait::available_from( self::text( $post, 'wait_from' ) ),
				default   => null,
			};
		} catch ( \InvalidArgumentException ) {
			return __( 'Fill in the waiting time: a number of days or weeks, or a date.', 'cetech-woocommerce-delivery-engine' );
		}
		if ( null === $wait && $kind->needs_wait() ) {
			return __( 'Say how long the customer waits. This kind of message needs it.', 'cetech-woocommerce-delivery-engine' );
		}
		$starts = self::time( self::text( $post, 'starts_at' ) );
		$ends   = self::time( self::text( $post, 'ends_at' ) );
		if ( false === $starts || false === $ends ) {
			return __( 'Check the start and end: use a date and a time.', 'cetech-woocommerce-delivery-engine' );
		}
		if ( null !== $starts && null !== $ends && $ends <= $starts ) {
			return __( 'The end must be after the start.', 'cetech-woocommerce-delivery-engine' );
		}
		$places = array_values( array_intersect( ProductMessage::PLACES, self::texts( $post, 'places' ) ) );
		if ( [] === $places ) {
			return __( 'Tick at least one place where customers see the message.', 'cetech-woocommerce-delivery-engine' );
		}
		$automatic = 'automatic' === self::text( $post, 'products' );

		return new ProductMessage(
			$old->id ?? ProductMessageStore::new_id(),
			null === $old ? 1 : absint( self::text( $post, 'version' ) ) + 1,
			$kind,
			$text,
			$wait,
			'1' === self::text( $post, 'active' ),
			$starts,
			$ends,
			$places,
			$automatic,
			$automatic ? array_values( array_intersect( array_map( static fn ( object $profile ): string => $profile->availability, FulfilmentProfileRegistry::all() ), self::texts( $post, 'types' ) ) ) : [],
			$automatic ? array_values( array_unique( array_filter( array_map( 'absint', self::texts( $post, 'categories' ) ) ) ) ) : [],
			$automatic ? array_values( array_intersect( ProductMessage::STOCK, self::texts( $post, 'stock' ) ) ) : []
		);
	}

	/** Unix time of what was typed in the shop's time zone, null when empty, false when it can't be read. */
	private static function time( string $typed ): int|false|null {
		if ( '' === $typed ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', substr( $typed, 0, 16 ), wp_timezone() );

		return false === $time ? false : $time->getTimestamp();
	}

	private function answer( bool $good, string $text, string $id = '' ): never {
		$good ? $this->actions->notices()->flash_success( $text ) : $this->actions->notices()->flash_error( $text );
		$this->actions->redirect( self::SLUG, '' === $id ? [] : [ 'message' => $id ] );
	}

	private static function draft_name(): string {
		return 'cetech_de_admin_draft_messages_' . get_current_user_id();
	}

	public function render(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what to show.
		$id      = isset( $_GET['message'] ) ? sanitize_key( wp_unslash( (string) $_GET['message'] ) ) : '';
		$message = $this->store->find( $id );
		AdminPageLayout::open_page( 'cetech-de-product-messages-admin' );
		$this->actions->notices()->render_notices();
		self::NEW === $id || null !== $message ? $this->render_form( $message ) : $this->render_list();
		AdminPageLayout::close_page();
	}

	private function render_list(): void {
		$messages = $this->store->all();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Product Messages', 'cetech-woocommerce-delivery-engine' ),
			__( 'Short messages that customers see with a product, such as “Pre-order – Ready in 2 to 3 weeks”. They inform only: prices, stock and delivery do not change.', 'cetech-woocommerce-delivery-engine' ),
			$this->store->is_full() ? null : [ 'label' => __( 'Add a message', 'cetech-woocommerce-delivery-engine' ), 'url' => self::url( self::NEW ) ]
		);
		if ( [] === $messages ) {
			AdminPageLayout::render_empty_state( __( 'No messages yet', 'cetech-woocommerce-delivery-engine' ), __( 'Customers see nothing until you add one.', 'cetech-woocommerce-delivery-engine' ), __( 'Add a message', 'cetech-woocommerce-delivery-engine' ), self::url( self::NEW ) );

			return;
		}
		/* translators: %d: highest number of messages on one product */
		$limit = sprintf( __( 'A product shows at most %d, in this order.', 'cetech-woocommerce-delivery-engine' ), ProductMessages::MAX_SHOWN );
		AdminPageLayout::open_section( __( 'Your messages', 'cetech-woocommerce-delivery-engine' ), $limit );
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table"><thead><tr>';
		foreach ( [ __( 'Message', 'cetech-woocommerce-delivery-engine' ), __( 'State', 'cetech-woocommerce-delivery-engine' ), __( 'Products', 'cetech-woocommerce-delivery-engine' ), __( 'Where', 'cetech-woocommerce-delivery-engine' ) ] as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $messages as $message ) {
			$places = array_intersect_key( self::places(), array_flip( $message->places ) );
			echo '<tr><td><a href="' . esc_url( self::url( $message->id ) ) . '"><strong>' . esc_html( ProductMessageTexts::line( '' === $message->text ? ProductMessageTexts::standard( $message->kind ) : $message->text, ProductMessageTexts::wait( $message->wait ) ) ) . '</strong></a></td>';
			echo '<td>' . esc_html( $this->state( $message ) ) . '</td><td>' . esc_html( self::products( $message ) ) . '</td><td>' . esc_html( implode( ', ', $places ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( in_array( ProductMessage::ON_LISTS, array_merge( ...array_values( array_map( static fn ( ProductMessage $message ): array => $message->places, $messages ) ) ), true ) ) {
			$this->say_when_lists_are_off();
		}
		AdminPageLayout::close_section();
	}

	public function state( ProductMessage $message ): string {
		if ( ! $message->active ) {
			return __( 'Off', 'cetech-woocommerce-delivery-engine' );
		}
		$ends = ProductMessages::ends_at( $message );
		if ( $this->messages->is_shown_now( $message ) ) {
			return null === $ends
				? __( 'On', 'cetech-woocommerce-delivery-engine' )
				/* translators: %s: date and time */
				: sprintf( __( 'On until %s', 'cetech-woocommerce-delivery-engine' ), self::date( $ends ) );
		}

		return null !== $ends && $ends <= time() || null === $message->starts_at
			? __( 'Ended', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: date and time */
			: sprintf( __( 'Starts %s', 'cetech-woocommerce-delivery-engine' ), self::date( $message->starts_at ) );
	}

	private static function date( int $time ): string {
		return (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $time );
	}

	private static function products( ProductMessage $message ): string {
		if ( ! $message->automatic ) {
			return __( 'Only where you choose it', 'cetech-woocommerce-delivery-engine' );
		}
		$parts = array_filter( [
			implode( ' / ', array_intersect_key( self::types(), array_flip( $message->types ) ) ),
			implode( ' / ', array_intersect_key( self::stock(), array_flip( $message->stock ) ) ),
			implode( ' / ', array_intersect_key( [] === $message->categories ? [] : self::categories(), array_flip( $message->categories ) ) ),
		] );

		return [] === $parts ? __( 'All products', 'cetech-woocommerce-delivery-engine' ) : implode( ', ', $parts );
	}

	private function render_form( ?ProductMessage $message ): void {
		$values = $this->form_values( $message );
		$text   = static fn ( string $key ): string => self::text( $values, $key );
		AdminPageLayout::render_page_header(
			__( 'Product Messages', 'cetech-woocommerce-delivery-engine' ),
			null === $message ? __( 'Add a message', 'cetech-woocommerce-delivery-engine' ) : __( 'Change a message', 'cetech-woocommerce-delivery-engine' ),
			__( 'Say only what is true for every product the message is shown on.', 'cetech-woocommerce-delivery-engine' ),
			null,
			[ 'label' => __( 'All messages', 'cetech-woocommerce-delivery-engine' ), 'url' => self::url() ]
		);
		$this->open_form( 'save', $message );
		AdminPageLayout::open_section( __( 'The message', 'cetech-woocommerce-delivery-engine' ) );
		echo '<table class="form-table" role="presentation">';
		$kinds = [];
		foreach ( ProductMessageKind::cases() as $kind ) {
			$kinds[ $kind->value ] = $kind->needs_wait() ? ProductMessageTexts::standard( $kind ) : ( ProductMessageKind::GoodNews === $kind ? __( 'Good news, in your own words', 'cetech-woocommerce-delivery-engine' ) : __( 'Something to know, in your own words', 'cetech-woocommerce-delivery-engine' ) );
		}
		AdminFormHelper::select_field( 'kind', __( 'About', 'cetech-woocommerce-delivery-engine' ), $kinds, $text( 'kind' ) );
		self::row( 'cetech-de-message-text', __( 'Text', 'cetech-woocommerce-delivery-engine' ), '<input type="text" class="regular-text" id="cetech-de-message-text" name="text" maxlength="' . ProductMessage::TEXT_MAX . '" value="' . esc_attr( $text( 'text' ) ) . '" aria-describedby="cetech-de-message-text-help" />', 'cetech-de-message-text-help', __( 'Leave it empty to use the words above, which French customers then read in French. Good news and something to know need your own text.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Waiting time', 'cetech-woocommerce-delivery-engine' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Waiting time', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p>' . self::radio( 'wait', 'between', $text( 'wait' ), __( 'Ready in', 'cetech-woocommerce-delivery-engine' ) ) . ' ' . self::number( 'wait_min', $text( 'wait_min' ), __( 'At least', 'cetech-woocommerce-delivery-engine' ) ) . ' – ' . self::number( 'wait_max', $text( 'wait_max' ), __( 'At most', 'cetech-woocommerce-delivery-engine' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo ' <select name="wait_unit" aria-label="' . esc_attr__( 'Days or weeks', 'cetech-woocommerce-delivery-engine' ) . '">';
		foreach ( [ ProductMessageWait::DAYS => __( 'days', 'cetech-woocommerce-delivery-engine' ), ProductMessageWait::WEEKS => __( 'weeks', 'cetech-woocommerce-delivery-engine' ) ] as $unit => $label ) {
			echo '<option value="' . esc_attr( $unit ) . '"' . selected( $text( 'wait_unit' ), $unit, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p>' . self::radio( 'wait', 'from', $text( 'wait' ), __( 'Available from', 'cetech-woocommerce-delivery-engine' ) ) . ' <input type="date" name="wait_from" aria-label="' . esc_attr__( 'Available from', 'cetech-woocommerce-delivery-engine' ) . '" value="' . esc_attr( $text( 'wait_from' ) ) . '" /></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo '<p>' . self::radio( 'wait', 'none', $text( 'wait' ), __( 'No waiting time (only for good news and something to know)', 'cetech-woocommerce-delivery-engine' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo '</fieldset><p class="description">' . esc_html__( 'A message with a date stops by itself at the start of that day. The delivery estimate and price stay as they are, so check that they agree.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr></table>';
		AdminPageLayout::close_section();

		AdminPageLayout::open_section( __( 'When', 'cetech-woocommerce-delivery-engine' ) );
		echo '<table class="form-table" role="presentation">';
		self::row( '', __( 'On', 'cetech-woocommerce-delivery-engine' ), self::tick( 'active', '1', '1' === $text( 'active' ), __( 'Show this message', 'cetech-woocommerce-delivery-engine' ) ) );
		/* translators: %s: time zone such as Africa/Accra */
		$zone = sprintf( __( 'Leave it empty for no limit. Time zone of the shop: %s.', 'cetech-woocommerce-delivery-engine' ), wp_timezone_string() );
		self::row( 'cetech-de-message-start', __( 'From', 'cetech-woocommerce-delivery-engine' ), '<input type="datetime-local" id="cetech-de-message-start" name="starts_at" value="' . esc_attr( $text( 'starts_at' ) ) . '" aria-describedby="cetech-de-message-start-help" />', 'cetech-de-message-start-help', $zone );
		self::row( 'cetech-de-message-end', __( 'Until', 'cetech-woocommerce-delivery-engine' ), '<input type="datetime-local" id="cetech-de-message-end" name="ends_at" value="' . esc_attr( $text( 'ends_at' ) ) . '" aria-describedby="cetech-de-message-end-help" />', 'cetech-de-message-end-help', $zone );
		echo '</table>';
		AdminPageLayout::close_section();

		AdminPageLayout::open_section( __( 'Where', 'cetech-woocommerce-delivery-engine' ) );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Where', 'cetech-woocommerce-delivery-engine' ) . '</legend>' . self::ticks( 'places', self::places(), self::texts( $values, 'places' ) ) . '</fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo '<p class="description">' . esc_html__( 'Every new order keeps its messages for staff, also when customers don’t see them there.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$this->say_when_lists_are_off();
		AdminPageLayout::close_section();

		AdminPageLayout::open_section( __( 'Products', 'cetech-woocommerce-delivery-engine' ) );
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Products', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p>' . self::radio( 'products', 'chosen', $text( 'products' ), __( 'Only products where I choose it, on the product’s own page', 'cetech-woocommerce-delivery-engine' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		echo '<p>' . self::radio( 'products', 'automatic', $text( 'products' ), __( 'Every product that fits all of these. Tick nothing in a group to leave it open:', 'cetech-woocommerce-delivery-engine' ) ) . '</p></fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		foreach ( [
			[ 'types', __( 'Availability type, from your delivery settings', 'cetech-woocommerce-delivery-engine' ), self::types() ],
			[ 'stock', __( 'Stock', 'cetech-woocommerce-delivery-engine' ), self::stock() ],
			[ 'categories', __( 'Category, with its subcategories', 'cetech-woocommerce-delivery-engine' ), self::categories() ],
		] as [ $name, $legend, $options ] ) {
			echo '<fieldset style="margin:0 0 1em 1.8em;max-height:16em;overflow:auto"><legend><strong>' . esc_html( $legend ) . '</strong></legend>' . self::ticks( $name, $options, self::texts( $values, $name ) ) . '</fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made.
		}
		echo '<p class="description">' . esc_html__( 'A single product can add messages, use only its own, or show none.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		AdminPageLayout::close_section();
		submit_button( __( 'Save message', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';

		if ( null !== $message ) {
			$this->open_form( 'delete', $message );
			submit_button( __( 'Delete this message', 'cetech-woocommerce-delivery-engine' ), 'delete', 'submit', false, [ 'onclick' => 'return confirm(' . wp_json_encode( __( 'Delete this message? Customers stop seeing it at once.', 'cetech-woocommerce-delivery-engine' ) ) . ');' ] );
			echo '</form>';
		}
	}

	/** @return array<string, mixed> What was typed before an error, or what is saved. */
	private function form_values( ?ProductMessage $message ): array {
		$draft = get_transient( self::draft_name() );
		if ( is_array( $draft ) && self::text( $draft, 'message_id' ) === ( $message->id ?? '' ) ) {
			delete_transient( self::draft_name() );

			return $draft;
		}
		if ( null === $message ) {
			return [ 'kind' => ProductMessageKind::PreOrder->value, 'wait' => 'between', 'wait_unit' => ProductMessageWait::WEEKS, 'active' => '1', 'places' => ProductMessage::PLACES, 'products' => 'chosen' ];
		}
		$local = static fn ( ?int $time ): string => null === $time ? '' : (string) wp_date( 'Y-m-d\TH:i', $time );

		return [
			'kind'       => $message->kind->value,
			'text'       => $message->text,
			'wait'       => null === $message->wait ? 'none' : ( null === $message->wait->available_from ? 'between' : 'from' ),
			'wait_min'   => (string) ( $message->wait->min ?? '' ),
			'wait_max'   => (string) ( $message->wait->max ?? '' ),
			'wait_unit'  => $message->wait->unit ?? '',
			'wait_from'  => (string) $message->wait?->available_from,
			'active'     => $message->active ? '1' : '',
			'starts_at'  => $local( $message->starts_at ),
			'ends_at'    => $local( $message->ends_at ),
			'places'     => $message->places,
			'products'   => $message->automatic ? 'automatic' : 'chosen',
			'types'      => $message->types,
			'stock'      => $message->stock,
			'categories' => array_map( 'strval', $message->categories ),
		];
	}

	private function open_form( string $do, ?ProductMessage $message ): void {
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		AdminFormHelper::nonce_field( self::ACTION );
		foreach ( [ 'cetech_de_action' => self::ACTION, 'do' => $do, 'message_id' => $message->id ?? '', 'version' => (string) ( $message->version ?? 0 ) ] as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	/** @param string $field HTML, already escaped. */
	private static function row( string $id, string $label, string $field, string $help_id = '', string $help = '' ): void {
		echo '<tr><th scope="row">' . ( '' === $id ? esc_html( $label ) : '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' ) . '</th><td>' . $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see the parameter.
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $help_id ) . '">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function radio( string $name, string $value, string $saved, string $label ): string {
		return '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $saved, $value, false ) . ' /> ' . esc_html( $label ) . '</label>';
	}

	private static function number( string $name, string $value, string $label ): string {
		return '<input type="number" class="small-text" min="1" max="730" name="' . esc_attr( $name ) . '" value="' . esc_attr( '0' === $value ? '' : $value ) . '" aria-label="' . esc_attr( $label ) . '" />';
	}

	private static function tick( string $name, string $value, bool $on, string $label ): string {
		return '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * @param array<int|string, string> $options
	 * @param list<string>              $saved
	 */
	private static function ticks( string $name, array $options, array $saved ): string {
		$html = '';
		foreach ( $options as $value => $label ) {
			$html .= '<p style="margin:.3em 0">' . self::tick( $name . '[]', (string) $value, in_array( (string) $value, $saved, true ), $label ) . '</p>';
		}

		return $html;
	}

	private function say_when_lists_are_off(): void {
		if ( ! $this->lists_are_on ) {
			echo '<p class="description">' . esc_html__( 'Shop and category pages show no messages now. An administrator can change that in Settings, under Advanced settings: “Show in product lists and on other pages”.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
	}

	/** @return array<string, string> */
	private static function places(): array {
		return [
			ProductMessage::ON_PRODUCT => __( 'Product page', 'cetech-woocommerce-delivery-engine' ),
			ProductMessage::ON_LISTS   => __( 'Shop and category pages', 'cetech-woocommerce-delivery-engine' ),
			ProductMessage::ON_CART    => __( 'Cart and checkout', 'cetech-woocommerce-delivery-engine' ),
			ProductMessage::ON_ORDER   => __( 'Order page and order emails', 'cetech-woocommerce-delivery-engine' ),
		];
	}

	/** @return array<string, string> */
	private static function stock(): array {
		return [
			ProductMessage::IN_STOCK     => __( 'In stock', 'cetech-woocommerce-delivery-engine' ),
			ProductMessage::BACKORDER    => __( 'Not in stock, can be ordered', 'cetech-woocommerce-delivery-engine' ),
			ProductMessage::OUT_OF_STOCK => __( 'Sold out', 'cetech-woocommerce-delivery-engine' ),
		];
	}

	/** @return array<string, string> */
	private static function types(): array {
		$types = [];
		foreach ( FulfilmentProfileRegistry::all() as $profile ) {
			$types[ $profile->availability ] = $profile->label;
		}

		return $types;
	}

	/** @return array<int, string> With the names of the categories above it. */
	private static function categories(): array {
		$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
		$names = [];
		$above = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			$names[ $term->term_id ] = $term->name;
			$above[ $term->term_id ] = $term->parent;
		}
		$paths = [];
		foreach ( $names as $id => $name ) {
			$path = $name;
			$up   = $above[ $id ];
			for ( $step = 0; $step < 10 && isset( $names[ $up ] ); ++$step ) {
				$path = $names[ $up ] . ' › ' . $path;
				$up   = $above[ $up ];
			}
			$paths[ $id ] = html_entity_decode( $path, ENT_QUOTES, 'UTF-8' );
		}
		natcasesort( $paths );

		return $paths;
	}

	/** @param array<string, mixed> $values */
	private static function text( array $values, string $name ): string {
		return isset( $values[ $name ] ) && is_string( $values[ $name ] ) ? trim( $values[ $name ] ) : '';
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return list<string>
	 */
	private static function texts( array $values, string $name ): array {
		return isset( $values[ $name ] ) && is_array( $values[ $name ] ) ? array_values( array_filter( $values[ $name ], 'is_string' ) ) : [];
	}
}
