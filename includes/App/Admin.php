<?php
namespace SimpleWPBackupRestore\App;

use SimpleWPBackupRestore\App\Traits\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * Admin interface for backup and restore
 *
 * @since 1.2.0
 */
class Admin {
	use Singleton;

	/**
	 * @var BackupRestore Main plugin instance
	 */
	private $plugin;

	/**
	 * Initialize admin interface
	 */
	public function init( $plugin = null ) {
		$this->plugin = $plugin;

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SWBR_PATH . 'simple-wp-backup-restore.php' ), array( $this, 'add_settings_link' ) );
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
	 * Enqueue admin assets
	 */
	public function enqueue_assets( $hook ) {
		if ( 'tools_page_simple-wp-backup-restore' !== $hook ) {
			return;
		}

		// Enqueue admin CSS and JS if we extract them later
		// For now, everything is inline in admin_page()
	}

	/**
	 * Add settings link to plugin list
	 *
	 * @param array $links Existing plugin action links
	 * @return array Modified links with settings link
	 */
	public function add_settings_link( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'tools.php?page=simple-wp-backup-restore' ),
			'Backup & Restore'
		);

		// Add settings link at the beginning
		array_unshift( $links, $settings_link );

		return $links;
	}

	/**
	 * Render admin page
	 */
	public function admin_page() {
		$backup_dir = $this->plugin ? $this->plugin->get_backup_dir() : WP_CONTENT_DIR . '/swbr-backups/';
		$backups = $this->get_backups( $backup_dir );

		?>
		<div class="wrap">
			<h1>Simple WP Backup & Restore</h1>

			<div class="swbr-tabs">
				<h2 class="nav-tab-wrapper">
					<a href="#backup" class="nav-tab nav-tab-active">Backup</a>
					<a href="#restore" class="nav-tab">Restore</a>
					<a href="#tools" class="nav-tab">Tools</a>
				</h2>

				<!-- Backup Tab -->
				<div id="backup" class="tab-content active">
					<div class="card" style="max-width: 600px;">
						<h2>Create New Backup</h2>
						<p>Create a complete backup of your WordPress site including database, plugins, themes, and uploads.</p>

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
								<?php echo $this->get_backups_list( $backups ); ?>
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
						<p><strong>Important:</strong> This backup contains <strong>wp-content only</strong> (plugins, themes, uploads, database). WordPress core files are <strong>NOT</strong> included.</p>

						<p style="margin-top: 10px;"><strong>Before restoring:</strong></p>
						<ul style="list-style: disc; margin-left: 20px;">
							<li>Make sure WordPress is installed at the target location</li>
							<li>Check the WordPress version in the backup info when restoring</li>
							<li>Create a backup of your current site first</li>
						</ul>

						<p style="margin-top: 10px;"><strong>What will be restored:</strong></p>
						<ul style="list-style: disc; margin-left: 20px;">
							<li>All plugins</li>
							<li>All themes</li>
							<li>All media/uploads</li>
							<li>Complete database (with URL replacement)</li>
						</ul>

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
								<?php echo $this->get_restore_list( $backups ); ?>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Tools Tab -->
				<div id="tools" class="tab-content" style="display: none;">
					<div class="card" style="max-width: 600px;">
						<h2>🧹 Cleanup Temporary Folders</h2>
						<p>Remove all orphaned temporary folders created during backup or restore operations. This can free up disk space if previous operations were interrupted.</p>

						<p>
							<button type="button" id="swbr-cleanup-temp-btn" class="button button-secondary">
								Cleanup Temp Folders
							</button>
							<span id="swbr-cleanup-status" style="margin-left: 10px;"></span>
						</p>

						<div id="swbr-cleanup-result" style="margin-top: 15px; padding: 10px; background: #f0f0f1; border-left: 4px solid #ddd; display: none;">
							<p><strong>Cleanup Summary:</strong></p>
							<ul id="swbr-cleanup-details" style="margin: 5px 0 0 20px;"></ul>
						</div>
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

				// Auto-generate options - always backup everything
				var options = {
					database: 1,
					plugins: 1,
					themes: 1,
					uploads: 1
				};

				btn.prop('disabled', true);
				status.html('<span class="spinner is-active"></span> Initializing backup...');

				// Initialize backup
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
							// Start processing steps
							processBackupStep(response.data.backup_name, response.data.next_step);
						} else {
							status.html('<span style="color: red;">Error: ' + response.data + '</span>');
							btn.prop('disabled', false);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = 'Unknown error';
						if (xhr.responseJSON && xhr.responseJSON.data) {
							errorMsg = xhr.responseJSON.data;
						} else if (xhr.responseText) {
							errorMsg = 'Server error: ' + xhr.status;
						} else if (error) {
							errorMsg = error;
						}
						status.html('<span style="color: red;">Error: ' + errorMsg + '</span>');
						btn.prop('disabled', false);
					}
				});
			});

			// Process backup steps sequentially
			function processBackupStep(backupName, step) {
				if (!step) {
					// All steps complete
					$('#swbr-backup-status').html('<span style="color: green;">✓ Backup created successfully!</span>');
					setTimeout(function() {
						location.reload();
					}, 1500);
					return;
				}

				var stepMessages = {
					database: 'Backing up database...',
					plugins: 'Backing up plugins...',
					themes: 'Backing up themes...',
					uploads: 'Backing up uploads...',
					package: 'Creating package metadata...',
					zip: 'Creating ZIP archive...'
				};

				$('#swbr-backup-status').html('<span class="spinner is-active"></span> ' + (stepMessages[step] || 'Processing...'));

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_backup_step',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						backup_name: backupName,
						step: step
					},
					success: function(response) {
						if ( response.success ) {
							if ( response.data.complete ) {
								// Backup complete
								$('#swbr-backup-status').html('<span style="color: green;">✓ Backup created successfully!</span>');
								setTimeout(function() {
									location.reload();
								}, 1500);
							} else {
								// Process next step (may repeat the same step for resumable chunks)
								processBackupStep(backupName, response.data.next_step || step);
							}
						} else {
							$('#swbr-backup-status').html('<span style="color: red;">Error: ' + response.data + '</span>');
							$('#swbr-create-backup-btn').prop('disabled', false);
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = 'Unknown error';
						if (xhr.responseJSON && xhr.responseJSON.data) {
							errorMsg = xhr.responseJSON.data;
						} else if (xhr.responseText) {
							errorMsg = 'Server error: ' + xhr.status;
						} else if (error) {
							errorMsg = error;
						}
						$('#swbr-backup-status').html('<span style="color: red;">Error: ' + errorMsg + '</span>');
						$('#swbr-create-backup-btn').prop('disabled', false);
					}
				});
			};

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

			// Restore backup with progress
			$(document).on('click', '.swbr-restore-backup', function() {
				var btn = $(this);
				var backup = btn.data('backup');

				// First, get backup info to show version compatibility
				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_get_backup_info',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						backup: backup
					},
					success: function(response) {
						if (response.success) {
							var backupInfo = response.data.backup;
							var currentInfo = response.data.current;

							var message = 'Are you sure you want to restore this backup?\n\n' +
								'Backup Details:\n' +
								'  Name: ' + backupInfo.name + '\n' +
								'  URL: ' + backupInfo.url + '\n' +
								'  Date: ' + backupInfo.date + '\n' +
								'  WordPress: ' + backupInfo.wp_version + '\n' +
								'  PHP: ' + backupInfo.php_version + '\n' +
								'  Plugins: ' + backupInfo.active_plugins + '\n' +
								'  Theme: ' + backupInfo.active_theme + '\n\n' +
								'Current Site:\n' +
								'  WordPress: ' + currentInfo.wp_version + '\n' +
								'  PHP: ' + currentInfo.php_version + '\n\n' +
								'⚠️ IMPORTANT: Make sure WordPress ' + backupInfo.wp_version + ' is installed!\n' +
								'This backup does NOT include WordPress core files.\n' +
								'This will overwrite your current site!';

							if ( ! confirm(message) ) {
								return;
							}

							startRestore(backup);
						} else {
							alert('Error: ' + (response.data.message || 'Failed to get backup info'));
						}
					},
					error: function() {
						// Fallback to simple confirm if AJAX fails
						if ( ! confirm('Are you sure you want to restore this backup? This will overwrite your current site!') ) {
							return;
						}
						startRestore(backup);
					}
				});

				function startRestore(backup) {
					// Show progress modal
				var progressModal = $('<div id="swbr-restore-progress" style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 999999; display: flex; align-items: center; justify-content: center;">' +
					'<div style="background: #fff; padding: 30px; border-radius: 4px; max-width: 500px; width: 90%;">' +
					'<h2 style="margin-top: 0;">Restoring Backup</h2>' +
					'<p id="swbr-restore-status">Initializing restore process...</p>' +
					'<div style="background: #f0f0f0; border-radius: 3px; overflow: hidden; margin: 20px 0;">' +
					'<div id="swbr-restore-progress-bar" style="background: #0073aa; height: 30px; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: #fff; font-weight: bold;">0%</div>' +
					'</div>' +
					'<ul id="swbr-restore-steps" style="list-style: none; padding: 0; margin: 0;">' +
					'<li style="padding: 5px 0;">✓ Validating backup file</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Extracting files</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Restoring must-use plugins</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Restoring plugins</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Restoring themes</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Restoring uploads</li>' +
					'<li style="padding: 5px 0; opacity: 0.5;">○ Restoring database</li>' +
					'</ul>' +
					'</div>' +
					'</div>');

				$('body').append(progressModal);

				// Restore steps - wp-content restore only (no WordPress core files)
				// DB restore can invalidate current auth/nonce, so do it at the end.
				var steps = ['validate', 'extract', 'mu-plugins', 'plugins', 'themes', 'uploads', 'database'];

				var currentStep = 0;

				// First, initialize the restore state
				$('#swbr-restore-status').text('Initializing restore...');
				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_restore_backup',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
						backup: backup
					},
					success: function(response) {
						if (response.success) {
							// Start processing steps
							executeRestoreStep();
						} else {
							progressModal.fadeOut(function() {
								$(this).remove();
								alert('Error: ' + response.data);
							});
						}
					},
					error: function(xhr, status, error) {
						var errorMsg = 'Unknown error';
						if (xhr.responseJSON && xhr.responseJSON.data) {
							errorMsg = xhr.responseJSON.data;
						} else if (xhr.responseText) {
							errorMsg = 'Server error: ' + xhr.status;
						}

						progressModal.fadeOut(function() {
							$(this).remove();
							alert('Restore initialization failed: ' + errorMsg);
						});
					}
				});

				function executeRestoreStep() {
					if (currentStep >= steps.length) {
						// All steps complete - cleanup already handled by PHP
						setTimeout(function() {
							progressModal.fadeOut(function() {
								$(this).remove();
								alert('Restore completed successfully!\n\nAll files, database, and media have been restored.');
								location.reload();
							});
						}, 1000);
						return;
					}

					var step = steps[currentStep];

					$.ajax({
						url: ajaxurl,
						type: 'POST',
						data: {
							action: 'swbr_restore_step',
							nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>',
							backup: backup,
							step: step
						},
						success: function(response) {
							if (response.success) {
								// If server asks to repeat this step (resumable chunk), do not advance.
								if (response.data && response.data.repeat_step) {
									$('#swbr-restore-status').text(response.data.message || 'Processing...');
									// Keep progress bar roughly moving by tiny increments within the step.
									var baseProgress = Math.round((currentStep / steps.length) * 100);
									$('#swbr-restore-progress-bar').css('width', baseProgress + '%').text(baseProgress + '%');
									// Don't hammer admin-ajax.php; give the server breathing room.
									setTimeout(function() {
										executeRestoreStep();
									}, 400);
									return;
								}

								// Update progress
								var progress = Math.round(((currentStep + 1) / steps.length) * 100);
								$('#swbr-restore-progress-bar').css('width', progress + '%').text(progress + '%');

								// Update status
								$('#swbr-restore-status').text(response.data.message || 'Processing...');

								// Update step indicator
								$('#swbr-restore-steps li').eq(currentStep).css('opacity', '1').text('✓ ' + $('#swbr-restore-steps li').eq(currentStep).text().substring(2));

								currentStep++;
								executeRestoreStep();
							} else {
								progressModal.fadeOut(function() {
									$(this).remove();
									alert('Error: ' + response.data);
								});
							}
						},
						error: function(xhr, status, error) {
							var errorMsg = 'Unknown error';
							if (xhr.responseJSON && xhr.responseJSON.data) {
								errorMsg = xhr.responseJSON.data;
							} else if (xhr.responseText) {
								errorMsg = 'Server error: ' + xhr.status;
							}

							progressModal.fadeOut(function() {
								$(this).remove();
								alert('Restore failed: ' + errorMsg);
								// Reload page to reset state
								setTimeout(function() {
									location.reload();
								}, 100);
							});
						}
					});
				}
				// Close startRestore function
				}

				// executeRestoreStep() will be called after initialization succeeds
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

			// Cleanup temp folders
			$('#swbr-cleanup-temp-btn').on('click', function() {
				var btn = $(this);
				var status = $('#swbr-cleanup-status');
				var result = $('#swbr-cleanup-result');
				var details = $('#swbr-cleanup-details');

				btn.prop('disabled', true);
				status.html('<span class="spinner is-active"></span> Cleaning up...');
				result.hide();

				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'swbr_cleanup_temp',
						nonce: '<?php echo wp_create_nonce( 'swbr_backup_nonce' ); ?>'
					},
					success: function(response) {
						if (response.success) {
							status.html('<span style="color: green;">✓ ' + response.data.message + '</span>');
							details.html(
								'<li>Total folders cleaned: ' + response.data.cleaned.total + '</li>' +
								'<li>Backup temp folders: ' + response.data.cleaned.backup_temp + '</li>' +
								'<li>Restore temp folders: ' + response.data.cleaned.restore_temp + '</li>' +
								'<li>Transients cleaned: ' + response.data.cleaned.transients + '</li>'
							);
							result.show();
						} else {
							status.html('<span style="color: red;">Error: ' + response.data + '</span>');
						}
						btn.prop('disabled', false);
					},
					error: function(xhr, status, error) {
						status.html('<span style="color: red;">Error: ' + error + '</span>');
						btn.prop('disabled', false);
					}
				});
			});
		});
		</script>
		<?php
	}

	/**
	 * Get list of existing backups
	 */
	private function get_backups_list( $backups ) {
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
	private function get_restore_list( $backups ) {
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
	public function generate_backup_name() {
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
	public function get_backups( $backup_dir ) {
		$backups = array();

		// Ensure trailing slash
		$backup_dir = rtrim( $backup_dir, '/' ) . '/';

		// Check if backup directory exists
		if ( ! is_dir( $backup_dir ) ) {
			error_log( 'SWBR: Backup directory does not exist: ' . $backup_dir );
			return $backups;
		}

		$files = glob( $backup_dir . '*.zip' );

		error_log( 'SWBR: Scanning backup directory: ' . $backup_dir );
		error_log( 'SWBR: Found ' . count( $files ) . ' backup files' );

		foreach ( $files as $file ) {
			$filename = basename( $file );

			// Generate readable name from filename
			// New format: rb-panze-local-20260315-143022.zip
			// Old format: backup-2026-03-14-22-41-54.zip
			if ( strpos( $filename, 'rb-' ) === 0 ) {
				// New format: rb-[domain]-[date]-[time].zip
				$name = str_replace( '.zip', '', $filename );
				// Replace hyphens with spaces for better readability
				$name = str_replace( '-', ' ', $name );
				// Capitalize first letter
				$name = ucwords( $name );
			} elseif ( strpos( $filename, 'backup-' ) === 0 ) {
				// Old format: backup-[date]-[time].zip
				$name = str_replace( array( 'backup-', '.zip', '-' ), array( '', '', ' ' ), $filename );
			} else {
				// Unknown format, use filename as is
				$name = str_replace( '.zip', '', $filename );
			}

			$backups[] = array(
				'filename' => $filename,
				'name' => $name,
				'date' => date( 'Y-m-d H:i:s', filemtime( $file ) ),
				'size' => filesize( $file ),
			);

			error_log( 'SWBR: Added backup ' . $filename . ' to list' );
		}

		error_log( 'SWBR: Total backups before sorting: ' . count( $backups ) );

		// Sort by date (newest first)
		usort( $backups, function( $a, $b ) {
			return strtotime( $b['date'] ) - strtotime( $a['date'] );
		} );

		error_log( 'SWBR: Total backups after sorting: ' . count( $backups ) );

		return $backups;
	}
}
