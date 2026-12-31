<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Geography;

use CetechDeliveryEngine\Application\Destination\ServedPlaces;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\GeographyPackRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\ServedPlaceScope;
use CetechDeliveryEngine\Application\DataLifecycle\ManagedGeographyCache;
use CetechDeliveryEngine\Domain\DataLifecycle\ManagedGeographyCacheTicket;
use CetechDeliveryEngine\Support\ClientRequestBudget;
use CetechDeliveryEngine\Support\StorefrontRequestCheck;

/**
 * Customer-safe cascading geography endpoints.
 */
final class StorefrontGeographyEndpoint {

	public const CHILDREN_ACTION = 'cetech_de_geography_children';

	public const SEARCH_ACTION = 'cetech_de_geography_locality_search';

	public const POSTCODE_ACTION = 'cetech_de_geography_postcode_relevance';

	/** Answers one address may have built per minute. Cached answers are not counted. */
	public const RATE_LIMIT = 300;

	public const CACHE_TTL = 120;

	/**
	 * @param (\Closure(CanonicalLocation, string, int): list<CanonicalLocation>)|null $nearby    Town, typed text, limit => places around it.
	 * @param (\Closure(string): bool)|null                                           $asks_area Whether shoppers in this country give their area.
	 */
	public function __construct(
		private CanonicalLocationRepositoryInterface $locations,
		private CanonicalLocationResolver $resolver,
		private GeographyPackRepositoryInterface $packs,
		private ?\CetechDeliveryEngine\Domain\Geography\ProviderMappingRepositoryInterface $mappings = null,
		private ?GeographyPostcodeRelevance $postcodes = null,
		private ?ManagedGeographyCache $managed_cache = null,
		private ?ServedPlaces $served = null,
		private ?\Closure $nearby = null,
		private ?\Closure $asks_area = null
	) {
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::CHILDREN_ACTION, [ $this, 'handle_children' ] );
		add_action( 'wp_ajax_nopriv_' . self::CHILDREN_ACTION, [ $this, 'handle_children' ] );
		add_action( 'wp_ajax_' . self::SEARCH_ACTION, [ $this, 'handle_search' ] );
		add_action( 'wp_ajax_nopriv_' . self::SEARCH_ACTION, [ $this, 'handle_search' ] );
		add_action( 'wp_ajax_' . self::POSTCODE_ACTION, [ $this, 'handle_postcode' ] );
		add_action( 'wp_ajax_nopriv_' . self::POSTCODE_ACTION, [ $this, 'handle_postcode' ] );
	}

	public function handle_children(): void {
		$this->verify( self::CHILDREN_ACTION );
		$country = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_REQUEST['country'] ?? '' ) ) ) );
		$parent  = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['parent_key'] ?? '' ) ) );
		$type    = sanitize_key( (string) ( $_REQUEST['type'] ?? GeographyLocationType::Administrative->value ) );
		$page    = max( 1, (int) ( $_REQUEST['page'] ?? 1 ) );
		$location_type = GeographyLocationType::tryFrom( $type ) ?? GeographyLocationType::Administrative;

		$parent_supplied = '' !== $parent;
		$parent_location = $parent_supplied
			? $this->resolver->require_valid_key( $parent, $country )
			: $this->locations->find_country( $country );

		if ( $parent_supplied && null === $parent_location ) {
			wp_send_json_success( [ 'items' => [], 'error' => 'invalid_parent' ] );
		}

		if ( null === $parent_location ) {
			wp_send_json_success( [ 'items' => [] ] );
		}

		$served = $this->served_requested();
		$ticket = $this->cache_lookup( 'children', $country, $parent, $location_type->value, $page . ( $served ? '|served' : '' ), $page );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}

		$payload = $this->children_result_for( $parent_location, $country, $location_type, $page, $served );
		$this->cache_set( $ticket, $payload );

		wp_send_json_success( $payload );
	}

	public function handle_search(): void {
		$this->verify( self::SEARCH_ACTION );
		$country = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_REQUEST['country'] ?? '' ) ) ) );
		$parent  = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['parent_key'] ?? '' ) ) );
		$query   = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['q'] ?? '' ) ) );
		$page    = max( 1, (int) ( $_REQUEST['page'] ?? 1 ) );
		$token   = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['request_token'] ?? '' ) ) );

		if ( isset( $_REQUEST['near'] ) ) {
			$this->answer_areas( $country, sanitize_text_field( wp_unslash( (string) $_REQUEST['near'] ) ), $query, $token );
		}

		$parent_supplied = '' !== $parent;
		$parent_location = $parent_supplied ? $this->resolver->require_valid_key( $parent, $country ) : null;
		if ( $parent_supplied && null === $parent_location ) {
			$payload = [
				'items'         => [],
				'page'          => $page,
				'request_token' => $token,
				'total'         => 0,
				'has_pack'      => $this->country_has_locality_pack( $country ),
				'error'         => 'invalid_parent',
			];
			wp_send_json_success( $payload );
		}

		$parent_id = $parent_location?->id;
		$served = $this->served_requested();
		$ticket = $this->cache_lookup( 'search', $country, $parent, $query, $page . ( $served ? '|served' : '' ), $page );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			$cached['request_token'] = $token;
			wp_send_json_success( $cached );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}

		$payload = $this->locality_page( $country, $parent_id, $query, $page, $token, $served );
		$this->cache_set( $ticket, $payload );

		wp_send_json_success( $payload );
	}

	/**
	 * Suggestions for the area field: places of the town list around the chosen town.
	 *
	 * @return never
	 */
	private function answer_areas( string $country, string $town_key, string $query, string $token ): void {
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}

		wp_send_json_success( [ 'request_token' => $token ] + $this->areas( $country, $town_key, $query ) );
	}

	/** @return array<string, mixed> The areas, from the shop's place cache when they were asked for before. */
	private function areas( string $country, string $town_key, string $query ): array {
		$ticket = $this->cache_lookup( 'search', $country, $town_key, $query, '1|areas', 1 );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$payload = $this->areas_result( $country, $town_key, $query );
		$this->cache_set( $ticket, $payload );

		return $payload;
	}

	/** @return array{items: list<array<string, mixed>>, page: int, total: int, has_more: false, has_pack: bool} */
	public function areas_result( string $country, string $town_key, string $query ): array {
		$town  = '' !== $town_key ? $this->resolver->require_valid_key( $town_key, $country ) : null;
		$found = null !== $town && $town->isLocality() && null !== $this->nearby ? ( $this->nearby )( $town, $query, 25 ) : [];

		return [
			'items'    => array_map(
				static fn ( CanonicalLocation $place ): array => [ 'key' => $place->location_key, 'name' => $place->canonical_name, 'type' => $place->location_type->value, 'label' => $place->canonical_name, 'breadcrumb' => '' ],
				$found
			),
			'page'     => 1,
			'total'    => count( $found ),
			'has_more' => false,
			'has_pack' => $this->country_has_locality_pack( $country ),
		];
	}

	public function handle_postcode(): void {
		$this->verify( self::POSTCODE_ACTION );
		$country   = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_REQUEST['country'] ?? '' ) ) ) );
		$parent    = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['parent_key'] ?? '' ) ) );
		$ticket = $this->cache_lookup( 'postcode', $country, $parent, '', '', 1 );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached + $this->with_areas( $country, $parent ) );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}
		$visible = $this->postcodes instanceof GeographyPostcodeRelevance
			? $this->postcodes->is_visible( $country, $parent )
			: $this->country_requires_postcode( $country );
		$payload = [ 'required' => $visible, 'visible' => $visible ];
		$this->cache_set( $ticket, $payload );
		wp_send_json_success( $payload + $this->with_areas( $country, $parent ) );
	}

	/**
	 * The product page asks about the postcode once a town is picked. The town's areas travel with
	 * that answer, which saves the page a request of its own.
	 *
	 * @return array{areas?: list<array<string, mixed>>}
	 */
	private function with_areas( string $country, string $town_key ): array {
		if ( null === $this->nearby || '' === $town_key || empty( $_REQUEST['areas'] ) ) {
			return [];
		}

		return [ 'areas' => (array) ( $this->areas( $country, $town_key, '' )['items'] ?? [] ) ];
	}

	/**
	 * @return array{key:string,name:string,type:string,code?:string}
	 */
	public function customer_item( \CetechDeliveryEngine\Domain\Geography\CanonicalLocation $location ): array {
		$breadcrumb = $this->locations->display_breadcrumb( $location );
		$label      = '' !== $breadcrumb ? $location->canonical_name . ' — ' . $breadcrumb : $location->canonical_name;
		$item       = [
			'key'        => $location->location_key,
			'name'       => $location->canonical_name,
			'type'       => $location->location_type->value,
			'label'      => $label,
			'breadcrumb' => $breadcrumb,
		];
		$code = $this->public_woo_code( $location );
		if ( '' !== $code ) {
			$item['code'] = $code;
		}

		return $item;
	}

	private function public_woo_code( \CetechDeliveryEngine\Domain\Geography\CanonicalLocation $location ): string {
		if ( ! $this->mappings instanceof \CetechDeliveryEngine\Domain\Geography\ProviderMappingRepositoryInterface ) {
			return '';
		}

		$external = $this->mappings->find_external_id( $location->id, \CetechDeliveryEngine\Domain\Enum\GeographyProvider::WooCommerce );
		if ( ! is_string( $external ) || '' === $external ) {
			return '';
		}

		if ( $location->isCountry() ) {
			return strtoupper( $location->country_code );
		}

		$parts = explode( ':', $external );
		$code  = strtoupper( trim( (string) end( $parts ) ) );

		return '' !== $code && ctype_alnum( $code ) ? $code : '';
	}

	/**
	 * Canonical administrative children for a country or parent, independent of Woo SELECT vs text.
	 *
	 * @return array<string, mixed>
	 */
	public function children_result( string $country, string $parent = '', string $type = '', int $page = 1, bool $served = false ): array {
		$country       = strtoupper( trim( $country ) );
		$location_type = GeographyLocationType::tryFrom( $type ) ?? GeographyLocationType::Administrative;
		$parent        = trim( $parent );
		$parent_location = '' !== $parent
			? $this->resolver->require_valid_key( $parent, $country )
			: $this->locations->find_country( $country );
		if ( null === $parent_location ) {
			return [
				'items'      => [],
				'page'       => max( 1, $page ),
				'has_more'   => false,
				'label'      => GeographyAdminLabels::shopper_label( $country ),
				'skip_admin' => GeographyLocationType::Administrative === $location_type,
			];
		}

		return $this->children_result_for( $parent_location, $country, $location_type, $page, $served );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function children_result_for( CanonicalLocation $parent_location, string $country, GeographyLocationType $location_type, int $page = 1, bool $served = false ): array {
		$page   = max( 1, $page );
		$limit  = 50;
		$offset = ( $page - 1 ) * $limit;
		if ( $served ) {
			$listed   = $this->served_children( $parent_location->id, $location_type, $country );
			$children = array_slice( $listed, $offset, $limit );
			$total    = count( $listed );
		} else {
			$children = $this->locations->list_children( $parent_location->id, $location_type, $limit, $offset );
			$total    = $this->locations->count_children( $parent_location->id, $location_type );
		}

		$result = [
			'items'      => array_map( [ $this, 'customer_item' ], $children ),
			'page'       => $page,
			'total'      => $total,
			'has_more'   => ( $page * $limit ) < $total,
			'label'      => GeographyAdminLabels::shopper_label( $country ),
			'skip_admin' => GeographyLocationType::Administrative === $location_type && 0 === $total,
		];
		if ( $served ) {
			$result['has_pack']  = $this->country_has_locality_pack( $country );
			$result['asks_area'] = null !== $this->asks_area && ( $this->asks_area )( $country );
		}

		return $result;
	}

	/**
	 * The places a shopper may choose from. A region with no town is left out when the country's
	 * other regions have towns: it is an old name (Brong-Ahafo), and choosing it leads nowhere.
	 *
	 * @return list<CanonicalLocation>
	 */
	private function served_children( int $parent_id, GeographyLocationType $type, string $country ): array {
		$scope  = $this->served?->scope( $country );
		$out    = [];
		$offset = 0;
		do {
			$page = $this->locations->list_children( $parent_id, $type, 250, $offset );
			foreach ( $page as $child ) {
				if ( ! $scope instanceof ServedPlaceScope || $scope->touches( $child ) ) {
					$out[] = $child;
				}
			}
			$offset += 250;
		} while ( 250 === count( $page ) );

		if ( GeographyLocationType::Administrative !== $type || ! $this->country_has_locality_pack( $country ) ) {
			return $out;
		}
		$with_towns = array_values(
			array_filter( $out, fn ( CanonicalLocation $child ): bool => $this->locations->count_localities( $country, $child->id ) > 0 )
		);

		return [] === $with_towns ? $out : $with_towns;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function search_result( string $country, string $parent, string $query, int $page = 1, string $token = '', bool $served = false ): array {
		$country         = strtoupper( trim( $country ) );
		$parent_supplied = '' !== trim( $parent );
		$parent_location = $parent_supplied ? $this->resolver->require_valid_key( $parent, $country ) : null;
		if ( $parent_supplied && null === $parent_location ) {
			return [
				'items'         => [],
				'page'          => $page,
				'total'         => 0,
				'has_pack'      => $this->country_has_locality_pack( $country ),
				'error'         => 'invalid_parent',
				'request_token' => $token,
			];
		}

		return $this->locality_page( $country, $parent_location?->id, $query, $page, $token, $served );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function locality_page( string $country, ?int $parent_id, string $query, int $page, string $token, bool $served ): array {
		$limit  = 25;
		$scope  = $served ? $this->served?->scope( $country ) : null;
		$places = $this->locations->search_localities( $country, $parent_id, $query, $limit, ( $page - 1 ) * $limit, $scope );
		$items  = array_map( [ $this, 'customer_item' ], $places );
		if ( $served ) {
			$items = $this->with_regions( $items, $places );
		}
		$total = $this->locations->count_localities( $country, $parent_id, $query, $scope );

		return [
			'items'         => $items,
			'page'          => $page,
			'request_token' => $token,
			'total'         => $total,
			'has_more'      => ( $page * $limit ) < $total,
			'has_pack'      => $this->country_has_locality_pack( $country ),
		];
	}

	/**
	 * Names each town's region, so a shopper who starts with the town does not choose the region too.
	 *
	 * @param list<array<string, mixed>> $items
	 * @param list<CanonicalLocation>    $places The same places, in the same order.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function with_regions( array $items, array $places ): array {
		$ids = [];
		foreach ( $places as $place ) {
			array_push( $ids, ...self::ancestor_ids( $place ) );
		}
		$regions = [];
		foreach ( [] === $ids ? [] : $this->locations->find_by_ids( array_values( array_unique( $ids ) ) ) as $ancestor ) {
			if ( $ancestor->isActive() && $ancestor->isAdministrative() && 1 === ( $ancestor->administrative_level ?? 1 ) ) {
				$regions[ $ancestor->id ] = [
					'key'  => $ancestor->location_key,
					'name' => $ancestor->canonical_name,
					'code' => $this->public_woo_code( $ancestor ),
				];
			}
		}
		foreach ( $places as $index => $place ) {
			foreach ( self::ancestor_ids( $place ) as $id ) {
				if ( isset( $regions[ $id ] ) ) {
					$items[ $index ]['region'] = $regions[ $id ];
					break;
				}
			}
		}

		return $items;
	}

	/**
	 * @return list<int>
	 */
	private static function ancestor_ids( CanonicalLocation $place ): array {
		$ids = array_map( 'intval', array_filter( explode( '/', $place->ancestry_path ) ) );
		if ( null !== $place->parent_location_id ) {
			$ids[] = $place->parent_location_id;
		}

		return array_values( array_unique( array_diff( $ids, [ $place->id, 0 ] ) ) );
	}

	public function country_has_locality_pack( string $country_code ): bool {
		foreach ( $this->packs->list_all() as $pack ) {
			if ( $pack->country_code === strtoupper( $country_code ) && $pack->has_usable_dataset() ) {
				return true;
			}
		}

		return false;
	}

	private function country_requires_postcode( string $country_code ): bool {
		$countries = apply_filters( 'cetech_de_postcode_required_countries', [] );
		if ( is_array( $countries ) && in_array( strtoupper( $country_code ), array_map( 'strtoupper', $countries ), true ) ) {
			return true;
		}

		return false;
	}

	/** The product page asks for the places served; the cart editor and other callers get every place. */
	private function served_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verify() ran first; read-only list.
		return $this->served instanceof ServedPlaces && '1' === (string) ( $_REQUEST['served'] ?? '' );
	}

	private function allow_request(): bool {
		return ( new ClientRequestBudget( 'cetech_de_geo_rl_', self::RATE_LIMIT ) )->allow( (string) ( $_SERVER['REMOTE_ADDR'] ?? '0' ) );
	}

	private function cache_lookup( string $kind, string $country, string $parent, string $query, string $extra, int $page ): ?ManagedGeographyCacheTicket {
		try {
			$cache = $this->managed_cache ??= new ManagedGeographyCache();
			$identity = $cache->identity(
				function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1,
				$kind, $country, $parent, $query, $extra, $page,
				(string) get_option( GeographyPackService::REVISION_OPTION, '0' ),
				function_exists( 'get_locale' ) ? get_locale() : 'en_US'
			);
			return $cache->lookup( $identity );
		} catch ( \Throwable ) {
			return null;
		}
	}

	private function cache_set( ?ManagedGeographyCacheTicket $ticket, array $payload ): void {
		if ( null === $ticket ) { return; }
		try {
			$this->managed_cache?->publish( $ticket, $payload );
		} catch ( \Throwable ) {
			// Derived cache storage never changes the fresh geography response.
		}
	}

	private function verify( string $action ): void {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['nonce'] ) ) : '';
		if ( ! StorefrontRequestCheck::passes( $nonce, $action ) ) {
			wp_send_json_error( [ 'message' => __( 'Please refresh and try again.', 'cetech-woocommerce-delivery-engine' ) ], 400 );
		}
	}
}
