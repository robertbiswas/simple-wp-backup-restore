<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;
use SimpleWPBackupRestore\App\Database;
use SimpleWPBackupRestore\App\Files;
use SimpleWPBackupRestore\App\Cleaner;
use SimpleWPBackupRestore\App\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX handlers for backup and restore operations
 *
 * @since 1.2.0
 */
class AJAX {
	use Singleton;

	/**
	 * @var Database Database instance
	 */
	private $database;

	/**
	 * @var Files Files instance
	 */
	private $files;

	/**
	 * @var Cleaner Cleaner instance
	 */
	private $cleaner;
	/**
	 * @var Migration Migration instance
	 */
	private $migration;

	/**
	 * @var string Backup directory
	 */
	private $backup_dir;

	/**
	 * @var string Backup URL
	 */
	private $backup_url;

	/**
	 * Initialize AJAX handlers
	 */
	public function init( $plugin = null ) {
		try {
			$this->database = Database::instance();
			$this->files = Files::instance();
			$this->cleaner = Cleaner::instance();
			$this->migration = Migration::instance();
		} catch ( Exception $e ) {
			error_log( 'SWBR Init Error: ' . $e->getMessage() );
			return;
		}

		$this->backup_dir = $plugin ? $plugin->get_backup_dir() : WP_CONTENT_DIR . '/swbr-backups/';
		$this->backup_url = WP_CONTENT_URL . '/swbr-backups/';

		// Register AJAX handlers
		add_action( 'wp_ajax_swbr_test', array( $this, 'ajax_test' ) );
		add_action( 'wp_ajax_swbr_create_backup', array( $this, 'ajax_create_backup' ) );
		add_action( 'wp_ajax_swbr_backup_step', array( $this, 'ajax_backup_step' ) );
		add_action( 'wp_ajax_swbr_restore_backup', array( $this, 'ajax_restore_backup' ) );
		add_action( 'wp_ajax_swbr_restore_step', array( $this, 'ajax_restore_step' ) );
		add_action( 'wp_ajax_swbr_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_swbr_download_backup', array( $this, 'ajax_download_backup' ) );
		add_action( 'wp_ajax_swbr_upload_backup', array( $this, 'ajax_upload_backup' ) );
		add_action( 'wp_ajax_swbr_upload_chunk', array( $this, 'ajax_upload_chunk' ) );
		add_action( 'wp_ajax_swbr_finalize_upload', array( $this, 'ajax_finalize_upload' ) );
		add_action( 'wp_ajax_swbr_cleanup_temp', array( $this, 'ajax_cleanup_temp' ) );
		add_action( 'wp_ajax_swbr_get_backup_info', array( $this, 'ajax_get_backup_info' ) );
	}

	/**
	 * Test AJAX handler
	 */
	public function ajax_test() {
		// Skip nonce check for testing
		wp_send_json_success( array(
			'message' => 'AJAX is working!',
			'time' => time(),
			'php_version' => phpversion(),
			'wp_version' => get_bloginfo('version'),
		) );
	}

	/**
	 * Get backup steps
	 */
	private function get_backup_steps() {
		return array( 'database', 'mu-plugins', 'plugins', 'themes', 'uploads', 'package', 'zip' );
	}

	/**
	 * Create backup AJAX handler
	 */
	public function ajax_create_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$options = isset( $_POST['options'] ) ? $_POST['options'] : array();

