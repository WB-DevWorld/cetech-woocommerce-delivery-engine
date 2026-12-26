<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rider;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Rider\RiderActionResult;
use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderLinks;
use CetechDeliveryEngine\Application\Rider\RiderPayment;
use CetechDeliveryEngine\Application\Rider\RiderStop;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Support\Logger;

/**
 * The phone page behind a rider's link. A complete page of its own: no theme, no script, no cookie.
 *
 * The link is the only key, so it is also what protects the forms: another site can't send one
 * without knowing it. The headers keep it out of caches, search engines, frames and referrers.
 */
final class RiderPage {

	private const MESSAGE = 'message';
	private const AT      = 'at';

	public function __construct(
		private readonly RiderLinks $links,
		private readonly RiderDeliveryService $service,
		private readonly PublicRateLimiter $limiter,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		// Before the theme, the cart and any "coming soon" page.
		add_action( 'wp_loaded', [ $this, 'handle' ], 1, 0 );
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the signed link is the authority, see the class comment.
		if ( ! isset( $_GET[ RiderLinks::QUERY ] ) || is_admin() ) {
			return;
		}
		$answer = $this->answer( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), wp_unslash( $_GET ), wp_unslash( $_POST ), PublicRateLimiter::client_address() );
		// phpcs:enable WordPress.Security.NonceVerification

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		foreach ( $answer['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( null !== $answer['location'] ) {
			wp_safe_redirect( $answer['location'], 303 );
			exit;
		}
		status_header( $answer['status'] );
		echo $answer['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped below.
		exit;
	}

	/**
	 * @param array<string, mixed> $get
	 * @param array<string, mixed> $post
	 * @return array{status: int, headers: array<string, string>, location: string|null, html: string}
	 */
	public function answer( string $method, array $get, array $post, string $client ): array {
		try {
			$rider = $this->links->open( self::text( $get, RiderLinks::QUERY ) );
			if ( null === $rider ) {
				// Only refused links are counted: riders of one phone network can share an address.
				$limit = $this->limiter->hit( $client, 'rider-link' );

				return $limit->allowed
					? self::page( 403, self::notice( __( 'This link does not work any more. Ask the shop for a new one.', 'cetech-woocommerce-delivery-engine' ), false ) )
					: self::page( 429, self::notice( __( 'Too many tries. Wait a minute and open the link again.', 'cetech-woocommerce-delivery-engine' ), false ), [ 'Retry-After' => (string) $limit->retry_after ] );
			}
			if ( 'POST' === $method ) {
				$shipment_id = absint( self::text( $post, 'delivery' ) );
				$result      = $this->act( $rider, $shipment_id, $post );

				return [
					'status'   => 303,
					'headers'  => self::headers(),
					'location' => add_query_arg( [ self::MESSAGE => $result->value, self::AT => $shipment_id ], (string) $this->links->url( $rider ) ) . '#d' . $shipment_id,
					'html'     => '',
				];
			}

			return self::page( 200, $this->body( $rider, RiderActionResult::tryFrom( self::text( $get, self::MESSAGE ) ), absint( self::text( $get, self::AT ) ) ) );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'The rider page failed.', [ 'error' => $error::class, 'reason' => $error->getMessage() ] );

			return self::page( 503, self::notice( __( 'The page could not be opened. Try again in a minute. If it stays like this, call the shop.', 'cetech-woocommerce-delivery-engine' ), false ) );
		}
	}

	/** @param array<string, mixed> $post */
	private function act( Rider $rider, int $shipment_id, array $post ): RiderActionResult {
		$due = self::text( $post, 'due' );

		return match ( self::text( $post, 'do' ) ) {
			'start'     => $this->service->start( $rider, $shipment_id ),
			'station'   => $this->service->at_station( $rider, $shipment_id ),
			'delivered' => $this->service->delivered( $rider, $shipment_id, 'full' === self::text( $post, 'cash' ) ? $due : self::text( $post, 'amount' ), $due ),
			'failed'    => $this->service->failed( $rider, $shipment_id, self::text( $post, 'reason' ), self::text( $post, 'note' ) ),
			default     => RiderActionResult::NotPossible,
		};
	}

