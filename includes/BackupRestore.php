<?php
namespace SimpleWPBackupRestore;

use SimpleWPBackupRestore\App\Traits\Singleton;
use SimpleWPBackupRestore\App\Admin;
use SimpleWPBackupRestore\App\AJAX;

defined( 'ABSPATH' ) || exit;

/**
 * Main BackupRestore Class
 *
 * @since 1.2.0
 */
class BackupRestore {
	use Singleton;

	/**
	 * Plugin version
	 */
	const VERSION = '1.3.2';

	/**
	 * Backup directory path
	 */
	private $backup_dir;

	/**
	 * Backup directory URL
	 */
	private $backup_url;

	/**
	 * Initialize the plugin
	 */
	public function init() {
		$this->define_constants();
		$this->create_backup_directory();

		// Initialize sub-modules
		Admin::instance()->init( $this );
		AJAX::instance()->init( $this );
	}

	/**
	 * Define plugin constants
	 */
	private function define_constants() {
		if ( ! defined( 'SWBR_VERSION' ) ) {
			define( 'SWBR_VERSION', self::VERSION );
		}
		if ( ! defined( 'SWBR_PATH' ) ) {
			define( 'SWBR_PATH', plugin_dir_path( dirname( __FILE__ ) ) );
		}
		if ( ! defined( 'SWBR_URL' ) ) {
			define( 'SWBR_URL', plugin_dir_url( dirname( __FILE__ ) ) );
		}
	}

	/**
	 * Create backup directory if it doesn't exist
	 */
	private function create_backup_directory() {
		$this->backup_dir = WP_CONTENT_DIR . '/swbr-backups/';
		$this->backup_url = WP_CONTENT_URL . '/swbr-backups/';

		if ( ! file_exists( $this->backup_dir ) ) {
			wp_mkdir_p( $this->backup_dir );

			// Create .htaccess to protect backups
			file_put_contents( $this->backup_dir . '.htaccess', 'Deny from all' );

			// Create index.php for extra security
			file_put_contents( $this->backup_dir . 'index.php', '<?php // Silence is golden ?>' );
		}
	}

	/**
	 * Get backup directory path
	 */
	public function get_backup_dir() {
		return $this->backup_dir;
	}

	/**
	 * Get backup directory URL
	 */
	public function get_backup_url() {
		return $this->backup_url;
	}
}