		$result = $this->create_backup( $options );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Backup step AJAX handler
	 */
	public function ajax_backup_step() {
		// Enable error reporting
		error_reporting( E_ALL );
		ini_set( 'display_errors', 0 );
		ini_set( 'log_errors', 1 );

		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup_name = isset( $_POST['backup_name'] ) ? sanitize_text_field( $_POST['backup_name'] ) : '';
		$step = isset( $_POST['step'] ) ? sanitize_text_field( $_POST['step'] ) : '';

		if ( empty( $backup_name ) || empty( $step ) ) {
			wp_send_json_error( 'Invalid parameters' );
		}

		// Get state from transient
		$transient_key = 'swbr_backup_state_' . md5( $backup_name );
		$state = get_transient( $transient_key );

		if ( ! $state ) {
			wp_send_json_error( 'Backup state not found. Please start over.' );
		}

		set_time_limit( 300 );
		ini_set( 'memory_limit', '512M' );

		try {
			$result = $this->process_backup_step( $step, $state );
		} catch ( \Throwable $e ) {
			error_log( 'SWBR Backup Step Fatal: ' . $e->getMessage() );
			if ( $this->cleaner ) {
				$this->cleaner->cleanup_backup_state( $backup_name );
			}
			wp_send_json_error( 'Backup failed: ' . $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			if ( $this->cleaner ) {
				$this->cleaner->cleanup_backup_state( $backup_name );
			}
			wp_send_json_error( $result->get_error_message() );
		}

		// Support resumable steps: a step may need multiple AJAX calls.
		$step_complete = true;
		if ( is_array( $result ) && isset( $result['_swbr_step_complete'] ) ) {
			$step_complete = (bool) $result['_swbr_step_complete'];
			unset( $result['_swbr_step_complete'] );
		}

		$state = is_array( $result ) ? $result : $state;

		if ( $step_complete ) {
			$state['completed_steps'][] = $step;
			$state['step'] = $step;
		}

		// Determine next step
		$steps = $this->get_backup_steps();
		if ( ! $step_complete ) {
			$next_step = $step; // repeat same step until completion
		} else {
			$step_index = array_search( $step, $steps );
			$next_step = isset( $steps[ $step_index + 1 ] ) ? $steps[ $step_index + 1 ] : null;
		}

		// Update state
		if ( null === $next_step ) {
			// All steps complete
			$state['complete'] = true;
			$state['next_step'] = null;

			// Cleanup temp folder
			if ( isset( $state['temp_dir'] ) && is_dir( $state['temp_dir'] ) ) {
				if ( $this->cleaner ) {
					$this->cleaner->cleanup_temp_dir( $state['temp_dir'] );
				}
			}

			delete_transient( $transient_key );
		} else {
			$state['next_step'] = $next_step;
			set_transient( $transient_key, $state, HOUR_IN_SECONDS );
		}

		wp_send_json_success( array(
			'complete' => $state['complete'] ?? false,
			'next_step' => $state['next_step'],
		) );
	}

	/**
	 * Process a single backup step
	 */
	private function process_backup_step( $step, $state ) {
		set_time_limit( 300 ); // Allow longer per step for large sites

		switch ( $step ) {
			case 'database':
				$res = $this->database->backup_database_chunk( $state['temp_dir'], $state, 5000 );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$state = $res['state'];
				$state['database_file'] = 'database.sql';
				$state['_swbr_step_complete'] = (bool) $res['complete'];
				break;

			case 'mu-plugins':
				// Large-site friendly mode: streamed into ZIP during the "zip" step.
				break;

			case 'plugins':
				// Large-site friendly mode: streamed into ZIP during the "zip" step.
				break;

			case 'themes':
				// Large-site friendly mode: streamed into ZIP during the "zip" step.
				break;

			case 'uploads':
				// Large-site friendly mode: streamed into ZIP during the "zip" step.
				break;

			case 'package':
				$package_json = $this->create_package_json( $state );
				if ( is_wp_error( $package_json ) ) {
					return $package_json;
				}
				break;

			case 'zip':
				$res = $this->create_zip_archive_chunk( $state );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$state = $res['state'];
				$state['_swbr_step_complete'] = (bool) $res['complete'];
				break;
		}

		return $state;
	}

	/**
	 * Create package.json file
	 */
	private function create_package_json( $state ) {
		$package_file = $state['temp_dir'] . 'package.json';

		$data = array(
			'version' => SWBR_VERSION,
			'date' => current_time( 'mysql' ),
			'site_url' => home_url(),
			'site_name' => get_bloginfo( 'name' ),
			'wordpress_version' => get_bloginfo( 'version' ),
			'php_version' => phpversion(),
			'active_plugins' => get_option( 'active_plugins', array() ),
			'active_theme' => get_option( 'stylesheet' ),
			'database_file' => isset( $state['database_file'] ) ? $state['database_file'] : 'database.sql',
		);

		$json = wp_json_encode( $data, JSON_PRETTY_PRINT );

		if ( file_put_contents( $package_file, $json ) === false ) {
			return new \WP_Error( 'package_failed', 'Failed to create package.json' );
		}

		return true;
	}

	/**
	 * Create ZIP archive
	 */
	private function create_zip_archive_chunk( $state, $max_files_per_call = 800 ) {
		$zip_file = $this->backup_dir . $state['backup_filename'] . '.zip';

		if ( ! isset( $state['zip'] ) || ! is_array( $state['zip'] ) ) {
			$state['zip'] = array(
				'initialized' => false,
				'section' => 'artifacts',
				'last_rel' => '',
				'file_count' => 0,
			);
		}
		$zs = &$state['zip'];

		$zip = new \ZipArchive();
		$flags = \ZipArchive::CREATE;
		if ( ! $zs['initialized'] ) {
			$flags |= \ZipArchive::OVERWRITE;
		}
		if ( $zip->open( $zip_file, $flags ) !== true ) {
			return new \WP_Error( 'zip_open_failed', 'Failed to create ZIP archive' );
		}

		$budget = max( 50, (int) $max_files_per_call );

		// One-time additions (artifacts + root files).
		if ( ! $zs['initialized'] ) {
			// Add generated artifacts from temp directory (database.sql, package.json).
			if ( isset( $state['temp_dir'] ) && is_dir( $state['temp_dir'] ) ) {
				$db_file = $state['temp_dir'] . ( $state['database_file'] ?? 'database.sql' );
				if ( is_file( $db_file ) && false === $zip->locateName( 'database.sql' ) ) {
					$this->files->add_source_file_to_zip( $db_file, $zip, 'database.sql' );
					$zs['file_count']++;
				}

				$package_file = $state['temp_dir'] . 'package.json';
				if ( is_file( $package_file ) && false === $zip->locateName( 'package.json' ) ) {
					$this->files->add_source_file_to_zip( $package_file, $zip, 'package.json' );
					$zs['file_count']++;
				}
			}

			$zs['initialized'] = true;
			$zs['section'] = 'mu-plugins';
			$zs['last_rel'] = '';
		}

		$sections = array(
			'mu-plugins' => array( 'src' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '', 'prefix' => 'mu-plugins' ),
			'plugins' => array( 'src' => WP_PLUGIN_DIR, 'prefix' => 'plugins' ),
			'themes' => array( 'src' => get_theme_root(), 'prefix' => 'themes' ),
			'uploads' => array( 'src' => ( wp_upload_dir()['basedir'] ?? '' ), 'prefix' => 'uploads' ),
		);

		$keys = array_keys( $sections );
		$current_index = array_search( $zs['section'], $keys, true );
		if ( false === $current_index ) {
			$current_index = 0;
			$zs['section'] = $keys[0];
		}

		for ( $si = $current_index; $si < count( $keys ); $si++ ) {
			$key = $keys[ $si ];
			$src = $sections[ $key ]['src'];
			$prefix = $sections[ $key ]['prefix'];

			if ( ! $src || ! is_dir( $src ) ) {
				$zs['section'] = ( $si + 1 < count( $keys ) ) ? $keys[ $si + 1 ] : 'done';
				$zs['last_rel'] = '';
				continue;
			}

			$src = rtrim( $src, '/' ) . '/';
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $src, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $it as $fileinfo ) {
				if ( $budget <= 0 ) {
					break 2;
				}
				if ( ! $fileinfo->isFile() ) {
					continue;
				}

				$file_path = $fileinfo->getPathname();
				$rel = substr( $file_path, strlen( $src ) );
				$rel = str_replace( '\\', '/', $rel );

				// Resume: skip already-processed relative paths for the current section.
				if ( $si === $current_index && $zs['last_rel'] !== '' && strcmp( $rel, $zs['last_rel'] ) <= 0 ) {
					continue;
				}

				$zip_path = $prefix . '/' . $rel;
				if ( false === $zip->locateName( $zip_path ) ) {
					$zip->addFile( $file_path, $zip_path );
					$zs['file_count']++;
					$budget--;
				}

				$zs['last_rel'] = $rel;
			}

			// Section finished.
			$zs['section'] = ( $si + 1 < count( $keys ) ) ? $keys[ $si + 1 ] : 'done';
			$zs['last_rel'] = '';
		}

		if ( $zip->close() === false ) {
			return new \WP_Error( 'zip_close_failed', 'Failed to close ZIP archive' );
		}

		if ( $zs['section'] === 'done' ) {
			error_log( "SWBR: ZIP archive created with {$zs['file_count']} files" );
			return array(
				'complete' => true,
				'state' => $state,
			);
		}

		return array(
			'complete' => false,
			'state' => $state,
		);
	}

