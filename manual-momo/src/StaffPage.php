<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * "MoMo payments" in WordPress admin: the list to check, and who may check. Everything here needs the
 * right to confirm payments. Administrators always have it and give it to others.
 *
 * @phpstan-import-type Payment from Payments
 */
final class StaffPage {

	public const RIGHT = 'confirm_cetech_momo';

	private const SLUG     = 'cetech-momo';
	private const PER_PAGE = 50;
	private const VIEWS    = [
		'check'   => [ 'submitted' ],
		'waiting' => [ 'awaiting' ],
		'all'     => [ 'submitted', 'awaiting', 'confirmed', 'rejected', 'expired', 'cancelled' ],
	];

	public static function hooks(): void {
		add_filter( 'user_has_cap', [ self::class, 'give_right' ], 10, 4 );
		add_filter( 'woocommerce_prevent_admin_access', [ self::class, 'let_in' ] );
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_post_cetech_momo_decide', [ self::class, 'decide' ] );
		add_action( 'admin_post_cetech_momo_picture', [ self::class, 'picture' ] );
		add_action( 'admin_post_cetech_momo_staff', [ self::class, 'staff' ] );
		add_action( 'woocommerce_admin_order_data_after_billing_address', [ self::class, 'on_order' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), [ self::class, 'plugin_links' ] );
	}

