<?php
/** WordPress admin screens and protected actions. */
namespace VariationImportGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the CSV preflight page under Tools.
 */
final class Admin {
	const PAGE = 'variation-import-guard';
	const UPLOAD_PREFIX = 'variation_import_guard_upload_';
	const JOB_TTL = DAY_IN_SECONDS;

	/** Register page, form handlers, and private-file cleanup. */
	public function register() {
		Storage::register_hooks();
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_post_variation_import_guard_stage', array( $this, 'stage_upload' ) );
		add_action( 'admin_post_variation_import_guard_process', array( $this, 'process_upload' ) );
		add_action( 'admin_post_variation_import_guard_download', array( $this, 'download' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'load-tools_page_' . self::PAGE, array( 'VariationImportGuard\\Storage', 'cleanup' ) );
	}

	/** Add a Tools screen accessible to store managers and administrators. */
	public function add_page() {
		$capability = current_user_can( 'manage_woocommerce' ) ? 'manage_woocommerce' : 'manage_options';
		add_management_page(
			esc_html__( 'Variation Import Guard', 'variation-import-guard' ),
			esc_html__( 'Variation Import Guard', 'variation-import-guard' ),
			$capability,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/** Load the stylesheet on this plugin page only. */
	public function enqueue_assets( $hook ) {
		if ( 'tools_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'variation-import-guard-admin', VARIATION_IMPORT_GUARD_URL . 'assets/css/admin.css', array(), VARIATION_IMPORT_GUARD_VERSION );
	}

	/** Render upload, mapping, or result view. */
	public function render_page() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'variation-import-guard' ) );
		}
		$upload_token = isset( $_GET['variation_import_guard_upload'] ) ? sanitize_text_field( wp_unslash( $_GET['variation_import_guard_upload'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a read-only view; the token is checked against the current user's transient.
		$job_token    = isset( $_GET['variation_import_guard_job'] ) ? sanitize_text_field( wp_unslash( $_GET['variation_import_guard_job'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a read-only view; the token is checked against the current user's transient.
		$error_token  = isset( $_GET['variation_import_guard_error'] ) ? sanitize_text_field( wp_unslash( $_GET['variation_import_guard_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects a read-only notice; the token is checked against the current user's transient.
		$error = '';
		if ( $error_token && preg_match( '/^[a-f0-9]{48}$/', $error_token ) ) {
			$error_data = get_transient( 'variation_import_guard_error_' . $error_token );
			if ( is_array( $error_data ) && get_current_user_id() === (int) $error_data['user_id'] ) {
				$error = $error_data['message'];
			}
		}
		?>
		<div class="wrap vig-wrap">
			<header class="vig-header">
				<h1><?php esc_html_e( 'Variation Import Guard', 'variation-import-guard' ); ?></h1>
				<p><?php esc_html_e( 'Check product variations before a WooCommerce CSV import.', 'variation-import-guard' ); ?></p>
			</header>
			<?php if ( $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>
			<p class="vig-safety-note"><?php esc_html_e( 'This check creates CSV downloads and leaves your store catalog untouched.', 'variation-import-guard' ); ?></p>
			<?php
			if ( $job_token && preg_match( '/^[a-f0-9]{48}$/', $job_token ) ) {
				$this->render_result( $job_token );
			} elseif ( $upload_token && preg_match( '/^[a-f0-9]{48}$/', $upload_token ) ) {
				$this->render_mapping( $upload_token );
			} else {
				$this->render_upload();
			}
			?>
			<footer class="vig-footer"><span><?php esc_html_e( 'Downloads expire after 24 hours. Scheduled cleanup removes expired files.', 'variation-import-guard' ); ?></span></footer>
		</div>
		<?php
	}

	/** Render initial CSV upload form. */
	private function render_upload() {
		?>
		<section class="vig-card">
			<div class="vig-section-heading">
				<h2><?php esc_html_e( 'Choose a CSV file', 'variation-import-guard' ); ?></h2>
				<p><?php esc_html_e( 'Upload a WooCommerce export or supplier CSV.', 'variation-import-guard' ); ?></p>
			</div>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" enctype="multipart/form-data">
				<input type="hidden" name="action" value="variation_import_guard_stage">
				<?php wp_nonce_field( 'variation_import_guard_stage_upload', 'variation_import_guard_nonce' ); ?>
				<label class="vig-file-label" for="vig-file"><?php esc_html_e( 'CSV file (up to 8 MB)', 'variation-import-guard' ); ?></label>
				<input id="vig-file" name="variation_import_guard_file" type="file" accept=".csv,text/csv" aria-describedby="vig-file-limits" required>
				<p id="vig-file-limits" class="description"><?php esc_html_e( 'Up to 15,000 data rows and 256 columns.', 'variation-import-guard' ); ?></p>
				<div class="vig-actions"><button type="submit" class="button button-primary"><?php esc_html_e( 'Continue to column mapping', 'variation-import-guard' ); ?></button></div>
			</form>
		</section>
		<section class="vig-card vig-howto">
			<h2><?php esc_html_e( 'What gets checked', 'variation-import-guard' ); ?></h2>
			<ul class="vig-check-list">
				<li><?php esc_html_e( 'Duplicate or missing variation SKUs', 'variation-import-guard' ); ?></li>
				<li><?php esc_html_e( 'Missing parent rows and parent order', 'variation-import-guard' ); ?></li>
				<li><?php esc_html_e( 'Attribute names and values against the parent', 'variation-import-guard' ); ?></li>
				<li><?php esc_html_e( 'Variation price and stock quantity', 'variation-import-guard' ); ?></li>
			</ul>
		</section>
		<?php
	}

	/** Render header mapping and repair choices for a staged file. */
	private function render_mapping( $token ) {
		$upload = get_transient( self::UPLOAD_PREFIX . $token );
		if ( ! $this->owned_upload( $upload ) || ! is_file( $upload['path'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This staged file has expired. Upload the CSV again.', 'variation-import-guard' ) . '</p></div>';
			$this->render_upload();
			return;
		}
		$headers = $upload['headers'];
		$detected = $upload['mapping'];
		?>
		<section class="vig-card">
			<div class="vig-section-heading">
				<h2><?php esc_html_e( 'Confirm the columns', 'variation-import-guard' ); ?></h2>
				<p><?php esc_html_e( 'Check the detected headers. Leave optional fields unmapped to skip their checks.', 'variation-import-guard' ); ?></p>
			</div>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="variation_import_guard_process"><input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
				<?php wp_nonce_field( 'variation_import_guard_process_' . $token, 'variation_import_guard_nonce' ); ?>
				<div class="vig-map-grid">
					<?php
					$roles = array(
						'type' => __( 'Product type', 'variation-import-guard' ),
						'sku' => __( 'Product or variation SKU', 'variation-import-guard' ),
						'parent' => __( 'Variation parent', 'variation-import-guard' ),
						'id' => __( 'Product ID', 'variation-import-guard' ),
						'price' => __( 'Regular price', 'variation-import-guard' ),
						'stock' => __( 'Stock quantity', 'variation-import-guard' ),
					);
					foreach ( $roles as $role => $label ) :
						$required = in_array( $role, array( 'type', 'sku', 'parent' ), true );
						?>
						<div class="vig-map-field"><label for="vig-map-<?php echo esc_attr( $role ); ?>"><?php echo esc_html( $label ); ?><?php if ( $required ) : ?> <span class="vig-required"><?php esc_html_e( 'required', 'variation-import-guard' ); ?></span><?php endif; ?></label>
							<select id="vig-map-<?php echo esc_attr( $role ); ?>" name="mapping[<?php echo esc_attr( $role ); ?>]" <?php echo $required ? 'required' : ''; ?>>
								<option value=""><?php esc_html_e( 'Not mapped', 'variation-import-guard' ); ?></option>
								<?php foreach ( $headers as $index => $header ) : ?>
									<option value="<?php echo esc_attr( (string) $index ); ?>" <?php selected( isset( $detected[ $role ] ) && $detected[ $role ] === $index ); ?>><?php echo esc_html( $header . ' (' . self::column_letter( $index ) . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					<?php endforeach; ?>
				</div>
				<fieldset class="vig-options">
					<legend><?php esc_html_e( 'Optional checks and repairs', 'variation-import-guard' ); ?></legend>
					<label><input type="checkbox" name="normalize" value="1" aria-describedby="vig-trim-help"> <?php esc_html_e( 'Trim surrounding whitespace in mapped values and attribute cells', 'variation-import-guard' ); ?></label>
					<p id="vig-trim-help" class="description"><?php esc_html_e( 'Off by default. Matching stays case-sensitive. Trimming changes only the corrected download.', 'variation-import-guard' ); ?></p>
					<?php if ( function_exists( 'wc_get_product' ) ) : ?>
						<label><input type="checkbox" name="catalog_check" value="1"> <?php esc_html_e( 'Compare SKUs and parent products with this store (read-only)', 'variation-import-guard' ); ?></label>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'Live catalog matching is available when WooCommerce is active.', 'variation-import-guard' ); ?></p>
					<?php endif; ?>
				</fieldset>
				<div class="vig-actions"><a class="button" href="<?php echo esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Choose another file', 'variation-import-guard' ); ?></a><button type="submit" class="button button-primary"><?php esc_html_e( 'Run preflight', 'variation-import-guard' ); ?></button></div>
			</form>
		</section>
		<div class="vig-file-meta"><span><?php echo esc_html( number_format_i18n( (int) $upload['bytes'] ) ); ?> <?php esc_html_e( 'bytes', 'variation-import-guard' ); ?></span><span><?php echo esc_html( count( $headers ) ); ?> <?php esc_html_e( 'columns detected', 'variation-import-guard' ); ?></span><span><?php echo esc_html( $upload['encoding'] ); ?> <?php esc_html_e( 'detected', 'variation-import-guard' ); ?></span></div>
		<?php
	}

	/** Show summary, findings, and authorized download links. */
	private function render_result( $token ) {
		$job = get_transient( Storage::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $job ) || get_current_user_id() !== (int) $job['user_id'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This result has expired or belongs to another account. Run the check again.', 'variation-import-guard' ) . '</p></div>';
			$this->render_upload();
			return;
		}
		$summary = $job['summary'];
		$status = 'ready' === $summary['status'] ? 'vig-status-ready' : ( 'review' === $summary['status'] ? 'vig-status-review' : 'vig-status-warnings' );
		?>
		<section class="vig-card vig-results">
			<div class="vig-results-head">
				<div class="vig-section-heading">
					<h2><?php esc_html_e( 'Preflight results', 'variation-import-guard' ); ?></h2>
					<p><?php esc_html_e( 'Review the findings before importing into WooCommerce.', 'variation-import-guard' ); ?></p>
				</div>
				<span class="vig-status <?php echo esc_attr( $status ); ?>"><?php echo esc_html( $this->status_label( $summary['status'] ) ); ?></span>
			</div>
			<dl class="vig-stats" aria-label="<?php esc_attr_e( 'CSV summary', 'variation-import-guard' ); ?>">
				<?php $this->stat( __( 'Rows checked', 'variation-import-guard' ), $summary['rows'] ); ?>
				<?php $this->stat( __( 'Variable parents', 'variation-import-guard' ), $summary['parents'] ); ?>
				<?php $this->stat( __( 'Variations', 'variation-import-guard' ), $summary['variations'] ); ?>
				<?php $this->stat( __( 'Orphan rows', 'variation-import-guard' ), $summary['orphan_rows'] ); ?>
				<?php $this->stat( __( 'Duplicate SKUs', 'variation-import-guard' ), $summary['duplicate_skus'] ); ?>
				<?php $this->stat( __( 'Rows repaired', 'variation-import-guard' ), $summary['repairable_rows'] ); ?>
			</dl>
			<div class="vig-severity-summary">
				<?php
				// translators: %s: number of errors in the CSV report.
				$errors = _n( '%s error', '%s errors', $summary['errors'], 'variation-import-guard' );
				// translators: %s: number of warnings in the CSV report.
				$warnings = _n( '%s warning', '%s warnings', $summary['warnings'], 'variation-import-guard' );
				// translators: %s: number of notes in the CSV report.
				$notices = _n( '%s note', '%s notes', $summary['notices'], 'variation-import-guard' );
				?>
				<span class="vig-severity-error"><?php echo esc_html( sprintf( $errors, number_format_i18n( $summary['errors'] ) ) ); ?></span>
				<span class="vig-severity-warning"><?php echo esc_html( sprintf( $warnings, number_format_i18n( $summary['warnings'] ) ) ); ?></span>
				<span><?php echo esc_html( sprintf( $notices, number_format_i18n( $summary['notices'] ) ) ); ?></span>
			</div>
			<?php if ( ! empty( $summary['catalog_checked'] ) ) : ?><p class="vig-inline-note"><?php esc_html_e( 'Store SKU matching ran as a read-only check.', 'variation-import-guard' ); ?></p><?php endif; ?>
			<?php if ( ! empty( $summary['sample'] ) ) : ?>
				<h3 id="vig-findings-title"><?php esc_html_e( 'Findings and repair preview', 'variation-import-guard' ); ?></h3>
				<div class="vig-table-wrap" role="region" aria-labelledby="vig-findings-title" tabindex="0"><table class="widefat striped vig-findings"><thead><tr><th scope="col"><?php esc_html_e( 'CSV row', 'variation-import-guard' ); ?></th><th scope="col"><?php esc_html_e( 'Severity', 'variation-import-guard' ); ?></th><th scope="col"><?php esc_html_e( 'Check', 'variation-import-guard' ); ?></th><th scope="col"><?php esc_html_e( 'Finding', 'variation-import-guard' ); ?></th></tr></thead><tbody>
					<?php
				$severity_labels = array(
					'error'   => __( 'Error', 'variation-import-guard' ),
					'warning' => __( 'Warning', 'variation-import-guard' ),
					'notice'  => __( 'Note', 'variation-import-guard' ),
				);
				foreach ( $summary['sample'] as $finding ) :
					?>
					<tr>
						<td><?php echo esc_html( (string) $finding['row'] ); ?></td>
						<td><span class="vig-finding-<?php echo esc_attr( $finding['severity'] ); ?>"><?php echo esc_html( $severity_labels[ $finding['severity'] ] ); ?></span></td>
						<td><code><?php echo esc_html( $finding['code'] ); ?></code></td>
						<td>
							<?php echo esc_html( $finding['message'] ); ?>
							<code class="vig-mobile-check"><?php echo esc_html( $finding['code'] ); ?></code>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody></table></div>
				<?php if ( $summary['errors'] + $summary['warnings'] + $summary['notices'] > count( $summary['sample'] ) ) : ?><p class="description"><?php esc_html_e( 'The full report includes every finding.', 'variation-import-guard' ); ?></p><?php endif; ?>
			<?php else : ?><div class="vig-clean"><h3><?php esc_html_e( 'No issues found', 'variation-import-guard' ); ?></h3><p><?php esc_html_e( 'The CSV passed the checks that apply to its mapped columns.', 'variation-import-guard' ); ?></p></div><?php endif; ?>
			<div class="vig-downloads"><div><h3><?php esc_html_e( 'Download your files', 'variation-import-guard' ); ?></h3><p><?php esc_html_e( 'The corrected CSV places variable parents before their variations. The report contains each flagged row.', 'variation-import-guard' ); ?></p><p><?php esc_html_e( 'Formula-like values are prefixed with an apostrophe so spreadsheet software treats them as text. Review those values before importing.', 'variation-import-guard' ); ?></p></div><div class="vig-actions"><a class="button button-primary" href="<?php echo esc_url( $this->download_url( $token, 'fixed' ) ); ?>"><?php esc_html_e( 'Download corrected CSV', 'variation-import-guard' ); ?></a><a class="button" href="<?php echo esc_url( $this->download_url( $token, 'report' ) ); ?>"><?php esc_html_e( 'Download row report', 'variation-import-guard' ); ?></a></div></div>
			<p class="vig-caution"><?php esc_html_e( 'A clean preflight checks CSV structure. Review WooCommerce column mapping and test an import on a staging store before updating a large catalog.', 'variation-import-guard' ); ?></p>
		</section>
		<div class="vig-actions vig-bottom-actions"><a class="button" href="<?php echo esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Check another CSV', 'variation-import-guard' ); ?></a></div>
		<?php
	}

	/** Store a newly uploaded file and display column mapping. */
	public function stage_upload() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'variation-import-guard' ) );
		}
		check_admin_referer( 'variation_import_guard_stage_upload', 'variation_import_guard_nonce' );
		if ( empty( $_FILES['variation_import_guard_file'] ) || ! isset( $_FILES['variation_import_guard_file']['error'], $_FILES['variation_import_guard_file']['tmp_name'], $_FILES['variation_import_guard_file']['name'], $_FILES['variation_import_guard_file']['size'] ) ) {
			$this->fail( __( 'Choose a CSV file to continue.', 'variation-import-guard' ) );
		}
		$file = $_FILES['variation_import_guard_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as a PHP upload, then the filename and size are checked before moving it.
		if ( UPLOAD_ERR_OK !== $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) || ! is_int( $file['size'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$this->fail( __( 'The upload did not finish. Check the file size allowed by your server and try again.', 'variation-import-guard' ) );
		}
		$name = sanitize_file_name( wp_unslash( $file['name'] ) );
		if ( 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) || (int) $file['size'] < 1 || (int) $file['size'] > CSV_Preflight::MAX_BYTES ) {
			$this->fail( __( 'Choose a non-empty CSV file no larger than 8 MB.', 'variation-import-guard' ) );
		}
		$directory = Storage::ensure_directory();
		if ( is_wp_error( $directory ) ) {
			$this->fail( $directory->get_error_message() );
		}
		$token = Storage::token();
		$file['name'] = $token . '-source.csv';
		$private_upload_dir = static function ( $uploads ) use ( $directory ) {
			$uploads['path']    = $directory;
			$uploads['url']     = '';
			$uploads['subdir']  = '';
			$uploads['basedir'] = $directory;
			$uploads['baseurl'] = '';
			return $uploads;
		};
		add_filter( 'upload_dir', $private_upload_dir, 99 );
		$handled_upload = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				// Server MIME probes vary for CSV; the extension is restricted above and the bounded contents are parsed before use.
				'test_type' => false,
			)
		);
		remove_filter( 'upload_dir', $private_upload_dir, 99 );
		if ( ! is_array( $handled_upload ) || empty( $handled_upload['file'] ) ) {
			$message = is_array( $handled_upload ) && ! empty( $handled_upload['error'] ) ? $handled_upload['error'] : __( 'The uploaded file could not be stored in the protected temporary folder.', 'variation-import-guard' );
			$this->fail( $message );
		}
		$path = $handled_upload['file'];
		if ( DIRECTORY_SEPARATOR !== '\\' ) {
			chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort POSIX hardening; download access also requires authorization.
		}
		$inspection = CSV_Preflight::inspect_headers( $path );
		if ( is_wp_error( $inspection ) ) {
			wp_delete_file( $path );
			$this->fail( $inspection->get_error_message() );
		}
		$upload = array( 'user_id' => get_current_user_id(), 'path' => $path, 'bytes' => (int) $file['size'], 'headers' => $inspection['headers'], 'mapping' => $inspection['mapping'], 'encoding' => $inspection['encoding'], 'created' => time() );
		if ( ! set_transient( self::UPLOAD_PREFIX . $token, $upload, self::JOB_TTL ) ) {
			wp_delete_file( $path );
			$this->fail( __( 'The upload could not be saved. Try again.', 'variation-import-guard' ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'variation_import_guard_upload' => $token ), admin_url( 'tools.php' ) ) );
		exit;
	}

	/** Run validation and store the result for authorized downloads. */
	public function process_upload() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to use this tool.', 'variation-import-guard' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The token selects the matching per-upload nonce; it is format-checked before nonce verification.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{48}$/D', $token ) ) {
			$this->fail( __( 'The upload reference is invalid. Upload the CSV again.', 'variation-import-guard' ) );
		}
		check_admin_referer( 'variation_import_guard_process_' . $token, 'variation_import_guard_nonce' );
		$upload = get_transient( self::UPLOAD_PREFIX . $token );
		if ( ! $this->owned_upload( $upload ) || ! is_file( $upload['path'] ) ) {
			$this->fail( __( 'This staged file has expired. Upload the CSV again.', 'variation-import-guard' ) );
		}
		$mapping = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The matching action nonce was verified above.
		if ( isset( $_POST['mapping'] ) && is_array( $_POST['mapping'] ) ) {
			$posted = wp_unslash( $_POST['mapping'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each key is allow-listed and each value must be decimal before absint.
			foreach ( array( 'type', 'sku', 'parent', 'id', 'price', 'stock' ) as $role ) {
				if ( ! isset( $posted[ $role ] ) || ! is_string( $posted[ $role ] ) ) {
					continue;
				}
				if ( '' === $posted[ $role ] ) {
					$mapping[ $role ] = '';
				} elseif ( ctype_digit( $posted[ $role ] ) && isset( $upload['headers'][ (int) $posted[ $role ] ] ) ) {
					$mapping[ $role ] = absint( $posted[ $role ] );
				} else {
					$this->fail( __( 'A mapped column is no longer available. Review the column mapping and try again.', 'variation-import-guard' ) );
				}
			}
		}
		if ( ! isset( $mapping['type'], $mapping['sku'], $mapping['parent'] ) || in_array( '', array( $mapping['type'], $mapping['sku'], $mapping['parent'] ), true ) ) {
			$this->fail( __( 'Map the product type, SKU, and parent columns before running the preflight.', 'variation-import-guard' ) );
		}
		$job_token = Storage::token();
		$options = array(
			'mapping' => $mapping,
			'normalize' => isset( $_POST['normalize'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['normalize'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The action nonce was verified above.
			'catalog_check' => isset( $_POST['catalog_check'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['catalog_check'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The action nonce was verified above.
			'token' => $job_token,
		);
		$fixed_path = Storage::job_file( $job_token, 'fixed' );
		$report_path = Storage::job_file( $job_token, 'report' );
		if ( ! $fixed_path || ! $report_path ) {
			$this->fail( __( 'The private working folder is not available.', 'variation-import-guard' ) );
		}
		$claimed_path = trailingslashit( dirname( $fixed_path ) ) . $job_token . '-source.csv';
		// An atomic move gives only one submission ownership of the staged file.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- Another submission may already have claimed this local file.
		if ( ! @rename( $upload['path'], $claimed_path ) ) {
			$this->fail( __( 'The staged file could not be opened for processing. It may already be in use. Upload it again if needed.', 'variation-import-guard' ) );
		}
		delete_transient( self::UPLOAD_PREFIX . $token );
		try {
			$summary = CSV_Preflight::run( $claimed_path, $fixed_path, $report_path, $options );
		} finally {
			wp_delete_file( $claimed_path );
		}
		if ( is_wp_error( $summary ) ) {
			$this->fail( $summary->get_error_message() );
		}
		$job = array( 'user_id' => get_current_user_id(), 'summary' => $summary, 'created' => time() );
		if ( ! set_transient( Storage::TRANSIENT_PREFIX . $job_token, $job, self::JOB_TTL ) ) {
			wp_delete_file( $fixed_path );
			wp_delete_file( $report_path );
			$this->fail( __( 'The result could not be saved. Run the check again.', 'variation-import-guard' ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'variation_import_guard_job' => $job_token ), admin_url( 'tools.php' ) ) );
		exit;
	}

	/** Stream one private output after capability, ownership, and nonce checks. */
	public function download() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to download this file.', 'variation-import-guard' ) );
		}
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$kind  = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		check_admin_referer( 'variation_import_guard_download_' . $token );
		$job = get_transient( Storage::TRANSIENT_PREFIX . $token );
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $token ) || ! in_array( $kind, array( 'fixed', 'report' ), true ) || ! is_array( $job ) || get_current_user_id() !== (int) $job['user_id'] ) {
			wp_die( esc_html__( 'This download has expired or is not available to your account.', 'variation-import-guard' ) );
		}
		$path = Storage::job_file( $token, $kind );
		if ( ! $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'The requested file has expired. Run the check again.', 'variation-import-guard' ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="variation-import-' . ( 'fixed' === $kind ? 'corrected' : 'report' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the private CSV without loading the whole result into PHP memory; access is gated by capability, nonce, owner and random token.
		exit;
	}

	/** Inspect mapping metadata for safe file ownership. */
	private function owned_upload( $upload ) {
		if ( ! is_array( $upload ) || ! isset( $upload['user_id'], $upload['path'] ) || get_current_user_id() !== (int) $upload['user_id'] || is_link( $upload['path'] ) ) {
			return false;
		}
		$directory = Storage::ensure_directory();
		$path = realpath( $upload['path'] );
		return ! is_wp_error( $directory ) && false !== $path && realpath( $directory ) === dirname( $path );
	}

	/** Require a WooCommerce manager or WordPress administrator. */
	private function can_manage() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/** Redirect with a short-lived user-owned error. */
	private function fail( $message ) {
		$error_token = Storage::token();
		set_transient( 'variation_import_guard_error_' . $error_token, array( 'user_id' => get_current_user_id(), 'message' => sanitize_text_field( $message ) ), MINUTE_IN_SECONDS * 10 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'variation_import_guard_error' => $error_token ), admin_url( 'tools.php' ) ) );
		exit;
	}

	/** Render one count card. */
	private function stat( $label, $value ) {
		?>
		<div class="vig-stat">
			<dt><?php echo esc_html( $label ); ?></dt>
			<dd><?php echo esc_html( number_format_i18n( (int) $value ) ); ?></dd>
		</div>
		<?php
	}

	/** Build a capability and nonce protected download URL. */
	private function download_url( $token, $kind ) {
		$url = add_query_arg( array( 'action' => 'variation_import_guard_download', 'token' => $token, 'kind' => $kind ), admin_url( 'admin-post.php' ) );
		return wp_nonce_url( $url, 'variation_import_guard_download_' . $token );
	}

	/** Human-readable status label. */
	private function status_label( $status ) {
		$labels = array( 'ready' => __( 'Ready to review', 'variation-import-guard' ), 'review' => __( 'Review findings', 'variation-import-guard' ), 'warnings' => __( 'Review warnings', 'variation-import-guard' ) );
		return isset( $labels[ $status ] ) ? $labels[ $status ] : __( 'Results', 'variation-import-guard' );
	}

	/** Convert zero-based index to spreadsheet column letters. */
	private static function column_letter( $index ) {
		$label = '';
		for ( ++$index; $index > 0; $index = (int) floor( ( $index - 1 ) / 26 ) ) {
			$label = chr( 65 + ( $index - 1 ) % 26 ) . $label;
		}
		return $label;
	}
}
