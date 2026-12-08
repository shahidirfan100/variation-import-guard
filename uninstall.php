<?php
/** Remove Variation Import Guard temporary output files on uninstall. */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-storage.php';

wp_clear_scheduled_hook( 'variation_import_guard_cleanup_files' );
VariationImportGuard\Storage::cleanup( true );