	/** @param array<string, string|int> $more */
	public static function url( array $more = [] ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + $more, admin_url( 'admin.php' ) );
	}

	/**
	 * Administrators, and people who were chosen by name. Not a whole role: shops and other plugins
	 * give roles more rights than they need, and nobody would see it in the list.
	 *
	 * @param array<string, bool> $rights
	 * @param array<int, string>  $asked
	 * @param array<int, mixed>   $context
	 * @return array<string, bool>
	 */
	public static function give_right( array $rights, array $asked, array $context, \WP_User $user ): array {
		$rights[ self::RIGHT ] = self::is_administrator( $user ) || ! empty( $user->caps[ self::RIGHT ] );

		return $rights;
	}

	/** Asks for the role. The right manage_options is no proof, because another role can have it too. */
	public static function is_administrator( ?\WP_User $user = null ): bool {
		$user ??= wp_get_current_user();

		return in_array( 'administrator', $user->roles, true ) || ( is_multisite() && is_super_admin( $user->ID ) );
	}

	/** WooCommerce keeps people who can't write posts out of the admin. A chosen cashier may be one of them. */
	public static function let_in( mixed $prevent ): bool {
		return (bool) $prevent && ! current_user_can( self::RIGHT );
	}

	public static function menu(): void {
		$waiting = current_user_can( self::RIGHT ) ? Payments::counts()['submitted'] ?? 0 : 0;
		$bubble  = $waiting > 0 ? ' <span class="awaiting-mod">' . number_format_i18n( $waiting ) . '</span>' : '';
		add_menu_page( __( 'MoMo payments', 'cetech-manual-momo' ), __( 'MoMo payments', 'cetech-manual-momo' ) . $bubble, self::RIGHT, self::SLUG, [ self::class, 'render' ], 'dashicons-smartphone', 55.6 );
	}

	public static function render(): void {
		Flow::sweep();
		$view = sanitize_key( $_GET['view'] ?? 'check' );
		$view = isset( self::VIEWS[ $view ] ) ? $view : 'check';
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$rows = Payments::page( self::VIEWS[ $view ], $page, self::PER_PAGE );

		echo '<div class="wrap"><h1>' . esc_html__( 'MoMo payments', 'cetech-manual-momo' ) . '</h1>';
		self::notice();
		if ( ! Gateway::is_ready() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Customers can\'t choose manual MoMo yet. An administrator switches it on and fills in the MoMo name and number under WooCommerce > Settings > Payments > Manual MoMo.', 'cetech-manual-momo' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Open the MoMo wallet itself and find each payment there: same transaction ID, exact amount, received after the order was placed. A picture can be edited, so it is never enough. Confirm makes the order paid. Reject cancels it, puts its goods back on sale and sends the customer your reason.', 'cetech-manual-momo' ) . '</p>';

		$counts = Payments::counts();
		$total  = array_sum( array_intersect_key( $counts, array_flip( self::VIEWS[ $view ] ) ) );
		$names  = [
			'check'   => __( 'To check', 'cetech-manual-momo' ),
			'waiting' => __( 'Waiting for the customer', 'cetech-manual-momo' ),
			'all'     => __( 'All', 'cetech-manual-momo' ),
		];
		$links  = [];
		foreach ( $names as $key => $name ) {
			$number  = array_sum( array_intersect_key( $counts, array_flip( self::VIEWS[ $key ] ) ) );
			$links[] = '<li><a href="' . esc_url( self::url( [ 'view' => $key ] ) ) . '"' . ( $key === $view ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $name ) . ' <span class="count">(' . esc_html( number_format_i18n( $number ) ) . ')</span></a>';
		}
		echo '<ul class="subsubsub">' . implode( ' | </li>', $links ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

		$heads = [ __( 'Order', 'cetech-manual-momo' ), __( 'Amount', 'cetech-manual-momo' ), __( 'Transaction ID', 'cetech-manual-momo' ), __( 'Paid from', 'cetech-manual-momo' ), __( 'State', 'cetech-manual-momo' ), __( 'Decision', 'cetech-manual-momo' ) ];
		echo '<style>.cetech-momo-list details{margin:0 0 .5em}.cetech-momo-list summary{cursor:pointer;color:#2271b1;padding:.25em 0}.cetech-momo-list input[type=text],.cetech-momo-list textarea{width:100%;max-width:22em}@media(max-width:782px){.cetech-momo-list thead{display:none}.cetech-momo-list tr{display:block;padding:.5em 0;border-bottom:1px solid #c3c4c7}.cetech-momo-list td{display:block!important;padding:.25em .75em}.cetech-momo-list td[data-name]:before{content:attr(data-name) ": ";font-weight:600}}</style>';
		echo '<table class="widefat striped cetech-momo-list"><thead><tr><th scope="col">' . implode( '</th><th scope="col">', array_map( 'esc_html', $heads ) ) . '</th></tr></thead><tbody>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here.
		foreach ( $rows as $payment ) {
			self::row( $payment, $heads );
		}
		if ( [] === $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No payments here.', 'cetech-manual-momo' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) paginate_links( [ 'base' => self::url( [ 'view' => $view ] ) . '&paged=%#%', 'format' => '', 'current' => $page, 'total' => max( 1, (int) ceil( $total / self::PER_PAGE ) ) ] ) ) . '</div></div>';
		if ( self::is_administrator() ) {
			self::staff_form();
		}
		echo '</div>';
	}

	/**
	 * @param Payment      $payment
	 * @param list<string> $heads
	 */
	private static function row( array $payment, array $heads ): void {
		$found = wc_get_order( $payment['order_id'] );
		$order = $found instanceof \WC_Order ? $found : null;
		$sent  = 'awaiting' !== $payment['status'] && $payment['submitted_at'] > 0;
		$cells = [
			self::order_cell( $payment['order_id'], $order ),
			null === $order ? '' : '<strong>' . esc_html( Rules::cedis( $order->get_total() ) ) . '</strong>',
			$sent ? '<code>' . esc_html( $payment['transaction_id'] ) . '</code>' . ( '' === $payment['picture_type'] ? '' : '<br><a target="_blank" rel="noopener" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cetech_momo_picture&order=' . $payment['order_id'] ), 'cetech_momo_picture' ) ) . '">' . esc_html__( 'See the picture', 'cetech-manual-momo' ) . '</a>' ) : '',
			$sent ? esc_html( $payment['payer_number'] ) . ( '' === $payment['whatsapp'] ? '' : '<br><a target="_blank" rel="noopener" href="' . esc_url( 'https://wa.me/' . $payment['whatsapp'] ) . '">' . esc_html( 'WhatsApp +' . $payment['whatsapp'] ) . '</a>' ) : '',
			self::state( $payment ),
			null === $order ? '' : self::decision_forms( $payment, $order ),
		];
		echo '<tr>';
		foreach ( $cells as $index => $cell ) {
			echo '<td' . ( '' === $cell ? '' : ' data-name="' . esc_attr( $heads[ $index ] ) . '"' ) . '>' . $cell . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each cell is escaped where it is made.
		}
		echo '</tr>';
	}

	private static function order_cell( int $order_id, ?\WC_Order $order ): string {
		if ( null === $order ) {
			/* translators: %d: order ID */
			return esc_html( sprintf( __( 'Order %d is gone', 'cetech-manual-momo' ), $order_id ) );
		}
		$number = esc_html( '#' . $order->get_order_number() );
		$link   = current_user_can( 'edit_shop_orders' ) ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . $number . '</a>' : $number;
		$placed = $order->get_date_created();

		return $link . ' ' . esc_html( $order->get_formatted_billing_full_name() ) . ( null === $placed ? '' : '<br>' . esc_html( self::moment( $placed->getTimestamp() ) ) );
	}

	/** @param Payment $payment */
	private static function state( array $payment ): string {
		$user = $payment['decided_by'] > 0 ? get_userdata( $payment['decided_by'] ) : false;
		$who  = $user instanceof \WP_User ? $user->display_name : __( 'the system', 'cetech-manual-momo' );
		$when = self::moment( $payment['decided_at'] );
		$text = match ( $payment['status'] ) {
			/* translators: %s: date and time */
			'submitted' => sprintf( __( 'Sent %s', 'cetech-manual-momo' ), self::moment( $payment['submitted_at'] ) ),
			/* translators: %s: date and time */
			'awaiting'  => $payment['expires_at'] > 0 ? sprintf( __( 'The time to pay ends %s', 'cetech-manual-momo' ), self::moment( $payment['expires_at'] ) ) : __( 'Waiting, without a time limit', 'cetech-manual-momo' ),
			/* translators: 1: staff member, 2: date and time */
			'confirmed' => sprintf( $payment['by_hand'] ? __( 'Not confirmed here: %1$s marked the order as paid, %2$s', 'cetech-manual-momo' ) : __( 'Confirmed by %1$s, %2$s', 'cetech-manual-momo' ), $who, $when ),
			/* translators: 1: staff member, 2: date and time, 3: reason */
			'rejected'  => sprintf( __( 'Rejected by %1$s, %2$s: %3$s', 'cetech-manual-momo' ), $who, $when, $payment['reason'] ),
			/* translators: %s: date and time */
			'expired'   => sprintf( __( 'The time ran out, cancelled %s', 'cetech-manual-momo' ), $when ),
			/* translators: 1: staff member, 2: date and time */
			default     => ! $payment['by_hand'] && 0 === $payment['decided_by']
				/* translators: %s: date and time */
				? sprintf( __( 'Cancelled by the customer before paying, %s', 'cetech-manual-momo' ), $when )
				: sprintf( __( 'Ended on the order itself by %1$s, %2$s', 'cetech-manual-momo' ), $who, $when ),
		};

		return esc_html( $text );
	}

	/** @param Payment $payment */
	private static function decision_forms( array $payment, \WC_Order $order ): string {
		if ( ! in_array( $payment['status'], [ 'submitted', 'awaiting' ], true ) ) {
			return '';
		}
		$id     = $order->get_id();
		$number = '#' . $order->get_order_number();
		$start  = static fn( string $decision ): string => '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cetech_momo_decide"><input type="hidden" name="order" value="' . $id . '"><input type="hidden" name="decision" value="' . $decision . '">' . wp_nonce_field( 'cetech_momo_decide_' . $id, '_wpnonce', false, false );
		$html   = '';
		if ( 'submitted' === $payment['status'] ) {
			$amount = Rules::cedis( $order->get_total() );
			/* translators: %s: order number */
			$html .= '<details><summary aria-label="' . esc_attr( sprintf( __( 'Confirm the payment of order %s', 'cetech-manual-momo' ), $number ) ) . '">' . esc_html__( 'Confirm', 'cetech-manual-momo' ) . '</summary>' . $start( 'confirm' )
				. '<input type="hidden" name="total" value="' . esc_attr( (string) $order->get_total() ) . '">'
				. '<p><label for="momo-id-' . $id . '">' . esc_html__( 'Transaction ID as it stands in the wallet', 'cetech-manual-momo' ) . '</label><br><input type="text" id="momo-id-' . $id . '" name="transaction_id" required maxlength="60" value="' . esc_attr( $payment['transaction_id'] ) . '"></p>'
				/* translators: %s: amount */
				. '<p><button class="button button-primary">' . esc_html( sprintf( __( 'I saw %s in the wallet', 'cetech-manual-momo' ), $amount ) ) . '</button></p></form></details>';
		}
		/* translators: %s: order number */
		$html .= '<details><summary aria-label="' . esc_attr( sprintf( __( 'Reject the payment of order %s', 'cetech-manual-momo' ), $number ) ) . '">' . esc_html__( 'Reject', 'cetech-manual-momo' ) . '</summary>' . $start( 'reject' )
			. '<p><label for="momo-reason-' . $id . '">' . esc_html__( 'Reason. The customer reads it.', 'cetech-manual-momo' ) . '</label><br><textarea id="momo-reason-' . $id . '" name="reason" rows="2" required maxlength="400">' . esc_textarea( __( 'The payment did not arrive in our MoMo account.', 'cetech-manual-momo' ) ) . '</textarea></p>'
			. '<p><button class="button">' . esc_html__( 'Reject and cancel the order', 'cetech-manual-momo' ) . '</button></p></form></details>';

		return $html;
	}

	public static function decide(): void {
		$order_id = absint( $_POST['order'] ?? 0 );
		self::allow_only( current_user_can( self::RIGHT ), 'cetech_momo_decide_' . $order_id );
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() ) {
			self::back( [ 'error' => __( 'This order is gone, or it is paid another way now.', 'cetech-manual-momo' ) ] );
		}
		$confirm = 'confirm' === sanitize_key( $_POST['decision'] ?? '' );
		$error   = $confirm
			? Flow::confirm( $order, sanitize_text_field( wp_unslash( $_POST['transaction_id'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['total'] ?? '' ) ) )
			: Flow::reject( $order, sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ) );
		if ( null !== $error ) {
			self::back( [ 'error' => $error ] );
		}
		/* translators: %s: order number */
		self::back( [ 'done' => sprintf( $confirm ? __( 'Order %s is paid.', 'cetech-manual-momo' ) : __( 'Order %s is cancelled, and the customer gets your reason.', 'cetech-manual-momo' ), $order->get_order_number() ) ] );
	}

	/** Shows the picture to staff with the right, and to nobody else. */
	public static function picture(): void {
		self::allow_only( current_user_can( self::RIGHT ), 'cetech_momo_picture' );
		$picture = Payments::picture( absint( $_GET['order'] ?? 0 ) );
		if ( null === $picture ) {
			wp_die( esc_html__( 'There is no picture.', 'cetech-manual-momo' ), '', [ 'response' => 404 ] );
		}
		nocache_headers();
		header( 'Content-Type: image/jpeg' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: inline; filename="payment.jpg"' );
		header( 'Content-Length: ' . strlen( $picture ) );
		echo $picture; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JPEG that this plugin drew itself.
		exit;
	}

	private static function staff_form(): void {
		echo '<h2>' . esc_html__( 'Who may confirm payments', 'cetech-manual-momo' ) . '</h2><p>' . esc_html__( 'Administrators, and the people you add here.', 'cetech-manual-momo' ) . '</p><ul>';
		foreach ( self::chosen() as $user ) {
			/* translators: %s: name */
			$label = sprintf( __( 'Remove %s', 'cetech-manual-momo' ), $user->display_name );
			echo '<li><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . esc_html( $user->display_name . ' (' . $user->user_login . ')' ) . ' <input type="hidden" name="action" value="cetech_momo_staff"><input type="hidden" name="remove" value="' . esc_attr( (string) $user->ID ) . '">';
			wp_nonce_field( 'cetech_momo_staff', '_wpnonce', false );
			echo '<button class="button-link-delete button-link" aria-label="' . esc_attr( $label ) . '">' . esc_html__( 'Remove', 'cetech-manual-momo' ) . '</button></form></li>';
		}
		echo '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cetech_momo_staff">';
		wp_nonce_field( 'cetech_momo_staff', '_wpnonce', false );
		echo '<label for="momo-staff">' . esc_html__( 'Username or email of a staff account', 'cetech-manual-momo' ) . '</label> <input type="text" id="momo-staff" name="add" required> <button class="button">' . esc_html__( 'Add', 'cetech-manual-momo' ) . '</button></form>';
	}

	public static function staff(): void {
		self::allow_only( self::is_administrator(), 'cetech_momo_staff' );
		$remove = get_userdata( absint( $_POST['remove'] ?? 0 ) );
		if ( $remove instanceof \WP_User ) {
			$remove->remove_cap( self::RIGHT );
			/* translators: %s: name */
			self::back( [ 'done' => sprintf( __( '%s can\'t confirm payments any more.', 'cetech-manual-momo' ), $remove->display_name ) ] );
		}
		$name = sanitize_text_field( wp_unslash( $_POST['add'] ?? '' ) );
		$add  = get_user_by( is_email( $name ) ? 'email' : 'login', $name );
		if ( ! $add instanceof \WP_User ) {
			self::back( [ 'error' => __( 'There is no account with this username or email.', 'cetech-manual-momo' ) ] );
		}
		$add->add_cap( self::RIGHT );
		/* translators: %s: name */
		self::back( [ 'done' => sprintf( __( '%s can now confirm payments.', 'cetech-manual-momo' ), $add->display_name ) ] );
	}

	/** @return list<\WP_User> */
	private static function chosen(): array {
		return array_values( array_filter( get_users( [ 'capability' => self::RIGHT ] ), static fn( \WP_User $user ): bool => ! empty( $user->caps[ self::RIGHT ] ) ) );
	}

	/** @param \WC_Order $order */
	public static function on_order( $order ): void {
		$payment = Gateway::ID === $order->get_payment_method() ? Payments::get( $order->get_id() ) : null;
		if ( null === $payment ) {
			return;
		}
		echo '<p><strong>' . esc_html__( 'MoMo payment:', 'cetech-manual-momo' ) . '</strong> ' . self::state( $payment ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in state().
		if ( current_user_can( self::RIGHT ) ) {
			echo ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open MoMo payments', 'cetech-manual-momo' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * @param array<int|string, string> $links
	 * @return array<int|string, string>
	 */
	public static function plugin_links( array $links ): array {
		return [ '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Gateway::ID ) ) . '">' . esc_html__( 'Settings', 'cetech-manual-momo' ) . '</a>', ...$links ];
	}

	private static function allow_only( bool $allowed, string $nonce ): void {
		if ( ! $allowed ) {
			wp_die( esc_html__( 'You may not do this.', 'cetech-manual-momo' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $nonce );
	}

	/**
	 * Goes back to the list, with a message for this user only.
	 *
	 * @param array{done?: string, error?: string} $message
	 */
	private static function back( array $message ): never {
		set_transient( 'cetech_momo_message_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function notice(): void {
		$key     = 'cetech_momo_message_' . get_current_user_id();
		$message = get_transient( $key );
		if ( ! is_array( $message ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div role="status" class="notice notice-' . ( isset( $message['error'] ) ? 'error' : 'success' ) . '"><p>' . esc_html( $message['error'] ?? $message['done'] ?? '' ) . '</p></div>';
	}

	private static function moment( int $time ): string {
		return $time > 0 ? (string) wp_date( 'j M Y, ' . get_option( 'time_format' ), $time ) : '';
	}
}