	private function body( Rider $rider, ?RiderActionResult $message, int $at ): string {
		$stops = $this->service->stops( $rider );
		$groups = [];
		foreach ( $stops as $stop ) {
			$groups[ $stop->state ][] = $stop;
		}
		/* translators: %s: rider's name */
		$html = '<h1>' . esc_html( sprintf( __( 'Deliveries for %s', 'cetech-woocommerce-delivery-engine' ), $rider->name ) ) . '</h1>';
		if ( null !== $message ) {
			$html .= self::notice( self::message( $message ), $message->ok() );
		}
		$held = [];
		foreach ( $this->service->cash_held( $rider ) as $currency => $amount ) {
			$held[] = self::money( $amount, (string) $currency );
		}
		if ( [] !== $held ) {
			/* translators: %s: amount of money */
			$html .= '<p class="held">' . esc_html( sprintf( __( 'Cash to bring to the shop: %s', 'cetech-woocommerce-delivery-engine' ), implode( ' + ', $held ) ) ) . '</p>';
		}
		if ( ! isset( $groups[ RiderStop::OPEN ] ) ) {
			$html .= '<p class="empty">' . esc_html__( 'There is nothing to deliver right now. New deliveries appear here when the shop sends them out.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		foreach ( $groups[ RiderStop::OPEN ] ?? [] as $stop ) {
			$html .= $this->open_stop( $rider, $stop, null !== $message && ! $message->ok() && $at === $stop->shipment->id );
		}
		$html .= self::short_list( __( 'Do not deliver', 'cetech-woocommerce-delivery-engine' ), __( 'These orders were cancelled. Bring the goods back to the shop.', 'cetech-woocommerce-delivery-engine' ), $groups[ RiderStop::CALLED_OFF ] ?? [] );
		$html .= self::short_list( __( 'Not ready yet', 'cetech-woocommerce-delivery-engine' ), __( 'You see the address when the shop sends these out.', 'cetech-woocommerce-delivery-engine' ), $groups[ RiderStop::WAITING ] ?? [] );
		$html .= self::short_list( __( 'Delivered today', 'cetech-woocommerce-delivery-engine' ), '', $groups[ RiderStop::DONE ] ?? [] );
		/* translators: %s: date and time */
		$html .= '<footer>' . esc_html( sprintf( __( 'This link works until %s. Do not share it.', 'cetech-woocommerce-delivery-engine' ), self::local_time( $rider->link_expires_at ) ) ) . '</footer>';

		return $html;
	}

	private function open_stop( Rider $rider, RiderStop $stop, bool $unfold ): string {
		$shipment = $stop->shipment;
		$contact  = $stop->contact;
		$payment  = $stop->payment;
		if ( null === $contact || null === $payment ) {
			return '';
		}
		$id   = $shipment->id;
		$html = '<article id="d' . $id . '"><h2>' . esc_html( self::order_title( $stop ) ) . '<span class="tag">' . esc_html( StationDeliveryOptions::status_label( $shipment ) ) . '</span></h2>';

		$station = StationDeliveryOptions::serves( $shipment );
		if ( $station ) {
			$html .= '<p class="note"><strong>' . esc_html__( 'Take this to the station, not to the customer’s address.', 'cetech-woocommerce-delivery-engine' ) . '</strong>' . ( '' === $contact->customer_note ? ' ' . esc_html__( 'The customer did not write which station. Ask the shop.', 'cetech-woocommerce-delivery-engine' ) : '' ) . '</p>';
		}

		$html .= [] === $contact->address_lines
			? '<p class="address">' . esc_html__( 'No address on the order. Ask the shop.', 'cetech-woocommerce-delivery-engine' ) . '</p>'
			: '<p class="address">' . implode( '<br>', array_map( 'esc_html', $contact->address_lines ) ) . '</p>';
		if ( '' !== $contact->phone ) {
			$html .= '<p class="phone">' . esc_html( $contact->phone ) . '</p>';
		}
		$buttons = '';
		$call    = $contact->call_url();
		/* translators: 1: rider's name, 2: shop name, 3: order number */
		$chat    = $contact->whatsapp_url( sprintf( __( 'Hello, this is %1$s from %2$s with your order %3$s.', 'cetech-woocommerce-delivery-engine' ), $rider->name, wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $stop->order_number ) );
		if ( '' !== $call ) {
			$buttons .= '<a class="button" href="' . esc_url( $call, [ 'tel' ] ) . '">' . esc_html__( 'Call', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}
		if ( '' !== $chat ) {
			$buttons .= '<a class="button" href="' . esc_url( $chat, [ 'https' ] ) . '" rel="noopener noreferrer" target="_blank">WhatsApp</a>';
		}
		$html .= '' === $buttons ? '' : '<p class="buttons">' . $buttons . '</p>';
		if ( '' !== $contact->customer_note ) {
			$html .= '<p class="note"><strong>' . esc_html__( 'Customer’s note:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . nl2br( esc_html( $contact->customer_note ) ) . '</p>';
		}
		if ( [] !== $stop->items ) {
			$html .= '<ul>';
			foreach ( $stop->items as $item ) {
				$html .= '<li>' . esc_html( $item->quantity . ' × ' . $item->product_name_snapshot ) . '</li>';
			}
			$html .= '</ul>';
		}
		$html .= '<p class="pay ' . esc_attr( $payment->state ) . '">' . esc_html( self::payment_text( $payment ) ) . '</p>';
		if ( $stop->parts ) {
			$html .= '<p class="hint">' . esc_html(
				$payment->must_collect()
					? __( 'This order comes in more than one delivery. The amount is for the whole order.', 'cetech-woocommerce-delivery-engine' )
					: __( 'This order comes in more than one delivery.', 'cetech-woocommerce-delivery-engine' )
			) . '</p>';
		}

		$can = static fn ( ShipmentStatus $to ): bool => ShipmentStatusTransitionPolicy::allows_normal( $shipment->status, $to, $shipment->fulfilment_choice );
		if ( $station && $can( ShipmentStatus::InTransit ) ) {
			$html .= self::form( $id, 'station', '<button>' . esc_html__( 'The station has it', 'cetech-woocommerce-delivery-engine' ) . '</button>' );
		} elseif ( $can( ShipmentStatus::OutForDelivery ) ) {
			$html .= self::form( $id, 'start', '<button>' . esc_html( ShipmentStatus::FailedAttempt === $shipment->status ? __( 'Try again now', 'cetech-woocommerce-delivery-engine' ) : __( 'I am on my way', 'cetech-woocommerce-delivery-engine' ) ) . '</button>' );
		}
		if ( $can( ShipmentStatus::Delivered ) && RiderPayment::ASK_SHOP !== $payment->state ) {
			$html .= '<details' . ( $unfold ? ' open' : '' ) . '><summary class="main">' . esc_html__( 'Delivered', 'cetech-woocommerce-delivery-engine' ) . '</summary>' . self::form( $id, 'delivered', self::delivered_fields( $id, $payment ) ) . '</details>';
		}
		if ( $can( ShipmentStatus::FailedAttempt ) ) {
			$html .= '<details><summary>' . esc_html__( 'Could not deliver', 'cetech-woocommerce-delivery-engine' ) . '</summary>' . self::form( $id, 'failed', self::failed_fields( $id ) ) . '</details>';
		}

		return $html . '</article>';
	}

	private static function delivered_fields( int $id, RiderPayment $payment ): string {
		$due  = RiderDeliveryService::decimal( $payment->due );
		$html = '<input type="hidden" name="due" value="' . esc_attr( $due ) . '">';
		if ( ! $payment->must_collect() ) {
			return $html . '<button>' . esc_html__( 'Yes, the customer has it', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		}

		return $html . '<fieldset><legend>' . esc_html__( 'How much cash did you get?', 'cetech-woocommerce-delivery-engine' ) . '</legend>'
			/* translators: %s: amount of money */
			. '<label><input type="radio" name="cash" value="full" required> ' . esc_html( sprintf( __( 'All of it: %s', 'cetech-woocommerce-delivery-engine' ), self::money( $payment->due, $payment->currency ) ) ) . '</label>'
			. '<label><input type="radio" name="cash" value="other" required> ' . esc_html__( 'Less, or nothing', 'cetech-woocommerce-delivery-engine' ) . '</label>'
			. '<label for="amount' . $id . '">' . esc_html__( 'If less, how much? Write 0 for nothing.', 'cetech-woocommerce-delivery-engine' ) . '</label>'
			. '<input id="amount' . $id . '" name="amount" inputmode="decimal" autocomplete="off" maxlength="14"></fieldset>'
			. '<button>' . esc_html__( 'Save: delivered', 'cetech-woocommerce-delivery-engine' ) . '</button>';
	}

	private static function failed_fields( int $id ): string {
		$html = '<fieldset><legend>' . esc_html__( 'What happened?', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		foreach ( RiderDeliveryService::REASONS as $reason ) {
			$html .= '<label><input type="radio" name="reason" value="' . esc_attr( $reason ) . '" required> ' . esc_html( RiderDeliveryService::reason_label( $reason ) ) . '</label>';
		}

		return $html . '<label for="note' . $id . '">' . esc_html__( 'Message to the shop', 'cetech-woocommerce-delivery-engine' ) . '</label>'
			. '<textarea id="note' . $id . '" name="note" rows="2" maxlength="' . RiderDeliveryService::NOTE_MAX . '"></textarea></fieldset>'
			. '<button>' . esc_html__( 'Save: not delivered', 'cetech-woocommerce-delivery-engine' ) . '</button>';
	}

	private static function form( int $id, string $action, string $fields ): string {
		return '<form method="post"><input type="hidden" name="do" value="' . esc_attr( $action ) . '"><input type="hidden" name="delivery" value="' . $id . '">' . $fields . '</form>';
	}

	/** @param list<RiderStop> $stops */
	private static function short_list( string $title, string $hint, array $stops ): string {
		if ( [] === $stops ) {
			return '';
		}
		$html = '<section><h2>' . esc_html( $title ) . '</h2>' . ( '' === $hint ? '' : '<p class="hint">' . esc_html( $hint ) . '</p>' ) . '<ul>';
		foreach ( $stops as $stop ) {
			$cash = null === $stop->record->cash_collected ? '' : ': ' . self::money( (float) $stop->record->cash_collected, $stop->record->currency_code );

			$html .= '<li id="d' . $stop->shipment->id . '">' . esc_html( self::order_title( $stop ) . $cash ) . '</li>';
		}

		return $html . '</ul></section>';
	}

	private static function order_title( RiderStop $stop ): string {
		/* translators: %s: order number */
		return sprintf( __( 'Order %s', 'cetech-woocommerce-delivery-engine' ), $stop->order_number );
	}

	private static function payment_text( RiderPayment $payment ): string {
		return match ( $payment->state ) {
			/* translators: %s: amount of money */
			RiderPayment::COLLECT => sprintf( __( 'Collect %s in cash', 'cetech-woocommerce-delivery-engine' ), self::money( $payment->due, $payment->currency ) ),
			RiderPayment::PAID    => __( 'Nothing to collect', 'cetech-woocommerce-delivery-engine' ),
			default               => __( 'Payment is not confirmed. Call the shop before you hand it over.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private static function message( RiderActionResult $result ): string {
		return match ( $result ) {
			RiderActionResult::Started       => __( 'Saved. The shop sees that you are on your way.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::Delivered     => __( 'Saved: delivered.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::AtStation     => __( 'Saved: the station has it.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::Failed        => __( 'Saved: not delivered. Keep the goods until you hear from the shop.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::NotYours      => __( 'That delivery is not on your list any more.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::NotPossible   => __( 'Not saved. The shop changed this delivery. Look at the list again, or call the shop.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::AskShop       => __( 'Not saved. Payment is not confirmed. Call the shop.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::AmountMissing => __( 'Not saved. Write the amount you got, for example 120 or 120.50.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::AmountTooHigh => __( 'Not saved. That is more than the customer had to pay. Check the amount.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::AmountChanged => __( 'Not saved. The amount to collect has changed. Check it below and save again.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::ReasonMissing => __( 'Not saved. Choose what happened. For “Something else”, write a message.', 'cetech-woocommerce-delivery-engine' ),
			RiderActionResult::NotSaved      => __( 'Not saved. Please try again.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private static function notice( string $text, bool $good ): string {
		return '<p class="notice ' . ( $good ? 'good' : 'bad' ) . '" role="' . ( $good ? 'status' : 'alert' ) . '">' . esc_html( $text ) . '</p>';
	}

	public static function money( float $amount, string $currency ): string {
		return trim( html_entity_decode( wp_strip_all_tags( ShopCurrency::price_html( $amount, $currency ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	private static function local_time( ?\DateTimeImmutable $at ): string {
		return null === $at ? '' : (string) wp_date( get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'H:i' ), $at->getTimestamp() );
	}

	/** @param array<string, mixed> $values */
	private static function text( array $values, string $name ): string {
		return isset( $values[ $name ] ) && is_string( $values[ $name ] ) ? $values[ $name ] : '';
	}

	/** @return array<string, string> */
	private static function headers(): array {
		return [
			'Cache-Control'           => 'no-store, private, max-age=0',
			'Referrer-Policy'         => 'no-referrer',
			'X-Robots-Tag'            => 'noindex, nofollow, noarchive',
			'X-Content-Type-Options'  => 'nosniff',
			'X-Frame-Options'         => 'DENY',
			'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
		];
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: array<string, string>, location: null, html: string}
	 */
	private static function page( int $status, string $body, array $headers = [] ): array {
		$language = str_replace( '_', '-', determine_locale() );
		$html     = '<!DOCTYPE html><html lang="' . esc_attr( $language ) . '"' . ( is_rtl() ? ' dir="rtl"' : '' ) . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
			. '<title>' . esc_html__( 'Deliveries', 'cetech-woocommerce-delivery-engine' ) . '</title><style>' . self::CSS . '</style></head><body><main>' . $body . '</main></body></html>';

		return [
			'status'   => $status,
			'headers'  => [ 'Content-Type' => 'text/html; charset=utf-8' ] + $headers + self::headers(),
			'location' => null,
			'html'     => $html,
		];
	}

	private const CSS = <<<'CSS'
*{box-sizing:border-box}
body{margin:0;background:#f1f3f5;color:#1a1d21;font:18px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:34rem;margin:0 auto;padding:16px}
h1{font-size:1.35rem;margin:4px 0 16px}
h2{font-size:1.15rem;margin:0 0 10px;display:flex;flex-wrap:wrap;gap:8px;justify-content:space-between;align-items:center}
p,ul{margin:0 0 12px}
ul{padding-left:1.2em}
article,section{background:#fff;border:1px solid #cfd4da;border-radius:12px;padding:16px;margin:0 0 16px;overflow-wrap:anywhere}
.tag{font-size:.8rem;font-weight:600;background:#e7eaee;border-radius:99px;padding:3px 10px}
.address{font-size:1.15rem;font-weight:600}
.phone{font-variant-numeric:tabular-nums}
.buttons{display:flex;gap:10px}
.button,button,summary{display:block;width:100%;min-height:52px;padding:13px 16px;border:2px solid #1d4f91;border-radius:10px;background:#fff;color:#1d4f91;font:inherit;font-weight:600;text-align:center;text-decoration:none;cursor:pointer}
button,summary.main{background:#1d4f91;color:#fff}
summary{list-style:none;margin-top:10px}
summary::-webkit-details-marker{display:none}
details[open]>summary{border-radius:10px 10px 0 0}
details form{border:2px solid #1d4f91;border-top:0;border-radius:0 0 10px 10px;padding:14px}
fieldset{border:0;margin:0 0 12px;padding:0}
legend{font-weight:600;padding:0;margin-bottom:6px}
label{display:block;padding:9px 0}
input[type=radio]{width:22px;height:22px;margin:0 8px 0 0;vertical-align:-4px}
input:not([type=radio]):not([type=hidden]),textarea{width:100%;font:inherit;padding:12px;border:1px solid #6b7480;border-radius:8px;background:#fff;color:inherit}
.pay{font-weight:700;padding:12px;border-radius:8px;background:#e7eaee}
.pay.collect{background:#ffe9a8;font-size:1.15rem}
.pay.ask_shop{background:#fbdcd9}
.note{border-left:4px solid #cfd4da;padding-left:12px}
.hint,footer,.empty{color:#4a525c}
.hint,footer{font-size:.9rem}
.held{font-weight:700}
.notice{padding:14px;border-radius:10px;font-weight:600}
.good{background:#d8f0dd;color:#0f4a20}
.bad{background:#fbdcd9;color:#7a1610}
a:focus-visible,button:focus-visible,summary:focus-visible,input:focus-visible,textarea:focus-visible{outline:3px solid #e07a00;outline-offset:2px}
CSS;
}
