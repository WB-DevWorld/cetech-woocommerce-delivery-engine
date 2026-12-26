<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\Destination\WooCommerceCountryCatalog;
use CetechDeliveryEngine\Application\Geography\AdminGeographyEndpoint;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\GeographyPackSource;
use CetechDeliveryEngine\Application\Geography\GeographyPackSourceException;
use CetechDeliveryEngine\Application\Geography\LocalPlaceNames;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\GeographyProvider;

final class LocationPacksPage {

	public const SLUG = 'cetech-delivery-engine-location-packs';

	private const ACTION_INSTALL = 'cetech_de_install_location_pack';

	private const ACTION_TICK = 'cetech_de_tick_location_pack';

	private const ACTION_RECONCILE = 'cetech_de_reconcile_legacy_coverage';

	private const ACTION_ADD_NAME = 'cetech_de_add_local_place_name';

	private const ACTION_REMOVE_NAME = 'cetech_de_remove_local_place_name';

	private const ACTION_SAVE_REGIONS = 'cetech_de_save_checkout_regions';

	private const REGIONS_PER_PAGE = 100;

	public function __construct(
		private GeographyPackService $packs,
		private AdminActionHandler $action_handler,
		private ?Schema6CoverageUpgradeService $upgrade = null,
		private ?LocalPlaceNames $place_names = null,
		private ?ConfigurationAuditLogger $audit_logger = null,
		private ?CheckoutRegionMap $regions = null
	) {
	}

	public function handle_actions(): void {
		try {
			$this->handle_pack_actions();
		} catch ( GeographyPackSourceException $exception ) {
			$this->action_handler->notices()->flash_error( $exception->getMessage() );
		}
		$this->handle_name_actions();
		$this->handle_region_actions();
	}

	private function handle_region_actions(): void {
		if ( ! $this->regions instanceof CheckoutRegionMap || ! $this->action_handler->verify_post( self::ACTION_SAVE_REGIONS, self::ACTION_SAVE_REGIONS, 'manage_delivery_zones', self::SLUG ) ) {
			return;
		}
		$country = $this->country_field( $_POST['region_country'] ?? '' );
		$region  = is_array( $_POST['region'] ?? null ) ? wp_unslash( $_POST['region'] ) : [];
		$town    = is_array( $_POST['town'] ?? null ) ? wp_unslash( $_POST['town'] ) : [];
		$before  = $this->regions->entries( $country );
		$changes = [];
		foreach ( $before as $code => $entry ) {
			if ( ! isset( $region[ $code ], $town[ $code ] ) ) {
				continue;
			}
			$row = [
				'region' => sanitize_text_field( (string) $region[ $code ] ),
				'town'   => sanitize_text_field( (string) $town[ $code ] ),
			];
			if ( $row['region'] !== $entry['region'] || $row['town'] !== $entry['town'] ) {
				$changes[ $code ] = $row;
			}
		}
		if ( [] !== $changes ) {
			$this->regions->save( $country, $changes );
			$this->audit_logger?->log( 'updated', 'checkout_region_map', 0, array_intersect_key( $before, $changes ), $changes );
		}
		$this->action_handler->notices()->flash_success( __( 'The matching of cities to regions is saved. The checkout uses it from now on.', 'cetech-woocommerce-delivery-engine' ) );
		$this->action_handler->redirect( self::SLUG, [ 'region_page' => max( 1, (int) ( $_POST['region_page'] ?? 1 ) ) ] );
	}

