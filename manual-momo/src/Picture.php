<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * The customer's picture of the payment. It is drawn again and made smaller before it is kept, which
 * also drops hidden data such as the place where it was taken, and anything that isn't a picture. It
 * goes into the database, not into the uploads folder, because everybody can open a file there.
 */
final class Picture {

	private const MAX_BYTES  = 5 * 1024 * 1024;
	private const MAX_PIXELS = 30_000_000;
	private const MAX_SIDE   = 1600;
	private const TYPES      = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/**
	 * @param array<string, mixed>|null $upload One entry of $_FILES.
	 * @return array{0: ?string, 1: string}|string The picture and its type (null without a picture), or an error code.
	 */
	public static function read( ?array $upload ): array|string {
		$error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return [ null, '' ];
		}
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return 'picture_large';
		}
		$file = $upload['tmp_name'] ?? '';
		if ( UPLOAD_ERR_OK !== $error || ! is_string( $file ) || ! is_uploaded_file( $file ) ) {
			return 'picture';
		}
		if ( filesize( $file ) > self::MAX_BYTES ) {
			return 'picture_large';
		}
		$size = getimagesize( $file );
		if ( false === $size || ! in_array( $size['mime'], self::TYPES, true ) ) {
			return 'picture';
		}
		if ( $size[0] * $size[1] > self::MAX_PIXELS ) {
			return 'picture_large';
		}

		return self::redraw( $file );
	}

	/** @return array{0: string, 1: string}|string */
	private static function redraw( string $file ): array|string {
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return 'picture';
		}
		$editor->maybe_exif_rotate();
		$size = $editor->get_size();
		if ( max( $size['width'], $size['height'] ) > self::MAX_SIDE ) {
			$editor->resize( self::MAX_SIDE, self::MAX_SIDE );
		}
		$editor->set_quality( 80 );
		require_once ABSPATH . 'wp-admin/includes/file.php'; // wp_tempnam() is not loaded on the shop's pages.
		$target = wp_tempnam( 'momo' );
		$saved  = $editor->save( $target . '.jpg', 'image/jpeg' );
		wp_delete_file( $target );
		if ( is_wp_error( $saved ) ) {
			return 'picture';
		}
		$bytes = file_get_contents( $saved['path'] );
		wp_delete_file( $saved['path'] );

		return false === $bytes || '' === $bytes ? 'picture' : [ $bytes, 'image/jpeg' ];
	}
}
