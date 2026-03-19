<?php
/*
Plugin Name: Simple WP Backup and Restore
Plugin URI: https://robertbiswas.com/simple-wp-backup-restore
Description: Simple WordPress backup and restore plugin. Export database and files, then restore them when needed.
Version: 1.4.0
Requires at least: 6.0.0
Requires PHP: 7.4
Author: Robert Biswas
Author URI: https://robertbiswas.com
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: simple-wp-backup-restore
Domain Path: /i18n
*/

namespace SimpleWPBackupRestore;

defined( 'ABSPATH' ) || exit;

// Autoloader
if ( ! class_exists( 'SimpleWPBackupRestore\BackupRestore' ) && is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

// For fallback if composer install hasn't been run yet
if ( ! class_exists( 'SimpleWPBackupRestore\BackupRestore' ) ) {
	spl_autoload_register( function( $class ) {
		// Project-specific namespace prefix
		$prefix = 'SimpleWPBackupRestore\\';

		// Base directory for the namespace prefix
		$base_dir = __DIR__ . '/includes/';

		// Does the class use the namespace prefix?
		$len = strlen( $prefix );
		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		// Get the relative class name
		$relative_class = substr( $class, $len );

		// Replace namespace separators with directory separators
		$file = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';

		// If the file exists, require it
		if ( file_exists( $file ) ) {
			require $file;
		}
	} );
}

// Initialize the plugin
if ( class_exists( 'SimpleWPBackupRestore\BackupRestore' ) ) {
	BackupRestore::instance()->init();
}