	/**
	 * Create backup
	 */
	private function create_backup( $options ) {
		// Generate backup name
		$backup_name = $this->generate_backup_name();

		// Create temp directory in backup folder
		$temp_dir = $this->backup_dir . 'temp-backup-' . $backup_name . '/';

		if ( ! wp_mkdir_p( $temp_dir ) ) {
			return new \WP_Error( 'temp_dir_failed', 'Failed to create temporary directory' );
		}

		// Initialize state
		$state = array(
			'backup_name' => $backup_name,
			'backup_filename' => $backup_name,
			'temp_dir' => $temp_dir,
			'options' => $options,
			'completed_steps' => array(),
			'next_step' => 'database',
		);

		// Store state in transient
		$transient_key = 'swbr_backup_state_' . md5( $backup_name );
		set_transient( $transient_key, $state, HOUR_IN_SECONDS );

		return array(
			'backup_name' => $backup_name,
			'next_step' => 'database',
		);
	}

	/**
	 * Generate backup name
	 */
	private function generate_backup_name() {
		$domain = parse_url( home_url(), PHP_URL_HOST );
		$domain = str_replace( array( 'http://', 'https://', 'www.' ), '', $domain );
		$domain = sanitize_title( $domain );

		$date = date( 'Ymd' );
		$time = date( 'His' );

		return 'rb-' . $domain . '-' . $date . '-' . $time;
	}

