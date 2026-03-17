<?php
namespace SimpleWPBackupRestore\App\Traits;

trait Singleton {
	private static $instance = null;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Prevent cloning of the instance
	 */
	private function __clone() {}

	/**
	 * Prevent unserializing of the instance
	 */
	public function __wakeup() {
		wp_die( 'Cannot unserialize singleton.' );
	}
}
