<?php
/**
 * Site Backups: download-only backup access for Site Admins + local retention janitor.
 *
 * Reads the UpdraftPlus backup history (`updraft_backup_history`) and streams
 * backup files through an authenticated, nonce-protected download endpoint.
 * Site Admins get download access only — no restore, create, delete, destination,
 * or settings UI. UpdraftPlus itself stays administrator-only.
 *
 * Also runs a daily local-retention janitor that keeps the newest local backup
 * set(s) and never deletes the only remaining local backup.
 *
 * @package CurlySiteTools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

curly_site_tools_register_toggle(
	'backup_access',
	__( 'Site Backups download page', 'curly-site-tools' ),
	__( 'Add a "Site Backups" page where Site Admins can download the latest UpdraftPlus backup files (download only; restores are handled by the site team).', 'curly-site-tools' ),
	false,
	array(
		'fields' => array(
			array(
				'label'       => __( 'Local backup sets to keep', 'curly-site-tools' ),
				'option'      => 'curly_site_tools_backup_local_retain',
				'min'         => 1,
				'step'        => 1,
				'default'     => 1,
				'description' => __( 'Newest local sets kept on the server. The newest set is never deleted (always keeps at least one backup).', 'curly-site-tools' ),
			),
			array(
				'type'        => 'text',
				'label'       => __( 'Restore contact email', 'curly-site-tools' ),
				'option'      => 'curly_site_tools_backup_restore_email',
				'default'     => 'grant@curlysproutcreative.com',
				'placeholder' => 'grant@curlysproutcreative.com',
				'description' => __( 'Shown on the Site Backups page for restore requests. Use grant@sdasteamboat.com on SDA-managed sites.', 'curly-site-tools' ),
			),
		),
	)
);

/**
 * Capability that gates both the Site Backups page and the download endpoint.
 */
function curly_site_tools_backup_cap() {
	return 'curly_backup_download';
}

/**
 * Resolve the UpdraftPlus backup directory from the `updraft_dir` option,
 * mirroring UpdraftPlus_Backup::backups_dir_location() enough for our needs
 * (absolute paths, relative-to-WP_CONTENT_DIR paths, and the default).
 *
 * @return string Absolute path (no trailing slash).
 */
function curly_site_tools_backup_dir() {
	$dir = get_option( 'updraft_dir', '' );
	$dir = is_string( $dir ) ? untrailingslashit( trim( $dir ) ) : '';

	if ( '' === $dir ) {
		$dir = WP_CONTENT_DIR . '/updraft';
	} elseif ( '/' !== substr( $dir, 0, 1 ) && '\\' !== substr( $dir, 0, 1 ) && ! preg_match( '/^[a-zA-Z]:/', $dir ) ) {
		if ( preg_match( '/^wp-content\/(.*)$/', $dir, $matches ) && ABSPATH . 'wp-content' === WP_CONTENT_DIR ) {
			$dir = WP_CONTENT_DIR . '/' . $matches[1];
		} else {
			$dir = trailingslashit( WP_CONTENT_DIR ) . $dir;
		}
	}

	return untrailingslashit( $dir );
}

/**
 * Read the UpdraftPlus backup history option (newest first).
 *
 * @return array Timestamp key => backup entry.
 */
function curly_site_tools_backup_history() {
	$history = get_option( 'updraft_backup_history', array() );
	if ( ! is_array( $history ) ) {
		return array();
	}
	uksort(
		$history,
		function ( $a, $b ) {
			return (int) $b <=> (int) $a;
		}
	);
	return $history;
}

/**
 * Whether a history entry key is a supported backup entity.
 *
 * @param string $entity Entity key.
 * @return bool
 */
function curly_site_tools_backup_entity_allowed( $entity ) {
	if ( in_array( $entity, array( 'db', 'plugins', 'themes', 'uploads', 'others', 'wpcore', 'mu-plugins' ), true ) ) {
		return true;
	}
	return (bool) preg_match( '/^db[0-9]+$/', $entity );
}

/**
 * Human label for a backup entity.
 *
 * @param string $entity Entity key.
 * @return string
 */
function curly_site_tools_backup_entity_label( $entity ) {
	switch ( $entity ) {
		case 'db':
			return __( 'Database', 'curly-site-tools' );
		case 'plugins':
			return __( 'Plugins', 'curly-site-tools' );
		case 'themes':
			return __( 'Themes', 'curly-site-tools' );
		case 'uploads':
			return __( 'Uploads', 'curly-site-tools' );
		case 'others':
			return __( 'Other files', 'curly-site-tools' );
		case 'wpcore':
			return __( 'WordPress core', 'curly-site-tools' );
		case 'mu-plugins':
			return __( 'Must-use plugins', 'curly-site-tools' );
	}
	if ( preg_match( '/^db([0-9]+)$/', $entity, $matches ) ) {
		/* translators: %s: database number. */
		return sprintf( __( 'Database %s', 'curly-site-tools' ), $matches[1] );
	}
	return $entity;
}

