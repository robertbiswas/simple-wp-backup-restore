<?php
/*
Plugin Name: Simple WP Backup and Restore
Plugin URI: https://robertbiswas.com/simple-wp-backup-restore
Description: Simple WordPress backup and restore plugin. Export database and files, then restore them when needed.
Version: 1.0.0
Requires at least: 6.0.0
Requires PHP: 7.4
Author: Robert Biswas
Author URI: https://robertbiswas.com
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: simple-wp-backup-restore
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Simple_WP_Backup_Restore {

	static $instance;
	private $backup_dir;
	private $backup_url;

	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->backup_dir = WP_CONTENT_DIR . '/swbr-backups/';
		$this->backup_url = WP_CONTENT_URL . '/swbr-backups/';

		// Create backup directory if it doesn't exist
		$this->create_backup_directory();

		// Admin menu
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );

		// AJAX handlers
		add_action( 'wp_ajax_swbr_create_backup', array( $this, 'ajax_create_backup' ) );
		add_action( 'wp_ajax_swbr_restore_backup', array( $this, 'ajax_restore_backup' ) );
		add_action( 'wp_ajax_swbr_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_swbr_download_backup', array( $this, 'ajax_download_backup' ) );
		add_action( 'wp_ajax_swbr_upload_backup', array( $this, 'ajax_upload_backup' ) );
		add_action( 'wp_ajax_swbr_upload_chunk', array( $this, 'ajax_upload_chunk' ) );
		add_action( 'wp_ajax_swbr_finalize_upload', array( $this, 'ajax_finalize_upload' ) );
	}

	private function __clone() {}

	/**
	 * Create backup directory if it doesn't exist
	 */
	private function create_backup_directory() {
		if ( ! file_exists( $this->backup_dir ) ) {
			wp_mkdir_p( $this->backup_dir );

			// Create .htaccess to protect backups
			file_put_contents( $this->backup_dir . '.htaccess', 'Deny from all' );

			// Create index.php for extra security
			file_put_contents( $this->backup_dir . 'index.php', '<?php // Silence is golden ?>' );
		}

		// Create chunks directory for chunked uploads
		$chunks_dir = $this->backup_dir . 'chunks/';
		if ( ! file_exists( $chunks_dir ) ) {
			wp_mkdir_p( $chunks_dir );

			// Create .htaccess to protect chunks
			file_put_contents( $chunks_dir . '.htaccess', 'Deny from all' );

			// Create index.php for extra security
			file_put_contents( $chunks_dir . 'index.php', '<?php // Silence is golden ?>' );
		}
	}

	/**
	 * Add admin menu
	 */
	public function add_admin_menu() {
		add_management_page(
			'Backup & Restore',
			'Backup & Restore',
			'manage_options',
			'simple-wp-backup-restore',
			array( $this, 'admin_page' )
		);
	}

	/**
	 * Render admin page
	 */
	public function admin_page() {
		?>
		<div class="wrap">
			<h1>Simple WP Backup & Restore</h1>

			<div class="swbr-tabs">
				<h2 class="nav-tab-wrapper">
					<a href="#backup" class="nav-tab nav-tab-active">Backup</a>
					<a href="#restore" class="nav-tab">Restore</a>
				</h2>

				<!-- Backup Tab -->
				<div id="backup" class="tab-content active">
					<div class="card" style="max-width: 600px;">
						<h2>Create New Backup</h2>
						<p>Create a backup of your WordPress site including database and files.</p>

						<table class="form-table">
							<tr>
								<th>Include in Backup:</th>
								<td>
									<label>
										<input type="checkbox" id="swbr-backup-database" checked> Database
									</label><br>
									<label>
										<input type="checkbox" id="swbr-backup-plugins" checked> Plugins
									</label><br>
									<label>
										<input type="checkbox" id="swbr-backup-themes" checked> Themes
									</label><br>
									<label>
										<input type="checkbox" id="swbr-backup-uploads" checked> Uploads
									</label>
								</td>
							</tr>
							<tr>
								<th>Backup Name:</th>
								<td>
									<input type="text" id="swbr-backup-name" value="<?php echo $this->generate_backup_name(); ?>" class="regular-text">
								</td>
							</tr>
						</table>

						<p>
							<button type="button" id="swbr-create-backup-btn" class="button button-primary">
								Create Backup
							</button>
							<span id="swbr-backup-status" style="margin-left: 10px;"></span>
						</p>
					</div>

					<div class="card" style="max-width: 600px; margin-top: 20px;">
						<h2>Existing Backups</h2>
						<table class="wp-list-table widefat fixed striped">
							<thead>
								<tr>
									<th>Backup Name</th>
									<th>Date</th>
									<th>Size</th>
									<th>Actions</th>
								</tr>
							</thead>
							<tbody id="swbr-backups-list">
								<?php echo $this->get_backups_list(); ?>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Restore Tab -->
				<div id="restore" class="tab-content" style="display: none;">
					<div class="card" style="max-width: 600px;">
						<h2>Upload Backup File</h2>
						<p>Upload a backup file (.zip) to restore. Large files are supported.</p>

						<div id="swbr-upload-area" style="border: 2px dashed #ddd; padding: 40px; text-align: center; margin-bottom: 20px;">
							<p><strong>Drag and drop your backup file here</strong></p>
							<p>or</p>
							<input type="file" id="swbr-upload-file" accept=".zip" style="margin: 10px auto; display: block;">
							<button type="button" id="swbr-upload-btn" class="button button-primary" disabled>Upload Backup</button>
						</div>

						<div id="swbr-upload-progress" style="display: none; margin: 20px 0;">
							<p><strong>Uploading...</strong></p>
							<div style="background: #f0f0f0; border-radius: 3px; overflow: hidden;">
								<div id="swbr-progress-bar" style="background: #0073aa; height: 20px; width: 0%; transition: width 0.3s;"></div>
							</div>
							<p id="swbr-upload-status" style="margin-top: 10px;"></p>
						</div>

						<div id="swbr-upload-info" style="margin: 10px 0; padding: 10px; background: #e7f3ff; border-left: 4px solid #0073aa; display: none;">
							<p><strong>Chunked Upload Enabled:</strong></p>
							<p>Large files are uploaded in chunks to bypass PHP limits.</p>
							<p>Chunk size: 2MB per chunk</p>
							<p>Max file size: Unlimited (system dependent)</p>
						</div>
					</div>

					<div class="card" style="max-width: 600px;">
						<h2>Restore from Existing Backups</h2>
						<p><strong>Warning:</strong> Restoring will overwrite your current database and files. Please create a backup before restoring.</p>

						<table class="wp-list-table widefat fixed striped">
							<thead>
								<tr>
									<th>Backup Name</th>
									<th>Date</th>
									<th>Size</th>
									<th>Actions</th>
								</tr>
							</thead>
							<tbody id="swbr-restore-list">
								<?php echo $this->get_restore_list(); ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		</div>

		<style>
		.swbr-tabs {
			margin-top: 20px;
		}
		.tab-content {
			display: none;
		}
		.tab-content.active {
			display: block;
		}
		.nav-tab-active {
			border-bottom: 1px solid #fff;
		}
		</style>

		<script>
		jQuery(document).ready(function($) {
			// Tab switching
			$('.nav-tab').on('click', function(e) {
				e.preventDefault();
				var target = $(this).attr('href');

				$('.nav-tab').removeClass('nav-tab-active');
				$(this).addClass('nav-tab-active');

				$('.tab-content').removeClass('active').hide();
				$(target).addClass('active').show();

				// Show upload info when restore tab is clicked
				if (target === '#restore') {
					$('#swbr-upload-info').fadeIn();
				}
			});

			// Create backup
			$('#swbr-create-backup-btn').on('click', function() {
				var btn = $(this);
				var status = $('#swbr-backup-status');

				var options = {
					database: $('#swbr-backup-database').is(':checked') ? 1 : 0,
					plugins: $('#swbr-backup-plugins').is(':checked') ? 1 : 0,
					themes: $('#swbr-backup-themes').is(':checked') ? 1 : 0,
					uploads: $('#swbr-backup-uploads').is(':checked') ? 1 : 0,
					name: $('#swbr-backup-name').val()
				};

				if ( ! options.name ) {
					alert('Please enter a backup name');
					return;
				}

				btn.prop('disabled', true);
				status.html('<span class="spinner is-active"></span> Creating backup...');

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_create_backup',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						options: options
					},
					success: function(response) {
						if ( response.success ) {
							status.html('<span style="color: green;">Backup created successfully!</span>');
							setTimeout(function() {
								location.reload();
							}, 1500);
						} else {
							status.html('<span style="color: red;">Error: ' + response.data + '</span>');
							btn.prop('disabled', false);
						}
					},
					error: function() {
						status.html('<span style="color: red;">Error creating backup</span>');
						btn.prop('disabled', false);
					}
				});
			});

			// Delete backup
			$(document).on('click', '.swbr-delete-backup', function() {
				if ( ! confirm('Are you sure you want to delete this backup?' ) ) {
					return;
				}

				var btn = $(this);
				var backup = btn.data('backup');

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_delete_backup',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						backup: backup
					},
					success: function(response) {
						if ( response.success ) {
							btn.closest('tr').fadeOut(300, function() {
								$(this).remove();
							});
						} else {
							alert('Error: ' + response.data);
						}
					}
				});
			});

			// Restore backup
			$(document).on('click', '.swbr-restore-backup', function() {
				if ( ! confirm('Are you sure you want to restore this backup? This will overwrite your current site!' ) ) {
					return;
				}

				var btn = $(this);
				var backup = btn.data('backup');

				btn.prop('disabled', true);
				btn.text('Restoring...');

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_restore_backup',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						backup: backup
					},
					success: function(response) {
						if ( response.success ) {
							alert('Backup restored successfully! Reloading...');
							location.reload();
						} else {
							alert('Error: ' + response.data);
							btn.prop('disabled', false);
							btn.text('Restore');
						}
					}
				});
			});

			// Download backup
			$(document).on('click', '.swbr-download-backup', function() {
				var backup = $(this).data('backup');
				var downloadUrl = '<?php echo admin_url( 'admin-ajax.php' ); ?>';
				downloadUrl += '?action=swbr_download_backup';
				downloadUrl += '&backup=' + encodeURIComponent(backup);
				downloadUrl += '&nonce=<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>';
				window.location.href = downloadUrl;
			});

			// File upload handling
			var selectedFile = null;

			$('#swbr-upload-file').on('change', function() {
				selectedFile = this.files[0];
				if (selectedFile) {
					$('#swbr-upload-btn').prop('disabled', false);
				} else {
					$('#swbr-upload-btn').prop('disabled', true);
				}
			});

			// Drag and drop
			$('#swbr-upload-area').on('dragover', function(e) {
				e.preventDefault();
				$(this).css('border-color', '#0073aa');
			}).on('dragleave', function() {
				$(this).css('border-color', '#ddd');
			}).on('drop', function(e) {
				e.preventDefault();
				$(this).css('border-color', '#ddd');

				var files = e.originalEvent.dataTransfer.files;
				if (files.length > 0) {
					$('#swbr-upload-file')[0].files = files;
					selectedFile = files[0];
					$('#swbr-upload-btn').prop('disabled', false);
				}
			});

			// Upload button with chunked upload
			$('#swbr-upload-btn').on('click', function() {
				if (!selectedFile) {
					alert('Please select a file to upload');
					return;
				}

				// Check file extension
				var fileName = selectedFile.name.toLowerCase();
				if (fileName.indexOf('.zip') === -1) {
					alert('Please upload a .zip file');
					return;
				}

				$('#swbr-upload-area').hide();
				$('#swbr-upload-progress').show();
				$('#swbr-upload-status').text('Starting upload...');

				// Use chunked upload for large files
				uploadFileInChunks(selectedFile);
			});

			function uploadFileInChunks(file) {
				var chunkSize = 2 * 1024 * 1024; // 2MB chunks
				var chunks = Math.ceil(file.size / chunkSize);
				var currentChunk = 0;
				var fileId = Date.now() + '_' + Math.random().toString(36).substr(2, 9);

				function uploadChunk() {
					if (currentChunk >= chunks) {
						// All chunks uploaded, finalize
						finalizeUpload(fileId, file.name, file.size);
						return;
					}

					var start = currentChunk * chunkSize;
					var end = Math.min(file.size, start + chunkSize);
					var chunk = file.slice(start, end);

					var formData = new FormData();
					formData.append('chunk', chunk);
					formData.append('chunk_index', currentChunk);
					formData.append('total_chunks', chunks);
					formData.append('file_id', fileId);
					formData.append('file_name', file.name);
					formData.append('action', 'swbr_upload_chunk');
					formData.append('nonce', '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>');

					$('#swbr-upload-status').text('Uploading chunk ' + (currentChunk + 1) + ' of ' + chunks + '...');

					$.ajax({
						url: ajaxurl,
						type: 'POST',
						data: formData,
						processData: false,
						contentType: false,
						success: function(response) {
							if (response.success) {
								currentChunk++;
								var percentComplete = (currentChunk / chunks) * 100;
								$('#swbr-progress-bar').css('width', percentComplete + '%');

								// Upload next chunk
								uploadChunk();
							} else {
								$('#swbr-upload-status').html('<span style="color: red;">Error: ' + response.data + '</span>');
								$('#swbr-upload-area').show();
							}
						},
						error: function(xhr, status, error) {
							$('#swbr-upload-status').html('<span style="color: red;">Upload failed: ' + error + '</span>');
							$('#swbr-upload-area').show();
						}
					});
				}

				// Start uploading chunks
				uploadChunk();
			}

			function finalizeUpload(fileId, fileName, fileSize) {
				$('#swbr-upload-status').text('Finalizing upload...');

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_finalize_upload',
						file_id: fileId,
						file_name: fileName,
						file_size: fileSize,
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>'
					},
					success: function(response) {
						if (response.success) {
							$('#swbr-upload-status').html('<span style="color: green;">Upload successful! Reloading...</span>');
							setTimeout(function() {
								location.reload();
							}, 1500);
						} else {
							$('#swbr-upload-status').html('<span style="color: red;">Error: ' + response.data + '</span>');
							$('#swbr-upload-area').show();
						}
					},
					error: function(xhr, status, error) {
						$('#swbr-upload-status').html('<span style="color: red;">Finalization failed: ' + error + '</span>');
						$('#swbr-upload-area').show();
					}
				});
			}
		});
		</script>
		<?php
	}

	/**
	 * Get list of existing backups
	 */
	private function get_backups_list() {
		$backups = $this->get_backups();

		if ( empty( $backups ) ) {
			return '<tr><td colspan="4">No backups found</td></tr>';
		}

		$output = '';
		foreach ( $backups as $backup ) {
			$output .= sprintf(
				'<tr>
					<td>%s</td>
					<td>%s</td>
					<td>%s</td>
					<td>
						<button type="button" class="button button-small swbr-download-backup" data-backup="%s">Download</button>
						<button type="button" class="button button-small swbr-delete-backup" data-backup="%s">Delete</button>
					</td>
				</tr>',
				esc_html( $backup['name'] ),
				esc_html( $backup['date'] ),
				esc_html( size_format( $backup['size'] ) ),
				esc_attr( $backup['filename'] ),
				esc_attr( $backup['filename'] )
			);
		}

		return $output;
	}

	/**
	 * Get list of backups for restore tab (with restore buttons)
	 */
	private function get_restore_list() {
		$backups = $this->get_backups();

		if ( empty( $backups ) ) {
			return '<tr><td colspan="4">No backups found</td></tr>';
		}

		$output = '';
		foreach ( $backups as $backup ) {
			$output .= sprintf(
				'<tr>
					<td>%s</td>
					<td>%s</td>
					<td>%s</td>
					<td>
						<button type="button" class="button button-small swbr-restore-backup" data-backup="%s">Restore</button>
						<button type="button" class="button button-small swbr-download-backup" data-backup="%s">Download</button>
						<button type="button" class="button button-small swbr-delete-backup" data-backup="%s">Delete</button>
					</td>
				</tr>',
				esc_html( $backup['name'] ),
				esc_html( $backup['date'] ),
				esc_html( size_format( $backup['size'] ) ),
				esc_attr( $backup['filename'] ),
				esc_attr( $backup['filename'] ),
				esc_attr( $backup['filename'] )
			);
		}

		return $output;
	}

	/**
	 * Generate backup name with format: rb-[domain]-[YearMonthDate]-[HourMinuteSec]
	 */
	private function generate_backup_name() {
		$domain = parse_url( home_url(), PHP_URL_HOST );

		// Remove http://, https://, and www.
		$domain = str_replace( array( 'http://', 'https://', 'www.' ), '', $domain );

		// Sanitize domain (replace dots with hyphens, remove special chars)
		$domain = sanitize_title( $domain );

		$date = date( 'Ymd' ); // YearMonthDate
		$time = date( 'His' ); // HourMinuteSec

		return 'rb-' . $domain . '-' . $date . '-' . $time;
	}

	/**
	 * Get all backups from backup directory
	 */
	private function get_backups() {
		$backups = array();
		$files = glob( $this->backup_dir . '*.zip' );

		foreach ( $files as $file ) {
			$filename = basename( $file );
			$name = str_replace( array( '.zip', 'backup-' ), '', $filename );
			$time = filemtime( $file );

			$backups[] = array(
				'filename' => $filename,
				'name' => $name,
				'date' => date( 'Y-m-d H:i:s', $time ),
				'size' => filesize( $file ),
				'time' => $time
			);
		}

		// Sort by time (newest first)
		usort( $backups, function( $a, $b ) {
			return $b['time'] - $a['time'];
		} );

		return $backups;
	}

	/**
	 * AJAX: Create backup
	 */
	public function ajax_create_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce' );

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
	 * Create backup
	 */
	private function create_backup( $options ) {
		global $wpdb;

		$name = isset( $options['name'] ) ? sanitize_file_name( $options['name'] ) : $this->generate_backup_name();
		$filename = $name . '.zip';
		$filepath = $this->backup_dir . $filename;

		// Increase execution time
		set_time_limit( 300 );

		// Create temporary directory
		$temp_dir = $this->backup_dir . 'temp-' . $name . '/';
		wp_mkdir_p( $temp_dir );

		// Backup database
		if ( isset( $options['database'] ) && $options['database'] ) {
			$result = $this->backup_database( $temp_dir );
			if ( is_wp_error( $result ) ) {
				$this->cleanup_temp_dir( $temp_dir );
				return $result;
			}
		}

		// Backup plugins
		if ( isset( $options['plugins'] ) && $options['plugins'] ) {
			$result = $this->backup_directory( WP_PLUGIN_DIR, $temp_dir . 'plugins/' );
			if ( is_wp_error( $result ) ) {
				$this->cleanup_temp_dir( $temp_dir );
				return $result;
			}
		}

		// Backup themes
		if ( isset( $options['themes'] ) && $options['themes'] ) {
			$result = $this->backup_directory( get_theme_root(), $temp_dir . 'themes/' );
			if ( is_wp_error( $result ) ) {
				$this->cleanup_temp_dir( $temp_dir );
				return $result;
			}
		}

		// Backup uploads
		if ( isset( $options['uploads'] ) && $options['uploads'] ) {
			$upload_dir = wp_upload_dir();
			$result = $this->backup_directory( $upload_dir['basedir'], $temp_dir . 'uploads/' );
			if ( is_wp_error( $result ) ) {
				$this->cleanup_temp_dir( $temp_dir );
				return $result;
			}
		}

		// Create package.json with site info
		$package_data = array(
			'name' => $name,
			'date' => date( 'Y-m-d H:i:s' ),
			'site_url' => get_site_url(),
			'home_url' => get_home_url(),
			'wp_version' => get_bloginfo( 'version' ),
			'db_prefix' => $wpdb->prefix,
			'options' => $options
		);

		file_put_contents( $temp_dir . 'package.json', wp_json_encode( $package_data, JSON_PRETTY_PRINT ) );

		// Create ZIP archive
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->cleanup_temp_dir( $temp_dir );
			return new WP_Error( 'no_zip', 'ZipArchive class not available' );
		}

		$zip = new ZipArchive();
		if ( $zip->open( $filepath, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
			$this->cleanup_temp_dir( $temp_dir );
			return new WP_Error( 'zip_error', 'Could not create ZIP archive' );
		}

		$this->add_directory_to_zip( $temp_dir, $temp_dir, $zip );
		$zip->close();

		// Cleanup
		$this->cleanup_temp_dir( $temp_dir );

		return array(
			'filename' => $filename,
			'path' => $filepath,
			'name' => $name
		);
	}

	/**
	 * Backup database to SQL file
	 */
	private function backup_database( $temp_dir ) {
		global $wpdb;

		// Use mysqldump if available, otherwise use WP method
		$mysqldump = $this->find_mysqldump();

		if ( $mysqldump ) {
			// Use mysqldump for faster backup
			$command = sprintf(
				'%s --host=%s --user=%s --password=%s %s --skip-add-locks --skip-lock-tables',
				escapeshellcmd( $mysqldump ),
				escapeshellarg( DB_HOST ),
				escapeshellarg( DB_USER ),
				escapeshellarg( DB_PASSWORD ),
				escapeshellarg( DB_NAME )
			);

			$output_file = $temp_dir . 'database.sql';
			$command .= ' > ' . escapeshellarg( $output_file ) . ' 2>&1';

			exec( $command, $output, $return_var );

			if ( $return_var !== 0 && ! file_exists( $output_file ) ) {
				return new WP_Error( 'db_error', 'Database backup failed' );
			}
		} else {
			// Fallback to PHP-based backup
			$result = $this->backup_database_php( $temp_dir );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * PHP-based database backup (fallback)
	 */
	private function backup_database_php( $temp_dir ) {
		global $wpdb;

		$output_file = $temp_dir . 'database.sql';
		$handle = fopen( $output_file, 'w' );

		if ( ! $handle ) {
			return new WP_Error( 'file_error', 'Could not create database file' );
		}

		// Get all tables
		$tables = $wpdb->get_col( 'SHOW TABLES' );

		foreach ( $tables as $table ) {
			// Write table structure
			fwrite( $handle, "\n-- Table: $table\n\n" );
			fwrite( $handle, "DROP TABLE IF EXISTS `$table`;\n" );

			$create_table = $wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_A );
			fwrite( $handle, $create_table['Create Table'] . ";\n\n" );

			// Get table data in chunks
			$row_count = $wpdb->get_var( "SELECT COUNT(*) FROM `$table`" );
			$chunk_size = 1000;

			for ( $offset = 0; $offset < $row_count; $offset += $chunk_size ) {
				$rows = $wpdb->get_results( "SELECT * FROM `$table` LIMIT $offset, $chunk_size", ARRAY_A );

				foreach ( $rows as $row ) {
					$values = array();
					foreach ( $row as $value ) {
						$values[] = is_null( $value ) ? 'NULL' : "'" . esc_sql( $value ) . "'";
					}
					$sql = "INSERT INTO `$table` VALUES (" . implode( ', ', $values ) . ");";
					fwrite( $handle, $sql . "\n" );
				}
			}
		}

		fclose( $handle );
		return true;
	}

	/**
	 * Find mysqldump executable
	 */
	private function find_mysqldump() {
		$paths = array( '/usr/bin/mysqldump', '/usr/local/bin/mysqldump', '/opt/homebrew/bin/mysqldump' );

		foreach ( $paths as $path ) {
			if ( file_exists( $path ) && is_executable( $path ) ) {
				return $path;
			}
		}

		// Try which command
		$output = shell_exec( 'which mysqldump 2>/dev/null' );
		if ( $output && file_exists( trim( $output ) ) ) {
			return trim( $output );
		}

		return false;
	}

	/**
	 * Backup directory recursively
	 */
	private function backup_directory( $source_dir, $dest_dir ) {
		if ( ! file_exists( $source_dir ) ) {
			return true; // Skip if doesn't exist
		}

		wp_mkdir_p( $dest_dir );

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$dest_path = $dest_dir . $iterator->getSubPathName();

			if ( $item->isDir() ) {
				wp_mkdir_p( $dest_path );
			} else {
				copy( $item->getPathname(), $dest_path );
			}
		}

		return true;
	}

	/**
	 * Add directory to ZIP archive
	 */
	private function add_directory_to_zip( $dir, $base_dir, $zip ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $item ) {
			$file_path = $item->getPathname();
			$relative_path = substr( $file_path, strlen( $base_dir ) );

			if ( $item->isFile() ) {
				$zip->addFile( $file_path, $relative_path );
			}
		}
	}

	/**
	 * Cleanup temporary directory
	 */
	private function cleanup_temp_dir( $dir ) {
		if ( is_dir( $dir ) ) {
			$files = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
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
	}

	/**
	 * AJAX: Restore backup
	 */
	public function ajax_restore_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce' );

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
	 * Restore backup
	 */
	private function restore_backup( $backup_filename ) {
		global $wpdb;

		$filepath = $this->backup_dir . $backup_filename;

		if ( ! file_exists( $filepath ) ) {
			return new WP_Error( 'not_found', 'Backup file not found' );
		}

		// Increase execution time
		set_time_limit( 300 );

		// Create temporary directory
		$temp_dir = $this->backup_dir . 'temp-restore-' . time() . '/';
		wp_mkdir_p( $temp_dir );

		// Extract ZIP
		$zip = new ZipArchive();
		if ( $zip->open( $filepath ) !== true ) {
			$this->cleanup_temp_dir( $temp_dir );
			return new WP_Error( 'zip_error', 'Could not open ZIP archive' );
		}

		$zip->extractTo( $temp_dir );
		$zip->close();

		// Read package.json
		$package_file = $temp_dir . 'package.json';
		if ( ! file_exists( $package_file ) ) {
			$this->cleanup_temp_dir( $temp_dir );
			return new WP_Error( 'invalid_package', 'Invalid backup package' );
		}

		$package_data = json_decode( file_get_contents( $package_file ), true );

		// Restore database
		$db_file = $temp_dir . 'database.sql';
		if ( file_exists( $db_file ) ) {
			$result = $this->restore_database( $db_file, $package_data );
			if ( is_wp_error( $result ) ) {
				$this->cleanup_temp_dir( $temp_dir );
				return $result;
			}
		}

		// Restore plugins
		if ( file_exists( $temp_dir . 'plugins/' ) ) {
			$this->restore_directory( $temp_dir . 'plugins/', WP_PLUGIN_DIR );
		}

		// Restore themes
		if ( file_exists( $temp_dir . 'themes/' ) ) {
			$this->restore_directory( $temp_dir . 'themes/', get_theme_root() );
		}

		// Restore uploads
		if ( file_exists( $temp_dir . 'uploads/' ) ) {
			$upload_dir = wp_upload_dir();
			$this->restore_directory( $temp_dir . 'uploads/', $upload_dir['basedir'] );
		}

		// Cleanup
		$this->cleanup_temp_dir( $temp_dir );

		// Flush cache
		wp_cache_flush();

		return array( 'success' => true );
	}

	/**
	 * Restore database from SQL file
	 */
	private function restore_database( $sql_file, $package_data ) {
		global $wpdb;

		// Read SQL file
		$sql_content = file_get_contents( $sql_file );

		if ( $sql_content === false ) {
			return new WP_Error( 'read_error', 'Could not read SQL file' );
		}

		// Replace URLs if they differ
		if ( isset( $package_data['site_url'] ) && $package_data['site_url'] !== get_site_url() ) {
			$old_url = $package_data['site_url'];
			$new_url = get_site_url();
			$sql_content = str_replace( $old_url, $new_url, $sql_content );
		}

		if ( isset( $package_data['home_url'] ) && $package_data['home_url'] !== get_home_url() ) {
			$old_url = $package_data['home_url'];
			$new_url = get_home_url();
			$sql_content = str_replace( $old_url, $new_url, $sql_content );
		}

		// Execute SQL queries
		$queries = $this->split_sql( $sql_content );

		foreach ( $queries as $query ) {
			$query = trim( $query );
			if ( empty( $query ) || preg_match( '/^--/', $query ) ) {
				continue;
			}

			// Suppress errors during import
			$wpdb->suppress_errors( true );
			$result = $wpdb->query( $query );
			$wpdb->suppress_errors( false );

			if ( $result === false && ! strpos( $query, 'DROP TABLE' ) !== false ) {
				// Continue on error unless it's a critical error
				continue;
			}
		}

		return true;
	}

	/**
	 * Split SQL file into individual queries
	 */
	private function split_sql( $sql ) {
		$queries = array();
		$current_query = '';
		$delimiter = ';';
		$char = '';

		for ( $i = 0; $i < strlen( $sql ); $i++ ) {
			$char = $sql[ $i ];

			if ( $char === '"' || $char === "'" ) {
				$quote = $char;
				$current_query .= $char;
				$i++;

				while ( $i < strlen( $sql ) ) {
					$char = $sql[ $i ];
					$current_query .= $char;

					if ( $char === '\\' ) {
						$i++;
						if ( $i < strlen( $sql ) ) {
							$current_query .= $sql[ $i ];
						}
					} elseif ( $char === $quote ) {
						break;
					}

					$i++;
				}
			} elseif ( $char === $delimiter ) {
				$queries[] = $current_query;
				$current_query = '';
			} else {
				$current_query .= $char;
			}
		}

		if ( ! empty( trim( $current_query ) ) ) {
			$queries[] = $current_query;
		}

		return $queries;
	}

	/**
	 * Restore directory
	 */
	private function restore_directory( $source_dir, $dest_dir ) {
		if ( ! is_dir( $source_dir ) ) {
			return;
		}

		wp_mkdir_p( $dest_dir );

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$dest_path = $dest_dir . '/' . $iterator->getSubPathName();

			if ( $item->isDir() ) {
				wp_mkdir_p( $dest_path );
			} else {
				copy( $item->getPathname(), $dest_path );
			}
		}
	}

	/**
	 * AJAX: Delete backup
	 */
	public function ajax_delete_backup() {
		check_ajax_referer( 'swbr_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$backup = isset( $_POST['backup'] ) ? sanitize_file_name( $_POST['backup'] ) : '';
		$filepath = $this->backup_dir . $backup;

		if ( ! file_exists( $filepath ) ) {
			wp_send_json_error( 'Backup file not found' );
		}

		if ( unlink( $filepath ) ) {
			wp_send_json_success();
		} else {
			wp_send_json_error( 'Could not delete backup file' );
		}
	}

	/**
	 * AJAX: Download backup
	 */
	public function ajax_download_backup() {
		$backup = isset( $_GET['backup'] ) ? sanitize_file_name( $_GET['backup'] ) : '';

		if ( empty( $backup ) ) {
			die( 'Invalid backup file' );
		}

		// Verify nonce
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( $_GET['nonce'], 'swbr_backup_nonce' ) ) {
			die( 'Invalid security token' );
		}

		// Security checks
		if ( ! current_user_can( 'manage_options' ) ) {
			die( 'Permission denied' );
		}

		$filepath = $this->backup_dir . $backup;

		if ( ! file_exists( $filepath ) ) {
			die( 'Backup file not found: ' . esc_html( $backup ) );
		}

		// Verify it's a zip file
		if ( pathinfo( $filepath, PATHINFO_EXTENSION ) !== 'zip' ) {
			die( 'Invalid file type' );
		}

		// Clear any existing output buffer
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		// Send file headers
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $backup . '"' );
		header( 'Content-Transfer-Encoding: binary' );
		header( 'Content-Length: ' . filesize( $filepath ) );
		header( 'Pragma: public' );
		header( 'Expires: 0' );
		header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );

		// Output file
		flush();
		readfile( $filepath );
		exit;
	}

	/**
	 * AJAX: Upload backup file
	 */
	public function ajax_upload_backup() {
		// This is kept for backward compatibility but chunked upload is recommended
		$this->ajax_upload_backup_single();
	}

	/**
	 * AJAX: Upload a chunk of the backup file
	 */
	public function ajax_upload_chunk() {
		// Verify nonce
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'swbr_backup_nonce' ) ) {
			wp_send_json_error( 'Invalid security token' );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		// Validate required parameters
		$required = array( 'chunk', 'chunk_index', 'total_chunks', 'file_id', 'file_name' );
		foreach ( $required as $key ) {
			if ( ! isset( $_POST[ $key ] ) && ! isset( $_FILES[ $key ] ) ) {
				wp_send_json_error( 'Missing parameter: ' . $key );
			}
		}

		$file_id = sanitize_text_field( $_POST['file_id'] );
		$file_name = sanitize_file_name( $_POST['file_name'] );
		$chunk_index = intval( $_POST['chunk_index'] );
		$total_chunks = intval( $_POST['total_chunks'] );

		// Validate file extension
		$file_ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( $file_ext !== 'zip' ) {
			wp_send_json_error( 'Invalid file type. Only .zip files are allowed.' );
		}

		// Create chunks directory
		$chunks_dir = $this->backup_dir . 'chunks/';
		if ( ! file_exists( $chunks_dir ) ) {
			wp_mkdir_p( $chunks_dir );
		}

		// Save chunk
		$chunk_file = $chunks_dir . $file_id . '_chunk_' . $chunk_index;

		if ( ! isset( $_FILES['chunk'] ) ) {
			wp_send_json_error( 'No chunk data received' );
		}

		$chunk = $_FILES['chunk'];

		// Check for upload errors
		if ( $chunk['error'] !== UPLOAD_ERR_OK ) {
			wp_send_json_error( 'Chunk upload error' );
		}

		// Move chunk to temporary location
		if ( ! move_uploaded_file( $chunk['tmp_name'], $chunk_file ) ) {
			wp_send_json_error( 'Failed to save chunk' );
		}

		wp_send_json_success( array(
			'chunk_index' => $chunk_index,
			'file_id' => $file_id
		) );
	}

	/**
	 * AJAX: Finalize chunked upload
	 */
	public function ajax_finalize_upload() {
		// Verify nonce
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'swbr_backup_nonce' ) ) {
			wp_send_json_error( 'Invalid security token' );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		$file_id = sanitize_text_field( $_POST['file_id'] );
		$file_name = sanitize_file_name( $_POST['file_name'] );
		$file_size = intval( $_POST['file_size'] );

		$chunks_dir = $this->backup_dir . 'chunks/';
		$filename = $file_name;

		// Check if file already exists
		if ( file_exists( $this->backup_dir . $filename ) ) {
			// Add timestamp to make unique
			$filename = pathinfo( $filename, PATHINFO_FILENAME ) . '-' . time() . '.zip';
		}

		$destination = $this->backup_dir . $filename;

		// Increase limits for large files
		set_time_limit( 300 );
		ini_set( 'memory_limit', '512M' );

		// Combine chunks
		$chunk_index = 0;
		$total_size = 0;

		$output = fopen( $destination, 'wb' );
		if ( ! $output ) {
			// Cleanup chunks
			$this->cleanup_chunks( $file_id );
			wp_send_json_error( 'Failed to create final file' );
		}

		while ( file_exists( $chunks_dir . $file_id . '_chunk_' . $chunk_index ) ) {
			$chunk_file = $chunks_dir . $file_id . '_chunk_' . $chunk_index;
			$chunk_content = file_get_contents( $chunk_file );

			if ( $chunk_content === false ) {
				fclose( $output );
				unlink( $destination );
				$this->cleanup_chunks( $file_id );
				wp_send_json_error( 'Failed to read chunk ' . $chunk_index );
			}

			fwrite( $output, $chunk_content );
			$total_size += strlen( $chunk_content );
			$chunk_index++;
		}

		fclose( $output );

		// Verify file size
		if ( $total_size !== $file_size ) {
			unlink( $destination );
			$this->cleanup_chunks( $file_id );
			wp_send_json_error( 'File size mismatch. Upload may be corrupted.' );
		}

		// Cleanup chunks
		$this->cleanup_chunks( $file_id );

		// Verify the uploaded file is a valid ZIP
		if ( ! class_exists( 'ZipArchive' ) ) {
			unlink( $destination );
			wp_send_json_error( 'ZipArchive class not available' );
		}

		$zip = new ZipArchive();
		if ( $zip->open( $destination ) !== true ) {
			unlink( $destination );
			wp_send_json_error( 'Invalid ZIP file' );
		}

		// Check for required package.json
		if ( $zip->locateName( 'package.json' ) === false ) {
			$zip->close();
			unlink( $destination );
			wp_send_json_error( 'Invalid backup package (missing package.json)' );
		}
		$zip->close();

		wp_send_json_success( array(
			'filename' => $filename,
			'size' => filesize( $destination ),
			'url' => $this->backup_url . $filename
		) );
	}

	/**
	 * Cleanup chunk files
	 */
	private function cleanup_chunks( $file_id ) {
		$chunks_dir = $this->backup_dir . 'chunks/';
		$chunk_index = 0;

		while ( file_exists( $chunks_dir . $file_id . '_chunk_' . $chunk_index ) ) {
			unlink( $chunks_dir . $file_id . '_chunk_' . $chunk_index );
			$chunk_index++;
		}
	}

	/**
	 * AJAX: Upload single file (backward compatibility)
	 */
	private function ajax_upload_backup_single() {
		// Verify nonce
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'swbr_backup_nonce' ) ) {
			wp_send_json_error( 'Invalid security token' );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Permission denied' );
		}

		// Check if file was uploaded
		if ( ! isset( $_FILES['backup_file'] ) ) {
			wp_send_json_error( 'No file uploaded' );
		}

		$file = $_FILES['backup_file'];

		// Check for upload errors
		if ( $file['error'] !== UPLOAD_ERR_OK ) {
			$error_messages = array(
				UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive. Please use chunked upload or increase PHP limits.',
				UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE directive. Please use chunked upload or increase PHP limits.',
				UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
				UPLOAD_ERR_NO_FILE => 'No file was uploaded',
				UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
				UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
				UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload',
			);
			$error_message = isset( $error_messages[ $file['error'] ] ) ? $error_messages[ $file['error'] ] : 'Unknown upload error';
			wp_send_json_error( $error_message );
		}

		// Validate file extension
		$file_ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		if ( $file_ext !== 'zip' ) {
			wp_send_json_error( 'Invalid file type. Only .zip files are allowed.' );
		}

		// Sanitize filename
		$filename = sanitize_file_name( $file['name'] );
		$destination = $this->backup_dir . $filename;

		// Check if file already exists
		if ( file_exists( $destination ) ) {
			// Add timestamp to make unique
			$filename = pathinfo( $filename, PATHINFO_FILENAME ) . '-' . time() . '.zip';
			$destination = $this->backup_dir . $filename;
		}

		// Increase limits for large files
		set_time_limit( 300 );

		// Move uploaded file
		if ( ! move_uploaded_file( $file['tmp_name'], $destination ) ) {
			wp_send_json_error( 'Failed to move uploaded file' );
		}

		// Verify the uploaded file is a valid ZIP
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_send_json_error( 'ZipArchive class not available' );
		}

		$zip = new ZipArchive();
		if ( $zip->open( $destination ) !== true ) {
			unlink( $destination );
			wp_send_json_error( 'Invalid ZIP file' );
		}

		// Check for required package.json
		if ( $zip->locateName( 'package.json' ) === false ) {
			$zip->close();
			wp_send_json_error( 'Invalid backup package (missing package.json)' );
		}
		$zip->close();

		wp_send_json_success( array(
			'filename' => $filename,
			'size' => filesize( $destination ),
			'url' => $this->backup_url . $filename
		) );
	}
}

// Initialize plugin
Simple_WP_Backup_Restore::get_instance();
