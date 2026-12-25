<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Destination\WooCommerceCountryCatalog;
use CetechDeliveryEngine\Application\Geography\AdminGeographyEndpoint;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;

final class LocationPacksPage {

	public const SLUG = 'cetech-delivery-engine-location-packs';

	private const ACTION_INSTALL = 'cetech_de_install_location_pack';

	private const ACTION_TICK = 'cetech_de_tick_location_pack';

	private const ACTION_RECONCILE = 'cetech_de_reconcile_legacy_coverage';

	public function __construct(
		private GeographyPackService $packs,
		private AdminActionHandler $action_handler,
		private ?Schema6CoverageUpgradeService $upgrade = null
	) {
	}

	public function handle_actions(): void {
		if ( $this->action_handler->verify_post( self::ACTION_INSTALL, self::ACTION_INSTALL, 'manage_delivery_zones', self::SLUG ) ) {
			$country = strtoupper( sanitize_text_field( wp_unslash( (string) ( $_POST['country_code'] ?? '' ) ) ) );
			if ( 2 !== strlen( $country ) || ! ctype_alpha( $country ) ) {
				$this->action_handler->notices()->flash_error( __( 'Choose a country.', 'cetech-woocommerce-delivery-engine' ) );
				return;
			}
			// A chosen file wins over the download box, which is ticked on a first visit.
			$has_file = isset( $_FILES['pack_file'] ) && is_array( $_FILES['pack_file'] ) && UPLOAD_ERR_NO_FILE !== (int) ( $_FILES['pack_file']['error'] ?? UPLOAD_ERR_NO_FILE );
			$download = ! $has_file && ! empty( $_POST['download_official'] );
			$path     = '';
			if ( $download ) {
				$this->packs->queue_official_download( $country );
				$this->action_handler->notices()->flash_success(
					sprintf(
						/* translators: %s country code */
						__( 'The town list for %s is being downloaded. This continues in the background. Reload this page to see the progress.', 'cetech-woocommerce-delivery-engine' ),
						$country
					)
				);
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
					$this->action_handler->notices()->flash_error( __( 'The file could not be saved. Use the country’s .txt or .zip file from GeoNames.', 'cetech-woocommerce-delivery-engine' ) );
					return;
				}
			}

			$op   = sanitize_key( (string) ( $_POST['pack_op'] ?? 'install' ) );
			$pack = match ( $op ) {
				'update' => $this->packs->update( $country, $path ),
				'retry' => $this->packs->retry( (int) ( $_POST['pack_id'] ?? 0 ), $path ),
				default => $this->packs->install( $country, $path ),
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
		echo '<p class="description">' . esc_html( \CetechDeliveryEngine\Application\Geography\GeoNamesPackImporter::ATTRIBUTION ) . '</p>';

		$rows      = $this->packs->list_public();
		$countries = WooCommerceCountryCatalog::options();

		echo '<h2>' . esc_html__( 'Get a town list', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data">';
		AdminFormHelper::nonce_field( self::ACTION_INSTALL );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_INSTALL ) . '" />';
		echo '<table class="form-table"><tr><th><label for="cetech-de-pack-country">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		$this->render_country_field( $countries );
		echo '</td></tr><tr><th>' . esc_html__( 'Download', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		echo '<label><input type="checkbox" name="download_official" value="1"' . checked( [] === $rows, true, false ) . ' /> ' . esc_html__( 'Download the country’s town list for me, free, from GeoNames', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-file">' . esc_html__( 'Or upload a file', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<input type="file" id="cetech-de-pack-file" name="pack_file" accept=".txt,.zip,text/plain,application/zip" />';
		echo '<p class="description">' . esc_html__( 'Only needed when the download does not work. Use the country’s .zip or .txt file from download.geonames.org. If you choose a file, it is used instead of the download.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</td></tr><tr><th><label for="cetech-de-pack-op">' . esc_html__( 'What to do', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		echo '<select id="cetech-de-pack-op" name="pack_op"><option value="install">' . esc_html__( 'Load the list, or continue loading', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="update">' . esc_html__( 'Replace with a newer list', 'cetech-woocommerce-delivery-engine' ) . '</option><option value="retry">' . esc_html__( 'Try the current list again', 'cetech-woocommerce-delivery-engine' ) . '</option></select>';
		echo '</td></tr></table>';
		submit_button( __( 'Load town list', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Your town lists', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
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
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Match older Delivery Areas to the town list', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html__( 'Only needed if your Delivery Areas were made before you loaded a town list. It looks at areas that have no places yet or still need your check. Areas that staff set up are never changed.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="post">';
		AdminFormHelper::nonce_field( self::ACTION_RECONCILE );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RECONCILE ) . '" />';
		submit_button( __( 'Match older areas now', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
		echo '</form>';
		echo '</div>';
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
	private function render_country_field( array $countries ): void {
		$default = $this->default_country_code();
		if ( [] === $countries ) {
			echo '<input type="text" id="cetech-de-pack-country" name="country_code" value="' . esc_attr( $default ) . '" maxlength="2" class="regular-text" />';
			echo '<p class="description">' . esc_html__( 'Two letters, for example GH for Ghana.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		echo '<select id="cetech-de-pack-country" name="country_code">';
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
			__( 'Provider', 'cetech-woocommerce-delivery-engine' ) => (string) $row['provider'],
			__( 'Version', 'cetech-woocommerce-delivery-engine' )  => (string) $row['dataset_version'],
			__( 'Checksum', 'cetech-woocommerce-delivery-engine' ) => '' !== $checksum ? substr( $checksum, 0, 16 ) : '—',
			__( 'License', 'cetech-woocommerce-delivery-engine' )  => (string) $row['license_name'],
			__( 'Progress', 'cetech-woocommerce-delivery-engine' ) => trim( (string) ( $progress['imported'] ?? 0 ) . ' / ' . (string) ( $progress['processed'] ?? 0 ) . ' ' . (string) ( $progress['phase'] ?? '' ) ),
		] as $label => $value ) {
			echo '<li>' . esc_html( $label . ': ' . $value ) . '</li>';
		}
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
