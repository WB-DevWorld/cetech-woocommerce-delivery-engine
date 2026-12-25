<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Integrations\WPML;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionFingerprint;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\Configuration\CatalogReadinessSignal;
use CetechDeliveryEngine\Integrations\WPML\WpmlLanguage;
use CetechDeliveryEngine\Integrations\WPML\WpmlTextRegistration;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryPickupLocationRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** WPML is stood in for by its documented hooks. WPML itself is a paid plugin and is not tested here. */
final class WpmlLanguageTest extends TestCase {

	/** @var array<string, string> Name => text, as listed in WPML. */
	private array $listed = [];
	private int $registrations = 0;
	private string $language = 'fr';

	protected function setUp(): void {
		$this->forget();
		( new WpmlLanguage() )->register();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	private function forget(): void {
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_filters'] = [];
		$GLOBALS['cetech_de_test_actions'] = [];
		$_GET                              = [];
		$_REQUEST                          = [];
	}

	/** @param array<string, string> $french Name => translation. */
	private function wpml( array $french = [], bool $string_translation = true ): void {
		define( 'ICL_SITEPRESS_VERSION', '4.9' );
		if ( $string_translation ) {
			define( 'WPML_ST_VERSION', '3.5' );
		}
		add_filter( 'wpml_translate_single_string', static fn ( $text, $domain, $name ) => WpmlLanguage::DOMAIN === $domain ? ( $french[ $name ] ?? $text ) : 'wrong group' );
		add_filter( 'wpml_original_element_id', static fn ( $none, $id, $type ) => [ 'post_product' => [ 901 => '101' ], 'post_product_variation' => [ 902 => '102' ] ][ $type ][ $id ] ?? null );
		add_filter( 'wpml_object_id', static fn ( $id, $type, $keep, $language ) => 'product_cat' === $type && 'en' === $language && 71 === $id ? 7 : ( $keep ? $id : null ) );
		add_filter( 'wpml_default_language', static fn () => 'en' );
		add_filter( 'wpml_current_language', fn () => $this->language );
		add_filter( 'wpml_active_languages', static fn () => [ 'en' => [], 'fr' => [] ] );
		add_action(
			'wpml_switch_language',
			function ( $language ): void {
				$this->language = (string) $language;
			}
		);
		add_action(
			'wpml_register_single_string',
			function ( $domain, $name, $text, $allow_empty, $language ): void {
				self::assertSame( [ WpmlLanguage::DOMAIN, false, 'en' ], [ $domain, $allow_empty, $language ] );
				$this->listed[ $name ] = $text;
				++$this->registrations;
			},
			10,
			5
		);
	}

	/** @return list<string> Every text of the delivery and pickup choices. */
	private static function shown(): array {
		$offers = new InMemoryDeliveryOfferRepository();
		$offers->seed( 3, [ 'status' => 'active', 'public_label' => 'Next day', 'public_description' => 'By rider' ] );
		$pickups = new InMemoryPickupLocationRepository();
		$pickups->seed( 4, [ 'status' => 'active', 'location_name' => 'Main showroom', 'public_pickup_instructions' => 'Bring your order number', 'readiness_estimate' => 'Ready in 2 hours' ] );
		$rule     = static fn ( string $availability, string $choice, array $offer_ids, ?int $place ): ResolvedProductDeliveryRule => new ResolvedProductDeliveryRule( 1, 'product', 101, null, 2, $availability, $choice, $offer_ids, null, null, null, 100, $place );
		$delivery = $rule( 'in_warehouse', 'delivery', [ 3 ], null );
		$pickup   = $rule( 'in_store', 'store_pickup', [], 4 );
		$options  = ( new ProductDeliveryOptionsBuilder( $offers, $pickups ) )->buildFromResolution(
			new ProductRuleResolutionResult( true, null, 'product', 101, null, [], '', [ $delivery, $pickup ], [ 'in_warehouse' => $delivery, 'in_store' => $pickup ], [], [], [], null )
		);
		$texts    = [];
		foreach ( $options as $option ) {
			array_push( $texts, ...array_values( array_filter( $option->toArray(), 'is_string' ) ) );
		}

		return $texts;
	}

	public function test_a_shop_without_wpml_is_shown_everything_as_staff_typed_it(): void {
		$with = self::shown();
		$url  = StorefrontLanguage::ajax_url();
		self::assertContains( 'Next day', $with );
		self::assertContains( 'Main showroom', $with );
		self::assertSame( [ 901, 902 ], [ StorefrontLanguage::settings_id( 'product', 901 ), StorefrontLanguage::settings_id( 'variation', 902 ) ] );
		self::assertSame( [ 71, 7 ], StorefrontLanguage::settings_category_ids( [ 71, 7 ] ) );

		$GLOBALS['cetech_de_test_filters'] = [];
		self::assertSame( self::shown(), $with );
		self::assertSame( StorefrontLanguage::ajax_url(), $url );
	}

	public function test_a_shop_without_wpml_saves_nothing(): void {
		$this->registration()->register();
		do_action( CatalogReadinessSignal::ACTION );
		do_action( 'admin_init' );

		self::assertSame( [], $GLOBALS['cetech_de_test_options'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_choices_are_shown_in_french_and_a_text_without_french_stays(): void {
		$this->wpml(
			[
				'delivery_offer.3.public_label'         => 'Livraison le lendemain',
				'pickup_location.4.location_name'       => 'Magasin principal',
				'pickup_location.4.pickup_instructions' => 'Apportez votre numéro de commande',
				'pickup_location.4.readiness_estimate'  => '   ',
			]
		);
		$shown = self::shown();

		foreach ( [ 'Livraison le lendemain', 'By rider', 'Magasin principal', 'Apportez votre numéro de commande', 'Ready in 2 hours' ] as $text ) {
			self::assertContains( $text, $shown );
		}
		self::assertNotContains( 'Next day', $shown );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_without_string_translation_the_ids_are_followed_and_the_texts_stay(): void {
		$this->wpml( [ 'delivery_offer.3.public_label' => 'Livraison le lendemain' ], false );

		self::assertContains( 'Next day', self::shown() );
		self::assertSame( 101, StorefrontLanguage::settings_id( 'product', 901 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_translated_product_leads_to_its_original(): void {
		$this->wpml();

		self::assertSame( [ 101, 101, 102, 55 ], [ StorefrontLanguage::settings_id( 'product', 901 ), StorefrontLanguage::settings_id( 'product', 101 ), StorefrontLanguage::settings_id( 'variation', 902 ), StorefrontLanguage::settings_id( 'product', 55 ) ] );
		self::assertSame( [ 7, 9 ], StorefrontLanguage::settings_category_ids( [ 71, 7, 9 ] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_choice_in_the_cart_survives_a_change_of_language_but_not_of_product(): void {
		$intent = static fn ( int $product ): array => [ 'product_id' => $product, 'variation_id' => 0, 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 3, 'fulfilment_availability' => 'in_warehouse' ];
		self::assertFalse( CartDeliverySelectionFingerprint::matches( $intent( 101 ), $intent( 901 ) ) );
		$this->wpml();
		( new WpmlLanguage() )->register();

		self::assertTrue( CartDeliverySelectionFingerprint::matches( $intent( 101 ), $intent( 901 ) ) );
		self::assertFalse( CartDeliverySelectionFingerprint::matches( $intent( 101 ), $intent( 55 ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_background_requests_answer_in_the_language_of_the_page(): void {
		if ( ! function_exists( 'wp_doing_ajax' ) ) {
			eval( 'function wp_doing_ajax(): bool { return true; }' );
		}
		$this->wpml();
		self::assertStringContainsString( WpmlLanguage::REQUEST_KEY . '=fr', StorefrontLanguage::ajax_url() );

		$ask = function ( string $action, string $language ): string {
			$this->language     = 'en';
			$_REQUEST['action'] = $action;
			$_GET               = [ WpmlLanguage::REQUEST_KEY => $language ];
			( new WpmlLanguage() )->use_request_language();

			return $this->language;
		};
		self::assertSame( 'fr', $ask( 'cetech_de_something', 'fr' ) );
		self::assertSame( 'en', $ask( 'other_plugin', 'fr' ) );
		self::assertSame( 'en', $ask( 'cetech_de_something', 'xx' ) );
		self::assertSame( 'en', $ask( 'cetech_de_something', '<b>' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_texts_are_listed_once_and_again_only_after_a_change(): void {
		$this->wpml();
		$this->registration()->register();

		do_action( 'admin_init' );
		self::assertSame(
			[
				'delivery_offer.3.public_label'                    => 'Next day',
				'pickup_location.4.location_name'                  => 'Main showroom',
				StorefrontLanguage::estimate_name( '1 to 2 days' ) => '1 to 2 days',
				StorefrontLanguage::return_name( 'Unused goods only' ) => 'Unused goods only',
			],
			$this->listed
		);
		do_action( 'admin_init' );
		self::assertSame( 4, $this->registrations );

		do_action( CatalogReadinessSignal::ACTION );
		self::assertSame( 4, $this->registrations );
		do_action( 'admin_init' );
		self::assertSame( 8, $this->registrations );

		do_action( StorefrontLanguage::CHANGED_ACTION );
		do_action( 'admin_init' );
		self::assertSame( 12, $this->registrations );

		// A shop that listed its texts with an earlier release lists them once more.
		update_option( WpmlTextRegistration::OPTION, 'listed' );
		do_action( 'admin_init' );
		do_action( 'admin_init' );
		self::assertSame( 16, $this->registrations );
	}

	private function registration(): WpmlTextRegistration {
		$offers = new InMemoryDeliveryOfferRepository();
		$offers->seed( 3, [ 'public_label' => 'Next day', 'public_description' => '' ] );
		$pickups = new InMemoryPickupLocationRepository();
		$pickups->seed( 4, [ 'location_name' => 'Main showroom' ] );

		return new WpmlTextRegistration( $offers, $pickups, static fn (): array => [ '1 to 2 days' ], static fn (): array => [ 'Unused goods only' ] );
	}
}
