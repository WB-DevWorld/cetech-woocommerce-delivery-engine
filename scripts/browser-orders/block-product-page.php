<?php
/** `wp eval-file block-product-page.php on|off`: a block theme with "Add to Cart + Options" on the product page, and back. */

const PRODUCT_TEMPLATE = 'single-product';

$on = 'on' === ( $args[0] ?? '' );
switch_theme( $on ? 'twentytwentyfive' : 'storefront' );
foreach ( get_posts( [ 'post_type' => 'wp_template', 'name' => PRODUCT_TEMPLATE, 'post_status' => 'any', 'numberposts' => -1 ] ) as $old ) {
	wp_delete_post( $old->ID, true );
}
if ( ! $on ) {
	return;
}

// WooCommerce's own product template, with the newer block in place of the classic form.
$content = (string) file_get_contents( WC_ABSPATH . 'templates/templates/blockified/single-product.html' );
$changed = str_replace( '<!-- wp:woocommerce/add-to-cart-form /-->', '<!-- wp:woocommerce/add-to-cart-with-options /-->', $content );
if ( $changed === $content ) {
	WP_CLI::error( 'The product template of WooCommerce has changed.' );
}
$id = wp_insert_post(
	[ 'post_type' => 'wp_template', 'post_status' => 'publish', 'post_name' => PRODUCT_TEMPLATE, 'post_title' => 'Single Product', 'post_content' => wp_slash( $changed ) ]
);
wp_set_object_terms( $id, 'twentytwentyfive', 'wp_theme' );
