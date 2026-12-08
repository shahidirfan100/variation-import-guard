<?php
/** Verify the real WooCommerce catalog and native importer from WP-CLI. */

$stage = getenv( 'VIG_CATALOG_STAGE' );
if ( 'seed' === $stage ) {
	$product = new WC_Product_Simple();
	$product->set_name( 'Existing catalog item' );
	$product->set_sku( 'VIG-STORE-PRODUCT' );
	$product->set_regular_price( '14.50' );
	$product->save();
	return;
}

$existing = wc_get_product( wc_get_product_id_by_sku( 'VIG-STORE-PRODUCT' ) );
if ( ! $existing || 14.50 !== (float) $existing->get_regular_price() || wc_get_product_id_by_sku( 'VIG-NEW-TEE' ) || wc_get_product_id_by_sku( 'VIG-NEW-TEE-BLUE' ) ) {
	throw new RuntimeException( 'The preflight should leave both existing and new products untouched.' );
}

require_once WC_ABSPATH . 'includes/admin/importers/class-wc-product-csv-importer-controller.php';
require_once WC_ABSPATH . 'includes/import/abstract-wc-product-importer.php';
require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';

class VIG_Smoke_Importer_Controller extends WC_Product_CSV_Importer_Controller {
	public function map_headers( $headers ) {
		return $this->auto_map_columns( $headers, false );
	}
}

$csv = getenv( 'VIG_CORRECTED_CSV' );
$reader = new WC_Product_CSV_Importer( $csv );
$controller = new VIG_Smoke_Importer_Controller();
$importer = new WC_Product_CSV_Importer(
	$csv,
	array(
		'parse'   => true,
		'mapping' => $controller->map_headers( $reader->get_raw_keys() ),
	)
);
$result = $importer->import();

$parent = wc_get_product( wc_get_product_id_by_sku( 'VIG-NEW-TEE' ) );
$child  = wc_get_product( wc_get_product_id_by_sku( 'VIG-NEW-TEE-BLUE' ) );
if ( ! empty( $result['failed'] ) || ! empty( $result['skipped'] ) || ! $parent || ! $parent->is_type( 'variable' ) || ! $child || ! $child->is_type( 'variation' ) || $child->get_parent_id() !== $parent->get_id() || 19.95 !== (float) $child->get_regular_price() ) {
	throw new RuntimeException( 'The WooCommerce importer did not create the expected variable product and variation.' );
}

echo "PASS: preflight makes no catalog writes, and WooCommerce imports the corrected parent and variation.\n";
