<?php
/**
 * Plugin Name: Theme & Plugin Exporter
 * Description: Export individual themes and plugins as ZIP files.
 * Version: 1.1.0
 * Author: Antigravity
 * Text Domain: theme-plugin-exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class Theme_Plugin_Exporter {

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
		add_action( 'admin_init', [ $this, 'handle_download_request' ] );
	}

	public function add_admin_menu() {
		add_management_page(
			'Theme & Plugin Exporter',
			'Export Themes & Plugins',
			'manage_options',
			'theme-plugin-exporter',
			[ $this, 'render_admin_page' ]
		);
	}

	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins = get_plugins();
		$themes  = wp_get_themes();
		?>
		<div class="wrap">
			<h1>Theme & Plugin Exporter</h1>
			<p>Click the "Download ZIP" button next to any theme or plugin to download it.</p>
			
			<div style="display: flex; gap: 20px; flex-wrap: wrap;">
				<div style="flex: 1; min-width: 300px;">
					<h2>Themes</h2>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th>Theme Name</th>
								<th style="width: 150px;">Action</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $themes as $slug => $theme ) : 
								$nonce_url = wp_nonce_url( admin_url( 'tools.php?page=theme-plugin-exporter&tpe_action=download&type=theme&item=' . urlencode( $slug ) ), 'tpe_download_item' );
							?>
								<tr>
									<td>
										<strong><?php echo esc_html( $theme->get( 'Name' ) ); ?></strong><br>
										<span style="color:#666;">Version: <?php echo esc_html( $theme->get( 'Version' ) ); ?></span>
									</td>
									<td>
										<a class="button button-primary" href="<?php echo esc_url( $nonce_url ); ?>">Download ZIP</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div style="flex: 1; min-width: 300px;">
					<h2>Plugins</h2>
					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th>Plugin Name</th>
								<th style="width: 150px;">Action</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $plugins as $file => $plugin ) : 
								$nonce_url = wp_nonce_url( admin_url( 'tools.php?page=theme-plugin-exporter&tpe_action=download&type=plugin&item=' . urlencode( $file ) ), 'tpe_download_item' );
							?>
								<tr>
									<td>
										<strong><?php echo esc_html( $plugin['Name'] ); ?></strong><br>
										<span style="color:#666;">Version: <?php echo esc_html( $plugin['Version'] ); ?></span>
									</td>
									<td>
										<a class="button button-primary" href="<?php echo esc_url( $nonce_url ); ?>">Download ZIP</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}

	public function handle_download_request() {
		if ( ! isset( $_GET['tpe_action'] ) || $_GET['tpe_action'] !== 'download' ) {
			return;
		}

		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( $_GET['_wpnonce'], 'tpe_download_item' ) ) {
			wp_die( 'Security check failed. Please refresh the page and try again.' );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to perform this action.' );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( 'ZipArchive is not supported on your server. Please enable the PHP zip extension.' );
		}

		$type = isset( $_GET['type'] ) ? sanitize_text_field( wp_unslash( $_GET['type'] ) ) : '';
		$item = isset( $_GET['item'] ) ? wp_unslash( $_GET['item'] ) : ''; // url decoding is handled by PHP automatically for $_GET

		// Prevent basic directory traversal strings
		$item = str_replace( [ '..', './', '.\\' ], '', $item );

		$source_path = '';
		$zip_name    = '';

		if ( $type === 'theme' ) {
			$theme_root  = get_theme_root();
			$source_path = $theme_root . '/' . $item;
			$zip_name    = $item . '-theme.zip';
		} elseif ( $type === 'plugin' ) {
			$plugin_dir = WP_PLUGIN_DIR;
			$dirname    = dirname( $item );
			
			if ( $dirname === '.' ) {
				// It's a single file plugin directly in wp-content/plugins/
				$source_path = $plugin_dir . '/' . $item;
				$zip_name    = basename( $item, '.php' ) . '-plugin.zip';
			} else {
				// It's a plugin in a folder
				$source_path = $plugin_dir . '/' . $dirname;
				$zip_name    = $dirname . '-plugin.zip';
			}
		} else {
			wp_die( 'Invalid download type.' );
		}

		// Security: strict path verification
		$normalized_source = wp_normalize_path( $source_path );
		$normalized_base   = wp_normalize_path( $type === 'theme' ? get_theme_root() : WP_PLUGIN_DIR );

		// Check that the source path begins exactly with the base path and file/dir exists
		if ( strpos( $normalized_source, $normalized_base ) !== 0 || ! file_exists( $normalized_source ) ) {
			wp_die( 'Invalid item path or item does not exist.' );
		}

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			wp_die( 'Upload directory is not writable.' );
		}

		$zip_file = $upload_dir['basedir'] . '/' . uniqid( 'export-' ) . '-' . $zip_name;
		$zip      = new ZipArchive();

		if ( $zip->open( $zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
			wp_die( 'Failed to create ZIP file. Please check folder permissions.' );
		}

		if ( is_dir( $normalized_source ) ) {
			$this->add_folder_to_zip( $normalized_source, $zip, basename( $normalized_source ) );
		} elseif ( is_file( $normalized_source ) ) {
			$zip->addFile( $normalized_source, basename( $normalized_source ) );
		}

		$zip->close();

		if ( file_exists( $zip_file ) ) {
			header( 'Content-Type: application/zip' );
			header( 'Content-Disposition: attachment; filename="' . basename( $zip_name ) . '"' );
			header( 'Content-Length: ' . filesize( $zip_file ) );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );
			
			// Clear output buffer to prevent corrupted ZIP files
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			
			readfile( $zip_file );
			unlink( $zip_file );
			exit;
		} else {
			wp_die( 'Failed to generate the ZIP file.' );
		}
	}

	private function add_folder_to_zip( $folder, $zip, $base_folder ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $folder, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $file ) {
			$file_path = $file->getRealPath();
			
			// Security measure: Prevent directory traversal outside the target folder
			$normalized_file_path = wp_normalize_path( $file_path );
			$normalized_folder    = wp_normalize_path( $folder );
			
			if ( strpos( $normalized_file_path, $normalized_folder ) !== 0 ) {
				continue;
			}
			
			// Calculate relative path for zip structure
			$relative_path = $base_folder . '/' . substr( $normalized_file_path, strlen( $normalized_folder ) + 1 );
			
			if ( $file->isDir() ) {
				$zip->addEmptyDir( $relative_path );
			} elseif ( $file->isFile() ) {
				$zip->addFile( $file_path, $relative_path );
			}
		}
	}
}

new Theme_Plugin_Exporter();