	/**
	 * Restore backup AJAX handler
	 */
	public function ajax_restore_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup = isset( $_POST['backup'] ) ? sanitize_file_name( $_POST['backup'] ) : '';

		if ( empty( $backup ) ) {
			wp_send_json_error( 'Invalid backup file' );
		}

		$result = $this->restore_backup( $backup );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Restore step AJAX handler
	 */
	public function ajax_restore_step() {
		error_reporting( 0 );
		ini_set( 'display_errors', 0 );

		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup = isset( $_POST['backup'] ) ? sanitize_file_name( $_POST['backup'] ) : '';
		$step = isset( $_POST['step'] ) ? sanitize_text_field( $_POST['step'] ) : '';

		if ( empty( $backup ) ) {
			wp_send_json_error( 'Invalid backup file' );
		}

		error_log( "SWBR: Starting restore step: {$step} for backup: {$backup}" );

		set_time_limit( 300 );
		ini_set( 'memory_limit', '512M' );

		try {
			$result = $this->process_restore_step( $backup, $step );
		} catch ( \Throwable $e ) {
			error_log( 'SWBR Restore Step Fatal: ' . $e->getMessage() );
			if ( $this->cleaner ) {
				$this->cleaner->cleanup_restore_state( $backup );
			}
			wp_send_json_error( 'Restore failed: ' . $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			error_log( "SWBR: Step {$step} failed: " . $result->get_error_message() );
			$this->cleaner->cleanup_restore_state( $backup );
			wp_send_json_error( $result->get_error_message() );
		}

		error_log( "SWBR: Step {$step} completed successfully" );

		// If this is the database step (last step), cleanup temp folder and transient
		if ( $step === 'database' ) {
			$transient_key = 'swbr_restore_state_' . md5( $backup );
			$restore_state = get_transient( $transient_key );

			if ( $restore_state && isset( $restore_state['temp_dir'] ) && is_dir( $restore_state['temp_dir'] ) ) {
				if ( $this->cleaner ) {
					$this->cleaner->cleanup_temp_dir( $restore_state['temp_dir'] );
				}
			}

			delete_transient( $transient_key );
			error_log( "SWBR: Restore completed - cleaned up temp folder and transient" );
		}

		$message = isset( $result['message'] ) ? $result['message'] : 'Step completed';
		wp_send_json_success( array( 'message' => $message, 'step' => $step ) );
	}

	/**
	 * Process restore step
	 */
	private function process_restore_step( $backup, $step ) {
		$transient_key = 'swbr_restore_state_' . md5( $backup );
		$restore_state = get_transient( $transient_key );

		if ( ! $restore_state ) {
			return new \WP_Error( 'invalid_state', 'Invalid restore state' );
		}

		$temp_dir = $restore_state['temp_dir'];
		// Use actual_temp_dir if files were extracted to subdirectory
		$actual_temp_dir = isset( $restore_state['actual_temp_dir'] ) ? $restore_state['actual_temp_dir'] : $temp_dir;

		switch ( $step ) {
			case 'validate':
				$backup_file = $this->backup_dir . $backup;

				if ( ! file_exists( $backup_file ) ) {
					return new \WP_Error( 'file_not_found', 'Backup file not found' );
				}

				return array( 'message' => 'Backup file validated' );

			case 'extract':
				$backup_file = $this->backup_dir . $backup;
				$zip = new \ZipArchive();

				if ( $zip->open( $backup_file ) !== true ) {
					return new \WP_Error( 'zip_open_failed', 'Failed to open backup ZIP file' );
				}

				$zip->extractTo( $temp_dir );
				$zip->close();

				error_log( "SWBR: Extracted backup to: {$temp_dir}" );

				// Check if files are in a subdirectory (common issue with ZIP structure)
				$extracted_files = glob( $temp_dir . '*', GLOB_ONLYDIR );
				error_log( "SWBR: Extracted directories: " . print_r( $extracted_files, true ) );

				// Look for database.sql in temp dir or subdirectories
				$db_file_found = false;
				$actual_temp_dir = $temp_dir;

				// Check if database.sql is directly in temp_dir
				if ( file_exists( $temp_dir . 'database.sql' ) ) {
					$db_file_found = true;
					error_log( "SWBR: Found database.sql in temp_dir root" );
				} else {
					// Check subdirectories
					$subdirs = glob( $temp_dir . '*', GLOB_ONLYDIR );
					foreach ( $subdirs as $subdir ) {
						if ( file_exists( $subdir . '/database.sql' ) ) {
							$db_file_found = true;
							$actual_temp_dir = $subdir . '/';
							error_log( "SWBR: Found database.sql in subdirectory: {$subdir}" );
							break;
						}
					}
				}

				// Store the actual temp dir where files are located
				$transient_key = 'swbr_restore_state_' . md5( $backup );
				$restore_state = get_transient( $transient_key );
				if ( $restore_state ) {
					$restore_state['actual_temp_dir'] = $actual_temp_dir;
					set_transient( $transient_key, $restore_state, HOUR_IN_SECONDS );
				}

				if ( ! $db_file_found ) {
					error_log( "SWBR: WARNING - database.sql not found in extracted ZIP!" );
					// List all files in temp_dir for debugging
					$all_files = $this->list_files_recursive( $temp_dir );
					error_log( "SWBR: All extracted files: " . print_r( $all_files, true ) );
				}

				return array( 'message' => 'Files extracted successfully' );

			case 'mu-plugins':
				// Restore must-use plugins
				$muplugins_source = $actual_temp_dir . 'mu-plugins/';

				if ( is_dir( $muplugins_source ) ) {
					$this->files->restore_directory( $muplugins_source, WPMU_PLUGIN_DIR . '/' );
				}

				return array( 'message' => 'Must-use plugins restored (non-destructive overwrite)' );

			case 'plugins':
				// Restore plugins
				$plugins_source = $actual_temp_dir . 'plugins/';

				if ( is_dir( $plugins_source ) ) {
					// Never overwrite this plugin during restore; otherwise we can replace ourselves
					// with an older version from the backup mid-process.
					$this->files->restore_directory( $plugins_source, WP_PLUGIN_DIR . '/', array( 'simple-wp-backup-restore' ) );
				}

				return array( 'message' => 'Plugins restored (non-destructive overwrite)' );

			case 'themes':
				// Restore themes
				$themes_source = $actual_temp_dir . 'themes/';

				if ( is_dir( $themes_source ) ) {
					$this->files->restore_directory( $themes_source, get_theme_root() . '/' );
				}

				return array( 'message' => 'Themes restored (non-destructive overwrite)' );

			case 'uploads':
				// Restore uploads
				$upload_dir = wp_upload_dir();
				$uploads_source = $actual_temp_dir . 'uploads/';

				// Restore uploads from backup
				if ( is_dir( $uploads_source ) ) {
					$this->files->restore_directory( $uploads_source, $upload_dir['basedir'] . '/' );
				}

				return array( 'message' => 'Uploads restored (non-destructive overwrite)' );

			case 'database':
				$sql_file = $actual_temp_dir . 'database.sql';

				// If database.sql is not found in the expected location, try to locate it recursively.
				if ( ! file_exists( $sql_file ) ) {
					$found_sql = $this->find_database_sql_file( $actual_temp_dir );

					if ( $found_sql ) {
						$sql_file = $found_sql;
						error_log( 'SWBR: database.sql located via recursive search at: ' . $sql_file );
					} else {
						error_log( 'SWBR: database.sql not found in backup. Searched under: ' . $actual_temp_dir );
						return new \WP_Error( 'sql_not_found', 'database.sql not found in backup (checked ' . $actual_temp_dir . ')' );
					}
				}

				// Check for URL migration parameters
				$package_file = $actual_temp_dir . 'package.json';
				$old_url = '';
				$new_url = home_url( '/' );

				if ( file_exists( $package_file ) ) {
					$package_data = json_decode( file_get_contents( $package_file ), true );
					if ( isset( $package_data['site_url'] ) ) {
						$old_url = $package_data['site_url'];
					}
				}

				// If URLs differ, do URL replacement in SQL
				// Fix corrupted percent signs from WordPress "placeholder escape" tokens in a
				// streaming way to avoid loading large SQL dumps into memory.
				$rewrite_result = $this->rewrite_sql_file_for_restore( $sql_file );
				if ( is_wp_error( $rewrite_result ) ) {
					return $rewrite_result;
				}

				// Resumable DB import: store import cursor in restore transient.
				$transient_key = 'swbr_restore_state_' . md5( $backup );
				$restore_state = get_transient( $transient_key );
				$import_state = ( $restore_state['db_import_state'] ?? array() );

				$import_res = $this->database->restore_database_chunk( $sql_file, $import_state, 400 );
				if ( is_wp_error( $import_res ) ) {
					return $import_res;
				}

				$restore_state['db_import_state'] = $import_res['state'];
				set_transient( $transient_key, $restore_state, HOUR_IN_SECONDS );

				if ( empty( $import_res['complete'] ) ) {
					// Tell UI to repeat the database step.
					return array(
						'message' => 'Restoring database (in progress)...',
						'repeat_step' => true,
					);
				}

				// Only update siteurl and home options if URLs were replaced
				if ( $old_url && rtrim( $old_url, '/' ) !== rtrim( $new_url, '/' ) ) {
					// Serialization-safe migration pass, similar in spirit to mature migrators.
					if ( $this->migration ) {
						$summary = $this->migration->migrate_urls( $old_url, $new_url, array(
							'deep_serialized' => true, // Always use serialization-safe migration
						) );
						error_log( 'SWBR: Migration updated rows=' . ( $summary['updated_rows'] ?? 0 ) . ', cells=' . ( $summary['updated_cells'] ?? 0 ) );
					}

					update_option( 'siteurl', $new_url );
					update_option( 'home', $new_url );
				}

				// Cleanup after successful restore
				// Remove import state cursor now that DB restore finished.
				$transient_key = 'swbr_restore_state_' . md5( $backup );
				$restore_state = get_transient( $transient_key );
				if ( $restore_state && isset( $restore_state['db_import_state'] ) ) {
					unset( $restore_state['db_import_state'] );
					set_transient( $transient_key, $restore_state, HOUR_IN_SECONDS );
				}

				$message = 'Database restored successfully';
				if ( $old_url && rtrim( $old_url, '/' ) !== rtrim( $new_url, '/' ) ) {
					$message .= ' (URLs updated from ' . $old_url . ')';
				}

				return array( 'message' => $message );
		}

		return new \WP_Error( 'invalid_step', 'Invalid restore step' );
	}

	/**
	 * Attempt to locate database.sql recursively under a given directory.
	 *
	 * @param string $base_dir Base directory to search.
	 * @return string|false Full path to database.sql or false if not found.
	 */
	private function find_database_sql_file( $base_dir ) {
		if ( ! is_dir( $base_dir ) ) {
			return false;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && strtolower( $file->getFilename() ) === 'database.sql' ) {
				return $file->getPathname();
			}
		}

		return false;
	}