	private function handle_name_actions(): void {
		if ( ! $this->place_names instanceof LocalPlaceNames ) {
			return;
		}
		$add    = $this->action_handler->verify_post( self::ACTION_ADD_NAME, self::ACTION_ADD_NAME, 'manage_delivery_zones', self::SLUG );
		$remove = ! $add && $this->action_handler->verify_post( self::ACTION_REMOVE_NAME, self::ACTION_REMOVE_NAME, 'manage_delivery_zones', self::SLUG );
		if ( ! $add && ! $remove ) {
			return;
		}
		$place_id = (int) ( $_POST['place_id'] ?? 0 );
		$name     = sanitize_text_field( wp_unslash( (string) ( $_POST['local_name'] ?? '' ) ) );
		if ( $add ) {
			$problem = $this->place_names->add( $place_id, $name );
			$done    = '' === $problem;
			$message = $done
				/* translators: %s: local place name */
				? sprintf( __( '"%s" added. Shoppers can find the place by this name now.', 'cetech-woocommerce-delivery-engine' ), $name )
				: $problem;
		} else {
			$done    = $this->place_names->remove( $place_id, $name );
			$message = $done
				/* translators: %s: local place name */
				? sprintf( __( '"%s" removed.', 'cetech-woocommerce-delivery-engine' ), $name )
				: __( 'Only names added by staff can be removed here.', 'cetech-woocommerce-delivery-engine' );
		}
		if ( $done ) {
			$this->audit_logger?->log( $add ? 'created' : 'deleted', 'local_place_name', $place_id, $add ? null : [ 'name' => $name ], $add ? [ 'name' => $name ] : null );
			$this->action_handler->notices()->flash_success( $message );
		} else {
			$this->action_handler->notices()->flash_error( $message );
		}
		$this->action_handler->redirect(
			self::SLUG,
			[
				'place_country' => rawurlencode( $this->country_field( $_POST['place_country'] ?? '' ) ),
				'place_q'       => rawurlencode( sanitize_text_field( wp_unslash( (string) ( $_POST['place_q'] ?? '' ) ) ) ),
			]
		);
	}

