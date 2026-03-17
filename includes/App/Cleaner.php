<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * Cleanup operations for temporary files and folders
 *
 * @since 1.2.0
 */
class Cleaner {
	use Singleton;

	/**
	 * Recursively delete a directory
	 *
	 * @param string $dir Directory path to delete
	 */
	public function cleanup_temp_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $dir );
	}

	/**
	 * Cleanup backup state - temp folder and transient
	 *
	 * @param string $backup_name Backup name
	 */
	public function cleanup_backup_state( $backup_name ) {
		$transient_key = 'swbr_backup_state_' . md5( $backup_name );
		$state = get_transient( $transient_key );

		if ( $state && isset( $state['temp_dir'] ) && is_dir( $state['temp_dir'] ) ) {
			$this->cleanup_temp_dir( $state['temp_dir'] );
		}

		delete_transient( $transient_key );
	}

	/**
	 * Cleanup restore state - temp folder and transient
	 *
	 * @param string $backup Backup filename
	 */
	public function cleanup_restore_state( $backup ) {
		$transient_key = 'swbr_restore_state_' . md5( $backup );
		$state = get_transient( $transient_key );

		if ( $state && isset( $state['temp_dir'] ) && is_dir( $state['temp_dir'] ) ) {
			$this->cleanup_temp_dir( $state['temp_dir'] );
		}

		delete_transient( $transient_key );
	}

	/**
	 * Cleanup all orphaned temp folders and transients
	 *
	 * @return array Summary of cleaned items
	 */
	public function cleanup_all_temp_folders() {
		global $wpdb;

		$backup_dirs_cleaned = 0;
		$restore_dirs_cleaned = 0;
		$chunks_dirs_cleaned = 0;
		$transients_deleted = 0;

		// Locations to check for temp folders
		$locations = array(
			wp_upload_dir()['basedir'],        // wp-content/uploads
			WP_CONTENT_DIR . '/swbr-backups',  // wp-content/swbr-backups
		);

		foreach ( $locations as $base_dir ) {
			if ( ! is_dir( $base_dir ) ) {
				continue;
			}

			$iterator = new \DirectoryIterator( $base_dir );

			foreach ( $iterator as $fileinfo ) {
				if ( $fileinfo->isDir() && ! $fileinfo->isDot() ) {
					$dirname = $fileinfo->getFilename();

					// Check if it's a temp-backup folder
					if ( strpos( $dirname, 'temp-backup-' ) === 0 ) {
						$this->cleanup_temp_dir( $fileinfo->getPathname() );
						$backup_dirs_cleaned++;
					}
					// Check if it's a temp-restore folder
					elseif ( strpos( $dirname, 'temp-restore-' ) === 0 ) {
						$this->cleanup_temp_dir( $fileinfo->getPathname() );
						$restore_dirs_cleaned++;
					}
					// Check if it's a temp-files-restore folder
					elseif ( strpos( $dirname, 'temp-files-restore-' ) === 0 ) {
						$this->cleanup_temp_dir( $fileinfo->getPathname() );
						$restore_dirs_cleaned++;
					}
					// Check if it's a swbr-chunks folder
					elseif ( $dirname === 'swbr-chunks' ) {
						$this->cleanup_temp_dir( $fileinfo->getPathname() );
						$chunks_dirs_cleaned++;
					}
				}
			}
		}

		// Delete all related transients
		// WordPress doesn't provide a way to search transients by wildcard,
		// so we need to query the options table directly
		$transient_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				'_transient_swbr_%'
			)
		);

		foreach ( $transient_keys as $option_name ) {
			// Get the actual transient key (remove '_transient_' prefix)
			$transient_key = str_replace( '_transient_', '', $option_name );
			delete_transient( $transient_key );
			$transients_deleted++;
		}

		error_log( 'SWBR Cleanup: ' . json_encode( array(
			'backup_temp_cleaned' => $backup_dirs_cleaned,
			'restore_temp_cleaned' => $restore_dirs_cleaned,
			'chunks_dirs_cleaned' => $chunks_dirs_cleaned,
			'transients_deleted' => $transients_deleted,
		) ) );

		return array(
			'backup_temp_cleaned' => $backup_dirs_cleaned,
			'restore_temp_cleaned' => $restore_dirs_cleaned,
			'transients_deleted' => $transients_deleted,
		);
	}

	/**
	 * Cleanup upload chunks for a file
	 *
	 * @param string $file_id File ID
	 */
	public function cleanup_chunks( $file_id ) {
		$chunks_dir = wp_upload_dir()['basedir'] . '/swbr-chunks/' . $file_id;

		if ( is_dir( $chunks_dir ) ) {
			$this->cleanup_temp_dir( $chunks_dir );
		}

		// Delete chunks info transient
		delete_transient( 'swbr_chunks_' . $file_id );
	}
}