	/**
	 * Rewrite a SQL dump in-place for restore.
	 *
	 * - Optionally replace old URL with new URL (and no-trailing-slash variants)
	 * - Replace WordPress placeholder escape tokens (e.g. "{64hex}") back to "%"
	 *
	 * Streaming implementation to avoid high memory usage.
	 *
	 * @param string $sql_file Path to SQL file.
	 * @param string $old_url Old site URL from backup.
	 * @param string $new_url New site URL for current site.
	 * @return true|\WP_Error True on success.
	 */
	private function rewrite_sql_file_for_restore( $sql_file ) {
		$in = fopen( $sql_file, 'rb' );
		if ( ! $in ) {
			return new \WP_Error( 'sql_read_failed', 'Failed to open SQL file for reading.' );
		}

		$tmp_file = $sql_file . '.swbr-tmp';
		$out = fopen( $tmp_file, 'wb' );
		if ( ! $out ) {
			fclose( $in );
			return new \WP_Error( 'sql_write_failed', 'Failed to open temporary SQL file for writing.' );
		}

		$placeholder_escape_count = 0;
		$line_count = 0;

		while ( ( $line = fgets( $in ) ) !== false ) {
			$line_count++;

			$line = preg_replace( '/\{[0-9a-f]{64}\}/i', '%', $line, -1, $line_placeholder_count );
			$placeholder_escape_count += (int) $line_placeholder_count;

			if ( fwrite( $out, $line ) === false ) {
				fclose( $in );
				fclose( $out );
				@unlink( $tmp_file );
				return new \WP_Error( 'sql_write_failed', 'Failed while writing rewritten SQL file.' );
			}
		}

		fclose( $in );
		fclose( $out );

		if ( ! rename( $tmp_file, $sql_file ) ) {
			@unlink( $tmp_file );
			return new \WP_Error( 'sql_write_failed', 'Failed to replace SQL file after rewriting.' );
		}

		if ( $placeholder_escape_count > 0 ) {
			error_log( "SWBR: Replaced {$placeholder_escape_count} placeholder-escape tokens with % across {$line_count} lines" );
		}

		return true;
	}