/**
 * Local files present for one history entry, grouped by entity.
 *
 * @param array  $entry     History entry.
 * @param string $backup_dir Absolute backup directory.
 * @return array Entity => array( array( 'index' => int, 'file' => string, 'size' => int ), ... ).
 */
function curly_site_tools_backup_local_files( $entry, $backup_dir ) {
	$out = array();
	if ( ! is_array( $entry ) || ! is_dir( $backup_dir ) ) {
		return $out;
	}

	foreach ( $entry as $entity => $files ) {
		if ( ! is_string( $entity ) || ! curly_site_tools_backup_entity_allowed( $entity ) ) {
			continue;
		}
		if ( ! is_array( $files ) ) {
			$files = array( 0 => $files );
		}
		foreach ( $files as $index => $file ) {
			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}
			// History filenames are bare basenames; reject anything else.
			if ( basename( $file ) !== $file || ! preg_match( '/^[A-Za-z0-9._-]+$/', $file ) ) {
				continue;
			}
			$path = $backup_dir . '/' . $file;
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			$out[ $entity ][] = array(
				'index' => (int) $index,
				'file'  => $file,
				'size'  => (int) filesize( $path ),
			);
		}
	}

	return $out;
}

/**
 * Sync the download capability onto the site_admin role (and administrator)
 * based on whether the backup_access toggle is enabled.
 */
function curly_site_tools_sync_backup_cap() {
	$enabled   = curly_site_tools_is_enabled( 'backup_access' );
	$cap       = curly_site_tools_backup_cap();
	$role_names = array( 'site_admin', 'administrator' );
	foreach ( $role_names as $role_name ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			continue;
		}
		if ( $enabled && ! $role->has_cap( $cap ) ) {
			$role->add_cap( $cap );
		} elseif ( ! $enabled && $role->has_cap( $cap ) ) {
			$role->remove_cap( $cap );
		}
	}
}

add_action( 'init', 'curly_site_tools_sync_backup_cap', 20 );
add_action( 'update_option_' . Curly_Site_Tools::OPTION_NAME, 'curly_site_tools_sync_backup_cap' );

// Register + schedule the local-retention janitor only when the toggle is on.
add_action(
	'init',
	function () {
		if ( curly_site_tools_is_enabled( 'backup_access' ) ) {
			if ( ! wp_next_scheduled( 'curly_site_tools_backup_janitor' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'curly_site_tools_backup_janitor' );
			}
		} else {
			wp_clear_scheduled_hook( 'curly_site_tools_backup_janitor' );
		}
	},
	30
);

/**
 * Local-retention janitor: keep the newest N local backup sets and never delete
 * the only remaining local set (or any file of the newest set).
 *
 * Only local files are removed; history entries are left intact so UpdraftPlus
 * (and the Site Backups page) still knows about remote copies. UpdraftPlus keeps
 * history entries with missing local files after its own local cleanup, so this
 * matches its normal state.
 */
function curly_site_tools_run_backup_janitor() {
	$retain      = max( 1, (int) get_option( 'curly_site_tools_backup_local_retain', 1 ) );
	$backup_dir  = curly_site_tools_backup_dir();
	$history     = curly_site_tools_backup_history();
	$local_sets  = array();

	foreach ( $history as $key => $entry ) {
		$local = curly_site_tools_backup_local_files( $entry, $backup_dir );
		if ( ! empty( $local ) ) {
			$local_sets[ (int) $key ] = $local;
		}
	}
	if ( count( $local_sets ) <= $retain ) {
		return;
	}

	// $local_sets is newest-first (history sorted desc). Delete older sets' files.
	$newest_key = array_key_first( $local_sets );
	foreach ( $local_sets as $key => $local ) {
		if ( (int) $key === (int) $newest_key ) {
			continue; // Never touch the newest set.
		}
		if ( count( $local_sets ) <= $retain ) {
			break; // Never leave fewer than $retain sets (and never delete the only one).
		}
		$all_deleted = true;
		foreach ( $local as $entity_files ) {
			foreach ( $entity_files as $info ) {
				if ( (int) $key === (int) $newest_key ) {
					$all_deleted = false;
					continue;
				}
				$path = $backup_dir . '/' . $info['file'];
				if ( is_file( $path ) && ! @unlink( $path ) ) { // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
					$all_deleted = false;
				}
			}
		}
		if ( $all_deleted ) {
			unset( $local_sets[ $key ] );
		}
	}
}
add_action( 'curly_site_tools_backup_janitor', 'curly_site_tools_run_backup_janitor' );

