<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * File operations for backup and restore
 *
 * @since 1.2.0
 */
class Files {
	use Singleton;

	/**
	 * Backup a directory to a destination
	 *
	 * @param string $source_dir Source directory path
	 * @param string $dest_dir Destination directory path
	 * @return int Number of files backed up
	 */
	public function backup_directory( $source_dir, $dest_dir ) {
		if ( ! is_dir( $source_dir ) ) {
			return 0;
		}

		wp_mkdir_p( $dest_dir );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		$file_count = 0;
		$batch_size = 50;

		foreach ( $iterator as $item ) {
			$dest_path = $dest_dir . '/' . $iterator->getSubPathName();

			if ( $item->isDir() ) {
				wp_mkdir_p( $dest_path );
			} else {
				copy( $item->getPathname(), $dest_path );
				$file_count++;

				if ( $file_count % $batch_size === 0 ) {
					set_time_limit( 30 );
				}
			}
		}

		error_log( "SWBR: Backed up {$file_count} files from {$source_dir} to {$dest_dir}" );

		return $file_count;
	}

	/**
	 * Restore a directory from source to destination
	 *
	 * @param string $source_dir Source directory path
	 * @param string $dest_dir Destination directory path
	 */
	public function restore_directory( $source_dir, $dest_dir, $exclude_top_level = array() ) {
		if ( ! is_dir( $source_dir ) ) {
			return;
		}

		wp_mkdir_p( $dest_dir );

		$exclude_top_level = array_map( 'strval', (array) $exclude_top_level );
		$exclude_top_level = array_values( array_filter( array_map( function( $s ) {
			return trim( $s, "/\\ \t\n\r\0\x0B" );
		}, $exclude_top_level ) ) );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		$file_count = 0;
		$batch_size = 50;

		foreach ( $iterator as $item ) {
			$sub_path = str_replace( '\\', '/', $iterator->getSubPathName() );
			$top = $sub_path;
			if ( false !== strpos( $top, '/' ) ) {
				$top = substr( $top, 0, strpos( $top, '/' ) );
			}

			if ( $top !== '' && ! empty( $exclude_top_level ) && in_array( $top, $exclude_top_level, true ) ) {
				continue;
			}

			$dest_path = $dest_dir . '/' . $sub_path;

			if ( $item->isDir() ) {
				wp_mkdir_p( $dest_path );
			} else {
				copy( $item->getPathname(), $dest_path );
				$file_count++;

				if ( $file_count % $batch_size === 0 ) {
					set_time_limit( 30 );
				}
			}
		}

		error_log( "SWBR: Restored {$file_count} files from {$source_dir} to {$dest_dir}" );
	}

	/**
	 * Add directory to ZIP archive
	 *
	 * @param string $dir Directory to add
	 * @param string $base_dir Base directory for relative paths
	 * @param \ZipArchive $zip ZipArchive instance
	 * @return int Number of files added
	 */
	public function add_directory_to_zip( $dir, $base_dir, $zip ) {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		$file_count = 0;
		$batch_size = 50;

		foreach ( $iterator as $file ) {
			$file_path = $file->getPathname();
			$relative_path = substr( $file_path, strlen( $base_dir ) );

			$zip->addFile( $file_path, $relative_path );
			$file_count++;

			if ( $file_count % $batch_size === 0 ) {
				set_time_limit( 30 );
			}
		}

		error_log( "SWBR: Added {$file_count} files to ZIP from {$dir}" );

		return $file_count;
	}

	/**
	 * Add a source directory to a ZIP archive under a target prefix.
	 *
	 * This is the large-site friendly approach: add files directly into the archive
	 * rather than copying everything into a temp directory first.
	 *
	 * @param string $source_dir Source directory path on disk.
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @param string $zip_prefix Prefix inside the ZIP (e.g. "plugins/").
	 * @return int Number of files added.
	 */
	public function add_source_directory_to_zip( $source_dir, $zip, $zip_prefix ) {
		if ( ! is_dir( $source_dir ) ) {
			return 0;
		}

		$source_dir = rtrim( $source_dir, '/' ) . '/';
		$zip_prefix = ltrim( (string) $zip_prefix, '/' );
		if ( $zip_prefix !== '' && substr( $zip_prefix, -1 ) !== '/' ) {
			$zip_prefix .= '/';
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		$file_count = 0;
		$batch_size = 200;

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}

			$file_path = $file->getPathname();
			$relative_path = substr( $file_path, strlen( $source_dir ) );
			$zip_path = $zip_prefix . str_replace( '\\', '/', $relative_path );

			$zip->addFile( $file_path, $zip_path );
			$file_count++;

			if ( $file_count % $batch_size === 0 ) {
				set_time_limit( 30 );
			}
		}

		error_log( "SWBR: Added {$file_count} files to ZIP from source {$source_dir} into {$zip_prefix}" );

		return $file_count;
	}

	/**
	 * Add a single file to ZIP under a target path.
	 *
	 * @param string $source_file Absolute file path.
	 * @param \ZipArchive $zip ZipArchive instance.
	 * @param string $zip_path Path inside the ZIP.
	 * @return bool
	 */
	public function add_source_file_to_zip( $source_file, $zip, $zip_path ) {
		if ( ! is_file( $source_file ) ) {
			return false;
		}
		$zip_path = ltrim( (string) $zip_path, '/' );
		return $zip->addFile( $source_file, $zip_path );
	}

	/**
	 * Count files in directory recursively
	 *
	 * @param string $dir Directory path
	 * @return int Number of files
	 */
	public function count_files( $dir ) {
		$count = 0;
		if ( is_dir( $dir ) ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					$count++;
				}
			}
		}
		return $count;
	}

	/**
	 * Get directory size
	 *
	 * @param string $dir Directory path
	 * @return int Size in bytes
	 */
	public function get_dir_size( $dir ) {
		$size = 0;
		if ( is_dir( $dir ) ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $item ) {
				if ( $item->isFile() ) {
					$size += $item->getSize();
				}
			}
		}
		return $size;
	}
}