	/**
	 * Restore backup
	 */
	private function restore_backup( $backup_filename ) {
		$backup_file = $this->backup_dir . $backup_filename;

		if ( ! file_exists( $backup_file ) ) {
			return new \WP_Error( 'file_not_found', 'Backup file not found' );
		}

		// Create temp directory in backup folder
		$temp_dir = $this->backup_dir . 'temp-restore-' . time() . '/';

		if ( ! wp_mkdir_p( $temp_dir ) ) {
			return new \WP_Error( 'temp_dir_failed', 'Failed to create temporary directory' );
		}

		// Store restore state
		$restore_state = array(
			'temp_dir' => $temp_dir,
			'backup_file' => $backup_filename,
		);

		$transient_key = 'swbr_restore_state_' . md5( $backup_filename );
		set_transient( $transient_key, $restore_state, HOUR_IN_SECONDS );

		return array(
			'message' => 'Restore initialized',
			'next_step' => 'validate',
		);
	}

	/**
	 * Delete backup AJAX handler
	 */
	public function ajax_delete_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup = isset( $_POST['backup'] ) ? sanitize_file_name( $_POST['backup'] ) : '';

		if ( empty( $backup ) ) {
			wp_send_json_error( 'Invalid backup file' );
		}

		$backup_file = $this->backup_dir . $backup;

