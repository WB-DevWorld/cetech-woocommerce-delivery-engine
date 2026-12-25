<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Geography\AdminGeographyEndpoint;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\GeographyPackSource;
use CetechDeliveryEngine\Application\Geography\GeographyPackSourceException;
use CetechDeliveryEngine\Application\Geography\LocalPlaceNames;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\GeographyProvider;

final class LocationPacksPage {

	public const SLUG = 'cetech-delivery-engine-location-packs';

	private const ACTION_INSTALL = 'cetech_de_install_location_pack';

	private const ACTION_TICK = 'cetech_de_tick_location_pack';

	private const ACTION_RECONCILE = 'cetech_de_reconcile_legacy_coverage';

	private const ACTION_ADD_NAME = 'cetech_de_add_local_place_name';

	private const ACTION_REMOVE_NAME = 'cetech_de_remove_local_place_name';

	public function __construct(
		private GeographyPackService $packs,
		private AdminActionHandler $action_handler,
		private ?Schema6CoverageUpgradeService $upgrade = null,
		private ?LocalPlaceNames $place_names = null,
		private ?ConfigurationAuditLogger $audit_logger = null
	) {
	}

	public function handle_actions(): void {
		try {
			$this->handle_pack_actions();
		} catch ( GeographyPackSourceException $exception ) {
			$this->action_handler->notices()->flash_error( $exception->getMessage() );
		}
		$this->handle_name_actions();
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
				$this->action_handler->notices()->flash_error( __( 'Enter a two-letter country code.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}
			$source   = sanitize_key( (string) ( $_POST['pack_source'] ?? '' ) );
			$path     = '';
			if ( GeographyProvider::CetechPlaces->value === $source || GeographyProvider::GeoNames->value === $source ) {
				$this->packs->queue_official_download( $country, GeographyProvider::from( $source ) );
				$this->action_handler->notices()->flash_success(
					sprintf(
						/* translators: 1: name of the place list, 2: country code */
						__( '%1$s for %2$s queued for background download.', 'cetech-woocommerce-delivery-engine' ),
						$this->provider_label( $source ),
						$country
					)
				);
				return;
			}

			if ( isset( $_FILES['pack_file'] ) && is_array( $_FILES['pack_file'] ) && (int) ( $_FILES['pack_file']['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_OK ) {
				$tmp  = (string) ( $_FILES['pack_file']['tmp_name'] ?? '' );
				$name = sanitize_file_name( (string) ( $_FILES['pack_file']['name'] ?? '' ) );
				$path = $this->packs->store_upload( $country, $tmp, $name );
				if ( '' === $path ) {
					$this->action_handler->notices()->flash_error( __( 'The uploaded pack could not be stored. Use a country .txt or .zip file.', 'cetech-woocommerce-delivery-engine' ) );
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
						__( 'Location pack for %s failed validation and was not queued.', 'cetech-woocommerce-delivery-engine' ),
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
							__( 'Location pack for %s failed.', 'cetech-woocommerce-delivery-engine' ),
							$country
						);
					$this->action_handler->notices()->flash_error( $message );

					return;
				}
			}
			$this->action_handler->notices()->flash_success(
				sprintf(
					/* translators: %s country code */
					__( 'Location pack for %s queued. Import continues in the background.', 'cetech-woocommerce-delivery-engine' ),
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
				$this->action_handler->notices()->flash_error( __( 'Legacy coverage reconciliation is not available.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}
			$result = $this->upgrade->reconcile( true );
			$migration = is_array( $result['migration'] ?? null ) ? $result['migration'] : [];
			$this->action_handler->notices()->flash_success(
				sprintf(
					/* translators: 1: scanned, 2: skipped manual, 3: reconciled, 4: still review, 5: activated */
					__( 'Safe reconciliation finished. Scanned %1$d, skipped manual %2$d, reconciled %3$d, still review required %4$d, activated %5$d.', 'cetech-woocommerce-delivery-engine' ),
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
						_n( '%d reconciliation warning was recorded.', '%d reconciliation warnings were recorded.', count( $warnings ), 'cetech-woocommerce-delivery-engine' ),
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
		echo '<p>' . esc_html__( 'A location pack is the list of regions, districts and towns of one country. Delivery Areas and the place choice on the product page use it. Shoppers never contact the source of the list; the shop keeps its own copy in the uploads folder.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		echo '<h2>' . esc_html__( 'Install or update a pack', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data">';
		AdminFormHelper::nonce_field( self::ACTION_INSTALL );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_INSTALL ) . '" />';
		$country  = $this->default_country_code();
		$selected = in_array( $country, GeographyPackSource::CETECH_COUNTRIES, true ) ? GeographyProvider::CetechPlaces->value : GeographyProvider::GeoNames->value;
		echo '<table class="form-table"><tr><th><label for="cetech-de-pack-country">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<input type="text" id="cetech-de-pack-country" name="country_code" value="' . esc_attr( $country ) . '" maxlength="2" class="regular-text" />';
		echo '</td></tr><tr><th><label for="cetech-de-pack-source">' . esc_html__( 'Place list', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<select id="cetech-de-pack-source" name="pack_source" aria-describedby="cetech-de-pack-source-help">';
		foreach ( [
			GeographyProvider::CetechPlaces->value => __( 'CETECH place list (Ghana)', 'cetech-woocommerce-delivery-engine' ),
			GeographyProvider::GeoNames->value     => __( 'GeoNames (any country)', 'cetech-woocommerce-delivery-engine' ),
			'upload'                               => __( 'The file I upload below', 'cetech-woocommerce-delivery-engine' ),
		] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . ( $selected === $value ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" id="cetech-de-pack-source-help">' . esc_html__( 'For Ghana, use the CETECH list: it has the 16 regions and 261 districts, and more towns. CETECH staff have checked part of the names. It also corrects towns that a GeoNames pack put in the wrong district. Your delivery areas and prices keep the same places, although some names are corrected. After it is installed, GeoNames can no longer be installed for that country.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-file">' . esc_html__( 'Upload a file instead', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<input type="file" id="cetech-de-pack-file" name="pack_file" accept=".txt,.zip,text/plain,application/zip" />';
		echo '<p class="description">' . esc_html__( 'Only when this server cannot download. Upload the country .zip or .txt of either list, and choose "The file I upload below" as the place list.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-op">' . esc_html__( 'Operation', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<select id="cetech-de-pack-op" name="pack_op"><option value="install">' . esc_html__( 'Install or continue', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="update">' . esc_html__( 'Update with a new dataset', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="retry">' . esc_html__( 'Retry / resume current dataset', 'cetech-woocommerce-delivery-engine' ) . '</option></select>';
		echo '</td></tr></table>';
		submit_button( __( 'Install / update pack', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Installed packs', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Provider', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Version', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Checksum', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Installed', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'License', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Progress', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '</tr></thead><tbody>';
		$rows = $this->packs->list_public();
		if ( [] === $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No location packs installed yet.', 'cetech-woocommerce-delivery-engine' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$status = (string) ( $row['status'] ?? '' );
			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['country_code'] ) . '</td>';
			echo '<td>' . esc_html( $this->provider_label( (string) $row['provider'] ) ) . '</td>';
			echo '<td>' . esc_html( (string) $row['dataset_version'] ) . '</td>';
			$checksum = (string) ( $row['checksum'] ?? '' );
			echo '<td><code>' . esc_html( '' !== $checksum ? substr( $checksum, 0, 16 ) : '—' ) . '</code></td>';
			echo '<td>' . esc_html( $status ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['installed_at'] ?? '—' ) ) . '</td>';
			$license_url = (string) ( $row['license_url'] ?? '' );
			echo '<td>' . ( '' !== $license_url ? '<a href="' . esc_url( $license_url ) . '">' . esc_html( (string) $row['license_name'] ) . '</a>' : esc_html( (string) $row['license_name'] ) ) . '</td>';
			$progress = is_array( $row['updated_progress'] ?? null ) ? $row['updated_progress'] : [];
			echo '<td>' . esc_html( (string) ( $progress['imported'] ?? 0 ) ) . ' / ' . esc_html( (string) ( $progress['processed'] ?? 0 ) );
			if ( '' !== (string) ( $progress['phase'] ?? '' ) ) {
				echo ' (' . esc_html( (string) $progress['phase'] ) . ')';
			}
			echo '</td><td>';
			if ( GeographyPackStatus::Failed->value === $status || GeographyPackStatus::Importing->value === $status || GeographyPackStatus::Pending->value === $status ) {
				echo '<form method="post" style="display:inline">';
				AdminFormHelper::nonce_field( self::ACTION_TICK );
				echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_TICK ) . '" />';
				echo '<input type="hidden" name="pack_id" value="' . esc_attr( (string) $row['id'] ) . '" />';
				echo '<input type="hidden" name="pack_op" value="retry" />';
				submit_button( __( 'Continue / retry', 'cetech-woocommerce-delivery-engine' ), 'secondary', 'submit', false );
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

		$this->render_place_names();

		echo '<h2>' . esc_html__( 'Safe post-pack reconciliation', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html__( 'Revisit only Delivery Areas with no coverage, migration-generated review-required groups, or unresolved migration records. Active manually created canonical coverage is never replaced.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="post">';
		AdminFormHelper::nonce_field( self::ACTION_RECONCILE );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RECONCILE ) . '" />';
		submit_button( __( 'Run safe legacy reconciliation', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
		echo '</form>';
		echo '</div>';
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
		echo '<input type="text" id="cetech-de-place-country" name="place_country" value="' . esc_attr( $country ) . '" maxlength="2" size="3" /> ';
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
			GeographyProvider::CetechPlaces->value => __( 'CETECH place list', 'cetech-woocommerce-delivery-engine' ),
			GeographyProvider::GeoNames->value     => __( 'GeoNames', 'cetech-woocommerce-delivery-engine' ),
			default                                => $provider,
		};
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
