<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Geography;

use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\GeographyPackRepositoryInterface;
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

	public function __construct(
		private CanonicalLocationRepositoryInterface $locations,
		private CanonicalLocationResolver $resolver,
		private GeographyPackRepositoryInterface $packs,
		private ?\CetechDeliveryEngine\Domain\Geography\ProviderMappingRepositoryInterface $mappings = null,
		private ?GeographyPostcodeRelevance $postcodes = null,
		private ?ManagedGeographyCache $managed_cache = null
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

		$ticket = $this->cache_lookup( 'children', $country, $parent, $location_type->value, (string) $page, $page );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}

		$payload = $this->children_result_for( $parent_location, $country, $location_type, $page );
		$this->cache_set( $ticket, $payload );

		wp_send_json_success( $payload );
	}

	public function handle_search(): void {
		$this->verify( self::SEARCH_ACTION );
		$country = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_REQUEST['country'] ?? '' ) ) ) );
		$parent  = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['parent_key'] ?? '' ) ) );
		$query   = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['q'] ?? '' ) ) );
		$page    = max( 1, (int) ( $_REQUEST['page'] ?? 1 ) );
		$limit   = 25;
		$token   = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['request_token'] ?? '' ) ) );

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
		$ticket = $this->cache_lookup( 'search', $country, $parent, $query, (string) $page, $page );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			$cached['request_token'] = $token;
			wp_send_json_success( $cached );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}

		$items = [];
		foreach ( $this->locations->search_localities( $country, $parent_id, $query, $limit, ( $page - 1 ) * $limit ) as $location ) {
			$items[] = $this->customer_item( $location );
		}
		$total = $this->locations->count_localities( $country, $parent_id, $query );

		$payload = [
			'items'         => $items,
			'page'          => $page,
			'request_token' => $token,
			'total'         => $total,
			'has_more'      => ( $page * $limit ) < $total,
			'has_pack'      => $this->country_has_locality_pack( $country ),
		];
		$this->cache_set( $ticket, $payload );

		wp_send_json_success( $payload );
	}

	public function handle_postcode(): void {
		$this->verify( self::POSTCODE_ACTION );
		$country   = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_REQUEST['country'] ?? '' ) ) ) );
		$parent    = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['parent_key'] ?? '' ) ) );
		$ticket = $this->cache_lookup( 'postcode', $country, $parent, '', '', 1 );
		$cached = $ticket?->payload();
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}
		if ( ! $this->allow_request() ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}
		$visible = $this->postcodes instanceof GeographyPostcodeRelevance
			? $this->postcodes->is_visible( $country, $parent )
			: $this->country_requires_postcode( $country );
		$payload = [ 'required' => $visible, 'visible' => $visible ];
		$this->cache_set( $ticket, $payload );
		wp_send_json_success( $payload );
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
	public function children_result( string $country, string $parent = '', string $type = '', int $page = 1 ): array {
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
				'label'      => GeographyAdminLabels::administrative_area_label( $country ),
				'skip_admin' => GeographyLocationType::Administrative === $location_type,
			];
		}

		return $this->children_result_for( $parent_location, $country, $location_type, $page );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function children_result_for( \CetechDeliveryEngine\Domain\Geography\CanonicalLocation $parent_location, string $country, GeographyLocationType $location_type, int $page = 1 ): array {
		$page   = max( 1, $page );
		$limit  = 50;
		$offset = ( $page - 1 ) * $limit;
		$items  = [];
		foreach ( $this->locations->list_children( $parent_location->id, $location_type, $limit, $offset ) as $child ) {
			$items[] = $this->customer_item( $child );
		}
		$total = $this->locations->count_children( $parent_location->id, $location_type );

		return [
			'items'      => $items,
			'page'       => $page,
			'total'      => $total,
			'has_more'   => ( $page * $limit ) < $total,
			'label'      => GeographyAdminLabels::administrative_area_label( $country ),
			'skip_admin' => GeographyLocationType::Administrative === $location_type && 0 === $total,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function search_result( string $country, string $parent, string $query, int $page = 1, string $token = '' ): array {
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

		$limit     = 25;
		$parent_id = $parent_location?->id;
		$items     = [];
		foreach ( $this->locations->search_localities( $country, $parent_id, $query, $limit, ( $page - 1 ) * $limit ) as $location ) {
			$items[] = $this->customer_item( $location );
		}
		$total = $this->locations->count_localities( $country, $parent_id, $query );

		return [
			'items'         => $items,
			'page'          => $page,
			'request_token' => $token,
			'total'         => $total,
			'has_more'      => ( $page * $limit ) < $total,
			'has_pack'      => $this->country_has_locality_pack( $country ),
		];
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