	private function handle_pack_actions(): void {
		if ( $this->action_handler->verify_post( self::ACTION_INSTALL, self::ACTION_INSTALL, 'manage_delivery_zones', self::SLUG ) ) {
			$country = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_POST['country_code'] ?? '' ) ) ) );
			if ( 2 !== strlen( $country ) || ! ctype_alpha( $country ) ) {
				$this->action_handler->notices()->flash_error( __( 'Choose a country.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}
			// A chosen file wins over the download that is selected in the form.
			$source   = sanitize_key( (string) ( $_POST['pack_source'] ?? '' ) );
			$has_file = isset( $_FILES['pack_file'] ) && is_array( $_FILES['pack_file'] ) && UPLOAD_ERR_NO_FILE !== (int) ( $_FILES['pack_file']['error'] ?? UPLOAD_ERR_NO_FILE );
			$path     = '';
			if ( ! $has_file && ( GeographyProvider::CetechPlaces->value === $source || GeographyProvider::GeoNames->value === $source ) ) {
				$this->packs->queue_official_download( $country, GeographyProvider::from( $source ) );
				$this->action_handler->notices()->flash_success(
					sprintf(
						/* translators: 1: name of the town list, 2: country code */
						__( 'The %1$s for %2$s is being downloaded. This continues in the background. Reload this page to see the progress.', 'cetech-woocommerce-delivery-engine' ),
						$this->provider_label( $source ),
						$country
					)
				);
				return;
			}

			if ( ! $has_file && 'upload' === $source ) {
				$this->action_handler->notices()->flash_error( __( 'Choose a file first, or choose a list to download.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}

			if ( $has_file && UPLOAD_ERR_OK !== (int) $_FILES['pack_file']['error'] ) {
				$this->action_handler->notices()->flash_error( __( 'The file did not arrive. It may be too large for your server. Try the .zip file, or use the download instead.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}

			if ( $has_file ) {
				$tmp  = (string) ( $_FILES['pack_file']['tmp_name'] ?? '' );
				$name = sanitize_file_name( (string) ( $_FILES['pack_file']['name'] ?? '' ) );
				$path = $this->packs->store_upload( $country, $tmp, $name );
				if ( '' === $path ) {
					$this->action_handler->notices()->flash_error( __( 'The file could not be saved. Use the country’s .txt or .zip file.', 'cetech-woocommerce-delivery-engine' ) );
					return;
				}
			}

			$op       = sanitize_key( (string) ( $_POST['pack_op'] ?? 'install' ) );
			$provider = '' !== $path ? GeographyPackSource::detect( $path ) : GeographyProvider::GeoNames;
			$pack     = match ( $op ) {
				'update' => $this->packs->update( $country, $path, $provider ),
				'retry' => $this->packs->retry( (int) ( $_POST['pack_id'] ?? 0 ), $path ),
				default => $this->packs->install( $country, $path, $provider ),
			};
			if ( GeographyPackStatus::Failed === $pack->status ) {
				$message = '' !== $pack->last_error
					? $pack->last_error
					: sprintf(
						/* translators: %s country code */
						__( 'The town list for %s has a problem and was not loaded.', 'cetech-woocommerce-delivery-engine' ),
						$country
					);
				$this->action_handler->notices()->flash_error( $message );

				return;
			}
			if ( '' !== $path && is_readable( $path ) ) {
				$this->packs->tick( $pack->id, $path, 100 );
				$pack = $this->packs->find( $pack->id ) ?? $pack;
				if ( GeographyPackStatus::Failed === $pack->status ) {
					$message = '' !== $pack->last_error
						? $pack->last_error
						: sprintf(
							/* translators: %s country code */
							__( 'The town list for %s could not be loaded.', 'cetech-woocommerce-delivery-engine' ),
							$country
						);
					$this->action_handler->notices()->flash_error( $message );

					return;
				}
			}
			$this->action_handler->notices()->flash_success(
				sprintf(
					/* translators: %s country code */
					__( 'The town list for %s is being loaded. This continues in the background. Reload this page to see the progress.', 'cetech-woocommerce-delivery-engine' ),
					$country
				)
			);
		}

		if ( $this->action_handler->verify_post( self::ACTION_TICK, self::ACTION_TICK, 'manage_delivery_zones', self::SLUG ) ) {
			$pack_id = (int) ( $_POST['pack_id'] ?? 0 );
			$op      = sanitize_key( (string) ( $_POST['pack_op'] ?? 'retry' ) );
			if ( 'retry' === $op ) {
				$this->packs->retry( $pack_id );
			}
			$this->packs->tick( $pack_id, '', 150 );
		}

		if ( $this->action_handler->verify_post( self::ACTION_RECONCILE, self::ACTION_RECONCILE, 'manage_delivery_zones', self::SLUG ) ) {
			if ( ! $this->upgrade instanceof Schema6CoverageUpgradeService ) {
				$this->action_handler->notices()->flash_error( __( 'Checking the older Delivery Areas is not available.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}
			$result = $this->upgrade->reconcile( true );
			$migration = is_array( $result['migration'] ?? null ) ? $result['migration'] : [];
			$this->action_handler->notices()->flash_success(
				sprintf(
					/* translators: 1: scanned, 2: skipped manual, 3: reconciled, 4: still review, 5: activated */
					__( 'Finished. Delivery Areas checked: %1$d. Left alone because staff set them up: %2$d. Matched to the town list: %3$d. Still need your check: %4$d. Now in use: %5$d.', 'cetech-woocommerce-delivery-engine' ),
					(int) ( $migration['scanned'] ?? 0 ),
					(int) ( $migration['skipped_manual'] ?? 0 ),
					(int) ( $migration['reconciled'] ?? 0 ),
					(int) ( $migration['still_review_required'] ?? 0 ),
					(int) ( $migration['activated'] ?? 0 )
				)
			);
			$warnings = is_array( $migration['warnings'] ?? null ) ? $migration['warnings'] : [];
			if ( [] !== $warnings ) {
				$this->action_handler->notices()->flash_warning(
					sprintf(
						/* translators: %d warning count */
						_n( '%d place needs a look.', '%d places need a look.', count( $warnings ), 'cetech-woocommerce-delivery-engine' ),
						count( $warnings )
					)
				);
			}
		}
	}

	public function render(): void {
		AdminPageAccess::require_capability( 'manage_delivery_zones' );
		$this->action_handler->notices()->render_notices();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Location Packs', 'cetech-woocommerce-delivery-engine' ) . '</h1>';
		echo '<p>' . esc_html__( 'A location pack is the list of regions and towns of one country. Customers choose their town from it, and you use it to set up Delivery Areas. Without a pack, no towns are shown for that country.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows      = $this->packs->list_public();
		$countries = WooCommerceCountryCatalog::options();

		echo '<h2>' . esc_html__( 'Get a town list', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data">';
		AdminFormHelper::nonce_field( self::ACTION_INSTALL );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_INSTALL ) . '" />';
		$country  = $this->default_country_code();
		$selected = GeographyPackSource::recommended( $country )->value;
		echo '<table class="form-table"><tr><th><label for="cetech-de-pack-country">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		$this->render_country_field( $countries, 'cetech-de-pack-country', 'country_code', $country );
		echo '</td></tr><tr><th><label for="cetech-de-pack-source">' . esc_html__( 'Town list', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<select id="cetech-de-pack-source" name="pack_source" aria-describedby="cetech-de-pack-source-help">';
		foreach ( [
			GeographyProvider::CetechPlaces->value => __( 'Download the CETECH town list (Ghana)', 'cetech-woocommerce-delivery-engine' ),
			GeographyProvider::GeoNames->value     => __( 'Download from GeoNames (any country)', 'cetech-woocommerce-delivery-engine' ),
			'upload'                               => __( 'Use the file I choose below', 'cetech-woocommerce-delivery-engine' ),
		] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . ( $selected === $value ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" id="cetech-de-pack-source-help">' . esc_html__( 'Both lists are free. For Ghana, use the CETECH list: it has the 16 regions and 261 districts, and more towns. CETECH staff have checked part of the names. Your Delivery Areas and prices keep the same places, although some names are corrected. After you load it, GeoNames can no longer be used for that country.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-file">' . esc_html__( 'Or upload a file', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<input type="file" id="cetech-de-pack-file" name="pack_file" accept=".txt,.zip,text/plain,application/zip" />';
		echo '<p class="description">' . esc_html__( 'Only needed when the download does not work. Use the country’s .zip or .txt file of either list. If you choose a file, it is used instead of the download.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-op">' . esc_html__( 'What to do', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<select id="cetech-de-pack-op" name="pack_op"><option value="install">' . esc_html__( 'Load the list, or continue loading', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="update">' . esc_html__( 'Replace with a newer list', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="retry">' . esc_html__( 'Try the current list again', 'cetech-woocommerce-delivery-engine' ) . '</option></select>';
		echo '</td></tr></table>';
		submit_button( __( 'Load town list', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Your town lists', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Places loaded', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Loaded on', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Actions', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '</tr></thead><tbody>';
		if ( [] === $rows ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No town lists yet. Without one, customers can’t choose their town.', 'cetech-woocommerce-delivery-engine' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$status  = (string) ( $row['status'] ?? '' );
			$country = (string) $row['country_code'];
			echo '<tr>';
			echo '<td>' . esc_html( $countries[ $country ] ?? $country );
			$this->render_pack_details( $row );
			echo '</td>';
			echo '<td>' . esc_html( self::status_label( $status ) ) . '</td>';
			$progress = is_array( $row['updated_progress'] ?? null ) ? $row['updated_progress'] : [];
			echo '<td>' . esc_html( number_format( (int) ( $progress['imported'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['installed_at'] ?? '—' ) ) . '</td><td>';
			if ( GeographyPackStatus::Failed->value === $status || GeographyPackStatus::Importing->value === $status || GeographyPackStatus::Pending->value === $status ) {
				echo '<form method="post" style="display:inline">';
				AdminFormHelper::nonce_field( self::ACTION_TICK );
				echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_TICK ) . '" />';
				echo '<input type="hidden" name="pack_id" value="' . esc_attr( (string) $row['id'] ) . '" />';
				echo '<input type="hidden" name="pack_op" value="retry" />';
				submit_button( __( 'Continue or try again', 'cetech-woocommerce-delivery-engine' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			if ( '' !== (string) ( $row['last_error'] ?? '' ) ) {
				echo '<p class="description">' . esc_html( (string) $row['last_error'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		$credits = array_unique( array_filter( array_map( static fn ( array $row ): string => (string) ( $row['attribution_text'] ?? '' ), $rows ) ) );
		if ( [] !== $credits ) {
			echo '<p>' . esc_html__( 'The licences ask for this credit. Put it on a public page of the shop, for example "About" or "Legal":', 'cetech-woocommerce-delivery-engine' ) . '</p><ul class="ul-disc">';
			foreach ( $credits as $credit ) {
				echo '<li>' . esc_html( $credit ) . '</li>';
			}
			echo '</ul>';
		}

		$this->render_checkout_regions();
		$this->render_place_names();

		echo '<h2>' . esc_html__( 'Match older Delivery Areas to the town list', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html__( 'Only needed if your Delivery Areas were made before you loaded a town list. It looks at areas that have no places yet or still need your check. Areas that staff set up are never changed.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="post">';
		AdminFormHelper::nonce_field( self::ACTION_RECONCILE );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RECONCILE ) . '" />';
		submit_button( __( 'Match older areas now', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
		echo '</form>';
		echo '</div>';
	}

	/** Shown only while another plugin fills the region field of the checkout with its own list. */
	private function render_checkout_regions(): void {
		foreach ( $this->regions?->countries() ?? [] as $country ) {
			$entries = $this->regions->entries( $country );
			$open    = count( array_filter( $entries, static fn ( array $entry ): bool => '' === $entry['region'] ) );
			// The ones that need a choice first.
			uasort( $entries, static fn ( array $a, array $b ): int => [ '' !== $a['region'], $a['label'] ] <=> [ '' !== $b['region'], $b['label'] ] );
			$pages = (int) ceil( count( $entries ) / self::REGIONS_PER_PAGE );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading only.
			$page  = min( $pages, max( 1, (int) ( $_GET['region_page'] ?? 1 ) ) );
			$id    = 'cetech-de-checkout-regions-' . strtolower( $country );

			/* translators: %s: country name */
			echo '<h2 id="' . esc_attr( $id ) . '">' . esc_html( sprintf( __( 'Cities at the checkout: %s', 'cetech-woocommerce-delivery-engine' ), WooCommerceCountryCatalog::options()[ $country ] ?? $country ) ) . '</h2>';
			echo '<p>' . esc_html__( 'Another plugin replaced the regions at the checkout with its own list of cities. Delivery Areas and prices work with regions and towns, so each city needs its region here. Check the suggestions and correct them where needed.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			if ( 0 < $open ) {
				echo '<p><strong>' . esc_html(
					sprintf(
						/* translators: %d: number of cities */
						_n( '%d city still needs a region. Customers who choose it can only order when they chose the same town on the product.', '%d cities still need a region. Customers who choose one of them can only order when they chose the same town on the product.', $open, 'cetech-woocommerce-delivery-engine' ),
						$open
					)
				) . '</strong></p>';
			}
			echo '<form method="post">';
			AdminFormHelper::nonce_field( self::ACTION_SAVE_REGIONS );
			echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_SAVE_REGIONS ) . '" />';
			echo '<input type="hidden" name="region_country" value="' . esc_attr( $country ) . '" /><input type="hidden" name="region_page" value="' . esc_attr( (string) $page ) . '" />';
			echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'City at the checkout', 'cetech-woocommerce-delivery-engine' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Region', 'cetech-woocommerce-delivery-engine' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Town', 'cetech-woocommerce-delivery-engine' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $entries, ( $page - 1 ) * self::REGIONS_PER_PAGE, self::REGIONS_PER_PAGE, true ) as $code => $entry ) {
				/* translators: %s: city name */
				$region_label = sprintf( __( 'Region of %s', 'cetech-woocommerce-delivery-engine' ), $entry['label'] );
				/* translators: %s: city name */
				$town_label = sprintf( __( 'Town of %s', 'cetech-woocommerce-delivery-engine' ), $entry['label'] );
				echo '<tr><td>' . esc_html( $entry['label'] ) . '</td>';
				echo '<td><select name="region[' . esc_attr( (string) $code ) . ']" aria-label="' . esc_attr( $region_label ) . '"><option value="">' . esc_html__( 'Choose a region', 'cetech-woocommerce-delivery-engine' ) . '</option>';
				foreach ( WooCommerceRegions::native( $country ) as $region => $name ) {
					echo '<option value="' . esc_attr( (string) $region ) . '"' . ( (string) $region === $entry['region'] ? ' selected="selected"' : '' ) . '>' . esc_html( $name ) . '</option>';
				}
				echo '</select></td>';
				echo '<td><input type="text" name="town[' . esc_attr( (string) $code ) . ']" value="' . esc_attr( $entry['town'] ) . '" aria-label="' . esc_attr( $town_label ) . '" /></td>';
				echo '<td>' . esc_html(
					match ( $entry['source'] ) {
						'staff'     => __( 'Set by staff', 'cetech-woocommerce-delivery-engine' ),
						'suggested' => __( 'Suggested', 'cetech-woocommerce-delivery-engine' ),
						default     => __( 'Needs a region', 'cetech-woocommerce-delivery-engine' ),
					}
				) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="description">' . esc_html__( 'Leave the town empty when an entry stands for a whole region. Choose no region to go back to our suggestion.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			submit_button( __( 'Save the cities', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
			echo '</form>';
			if ( 1 < $pages ) {
				echo '<p>' . wp_kses_post( (string) paginate_links( [ 'base' => add_query_arg( 'region_page', '%#%' ), 'format' => '', 'current' => $page, 'total' => $pages ] ) ) . '</p>';
			}
		}
	}

	private function render_place_names(): void {
		if ( ! $this->place_names instanceof LocalPlaceNames ) {
			return;
		}
		// Reading only: the search changes nothing.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$country = $this->country_field( $_GET['place_country'] ?? '' );
		$country = '' !== $country ? $country : $this->default_country_code();
		$query   = sanitize_text_field( wp_unslash( (string) ( $_GET['place_q'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<h2 id="cetech-de-local-names">' . esc_html__( 'Local names', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html__( 'Add the names people really use for a place. Shoppers can then find the place by that name, and an address typed with it matches. The place itself, its price and its delivery area do not change.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '#cetech-de-local-names">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="cetech-de-place-country">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		$this->render_country_field( WooCommerceCountryCatalog::options(), 'cetech-de-place-country', 'place_country', $country );
		echo ' ';
		echo '<label for="cetech-de-place-q">' . esc_html__( 'Place', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<input type="search" id="cetech-de-place-q" name="place_q" value="' . esc_attr( $query ) . '" /> ';
		submit_button( __( 'Find place', 'cetech-woocommerce-delivery-engine' ), 'secondary', '', false );
		echo '</form>';
		if ( '' === $query || '' === $country ) {
			return;
		}

		$places = $this->place_names->search( $country, $query );
		if ( [] === $places ) {
			echo '<p>' . esc_html__( 'No place starts with that name. Try the first letters only, or another spelling.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			return;
		}
		echo '<div style="overflow-x:auto;margin-top:1em"><table class="widefat striped"><thead><tr>';
		foreach ( [
			__( 'Place', 'cetech-woocommerce-delivery-engine' ),
			__( 'District and region', 'cetech-woocommerce-delivery-engine' ),
			__( 'Other names in the list', 'cetech-woocommerce-delivery-engine' ),
			__( 'Local names added by staff', 'cetech-woocommerce-delivery-engine' ),
		] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $places as $place ) {
			echo '<tr><td><strong>' . esc_html( $place['name'] ) . '</strong></td><td>' . esc_html( $place['area'] ) . '</td>';
			echo '<td>' . esc_html( [] !== $place['other_names'] ? implode( ', ', $place['other_names'] ) : '—' ) . '</td><td>';
			foreach ( $place['staff_names'] as $name ) {
				echo '<form method="post" style="margin-bottom:6px">';
				$this->name_form_fields( self::ACTION_REMOVE_NAME, $place['id'], $country, $query );
				echo '<input type="hidden" name="local_name" value="' . esc_attr( $name ) . '" />' . esc_html( $name ) . ' ';
				/* translators: %s: local place name */
				echo '<button type="submit" class="button-link button-link-delete" aria-label="' . esc_attr( sprintf( __( 'Remove %s', 'cetech-woocommerce-delivery-engine' ), $name ) ) . '">' . esc_html__( 'Remove', 'cetech-woocommerce-delivery-engine' ) . '</button></form>';
			}
			echo '<form method="post">';
			$this->name_form_fields( self::ACTION_ADD_NAME, $place['id'], $country, $query );
			/* translators: %s: place name */
			echo '<input type="text" name="local_name" required maxlength="' . esc_attr( (string) LocalPlaceNames::MAX_LENGTH ) . '" aria-label="' . esc_attr( sprintf( __( 'New local name for %s', 'cetech-woocommerce-delivery-engine' ), $place['name'] ) ) . '" /> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Add name', 'cetech-woocommerce-delivery-engine' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
		if ( LocalPlaceNames::SEARCH_LIMIT === count( $places ) ) {
			echo '<p class="description">' . esc_html__( 'Only the first places are shown. Type more letters to narrow the search.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
	}

	private function name_form_fields( string $action, int $place_id, string $country, string $query ): void {
		// Several of these forms are on the page, so the nonce field has no id.
		echo AdminFormHelper::nonce_field_html( $action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( [
			'cetech_de_action' => $action,
			'place_id'         => (string) $place_id,
			'place_country'    => $country,
			'place_q'          => $query,
		] as $field => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	private function country_field( mixed $value ): string {
		$country = strtoupper( sanitize_text_field( wp_unslash( is_string( $value ) ? $value : '' ) ) );

		return 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
	}

	private function provider_label( string $provider ): string {
		return match ( $provider ) {
			GeographyProvider::CetechPlaces->value => __( 'CETECH town list', 'cetech-woocommerce-delivery-engine' ),
			GeographyProvider::GeoNames->value     => __( 'GeoNames town list', 'cetech-woocommerce-delivery-engine' ),
			default                                => $provider,
		};
	}

	/** The words staff see for a stored pack status. */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			GeographyPackStatus::Pending->value   => __( 'Waiting to start', 'cetech-woocommerce-delivery-engine' ),
			GeographyPackStatus::Importing->value => __( 'Loading', 'cetech-woocommerce-delivery-engine' ),
			GeographyPackStatus::Ready->value     => __( 'Ready', 'cetech-woocommerce-delivery-engine' ),
			GeographyPackStatus::Failed->value    => __( 'Needs attention', 'cetech-woocommerce-delivery-engine' ),
			default                               => $status,
		};
	}

	/**
	 * @param array<string, string> $countries ISO-2 code => name.
	 */
	private function render_country_field( array $countries, string $id, string $name, string $default ): void {
		if ( [] === $countries ) {
			echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $default ) . '" maxlength="2" class="regular-text" />';
			echo '<p class="description">' . esc_html__( 'Two letters, for example GH for Ghana.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		echo '<option value="">' . esc_html__( 'Select a country', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $countries as $code => $label ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $default, $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Facts only support staff need, closed by default.
	 *
	 * @param array<string, mixed> $row
	 */
	private function render_pack_details( array $row ): void {
		$checksum = (string) ( $row['checksum'] ?? '' );
		$progress = is_array( $row['updated_progress'] ?? null ) ? $row['updated_progress'] : [];
		AdminPageLayout::open_technical_details();
		echo '<ul>';
		foreach ( [
			__( 'Provider', 'cetech-woocommerce-delivery-engine' ) => $this->provider_label( (string) $row['provider'] ),
			__( 'Version', 'cetech-woocommerce-delivery-engine' )  => (string) $row['dataset_version'],
			__( 'Checksum', 'cetech-woocommerce-delivery-engine' ) => '' !== $checksum ? substr( $checksum, 0, 16 ) : '—',
			__( 'Progress', 'cetech-woocommerce-delivery-engine' ) => trim( (string) ( $progress['imported'] ?? 0 ) . ' / ' . (string) ( $progress['processed'] ?? 0 ) . ' ' . (string) ( $progress['phase'] ?? '' ) ),
		] as $label => $value ) {
			echo '<li>' . esc_html( $label . ': ' . $value ) . '</li>';
		}
		$license     = (string) $row['license_name'];
		$license_url = (string) ( $row['license_url'] ?? '' );
		echo '<li>' . esc_html__( 'License', 'cetech-woocommerce-delivery-engine' ) . ': ' . ( '' !== $license_url ? '<a href="' . esc_url( $license_url ) . '">' . esc_html( $license ) . '</a>' : esc_html( $license ) ) . '</li>';
		echo '</ul>';
		AdminPageLayout::close_technical_details();
	}

	private function default_country_code(): string {
		if ( function_exists( 'wc_get_base_location' ) ) {
			$location = wc_get_base_location();
			$country  = strtoupper( (string) ( $location['country'] ?? '' ) );
			if ( preg_match( '/^[A-Z]{2}$/', $country ) ) {
				return $country;
			}
		}

		return '';
	}
}