/**
 * Register the Site Backups admin page (visible only with the download cap).
 */
add_action(
	'admin_menu',
	function () {
		if ( ! curly_site_tools_is_enabled( 'backup_access' ) ) {
			return;
		}
		add_menu_page(
			__( 'Site Backups', 'curly-site-tools' ),
			__( 'Site Backups', 'curly-site-tools' ),
			curly_site_tools_backup_cap(),
			'curly-site-backups',
			'curly_site_tools_render_backups_page',
			'dashicons-backup',
			80
		);
	},
	20
);

/**
 * URL for one backup entity download.
 *
 * @param int|string $backup_key Timestamp key.
 * @param string     $entity     Entity key.
 * @param int        $index      Archive index.
 * @return string
 */
function curly_site_tools_backup_download_url( $backup_key, $entity, $index ) {
	$url = add_query_arg(
		array(
			'action' => 'curly_backup_download',
			'backup' => (string) $backup_key,
			'entity' => $entity,
			'index'  => (int) $index,
		),
		admin_url( 'admin-post.php' )
	);
	return wp_nonce_url( $url, 'curly_backup_download_' . $backup_key . '_' . $entity . '_' . (int) $index );
}

/**
 * Render the Site Backups page.
 */
function curly_site_tools_render_backups_page() {
	if ( ! current_user_can( curly_site_tools_backup_cap() ) ) {
		wp_die( esc_html__( 'You do not have permission to view backups.', 'curly-site-tools' ), 403 );
	}

	$backup_dir = curly_site_tools_backup_dir();
	$history    = curly_site_tools_backup_history();
	$sets       = array();
	foreach ( $history as $key => $entry ) {
		$local = curly_site_tools_backup_local_files( $entry, $backup_dir );
		if ( ! empty( $local ) ) {
			$sets[ (int) $key ] = array(
				'entry' => $entry,
				'local' => $local,
			);
		}
	}

	$contact_email = get_option( 'curly_site_tools_backup_restore_email', 'grant@curlysproutcreative.com' );
	if ( ! is_string( $contact_email ) || ! is_email( $contact_email ) ) {
		$contact_email = 'grant@curlysproutcreative.com';
	}
	$contact_email = apply_filters( 'curly_site_tools_backup_restore_email', $contact_email );
	$latest_key    = ! empty( $sets ) ? (int) array_key_first( $sets ) : 0;
	$age_seconds   = $latest_key ? ( time() - $latest_key ) : null;
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Site Backups', 'curly-site-tools' ); ?></h1>
		<p>
			<?php esc_html_e( 'Download the latest backups of your site. Backups include your database (user accounts and content) and your files — store them somewhere safe.', 'curly-site-tools' ); ?>
		</p>
		<div class="notice notice-info inline">
			<p>
				<?php
				printf(
					/* translators: %s: contact email link. */
					esc_html__( 'Need to restore your site from a backup? Contact %s for assistance.', 'curly-site-tools' ),
					'<a href="' . esc_url( 'mailto:' . antispambot( $contact_email ) . '?subject=' . rawurlencode( 'Site restore request' ) ) . '">' . esc_html( antispambot( $contact_email ) ) . '</a>'
				);
				?>
			</p>
		</div>

		<?php if ( null !== $age_seconds && $age_seconds > DAY_IN_SECONDS ) : ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						/* translators: %s: human-readable age. */
						esc_html__( 'The latest backup available here is %s old. A fresh backup should be available every day — contact us if this persists.', 'curly-site-tools' ),
						esc_html( human_time_diff( $latest_key, time() ) )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<?php if ( empty( $sets ) ) : ?>
			<p><?php esc_html_e( 'No backups are available to download yet. Please check back after the next scheduled backup, or contact us.', 'curly-site-tools' ); ?></p>
		<?php else : ?>
			<table class="wp-list-table widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Backup date', 'curly-site-tools' ); ?></th>
						<th><?php esc_html_e( 'Download', 'curly-site-tools' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $sets as $key => $set ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $key ) ); ?></strong>
							<br />
							<span class="description">
								<?php
								/* translators: %s: human-readable age. */
								echo esc_html( sprintf( __( '%s ago', 'curly-site-tools' ), human_time_diff( $key, time() ) ) );
								?>
								<?php if ( ! empty( $set['entry']['label'] ) ) : ?>
									— <?php echo esc_html( $set['entry']['label'] ); ?>
								<?php endif; ?>
							</span>
						</td>
						<td>
							<?php foreach ( $set['local'] as $entity => $entity_files ) : ?>
								<?php foreach ( $entity_files as $info ) : ?>
									<p style="margin:0 0 4px;">
										<a class="button button-secondary" href="<?php echo esc_url( curly_site_tools_backup_download_url( $key, $entity, $info['index'] ) ); ?>">
											<?php
											printf(
												/* translators: 1: entity label, 2: file size. */
												esc_html__( 'Download %1$s (%2$s)', 'curly-site-tools' ),
												esc_html( curly_site_tools_backup_entity_label( $entity ) ),
												esc_html( size_format( $info['size'], 1 ) )
											);
											?>
										</a>
									</p>
								<?php endforeach; ?>
							<?php endforeach; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Stream a backup file to an authenticated, authorised user.
 */
