<?php
/** Private temporary-file handling. */
namespace VariationImportGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps uploads outside the public web root where possible and expires them.
 */
final class Storage {
	const TRANSIENT_PREFIX = 'variation_import_guard_job_';
	const RETENTION = DAY_IN_SECONDS;

	/** Set up private storage and scheduled cleanup. */
	public static function activate() {
		self::cleanup();
		if ( ! wp_next_scheduled( 'variation_import_guard_cleanup_files' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'variation_import_guard_cleanup_files' );
		}
	}

	/** Stop scheduled cleanup while the plugin is inactive. */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'variation_import_guard_cleanup_files' );
	}

	/** Register the cleanup callback on each plugin load. */
	public static function register_hooks() {
		add_action( 'variation_import_guard_cleanup_files', array( __CLASS__, 'cleanup' ) );
	}

	/** Create a private working directory outside known web roots. */
	public static function ensure_directory() {
		$base = self::directory_path();
		if ( ! $base || is_link( $base ) || ! wp_mkdir_p( $base ) || ! self::is_private_path( $base ) ) {
			return new \WP_Error( 'variation_import_guard_storage', __( 'A private working folder is unavailable. Configure a writable WordPress temporary directory outside the website root.', 'variation-import-guard' ) );
		}
		if ( DIRECTORY_SEPARATOR !== '\\' && 0700 !== ( fileperms( $base ) & 0777 ) && ! chmod( $base, 0700 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Require private permissions for direct access to local temporary files.
			return new \WP_Error( 'variation_import_guard_storage', __( 'The working folder could not be made private. Check its server permissions.', 'variation-import-guard' ) );
		}
		return $base;
	}

	/** Resolve the configured temporary directory and fall back to the system directory. */
	public static function directory_path() {
		$paths = self::directory_paths();
		return $paths ? $paths[0] : false;
	}

	/** Include both possible locations when a scheduled cleanup has a different document root. */
	private static function directory_paths() {
		$paths = array();
		$site_key = substr( hash( 'sha256', wp_normalize_path( ABSPATH ) ), 0, 16 );
		foreach ( array_unique( array( get_temp_dir(), sys_get_temp_dir() ) ) as $candidate ) {
			$parent = realpath( $candidate );
			if ( $parent && is_dir( $parent ) && wp_is_writable( $parent ) && self::is_private_path( $parent ) ) {
				$paths[] = trailingslashit( $parent ) . 'variation-import-guard-' . $site_key;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/** Refuse filesystem paths inside WordPress, its content directory, or the server document root. */
	private static function is_private_path( $path ) {
		$resolved = realpath( $path );
		if ( false === $resolved ) {
			return false;
		}
		$roots = array( ABSPATH, WP_CONTENT_DIR );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Use server metadata only for a conservative refusal, after realpath canonicalization.
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = wp_unslash( $_SERVER['DOCUMENT_ROOT'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Canonicalized before the comparison below.
		}
		$directory = trailingslashit( wp_normalize_path( $resolved ) );
		foreach ( $roots as $root ) {
			$canonical = realpath( $root );
			if ( false === $canonical ) {
				continue;
			}
			$root_path = trailingslashit( wp_normalize_path( $canonical ) );
			$is_inside = DIRECTORY_SEPARATOR === '\\' ? 0 === stripos( $directory, $root_path ) : 0 === strpos( $directory, $root_path );
			if ( $is_inside ) {
				return false;
			}
		}
		return true;
	}

	/** Create a cryptographically random job token. */
	public static function token() {
		return bin2hex( random_bytes( 24 ) );
	}

	/** Return a path only for a valid token and one of the plugin's known outputs. */
	public static function job_file( $token, $kind ) {
		if ( ! preg_match( '/^[a-f0-9]{48}$/D', (string) $token ) || ! in_array( $kind, array( 'fixed', 'report' ), true ) ) {
			return false;
		}
		$base = self::ensure_directory();
		if ( is_wp_error( $base ) ) {
			return false;
		}
		$path = trailingslashit( $base ) . $token . '-' . $kind . '.csv';
		return is_link( $path ) ? false : $path;
	}

	/** Remove expired job files without creating a directory or following links. */
	public static function cleanup( $all = false ) {
		$cutoff = time() - self::RETENTION;
		foreach ( self::directory_paths() as $base ) {
			if ( is_link( $base ) || ! is_dir( $base ) || ! self::is_private_path( $base ) ) {
				continue;
			}
			foreach ( glob( trailingslashit( $base ) . '*' ) ?: array() as $path ) {
				$name = basename( $path );
				$job_file = preg_match( '/^[a-f0-9]{48}-(?:(?:source|fixed|report)\.csv|(?:variations|metadata)\.tmp)$/D', $name );
				if ( ! $job_file || is_link( $path ) || ! is_file( $path ) ) {
					continue;
				}
				$modified = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Another cleanup can remove the file after is_file().
				if ( $all || ( false !== $modified && $modified < $cutoff ) ) {
					wp_delete_file( $path );
				}
			}
		}
	}
}
