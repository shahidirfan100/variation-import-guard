<?php
/** CSV detection, validation, and repair. */
namespace VariationImportGuard;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream bounded CSV records and private spool files; WP_Filesystem only exposes whole-file string methods.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Preflights a bounded CSV file, writes a WooCommerce-shaped CSV, and streams a row report.
 *
 * The source and outputs are files. CSV rows are never retained as a whole catalog in memory.
 */
final class CSV_Preflight {
	const MAX_BYTES = 8388608;
	const MAX_ROWS  = 15000;
	const MAX_COLUMNS = 256;
	// A CSV row cannot be larger than the complete 8 MB upload limit.
	const MAX_RECORD_BYTES = 8388608;

	/** Detect the source encoding and suggest column mappings without processing records. */
	public static function inspect_headers( $source_path ) {
		if ( ! is_file( $source_path ) || filesize( $source_path ) > self::MAX_BYTES ) {
			return new \WP_Error( 'variation_import_guard_file_size', __( 'Choose a CSV file no larger than 8 MB.', 'variation-import-guard' ) );
		}
		$encoding = self::detect_encoding( $source_path );
		if ( 'UTF-16' === $encoding ) {
			return new \WP_Error( 'variation_import_guard_encoding', __( 'This file appears to use UTF-16 encoding. Save a UTF-8 or Windows CSV and upload it again.', 'variation-import-guard' ) );
		}
		$handle = fopen( $source_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Read only the first record to detect the encoding and headers.
		if ( false === $handle ) {
			return new \WP_Error( 'variation_import_guard_open', __( 'The uploaded file could not be opened.', 'variation-import-guard' ) );
		}
		self::seek_header( $handle );
		$delimiter = self::detect_delimiter( $handle );
		$headers = self::read_csv_row( $handle, $delimiter );
		fclose( $handle );
		if ( false === $headers || empty( $headers ) ) {
			return new \WP_Error( 'variation_import_guard_header', __( 'The file has no readable header row.', 'variation-import-guard' ) );
		}
		if ( count( $headers ) > self::MAX_COLUMNS ) {
			return self::column_limit_error();
		}
		$headers = array_map( static function ( $value ) use ( $encoding ) {
			return self::convert_to_utf8( (string) $value, $encoding );
		}, $headers );
		return array( 'headers' => $headers, 'mapping' => self::map_columns( $headers, array() ), 'encoding' => $encoding, 'delimiter' => self::delimiter_name( $delimiter ) );
	}

	/**
	 * Validate and repair one CSV file.
	 *
	 * @param string $source_path Original uploaded CSV.
	 * @param string $fixed_path Corrected CSV destination.
	 * @param string $report_path Row-level CSV report destination.
	 * @param array  $options Mapping and opt-in settings.
	 * @return array|\WP_Error Summary or an error.
	 */
	public static function run( $source_path, $fixed_path, $report_path, $options = array() ) {
		if ( ! is_file( $source_path ) || filesize( $source_path ) > self::MAX_BYTES ) {
			return new \WP_Error( 'variation_import_guard_file_size', __( 'Choose a CSV file no larger than 8 MB.', 'variation-import-guard' ) );
		}

		$encoding = self::detect_encoding( $source_path );
		if ( 'UTF-16' === $encoding ) {
			return new \WP_Error( 'variation_import_guard_encoding', __( 'This file appears to use UTF-16 encoding. Save a UTF-8 or Windows CSV and upload it again.', 'variation-import-guard' ) );
		}
		$source = fopen( $source_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- fgetcsv streams the bounded upload without buffering the file.
		if ( false === $source ) {
			return new \WP_Error( 'variation_import_guard_open', __( 'The uploaded file could not be opened.', 'variation-import-guard' ) );
		}

		self::seek_header( $source );
		$delimiter = self::detect_delimiter( $source );
		$header    = self::read_csv_row( $source, $delimiter );
		if ( false === $header || empty( $header ) ) {
			fclose( $source );
			return new \WP_Error( 'variation_import_guard_header', __( 'The file has no readable header row.', 'variation-import-guard' ) );
		}
		if ( count( $header ) > self::MAX_COLUMNS ) {
			fclose( $source );
			return self::column_limit_error();
		}
		$header = array_map( static function ( $value ) use ( $encoding ) {
			return self::convert_to_utf8( (string) $value, $encoding );
		}, $header );
		$overrides = isset( $options['mapping'] ) ? $options['mapping'] : array();
		foreach ( $overrides as $column ) {
			if ( '' !== $column && ( ( ! is_int( $column ) && ( ! is_string( $column ) || ! ctype_digit( $column ) ) ) || ! isset( $header[ (int) $column ] ) ) ) {
				fclose( $source );
				return new \WP_Error( 'variation_import_guard_mapping', __( 'A mapped column is no longer available. Review the column mapping and try again.', 'variation-import-guard' ) );
			}
		}
		$mapping   = self::map_columns( $header, $overrides );
		if ( false === $mapping['type'] || false === $mapping['sku'] || false === $mapping['parent'] ) {
			fclose( $source );
			return new \WP_Error( 'variation_import_guard_mapping', __( 'Map the product type, SKU, and parent columns before running the check.', 'variation-import-guard' ) );
		}
		$mapped_indexes = array_filter( array( $mapping['type'], $mapping['sku'], $mapping['parent'], $mapping['id'], $mapping['price'], $mapping['stock'] ), static function ( $index ) {
			return false !== $index;
		} );
		if ( count( $mapped_indexes ) !== count( array_unique( $mapped_indexes ) ) ) {
			fclose( $source );
			return new \WP_Error( 'variation_import_guard_mapping_duplicate', __( 'Each mapped product field must use a different CSV column.', 'variation-import-guard' ) );
		}

		$normalize  = ! empty( $options['normalize'] );
		$catalog_on = ! empty( $options['catalog_check'] ) && function_exists( 'wc_get_product' );
		$check_price = ! isset( $overrides['price'] ) || '' !== $overrides['price'];
		$scan_rows  = 0;
		$max_columns = count( $header );
		while ( false !== ( $scan_row = self::read_csv_row( $source, $delimiter ) ) ) {
			++$scan_rows;
			$max_columns = max( $max_columns, count( $scan_row ) );
			if ( $max_columns > self::MAX_COLUMNS ) {
				fclose( $source );
				return self::column_limit_error();
			}
			if ( $scan_rows > self::MAX_ROWS ) {
				fclose( $source );
				return new \WP_Error( 'variation_import_guard_row_limit', __( 'This file has more than 15,000 data rows. Split it into smaller CSV files and run the check again.', 'variation-import-guard' ) );
			}
		}
		self::seek_header( $source );
		self::read_csv_row( $source, $delimiter );
		$token      = isset( $options['token'] ) ? $options['token'] : self::random_token();
		$base       = dirname( $fixed_path );
		$variation_path = trailingslashit( $base ) . $token . '-variations.tmp';
		$metadata_path  = trailingslashit( $base ) . $token . '-metadata.tmp';
		$output     = fopen( $fixed_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Private, randomized output path; streamed via an authorized download route.
		$variations = fopen( $variation_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Private row spool used to place parent rows first without retaining rows in memory.
		$metadata   = fopen( $metadata_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Compact relationship metadata spool.
		$report     = fopen( $report_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Private report output.
		if ( false === $output || false === $variations || false === $metadata || false === $report ) {
			fclose( $source );
			self::close_many( array( $output, $variations, $metadata, $report ) );
			self::delete_many( array( $fixed_path, $report_path, $variation_path, $metadata_path ) );
			return new \WP_Error( 'variation_import_guard_write', __( 'A private working file could not be created. Check the server temporary directory permissions.', 'variation-import-guard' ) );
		}

		$write_failed = false;
		$write_csv = static function ( $handle, $fields ) use ( &$write_failed, $output, $report ) {
			$spreadsheet_download = $handle === $output || $handle === $report;
			if ( false === self::write_csv_row( $handle, $fields, $spreadsheet_download ) ) {
				$write_failed = true;
			}
		};
		$summary = array(
			'rows' => 0,
			'parents' => 0,
			'variations' => 0,
			'orphan_rows' => 0,
			'duplicate_skus' => 0,
			'repairable_rows' => 0,
			'errors' => 0,
			'warnings' => 0,
			'notices' => 0,
			'sample' => array(),
		);
		$write_csv( $report, array( __( 'Row', 'variation-import-guard' ), __( 'Severity', 'variation-import-guard' ), __( 'Check', 'variation-import-guard' ), __( 'Finding', 'variation-import-guard' ) ) );
		$issue_writer = static function ( $row, $severity, $code, $message ) use ( $report, &$summary, $write_csv ) {
			$write_csv( $report, array( (int) $row, $severity, $code, $message ) );
			++$summary[ 'error' === $severity ? 'errors' : ( 'warning' === $severity ? 'warnings' : 'notices' ) ];
			if ( count( $summary['sample'] ) < 20 ) {
				$summary['sample'][] = array( 'row' => (int) $row, 'severity' => $severity, 'code' => $code, 'message' => $message );
			}
		};

		$output_layout = self::output_layout( $header, $mapping, $max_columns );
		$write_csv( $output, $output_layout['headers'] );
		$header_positions = array();
		foreach ( $header as $index => $label ) {
			$key = self::header_key( $label );
			if ( isset( $header_positions[ $key ] ) ) {
				// translators: %1$s: column heading; %2$d and %3$d: one-based CSV column positions.
				$issue_writer( 1, 'error', 'duplicate_header', sprintf( __( 'Column heading "%1$s" appears more than once (columns %2$d and %3$d).', 'variation-import-guard' ), $label, $header_positions[ $key ] + 1, $index + 1 ) );
			} else {
				$header_positions[ $key ] = $index;
			}
		}
		$parents       = array();
		$sku_first     = array();
		$all_skus      = array();
		$parent_refs   = array();
		$row_number    = 1;
		$attribute_sets = $mapping['attributes'];

		while ( false !== ( $row = self::read_csv_row( $source, $delimiter ) ) ) {
			++$row_number;
			++$summary['rows'];
			if ( $summary['rows'] > self::MAX_ROWS ) {
				fclose( $source );
				self::close_many( array( $output, $variations, $metadata, $report ) );
				self::delete_many( array( $fixed_path, $report_path, $variation_path, $metadata_path ) );
				return new \WP_Error( 'variation_import_guard_row_limit', __( 'This file has more than 15,000 data rows. Split it into smaller CSV files and run the check again.', 'variation-import-guard' ) );
			}
			if ( count( $row ) > count( $header ) ) {
				$issue_writer( $row_number, 'warning', 'extra_columns', __( 'This row has more cells than the header. Extra cells were kept in the corrected file.', 'variation-import-guard' ) );
			}
			$row = array_map( static function ( $value ) use ( $encoding ) {
				return self::convert_to_utf8( (string) $value, $encoding );
			}, $row );
			$row = array_pad( $row, count( $header ), '' );
			$type = self::cell( $row, $mapping['type'], $normalize );
			$type_parts = explode( ', ', self::normalize_type( $type ) );
			$type = array_shift( $type_parts );
			$sku  = self::cell( $row, $mapping['sku'], $normalize );
			$parent = self::cell( $row, $mapping['parent'], $normalize );
			$id = self::cell( $row, $mapping['id'], $normalize );
			$is_variation = ( 'variation' === $type || '' !== $parent );
			$attributes = self::row_attributes( $row, $attribute_sets, $normalize );
			$price = self::cell( $row, $mapping['price'], $normalize );
			$stock = self::cell( $row, $mapping['stock'], $normalize );
			if ( '' === trim( self::cell( $row, $mapping['type'], false ) ) ) {
				$issue_writer( $row_number, 'error', 'missing_type', __( 'Every product row needs a mapped product type.', 'variation-import-guard' ) );
			} elseif ( ! in_array( $type, array( 'simple', 'variable', 'variation', 'grouped', 'external', 'virtual', 'downloadable' ), true ) || array_diff( $type_parts, array( 'virtual', 'downloadable' ) ) ) {
				$issue_writer( $row_number, 'error', 'invalid_type', __( 'This product type is not recognized. Use a WooCommerce product type or supported supplier alias.', 'variation-import-guard' ) );
			}
			if ( '' !== trim( $parent ) && 'variation' !== $type ) {
				$issue_writer( $row_number, 'error', 'type_parent_mismatch', __( 'A row with a parent identifier must use the variation product type.', 'variation-import-guard' ) );
			}
			if ( '' !== trim( $sku ) ) {
				$key = self::identifier_key( $sku, $normalize );
				$all_skus[ $key ] = $sku;
				if ( isset( $sku_first[ $key ] ) ) {
					++$summary['duplicate_skus'];
					// translators: %1$s: duplicate product SKU; %2$d: CSV row number of the duplicate.
					$issue_writer( $sku_first[ $key ], 'error', 'duplicate_sku', sprintf( __( 'SKU "%1$s" also appears on row %2$d.', 'variation-import-guard' ), $sku, $row_number ) );
					// translators: %1$s: product SKU; %2$d: CSV row number where it first appeared.
					$issue_writer( $row_number, 'error', 'duplicate_sku', sprintf( __( 'SKU "%1$s" already appeared on row %2$d.', 'variation-import-guard' ), $sku, $sku_first[ $key ] ) );
				} else {
					$sku_first[ $key ] = $row_number;
				}
			}
			if ( $is_variation ) {
				++$summary['variations'];
				$parent_refs[ self::identifier_key( $parent, $normalize ) ] = $parent;
				if ( '' === trim( $sku ) ) {
					$issue_writer( $row_number, 'error', 'missing_variation_sku', __( 'Variation rows need a unique SKU.', 'variation-import-guard' ) );
				}
				if ( $check_price ) {
					if ( '' === $price ) {
						$issue_writer( $row_number, 'error', 'missing_price', __( 'Variation rows need a regular price.', 'variation-import-guard' ) );
					} elseif ( ! is_numeric( $price ) || ! is_finite( (float) $price ) || (float) $price < 0 ) {
						$issue_writer( $row_number, 'error', 'invalid_price', __( 'The variation price must be a number zero or greater.', 'variation-import-guard' ) );
					}
				}
				if ( '' !== $stock && 'parent' !== $stock && ! preg_match( '/^\d+$/D', $stock ) ) {
					$issue_writer( $row_number, 'error', 'invalid_stock', __( 'Variation stock must be a nonnegative whole number or "parent".', 'variation-import-guard' ) );
				}
				if ( '' === trim( $parent ) ) {
					$issue_writer( $row_number, 'error', 'missing_parent', __( 'Variation row has no parent identifier.', 'variation-import-guard' ) );
				}
				$meta = array( 'row' => $row_number, 'parent' => $parent, 'attributes' => $attributes );
				$encoded = wp_json_encode( $meta, JSON_INVALID_UTF8_SUBSTITUTE );
				if ( false === $encoded || strlen( $encoded ) + 1 !== fwrite( $metadata, $encoded . "\n" ) ) {
					$write_failed = true;
				}
				$row = self::make_output_row( $row, $output_layout, $normalize );
				$write_csv( $variations, $row );
			} else {
				if ( 'variable' === $type ) {
					++$summary['parents'];
					$parent_data = array( 'row' => $row_number, 'type' => $type, 'attributes' => $attributes, 'sku' => $sku );
					if ( '' !== trim( $sku ) ) {
						$key = self::identifier_key( $sku, $normalize );
						if ( ! isset( $parents[ $key ] ) ) {
							$parents[ $key ] = $parent_data;
						}
					}
					if ( '' !== trim( $id ) && preg_match( '/^\d+$/', trim( $id ) ) ) {
						$parents[ 'id:' . trim( $id ) ] = $parent_data;
					}
				}
				$row = self::make_output_row( $row, $output_layout, $normalize );
				$write_csv( $output, $row );
			}
		}
		fclose( $source );
		if ( ! self::close_many( array( $variations, $metadata ) ) ) {
			$write_failed = true;
		}
		if ( $write_failed ) {
			self::close_many( array( $output, $report ) );
			self::delete_many( array( $fixed_path, $report_path, $variation_path, $metadata_path ) );
			return new \WP_Error( 'variation_import_guard_write', __( 'A private output file could not be completed. Check the temporary folder space and permissions, then try again.', 'variation-import-guard' ) );
		}

		$catalog = array();
		if ( $catalog_on ) {
			$catalog = self::catalog_lookup( array_merge( array_values( $all_skus ), array_values( $parent_refs ) ), array_values( $parent_refs ), $normalize );
			foreach ( $all_skus as $key => $sku_value ) {
				if ( isset( $catalog[ self::identifier_key( $sku_value, $normalize ) ] ) ) {
					// translators: %s: product SKU that already exists in the store.
					$issue_writer( $sku_first[ $key ], 'warning', 'catalog_sku_exists', sprintf( __( 'SKU "%s" already exists in this store. Confirm the importer update setting before continuing.', 'variation-import-guard' ), $sku_value ) );
				}
			}
		}

		$metadata = fopen( $metadata_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Relationship metadata is read one record at a time.
		$variation_file = fopen( $variation_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Variations are appended after parent rows.
		if ( false === $metadata || false === $variation_file ) {
			self::close_many( array( $output, $metadata, $variation_file, $report ) );
			self::delete_many( array( $fixed_path, $report_path, $variation_path, $metadata_path ) );
			return new \WP_Error( 'variation_import_guard_spool', __( 'The temporary CSV could not be read back.', 'variation-import-guard' ) );
		}

		$seen_combinations = array();
		$variations_read = 0;
		while ( false !== ( $line = fgets( $metadata ) ) ) {
			$data = json_decode( $line, true );
			$row  = fgetcsv( $variation_file, 0, ',', '"', '' );
			if ( ! is_array( $data ) || false === $row ) {
				break;
			}
			++$variations_read;
			$parent_key = self::identifier_key( $data['parent'], $normalize );
			$parent_id_repair = null;
			$repairable = false;
			$parent_data = isset( $parents[ $parent_key ] ) ? $parents[ $parent_key ] : false;
			if ( ! $parent_data && $catalog_on && isset( $catalog[ $parent_key ] ) ) {
				$parent_data = $catalog[ $parent_key ];
			}
			if ( ! $parent_data && preg_match( '/^\d+$/', $data['parent'] ) && isset( $parents[ 'id:' . $data['parent'] ] ) ) {
				$parent_data = $parents[ 'id:' . $data['parent'] ];
				$parent_id_repair = 'id:' . $data['parent'];
				// translators: %s: numeric product ID used as the parent reference.
				$issue_writer( $data['row'], 'notice', 'parent_id_prefix', sprintf( __( 'The parent ID was rewritten as "id:%s", the format WooCommerce expects.', 'variation-import-guard' ), $data['parent'] ) );
				$repairable = true;
			}
			if ( ! $parent_data && $catalog_on && preg_match( '/^\d+$/', $data['parent'] ) && isset( $catalog[ 'id:' . $data['parent'] ] ) ) {
				$parent_data = $catalog[ 'id:' . $data['parent'] ];
				$parent_id_repair = 'id:' . $data['parent'];
				// translators: %s: numeric product ID used as the parent reference.
				$issue_writer( $data['row'], 'notice', 'parent_id_prefix', sprintf( __( 'The parent ID was rewritten as "id:%s", the format WooCommerce expects.', 'variation-import-guard' ), $data['parent'] ) );
				$repairable = true;
			}
			if ( ! $parent_data ) {
				++$summary['orphan_rows'];
				if ( '' !== trim( $data['parent'] ) ) {
					// translators: %s: missing parent SKU or product ID.
					$issue_writer( $data['row'], 'error', 'missing_parent', sprintf( __( 'Parent "%s" was not found in this CSV or the checked store catalog.', 'variation-import-guard' ), $data['parent'] ) );
				}
			} else {
				if ( ! empty( $parent_data['row'] ) && $parent_data['row'] > $data['row'] ) {
					// translators: %d: CSV row number containing the variable parent.
					$issue_writer( $data['row'], 'warning', 'parent_after_variation', sprintf( __( 'The parent row is row %d, after this variation. The corrected file moves parent rows first.', 'variation-import-guard' ), $parent_data['row'] ) );
					$repairable = true;
				}
				if ( 'variable' !== $parent_data['type'] ) {
					$issue_writer( $data['row'], 'error', 'parent_not_variable', __( 'The referenced parent is not marked as a variable product.', 'variation-import-guard' ) );
				}
				if ( ! empty( $parent_data['row'] ) ) {
					self::compare_attributes( $data, $parent_data, $normalize, $issue_writer );
				} elseif ( $catalog_on ) {
					$issue_writer( $data['row'], 'notice', 'catalog_attributes_not_checked', __( 'The parent SKU exists in this store. Attribute values were not compared with the store product.', 'variation-import-guard' ) );
				}
			}
			$combination_values = array();
			foreach ( $data['attributes'] as $attribute_key => $attribute_value ) {
				$combination_values[ $attribute_key ] = self::identifier_key( $attribute_value['value'], $normalize );
			}
			ksort( $combination_values, SORT_STRING );
			$parent_identity = $parent_data ? ( ! empty( $parent_data['row'] ) ? array( 'row', $parent_data['row'] ) : array( 'id', $parent_data['id'] ) ) : array( 'reference', $parent_key );
			$combination_key = hash( 'sha256', wp_json_encode( array( $parent_identity, $combination_values ), JSON_INVALID_UTF8_SUBSTITUTE ) );
			if ( isset( $seen_combinations[ $combination_key ] ) ) {
				// translators: %d: CSV row number with the same parent and attribute combination.
				$issue_writer( $data['row'], 'error', 'duplicate_variation_combination', sprintf( __( 'This attribute combination already appears on row %d.', 'variation-import-guard' ), $seen_combinations[ $combination_key ] ) );
			} else {
				$seen_combinations[ $combination_key ] = $data['row'];
			}
			if ( $repairable ) {
				++$summary['repairable_rows'];
			}
			if ( null !== $parent_id_repair ) {
				$row[ $output_layout['source_to_output'][ $mapping['parent'] ] ] = $parent_id_repair;
			}
			$write_csv( $output, $row );
		}
		if ( $variations_read !== $summary['variations'] || ! feof( $metadata ) || false !== fgetcsv( $variation_file, 0, ',', '"', '' ) || ! feof( $variation_file ) ) {
			self::close_many( array( $output, $metadata, $variation_file, $report ) );
			self::delete_many( array( $fixed_path, $report_path, $variation_path, $metadata_path ) );
			return new \WP_Error( 'variation_import_guard_spool', __( 'The temporary CSV could not be read back.', 'variation-import-guard' ) );
		}
		if ( ! self::close_many( array( $output, $metadata, $variation_file, $report ) ) ) {
			$write_failed = true;
		}
		self::delete_many( array( $variation_path, $metadata_path ) );
		if ( $write_failed ) {
			self::delete_many( array( $fixed_path, $report_path ) );
			return new \WP_Error( 'variation_import_guard_write', __( 'A private output file could not be completed. Check the temporary folder space and permissions, then try again.', 'variation-import-guard' ) );
		}

		if ( 0 === $summary['errors'] && 0 === $summary['warnings'] ) {
			$summary['status'] = 'ready';
		} elseif ( 0 < $summary['errors'] ) {
			$summary['status'] = 'review';
		} else {
			$summary['status'] = 'warnings';
		}
		$summary['catalog_checked'] = $catalog_on;
		$summary['normalized'] = $normalize;
		$summary['source_delimiter'] = self::delimiter_name( $delimiter );
		return $summary;
	}

	/** Skip the UTF-8 BOM before parsing the first CSV field. */
	private static function seek_header( $handle ) {
		rewind( $handle );
		if ( "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) {
			rewind( $handle );
		}
	}

	/** Report the supported source column count. */
	private static function column_limit_error() {
		return new \WP_Error( 'variation_import_guard_column_limit', __( 'This CSV has more than 256 columns. Remove unused columns or split the file before checking it.', 'variation-import-guard' ) );
	}

	/** Detect CSV delimiter from a short sample. */
	private static function detect_delimiter( $handle ) {
		$offset = ftell( $handle );
		$sample = (string) stream_get_contents( $handle, 65536 );
		fseek( $handle, $offset );
		// A trial delimiter may not recognize quotes following the real delimiter.
		// Mask quoted fields only in the sample, including doubled quotes.
		$sample = (string) preg_replace( '/(^|[,;\t|])"[^"]*+(?:""[^"]*+)*+"(?=[,;\t|\r\n]|$)/', '$1""', $sample );
		// A quoted heading can span physical lines. Stop at the first unquoted newline.
		$line = substr( $sample, 0, strcspn( $sample, "\r\n" ) );
		$candidates = array( ',', ';', "\t", '|' );
		$best = ',';
		$max = 1;
		foreach ( $candidates as $candidate ) {
			$count = count( str_getcsv( (string) $line, $candidate, '"', '' ) );
			if ( $count > $max ) {
				$best = $candidate;
				$max  = $count;
			}
		}
		return $best;
	}

	/** Detect UTF-8, UTF-8 with BOM, Windows-1252/Latin-1, or unsupported UTF-16. */
	private static function detect_encoding( $path ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file -- Inspect the complete bounded upload, including characters after the header.
		if ( false === $handle ) {
			return 'UTF-8';
		}
		$sample = (string) stream_get_contents( $handle, self::MAX_BYTES );
		fclose( $handle );
		if ( false !== strpos( $sample, "\0" ) ) {
			return 'UTF-16';
		}
		return 1 === preg_match( '//u', $sample ) ? 'UTF-8' : 'Windows-1252';
	}

	/** Convert one Windows-1252 field to UTF-8 without requiring mbstring or iconv. */
	private static function convert_to_utf8( $value, $encoding ) {
		if ( 'UTF-8' === $encoding ) {
			return $value;
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return mb_convert_encoding( $value, 'UTF-8', $encoding );
		}
		$special = array(
			0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021,
			0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D,
			0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013,
			0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
		);
		$output = '';
		for ( $index = 0, $length = strlen( $value ); $index < $length; ++$index ) {
			$byte = ord( $value[ $index ] );
			if ( $byte < 0x80 ) {
				$output .= $value[ $index ];
				continue;
			}
			$codepoint = isset( $special[ $byte ] ) ? $special[ $byte ] : $byte;
			if ( $codepoint < 0x800 ) {
				$output .= chr( 0xC0 | ( $codepoint >> 6 ) ) . chr( 0x80 | ( $codepoint & 0x3F ) );
			} else {
				$output .= chr( 0xE0 | ( $codepoint >> 12 ) ) . chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $codepoint & 0x3F ) );
			}
		}
		return $output;
	}

	/** Write an RFC 4180 CSV row with PHP 8.4's implicit escape disabled. */
	private static function write_csv_row( $handle, $fields, $spreadsheet_safe = false ) {
		if ( $spreadsheet_safe ) {
			$fields = array_map( static function ( $value ) {
				return is_string( $value ) ? self::spreadsheet_safe_cell( $value ) : $value;
			}, $fields );
		}
		return fputcsv( $handle, $fields, ',', '"', '' );
	}

	/** Prefix formula-like CSV cells so spreadsheet software opens them as text. */
	private static function spreadsheet_safe_cell( $value ) {
		if ( '' === $value || "'" === $value[0] ) {
			return $value;
		}
		if ( preg_match( '/^[\x00-\x20\x7F]*[=+@\-]/', $value ) || preg_match( '/^ *[\t\r\n]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/** Read one RFC-style CSV record with a bounded record buffer. */
	private static function read_csv_row( $handle, $delimiter ) {
		return fgetcsv( $handle, self::MAX_RECORD_BYTES, $delimiter, '"', '' );
	}

	/** Map canonical WooCommerce fields and common supplier aliases. */
	private static function map_columns( $headers, $overrides ) {
		$aliases = array(
			'type' => array( 'type', 'producttype', 'productkind', 'kind' ),
			'sku' => array( 'sku', 'variantsku', 'productsku', 'itemsku', 'itemcode', 'productcode', 'code' ),
			'parent' => array( 'parent', 'parentsku', 'parentid', 'parentcode', 'parentproduct', 'parentproductsku', 'parentskuid' ),
			'id' => array( 'id', 'productid' ),
			'price' => array( 'regularprice', 'price', 'variantprice', 'unitprice', 'wholesaleprice' ),
			'stock' => array( 'stock', 'stockquantity', 'quantity', 'qty', 'inventory', 'onhand' ),
		);
		$map = array( 'type' => false, 'sku' => false, 'parent' => false, 'id' => false, 'price' => false, 'stock' => false, 'attributes' => array() );
		$normalized = array();
		foreach ( $headers as $index => $header ) {
			$normalized[ self::header_key( $header ) ] = $index;
		}
		foreach ( $aliases as $role => $names ) {
			if ( array_key_exists( $role, $overrides ) ) {
				$map[ $role ] = '' === $overrides[ $role ] ? false : (int) $overrides[ $role ];
				continue;
			}
			foreach ( $names as $name ) {
				if ( isset( $normalized[ $name ] ) ) {
					$map[ $role ] = $normalized[ $name ];
					break;
				}
			}
		}
		$attribute_groups = array();
		$generic_groups = array();
		$generic = array( 'color', 'colour', 'size', 'material', 'fit', 'style', 'pattern', 'finish', 'capacity', 'flavor', 'scent' );
		foreach ( $headers as $index => $header ) {
			$key = self::header_key( $header );
			if ( preg_match( '/^attribute(\d+)(name|values?|visible|global|default)$/', $key, $match ) ) {
				$number = (int) $match[1];
				$part = rtrim( $match[2], 's' );
				if ( ! isset( $attribute_groups[ $number ] ) ) {
					// translators: %d: one-based WooCommerce attribute number.
					$attribute_groups[ $number ] = array( 'number' => $number, 'name_index' => false, 'value_index' => false, 'label' => sprintf( __( 'Attribute %d', 'variation-import-guard' ), $number ) );
				}
				if ( 'name' === $part ) {
					$attribute_groups[ $number ]['name_index'] = $index;
				} elseif ( 'value' === $part ) {
					$attribute_groups[ $number ]['value_index'] = $index;
				}
			} elseif ( in_array( $key, $generic, true ) ) {
				$generic_groups[] = array( 'name_index' => false, 'value_index' => $index, 'label' => ucwords( (string) $header ), 'generic' => true );
			}
		}
		ksort( $attribute_groups );
		$number = 1;
		foreach ( $generic_groups as $group ) {
			while ( isset( $attribute_groups[ $number ] ) ) {
				++$number;
			}
			$group['number'] = $number;
			$attribute_groups[ $number ] = $group;
		}
		foreach ( $attribute_groups as $group ) {
			if ( false !== $group['value_index'] ) {
				$map['attributes'][] = $group;
			}
		}
		return $map;
	}

	/** Convert source headings into WooCommerce field names and add names for generic attributes. */
	private static function output_layout( $headers, $mapping, $max_columns ) {
		$roles = array( 'type' => 'Type', 'sku' => 'SKU', 'parent' => 'Parent', 'id' => 'ID', 'price' => 'Regular price', 'stock' => 'Stock' );
		$rename = array();
		foreach ( $roles as $role => $label ) {
			if ( false !== $mapping[ $role ] ) {
				$rename[ $mapping[ $role ] ] = $label;
			}
		}
		$generic = array();
		foreach ( $mapping['attributes'] as $attribute ) {
			if ( ! empty( $attribute['generic'] ) ) {
				$generic[ $attribute['value_index'] ] = array( 'number' => $attribute['number'], 'label' => $attribute['label'] );
			} else {
				if ( false !== $attribute['name_index'] ) {
					$rename[ $attribute['name_index'] ] = sprintf( 'Attribute %d name', $attribute['number'] );
				}
				$rename[ $attribute['value_index'] ] = sprintf( 'Attribute %d value(s)', $attribute['number'] );
			}
		}
		$headers_out = array();
		$operations  = array();
		foreach ( $headers as $index => $header ) {
			if ( isset( $generic[ $index ] ) ) {
				$headers_out[] = sprintf( 'Attribute %d name', $generic[ $index ]['number'] );
				$operations[] = array( 'kind' => 'constant', 'value' => $generic[ $index ]['label'] );
				$headers_out[] = sprintf( 'Attribute %d value(s)', $generic[ $index ]['number'] );
				$operations[] = array( 'kind' => 'source', 'index' => $index, 'trim' => true );
			} else {
				$headers_out[] = isset( $rename[ $index ] ) ? $rename[ $index ] : $header;
				$operations[] = array( 'kind' => 'source', 'index' => $index, 'trim' => isset( $rename[ $index ] ) );
			}
		}
		for ( $index = count( $headers ); $index < $max_columns; ++$index ) {
			// translators: %d: one-based position of an extra CSV column.
			$headers_out[] = sprintf( __( 'Extra column %d', 'variation-import-guard' ), $index - count( $headers ) + 1 );
		}
		$source_to_output = array();
		foreach ( $operations as $output_index => $operation ) {
			if ( 'source' === $operation['kind'] ) {
				$source_to_output[ $operation['index'] ] = $output_index;
			}
		}
		return array( 'headers' => $headers_out, 'operations' => $operations, 'source_header_count' => count( $headers ), 'source_to_output' => $source_to_output, 'type_source_index' => $mapping['type'] );
	}

	/** Make one output row, applying only explicitly requested whitespace normalization. */
	private static function make_output_row( $row, $layout, $normalize ) {
		$result = array();
		foreach ( $layout['operations'] as $operation ) {
			if ( 'constant' === $operation['kind'] ) {
				$result[] = $operation['value'];
			} else {
				$value = isset( $row[ $operation['index'] ] ) ? (string) $row[ $operation['index'] ] : '';
				if ( $operation['index'] === $layout['type_source_index'] ) {
					$value = self::normalize_type( $value );
				} elseif ( $normalize && ! empty( $operation['trim'] ) ) {
					$value = trim( $value );
				}
				$result[] = $value;
			}
		}
		for ( $index = $layout['source_header_count']; $index < count( $row ); ++$index ) {
			$result[] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
		}
		return $result;
	}

	/** Extract attribute names and values for one row. */
	private static function row_attributes( $row, $groups, $normalize ) {
		$attributes = array();
		foreach ( $groups as $group ) {
			$name = false !== $group['name_index'] ? ( isset( $row[ $group['name_index'] ] ) ? $row[ $group['name_index'] ] : '' ) : $group['label'];
			$value = isset( $row[ $group['value_index'] ] ) ? $row[ $group['value_index'] ] : '';
			$name = self::cell_value( $name, $normalize );
			$value = self::cell_value( $value, $normalize );
			if ( '' !== $name ) {
				$attributes[ self::identifier_key( $name, $normalize ) ] = array( 'name' => $name, 'value' => $value );
			}
		}
		return $attributes;
	}

	/** Compare the variation's attributes with its parent row. */
	private static function compare_attributes( $variation, $parent, $normalize, $issue_writer ) {
		$parent_attributes = isset( $parent['attributes'] ) ? $parent['attributes'] : array();
		$child_attributes  = isset( $variation['attributes'] ) ? $variation['attributes'] : array();
		if ( empty( $parent_attributes ) && empty( $child_attributes ) ) {
			$issue_writer( $variation['row'], 'error', 'missing_attributes', __( 'The parent and variation rows have no variation attributes.', 'variation-import-guard' ) );
			return;
		}
		foreach ( $parent_attributes as $key => $parent_attribute ) {
			if ( ! isset( $child_attributes[ $key ] ) ) {
				// translators: %s: attribute name listed on the parent product row.
				$issue_writer( $variation['row'], 'error', 'attribute_name_mismatch', sprintf( __( 'Variation is missing parent attribute "%s".', 'variation-import-guard' ), $parent_attribute['name'] ) );
				continue;
			}
			$values = array_map( static function ( $value ) use ( $normalize ) {
				return self::identifier_key( $value, $normalize );
			}, array_map( 'trim', explode( ',', $parent_attribute['value'] ) ) );
			$child_value = $child_attributes[ $key ]['value'];
			if ( '' === $child_value ) {
				// translators: %s: attribute name expected on the variation row.
				$issue_writer( $variation['row'], 'error', 'attribute_value_missing', sprintf( __( 'Variation has no value for "%s".', 'variation-import-guard' ), $child_attributes[ $key ]['name'] ) );
			} elseif ( ! in_array( self::identifier_key( $child_value, $normalize ), $values, true ) ) {
				// translators: %1$s: variation attribute value; %2$s: attribute name.
				$issue_writer( $variation['row'], 'error', 'attribute_value_not_in_parent', sprintf( __( 'Value "%1$s" for "%2$s" does not appear in the parent row.', 'variation-import-guard' ), $child_value, $child_attributes[ $key ]['name'] ) );
			}
		}
		foreach ( $child_attributes as $key => $child_attribute ) {
			if ( ! isset( $parent_attributes[ $key ] ) ) {
				// translators: %s: attribute name that is absent from the parent row.
				$issue_writer( $variation['row'], 'error', 'attribute_name_mismatch', sprintf( __( 'Attribute "%s" is not listed on the parent row.', 'variation-import-guard' ), $child_attribute['name'] ) );
			}
		}
	}

	/** Fetch matching products using parameterized, read-only WooCommerce product queries. */
	private static function catalog_lookup( $skus, $parents, $normalize ) {
		global $wpdb;
		$result = array();
		$ids = array();
		foreach ( $parents as $parent ) {
			if ( preg_match( '/^(?:id:)?(\d+)$/i', trim( $parent ), $match ) ) {
				$ids[] = (int) $match[1];
			}
		}
		$variable_term = $wpdb->get_var( $wpdb->prepare( "SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND t.slug = %s", 'product_type', 'variable' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One read-only lookup is required for the optional live catalog check.
		foreach ( array_chunk( array_unique( array_filter( $skus, 'strlen' ) ), 300 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			$sql = "SELECT p.ID, p.post_type, pm.meta_value AS sku, CASE WHEN variable_rel.object_id IS NULL THEN 0 ELSE 1 END AS is_variable FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID LEFT JOIN {$wpdb->term_relationships} variable_rel ON variable_rel.object_id = p.ID AND variable_rel.term_taxonomy_id = %d WHERE p.post_type IN ('product', 'product_variation') AND pm.meta_key = '_sku' AND pm.meta_value IN ($placeholders)";
			$args = array_merge( array( (int) $variable_term ), $chunk );
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Chunked read-only lookup; dynamic placeholders and values are prepared together.
			foreach ( $rows as $row ) {
				if ( '1' === (string) $row['is_variable'] ) {
					$product_type = 'variable';
				} elseif ( 'product' === $row['post_type'] ) {
					$product_type = 'simple';
				} else {
					$product_type = 'variation';
				}
				$item = array( 'id' => (int) $row['ID'], 'type' => $product_type, 'row' => 0, 'attributes' => array() );
				$result[ self::identifier_key( $row['sku'], $normalize ) ] = $item;
				$result[ 'id:' . (int) $row['ID'] ] = $item;
			}
		}
		foreach ( array_chunk( array_unique( array_filter( $ids ) ), 300 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$sql = "SELECT p.ID, p.post_type, CASE WHEN variable_rel.object_id IS NULL THEN 0 ELSE 1 END AS is_variable FROM {$wpdb->posts} p LEFT JOIN {$wpdb->term_relationships} variable_rel ON variable_rel.object_id = p.ID AND variable_rel.term_taxonomy_id = %d WHERE p.ID IN ($placeholders) AND p.post_type IN ('product', 'product_variation')";
			$args = array_merge( array( (int) $variable_term ), $chunk );
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Chunked read-only lookup; dynamic placeholders and values are prepared together.
			foreach ( $rows as $row ) {
				if ( '1' === (string) $row['is_variable'] ) {
					$product_type = 'variable';
				} elseif ( 'product' === $row['post_type'] ) {
					$product_type = 'simple';
				} else {
					$product_type = 'variation';
				}
				$result[ 'id:' . (int) $row['ID'] ] = array( 'id' => (int) $row['ID'], 'type' => $product_type, 'row' => 0, 'attributes' => array() );
			}
		}
		return $result;
	}

	/** Return the first-value map for core product fields. */
	private static function cell( $row, $index, $normalize ) {
		return false === $index || ! isset( $row[ $index ] ) ? '' : self::cell_value( $row[ $index ], $normalize );
	}

	/** Normalize text for comparison and, optionally, output. */
	private static function cell_value( $value, $normalize ) {
		$value = (string) $value;
		return $normalize ? trim( $value ) : $value;
	}

	/** Normalize a CSV header for alias matching. */
	private static function header_key( $header ) {
		return preg_replace( '/[^a-z0-9]+/', '', strtolower( trim( (string) $header ) ) );
	}

	/** Normalize product type aliases. */
	private static function normalize_type( $type ) {
		$types = array_map( 'trim', explode( ',', strtolower( (string) $type ) ) );
		if ( in_array( $types[0], array( 'child', 'variant', 'productvariation' ), true ) ) {
			$types[0] = 'variation';
		} elseif ( in_array( $types[0], array( 'parent', 'variableproduct', 'variableitem' ), true ) ) {
			$types[0] = 'variable';
		}
		return implode( ', ', $types );
	}

	/** Return a deterministic exact or opted-in normalized identifier key. */
	private static function identifier_key( $value, $normalize ) {
		$value = (string) $value;
		if ( $normalize ) {
			$value = trim( $value );
		}
		return $value;
	}

	/** Generate a private file token when the caller did not supply one. */
	private static function random_token() {
		return bin2hex( random_bytes( 24 ) );
	}

	/** Close handles that opened successfully. */
	private static function close_many( $handles ) {
		$success = true;
		foreach ( $handles as $handle ) {
			if ( is_resource( $handle ) && ! fclose( $handle ) ) {
				$success = false;
			}
		}
		return $success;
	}

	/** Remove intermediate paths. */
	private static function delete_many( $paths ) {
		foreach ( $paths as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/** Describe the detected delimiter for the results screen. */
	private static function delimiter_name( $delimiter ) {
		$names = array( ',' => __( 'comma', 'variation-import-guard' ), ';' => __( 'semicolon', 'variation-import-guard' ), "\t" => __( 'tab', 'variation-import-guard' ), '|' => __( 'pipe', 'variation-import-guard' ) );
		return isset( $names[ $delimiter ] ) ? $names[ $delimiter ] : __( 'comma', 'variation-import-guard' );
	}
}