function curly_site_tools_handle_backup_download() {
	if ( ! current_user_can( curly_site_tools_backup_cap() ) ) {
		wp_die( esc_html__( 'You do not have permission to download backups.', 'curly-site-tools' ), 403 );
	}

	$backup_key = isset( $_GET['backup'] ) ? sanitize_text_field( wp_unslash( $_GET['backup'] ) ) : '';
	$entity     = isset( $_GET['entity'] ) ? sanitize_key( wp_unslash( $_GET['entity'] ) ) : '';
	$index      = isset( $_GET['index'] ) ? absint( $_GET['index'] ) : 0;

	if ( ! preg_match( '/^[0-9]{9,12}$/', $backup_key ) || ! curly_site_tools_backup_entity_allowed( $entity ) ) {
		wp_die( esc_html__( 'Invalid backup request.', 'curly-site-tools' ), 400 );
	}

	check_admin_referer( 'curly_backup_download_' . $backup_key . '_' . $entity . '_' . $index );

	$history = curly_site_tools_backup_history();
	if ( ! isset( $history[ $backup_key ] ) || ! is_array( $history[ $backup_key ] ) ) {
		wp_die( esc_html__( 'Backup not found.', 'curly-site-tools' ), 404 );
	}
	$entry = $history[ $backup_key ];
	if ( empty( $entry[ $entity ] ) ) {
		wp_die( esc_html__( 'Backup part not found.', 'curly-site-tools' ), 404 );
	}

	$files = is_array( $entry[ $entity ] ) ? $entry[ $entity ] : array( 0 => $entry[ $entity ] );
	if ( ! isset( $files[ $index ] ) || ! is_string( $files[ $index ] ) ) {
		wp_die( esc_html__( 'Backup part not found.', 'curly-site-tools' ), 404 );
	}
	$file = $files[ $index ];

	// Never trust a path: only a bare filename from the history entry.
	if ( basename( $file ) !== $file || ! preg_match( '/^[A-Za-z0-9._-]+$/', $file ) ) {
		wp_die( esc_html__( 'Invalid backup filename.', 'curly-site-tools' ), 400 );
	}

	$backup_dir = realpath( curly_site_tools_backup_dir() );
	$path       = realpath( curly_site_tools_backup_dir() . '/' . $file );
	if ( false === $backup_dir || false === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
		wp_die( esc_html__( 'Backup file is not available for download.', 'curly-site-tools' ), 404 );
	}
	if ( 0 !== strpos( $path, $backup_dir . DIRECTORY_SEPARATOR ) ) {
		wp_die( esc_html__( 'Invalid backup path.', 'curly-site-tools' ), 400 );
	}

	// Clean output buffers so bytes stream directly to the client.
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
	}
	@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	while ( ob_get_level() > 0 ) {
		@ob_end_clean(); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
	}

	nocache_headers();
	header( 'Content-Type: application/octet-stream' );
	header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $file ) . '"' );
	header( 'Content-Length: ' . filesize( $path ) );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Cache-Control: no-store, no-cache, must-revalidate, private' );
	header( 'X-Robots-Tag: noindex, nofollow' );

	$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( false === $handle ) {
		wp_die( esc_html__( 'Could not open backup file.', 'curly-site-tools' ), 500 );
	}
	while ( ! feof( $handle ) ) {
		$chunk = fread( $handle, 1024 * 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( false === $chunk ) {
			break;
		}
		echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file stream.
		if ( function_exists( 'flush' ) ) {
			flush();
		}
	}
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	exit;
}
add_action( 'admin_post_curly_backup_download', 'curly_site_tools_handle_backup_download' );
