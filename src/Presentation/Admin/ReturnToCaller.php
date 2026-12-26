<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

/**
 * The way back for staff whom another system sent here to put a delivery setup right.
 *
 * That system names its own page when it asks the API, and gets a link with that page in it,
 * signed by this site. So nobody can make a link to this admin that sends staff somewhere else:
 * only a signed-in API user with the staff right can. The way back is kept in the browser until it
 * is used, hidden or eight hours old. Nothing is stored in the database.
 */
final class ReturnToCaller {

	public const PARAM = 'cetech_de_back';

	public const MAX_LABEL = 80;

	private const COOKIE = 'cetech_de_back';

	private const GO = 'go';

	private const HIDE = 'hide';

	/** How long a link that another system shows stays usable. */
	private const LINK_SECONDS = 7 * 86400;

	private const VISIT_SECONDS = 8 * 3600;

	/** @var \Closure(string, int): void */
	private \Closure $keep;

	/** @var \Closure(string, bool): void */
	private \Closure $send;

	/**
	 * @param (\Closure(string, int): void)|null  $keep Production sets a cookie: its value and when it ends.
	 * @param (\Closure(string, bool): void)|null $send Production redirects and stops. True when the address may be another site.
	 */
	public function __construct( ?\Closure $keep = null, ?\Closure $send = null ) {
		$this->keep = $keep ?? self::set_cookie( ... );
		$this->send = $send ?? static function ( string $url, bool $elsewhere ): void {
			if ( $elsewhere ) {
				wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- signed by this site.
			} else {
				wp_safe_redirect( $url );
			}
			exit;
		};
	}

	/** The link with a way back, or the link alone when the address is not one to send people to. */
	public static function add( string $url, string $back, string $label ): string {
		if ( ! self::is_safe( $back ) ) {
			return $url;
		}

		return add_query_arg( self::PARAM, self::seal( $back, mb_substr( trim( wp_strip_all_tags( $label ) ), 0, self::MAX_LABEL ), time() + self::LINK_SECONDS ), $url );
	}

	/** An https address with a host, and no sign-in in it. */
	public static function is_safe( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && 0 === preg_match( '/[\s\\\\<>"\x00-\x1f\x7f]/', $url );
	}

	public function register(): void {
		add_action( 'admin_init', [ $this, 'handle' ] );
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	/** Takes the way back out of the address and into the browser, and follows or forgets it. */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the value carries its own signature, and nothing is saved.
		$value = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? wp_unslash( $_GET[ self::PARAM ] ) : '';
		if ( '' === $value || wp_doing_ajax() || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		$here = remove_query_arg( self::PARAM );
		if ( self::GO === $value ) {
			$back = self::kept();
			( $this->keep )( '', time() - 3600 );
			( $this->send )( null === $back ? $here : $back['url'], null !== $back );

			return;
		}
		$back = self::HIDE === $value ? null : self::open( $value );
		if ( null !== $back ) {
			$until = time() + self::VISIT_SECONDS;
			( $this->keep )( self::seal( $back['url'], $back['label'], $until ), $until );
		} elseif ( self::HIDE === $value ) {
			( $this->keep )( '', time() - 3600 );
		}
		( $this->send )( $here, false );
	}

	public function render(): void {
		$back = self::kept();
		if ( null === $back ) {
			return;
		}
		$host = (string) wp_parse_url( $back['url'], PHP_URL_HOST );
		echo '<div class="notice notice-info cetech-de-back"><p>';
		/* translators: %s: address of the other system, such as erp.example.com */
		echo esc_html( sprintf( __( 'You came here from %s to put the delivery setup right. Save your changes, then go back.', 'cetech-woocommerce-delivery-engine' ), $host ) );
		echo '</p><p><a class="button button-primary" href="' . esc_url( add_query_arg( self::PARAM, self::GO ) ) . '">';
		/* translators: %s: name of the page in the other system, such as "Togo, French" */
		echo esc_html( sprintf( __( 'Back to %s', 'cetech-woocommerce-delivery-engine' ), '' === $back['label'] ? $host : $back['label'] ) );
		echo '</a> <a class="button-link" href="' . esc_url( add_query_arg( self::PARAM, self::HIDE ) ) . '">' . esc_html__( 'Hide this', 'cetech-woocommerce-delivery-engine' ) . '</a></p></div>';
	}

	/** @return array{url: string, label: string}|null */
	private static function kept(): ?array {
		return isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? self::open( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : null;
	}

	private static function set_cookie( string $value, int $until ): void {
		setcookie(
			self::COOKIE,
			$value,
			[
				'expires'  => $until,
				'path'     => defined( 'ADMIN_COOKIE_PATH' ) ? ADMIN_COOKIE_PATH : '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}

	private static function seal( string $url, string $label, int $until ): string {
		$body = self::encode( (string) wp_json_encode( [ $url, $label, $until ] ) );

		return $body . '.' . self::sign( $body );
	}

	/** @return array{url: string, label: string}|null Null when it was not made here, was changed, or is too old. */
	private static function open( string $sealed ): ?array {
		[ $body, $signature ] = explode( '.', $sealed, 2 ) + [ '', '' ];
		if ( ! hash_equals( self::sign( $body ), $signature ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $body, '-_', '+/' ), true ), true );
		if ( ! is_array( $data ) || 3 !== count( $data ) || (int) $data[2] < time() || ! self::is_safe( (string) $data[0] ) ) {
			return null;
		}

		return [ 'url' => (string) $data[0], 'label' => (string) $data[1] ];
	}

	private static function sign( string $body ): string {
		return hash_hmac( 'sha256', self::PARAM . '|' . $body, wp_salt( 'auth' ) );
	}

	private static function encode( string $text ): string {
		return rtrim( strtr( base64_encode( $text ), '+/', '-_' ), '=' );
	}
}