		if ( file_exists( $backup_file ) ) {
			unlink( $backup_file );
		}

		wp_send_json_success( 'Backup deleted' );
	}

	/**
	 * Download backup AJAX handler
	 */
	public function ajax_download_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Permission denied' );
		}

		$backup = isset( $_GET['backup'] ) ? sanitize_file_name( $_GET['backup'] ) : '';

		if ( empty( $backup ) ) {
			wp_die( 'Invalid backup file' );
		}

		$backup_file = $this->backup_dir . $backup;

		if ( ! file_exists( $backup_file ) ) {
			wp_die( 'Backup file not found' );
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $backup . '"' );
		header( 'Content-Length: ' . filesize( $backup_file ) );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		readfile( $backup_file );
		exit;
	}

	/**
	 * Upload backup AJAX handler (single file, deprecated)
	 */
	public function ajax_upload_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		// This is now handled by chunked upload
		wp_send_json_error( 'Please use chunked upload instead' );
	}

	/**
	 * Upload chunk AJAX handler
	 */
	public function ajax_upload_chunk() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$chunk = isset( $_FILES['chunk'] ) ? $_FILES['chunk'] : null;
		$chunk_index = isset( $_POST['chunk_index'] ) ? intval( $_POST['chunk_index'] ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? intval( $_POST['total_chunks'] ) : 1;
		$file_id = isset( $_POST['file_id'] ) ? sanitize_text_field( $_POST['file_id'] ) : '';
		$file_name = isset( $_POST['file_name'] ) ? sanitize_file_name( $_POST['file_name'] ) : '';

		if ( ! $chunk || $chunk['error'] !== UPLOAD_ERR_OK ) {
			wp_send_json_error( 'Chunk upload failed' );
		}

		// Create chunks directory in backup folder
		$chunks_dir = $this->backup_dir . 'swbr-chunks/' . $file_id . '/';

		if ( ! wp_mkdir_p( $chunks_dir ) ) {
			wp_send_json_error( 'Failed to create chunks directory' );
		}

		// Save chunk
		$chunk_file = $chunks_dir . 'chunk_' . $chunk_index;
		if ( move_uploaded_file( $chunk['tmp_name'], $chunk_file ) === false ) {
			wp_send_json_error( 'Failed to save chunk' );
		}

		// Store chunks info
		$chunks_info = get_transient( 'swbr_chunks_' . $file_id );
		if ( ! $chunks_info ) {
			$chunks_info = array(
				'file_id' => $file_id,
				'file_name' => $file_name,
				'total_chunks' => $total_chunks,
				'uploaded_chunks' => array(),
			);
		}

		$chunks_info['uploaded_chunks'][] = $chunk_index;
		set_transient( 'swbr_chunks_' . $file_id, $chunks_info, HOUR_IN_SECONDS );

		wp_send_json_success( 'Chunk uploaded' );
	}

	/**
	 * Finalize upload AJAX handler
	 */
	public function ajax_finalize_upload() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$file_id = isset( $_POST['file_id'] ) ? sanitize_text_field( $_POST['file_id'] ) : '';
		$file_name = isset( $_POST['file_name'] ) ? sanitize_file_name( $_POST['file_name'] ) : '';

		$chunks_info = get_transient( 'swbr_chunks_' . $file_id );

		if ( ! $chunks_info ) {
			wp_send_json_error( 'Chunks info not found' );
		}

		$chunks_dir = $this->backup_dir . 'swbr-chunks/' . $file_id . '/';
		$backup_dir = $this->backup_dir;

		// Combine chunks
		$backup_file = $backup_dir . $file_name;

		$fp = fopen( $backup_file, 'wb' );

		if ( ! $fp ) {
			$this->cleaner->cleanup_chunks( $file_id );
			wp_send_json_error( 'Failed to create backup file' );
		}

		for ( $i = 0; $i < $chunks_info['total_chunks']; $i++ ) {
			$chunk_file = $chunks_dir . 'chunk_' . $i;

			if ( ! file_exists( $chunk_file ) ) {
				fclose( $fp );
				unlink( $backup_file );
				$this->cleaner->cleanup_chunks( $file_id );
				wp_send_json_error( 'Missing chunk: ' . $i );
			}

			$chunk_content = file_get_contents( $chunk_file );
			fwrite( $fp, $chunk_content );
		}

		fclose( $fp );

		// Cleanup chunks
		$this->cleaner->cleanup_chunks( $file_id );

		wp_send_json_success( 'Backup uploaded successfully' );
	}

	/**
	 * Get backup info AJAX handler
	 */
	public function ajax_get_backup_info() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup = isset( $_POST['backup'] ) ? sanitize_file_name( $_POST['backup'] ) : '';

		if ( empty( $backup ) ) {
			wp_send_json_error( 'Invalid backup file' );
		}

		$backup_file = $this->backup_dir . $backup;

		if ( ! file_exists( $backup_file ) ) {
			wp_send_json_error( 'Backup file not found' );
		}

		// Open ZIP file
		$zip = new \ZipArchive();
		if ( $zip->open( $backup_file ) !== true ) {
			wp_send_json_error( 'Failed to open backup file' );
		}

		// Read package.json
		$package_index = $zip->locateName( 'package.json' );
		if ( $package_index === false ) {
			$zip->close();
			wp_send_json_error( 'Package info not found in backup' );
		}

		$package_content = $zip->getFromIndex( $package_index );
		$zip->close();

		$package_data = json_decode( $package_content, true );

		if ( ! $package_data ) {
			wp_send_json_error( 'Invalid package data' );
		}

		// Get current WordPress version
		$current_wp_version = get_bloginfo( 'version' );
		$current_php_version = phpversion();

		$backup_wp_version = isset( $package_data['wordpress_version'] ) ? $package_data['wordpress_version'] : 'Unknown';
		$backup_php_version = isset( $package_data['php_version'] ) ? $package_data['php_version'] : 'Unknown';

		wp_send_json_success( array(
			'backup' => array(
				'name' => isset( $package_data['site_name'] ) ? $package_data['site_name'] : 'Unknown',
				'url' => isset( $package_data['site_url'] ) ? $package_data['site_url'] : 'Unknown',
				'date' => isset( $package_data['date'] ) ? $package_data['date'] : 'Unknown',
				'wp_version' => $backup_wp_version,
				'php_version' => $backup_php_version,
				'active_plugins' => isset( $package_data['active_plugins'] ) ? count( $package_data['active_plugins'] ) : 0,
				'active_theme' => isset( $package_data['active_theme'] ) ? $package_data['active_theme'] : 'Unknown',
			),
			'current' => array(
				'wp_version' => $current_wp_version,
				'php_version' => $current_php_version,
			),
		) );
	}

	/**
	 * Cleanup temp folders AJAX handler
	 */
	public function ajax_cleanup_temp() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce', true );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		if ( ! $this->cleaner ) {
			wp_send_json_error( 'Cleaner not initialized' );
		}

		$result = $this->cleaner->cleanup_all_temp_folders();

		if ( ! $result || ! is_array( $result ) ) {
			wp_send_json_error( 'Cleanup failed - invalid result' );
		}

		wp_send_json_success( array(
			'message' => 'Cleanup completed',
			'cleaned' => array(
				'total' => $result['backup_temp_cleaned'] + $result['restore_temp_cleaned'],
				'backup_temp' => $result['backup_temp_cleaned'],
				'restore_temp' => $result['restore_temp_cleaned'],
				'transients' => $result['transients_deleted'],
			),
		) );
	}

	/**
	 * List files recursively for debugging
	 *
	 * @param string $dir Directory to scan
	 * @return array Array of file paths
	 */
	private function list_files_recursive( $dir ) {
		$result = array();
		$files = scandir( $dir );

		foreach ( $files as $file ) {
			if ( $file === '.' || $file === '..' ) {
				continue;
			}

			$path = $dir . '/' . $file;

			if ( is_dir( $path ) ) {
				$result = array_merge( $result, $this->list_files_recursive( $path ) );
			} else {
				$result[] = $path;
			}
		}

		return $result;
	}
}
