<?php
/**
 * Core compression engine.
 *
 * @package Mera_Image_Compressor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compresses Media Library images in place until every file is under the size limit.
 */
class VIGIC_Compressor {

	const OPTION      = 'vigic_settings';
	const META_STATUS = '_vigic_status';
	const META_DATA   = '_vigic_data';
	const META_SAVED  = '_vigic_saved';
	const CRON_HOOK   = 'vigic_background_batch';
	const MIMES       = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * True while the plugin writes metadata itself, so hooks don't re-run compression.
	 *
	 * @var bool
	 */
	public static $skip = false;

	/* ------------------------------------------------------------------ *
	 * Setup
	 * ------------------------------------------------------------------ */

	/** Register hooks. */
	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 99, 2 );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_background' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'delete_backups' ) );
	}

	/** Default settings. */
	public static function defaults() {
		return array(
			'target_kb'        => 200,  // Every file must end up at or below this.
			'max_width'        => 1920, // Larger images are resized down first (0 = off).
			'start_quality'    => 82,
			'min_quality'      => 45,
			'min_width'        => 800,  // Never shrink an image narrower than this to hit the target.
			'on_upload'        => 1,
			'background'       => 1,
			'backup'           => 1,
			'delete_originals' => 0,    // Permanently delete WordPress's big unscaled original.
			'png_quantize'     => 1,    // Reduce PNGs to 256 colours when they're over the limit.
			'batch_size'       => 5,
		);
	}

	/** Current settings merged with defaults. */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/** Activation. */
	public static function activate() {
		add_option( self::OPTION, self::defaults() );
		self::maybe_schedule();
	}

	/** Deactivation. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Add a 5-minute cron interval.
	 *
	 * @param array $schedules Existing schedules.
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['vigic_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Mera Image Compressor)', 'vigyapan-image-compressor' ),
		);
		return $schedules;
	}

	/** Schedule or unschedule the background job to match the setting. */
	public static function maybe_schedule() {
		$s = self::settings();
		if ( $s['background'] && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'vigic_five_minutes', self::CRON_HOOK );
		} elseif ( ! $s['background'] && wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Entry points
	 * ------------------------------------------------------------------ */

	/**
	 * New uploads: runs after WordPress has generated every thumbnail size.
	 *
	 * @param array $meta          Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 */
	public static function on_generate_metadata( $meta, $attachment_id ) {
		if ( self::$skip ) {
			return $meta;
		}
		$s = self::settings();
		if ( ! $s['on_upload'] || ! self::is_supported( $attachment_id ) ) {
			return $meta;
		}
		try {
			$meta = self::process_attachment( $attachment_id, is_array( $meta ) ? $meta : array() );
		} catch ( \Throwable $e ) {
			self::set_status( $attachment_id, 'error', array( 'error' => $e->getMessage() ) );
		}
		return $meta;
	}

	/**
	 * Existing images: used by bulk, background cron, row action and WP-CLI.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function optimize_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		if ( ! self::is_supported( $attachment_id ) ) {
			self::set_status( $attachment_id, 'skipped' );
			return self::get_result( $attachment_id );
		}

		$lock = 'vigic_lock_' . $attachment_id;
		if ( get_transient( $lock ) ) {
			return self::get_result( $attachment_id );
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

		try {
			$meta       = wp_get_attachment_metadata( $attachment_id );
			$meta       = self::process_attachment( $attachment_id, is_array( $meta ) ? $meta : array() );
			self::$skip = true;
			wp_update_attachment_metadata( $attachment_id, $meta );
			self::$skip = false;
		} catch ( \Throwable $e ) {
			self::$skip = false;
			self::set_status( $attachment_id, 'error', array( 'error' => $e->getMessage() ) );
		}

		delete_transient( $lock );
		return self::get_result( $attachment_id );
	}

	/** Background cron: compresses a small batch of not-yet-processed images. */
	public static function run_background() {
		$s = self::settings();
		if ( ! $s['background'] || get_transient( 'vigic_bg_running' ) ) {
			return;
		}
		set_transient( 'vigic_bg_running', 1, 4 * MINUTE_IN_SECONDS );
		foreach ( self::pending_ids( max( 1, (int) $s['batch_size'] ) ) as $id ) {
			self::optimize_attachment( $id );
		}
		delete_transient( 'vigic_bg_running' );
	}

	/* ------------------------------------------------------------------ *
	 * Attachment processing
	 * ------------------------------------------------------------------ */

	/**
	 * Compress every file of one attachment and return updated metadata.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $meta          Attachment metadata.
	 */
	public static function process_attachment( $attachment_id, $meta ) {
		self::raise_limits();

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			self::set_status( $attachment_id, 'error', array( 'error' => __( 'File not found on server.', 'vigyapan-image-compressor' ) ) );
			return $meta;
		}

		$s      = self::settings();
		$mime   = get_post_mime_type( $attachment_id );
		$dir    = dirname( $file );
		$report = array(
			'before'     => 0,
			'after'      => 0,
			'files'      => 0,
			'compressed' => 0,
			'over'       => 0,
			'deleted'    => 0,
			'errors'     => array(),
		);

		// 1. Main (full-size) file.
		$r = self::compress_file( $file, $mime, true );
		self::tally( $report, $r );
		if ( $r['changed'] ) {
			$meta['width']  = $r['width'];
			$meta['height'] = $r['height'];
		}
		if ( $r['after'] ) {
			$meta['filesize'] = $r['after'];
		}

		// 2. Big untouched original kept by WordPress 5.3+ when it created a "-scaled" copy.
		if ( ! empty( $meta['original_image'] ) ) {
			$orig = path_join( $dir, $meta['original_image'] );
			if ( $s['delete_originals'] ) {
				if ( file_exists( $orig ) && wp_normalize_path( $orig ) !== wp_normalize_path( $file ) ) {
					clearstatcache( true, $orig );
					$bytes = (int) filesize( $orig );
					wp_delete_file( $orig );
					if ( ! file_exists( $orig ) ) {
						++$report['files'];
						++$report['deleted'];
						++$report['compressed'];
						$report['before'] += $bytes;
						unset( $meta['original_image'] );
					} else {
						/* translators: %s: file name. */
						$report['errors'][] = sprintf( __( 'Could not delete original %s (check file permissions).', 'vigyapan-image-compressor' ), basename( $orig ) );
					}
				} else {
					unset( $meta['original_image'] ); // File already gone; clean up the reference.
				}
			} elseif ( file_exists( $orig ) ) {
				self::tally( $report, self::compress_file( $orig, $mime, true ) );
			}
		}

		// 3. Every thumbnail / intermediate size.
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$done = array();
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$path = path_join( $dir, $size['file'] );
				if ( isset( $done[ $path ] ) || ! file_exists( $path ) ) {
					continue;
				}
				$done[ $path ] = true;
				$smime         = ! empty( $size['mime-type'] ) ? $size['mime-type'] : $mime;
				if ( ! in_array( $smime, self::MIMES, true ) ) {
					continue;
				}
				$r = self::compress_file( $path, $smime, false );
				self::tally( $report, $r );
				if ( $r['changed'] ) {
					$meta['sizes'][ $name ]['width']  = $r['width'];
					$meta['sizes'][ $name ]['height'] = $r['height'];
				}
				if ( $r['after'] ) {
					$meta['sizes'][ $name ]['filesize'] = $r['after'];
				}
			}
		}

		if ( $report['over'] ) {
			$status = 'partial';
		} elseif ( $report['compressed'] ) {
			$status = 'optimized';
		} elseif ( $report['errors'] ) {
			$status = 'error';
		} else {
			$status = 'already_small';
		}

		$report['error'] = implode( ' | ', array_unique( $report['errors'] ) );
		unset( $report['errors'] );
		$report['time'] = time();
		self::set_status( $attachment_id, $status, $report );
		update_post_meta( $attachment_id, self::META_SAVED, max( 0, $report['before'] - $report['after'] ) );

		return $meta;
	}

	/**
	 * Add one file result to the attachment report.
	 *
	 * @param array $report Report (by reference).
	 * @param array $r      File result.
	 */
	private static function tally( &$report, $r ) {
		++$report['files'];
		$report['before'] += $r['before'];
		$report['after']  += $r['after'];
		if ( $r['changed'] ) {
			++$report['compressed'];
		}
		if ( $r['over'] ) {
			++$report['over'];
		}
		if ( $r['error'] ) {
			$report['errors'][] = $r['error'];
		}
	}

	/**
	 * Compress one file in place until it is at or below the target size.
	 *
	 * Strategy: (a) resize anything wider than max_width, (b) step JPEG/WebP quality
	 * down to min_quality, (c) reduce PNGs to a 256-colour palette, (d) if still too
	 * big, scale dimensions down gradually, never below min_width. Each attempt
	 * re-encodes from the source file so quality loss never compounds.
	 *
	 * @param string $path   Absolute file path.
	 * @param string $mime   MIME type.
	 * @param bool   $backup Whether this file may be backed up first.
	 */
	public static function compress_file( $path, $mime, $backup = false ) {
		$s      = self::settings();
		$target = max( 20, (int) $s['target_kb'] ) * 1024;

		clearstatcache( true, $path );
		$before = file_exists( $path ) ? (int) filesize( $path ) : 0;

		$res = array(
			'before'  => $before,
			'after'   => $before,
			'changed' => false,
			'over'    => false,
			'width'   => 0,
			'height'  => 0,
			'error'   => '',
		);

		if ( ! $before ) {
			/* translators: %s: file name. */
			$res['error'] = sprintf( __( 'Unreadable file: %s', 'vigyapan-image-compressor' ), basename( $path ) );
			return $res;
		}
		if ( $before <= $target ) {
			return $res; // Already under the limit.
		}
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			$res['over'] = true;
			return $res;
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			$res['error'] = $editor->get_error_message();
			$res['over']  = true;
			return $res;
		}
		$dims = $editor->get_size();
		$w    = (int) $dims['width'];
		$h    = (int) $dims['height'];
		unset( $editor );

		if ( $w < 1 || $h < 1 ) {
			$res['error'] = __( 'Could not read image dimensions.', 'vigyapan-image-compressor' );
			return $res;
		}

		if ( $backup && $s['backup'] ) {
			self::backup( $path );
		}

		$info   = pathinfo( $path );
		$tmp    = $info['dirname'] . '/' . $info['filename'] . '-vigic-tmp.' . $info['extension'];
		$q      = min( 100, max( 10, (int) $s['start_quality'] ) );
		$minq   = min( $q, max( 10, (int) $s['min_quality'] ) );
		$minw   = max( 100, (int) $s['min_width'] );
		$maxw   = (int) $s['max_width'];
		$is_png = ( 'image/png' === $mime );
		$scale  = ( $maxw > 0 && $w > $maxw ) ? $maxw / $w : 1.0;
		$last   = null;

		for ( $i = 0; $i < 30; $i++ ) {
			$ed = wp_get_image_editor( $path );
			if ( is_wp_error( $ed ) ) {
				$res['error'] = $ed->get_error_message();
				break;
			}

			$nw = $w;
			$nh = $h;
			if ( $scale < 0.999 ) {
				$resized = $ed->resize( max( 1, (int) round( $w * $scale ) ), max( 1, (int) round( $h * $scale ) ), false );
				if ( is_wp_error( $resized ) ) {
					$res['error'] = $resized->get_error_message();
					break;
				}
				$sz = $ed->get_size();
				$nw = (int) $sz['width'];
				$nh = (int) $sz['height'];
			}

			$ed->set_quality( $q );
			wp_delete_file( $tmp );
			$saved = $ed->save( $tmp, $mime );
			unset( $ed );

			if ( is_wp_error( $saved ) ) {
				$res['error'] = $saved->get_error_message();
				break;
			}

			clearstatcache( true, $saved['path'] );
			$bytes = (int) filesize( $saved['path'] );

			// PNG is lossless, so reduce it to a 256-colour palette (keeps transparency).
			if ( $is_png && $bytes > $target && $s['png_quantize'] ) {
				$bytes = self::quantize_png( $saved['path'], $bytes );
			}

			$last = array(
				'path'  => $saved['path'],
				'bytes' => $bytes,
				'w'     => $nw,
				'h'     => $nh,
			);

			if ( $bytes <= $target ) {
				break; // Success.
			}

			// Next step 1: lower quality (not effective for PNG).
			if ( ! $is_png && $q > $minq ) {
				$q = max( $minq, $q - 8 );
				continue;
			}

			// Next step 2: shrink dimensions, aiming roughly at the target.
			if ( $w * $scale <= $minw + 1 ) {
				break; // Already at the minimum width; can't go further.
			}
			$ratio = min( 0.9, max( 0.5, sqrt( $target / $bytes ) * 0.95 ) );
			$next  = $scale * $ratio;
			if ( $w * $next < $minw ) {
				$next = $minw / $w;
			}
			$scale = $next;
		}

		if ( $last && $last['bytes'] < $before && file_exists( $last['path'] ) && self::move_file( $last['path'], $path ) ) {
			clearstatcache( true, $path );
			$res['after']   = (int) filesize( $path );
			$res['changed'] = true;
			$res['width']   = $last['w'];
			$res['height']  = $last['h'];
		} elseif ( $last ) {
			wp_delete_file( $last['path'] );
		}

		wp_delete_file( $tmp );

		$res['over'] = $res['after'] > $target;
		return $res;
	}

	/**
	 * Replace a file with another one.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination (overwritten).
	 */
	private static function move_file( $from, $to ) {
		if ( ! copy( $from, $to ) ) {
			return false;
		}
		wp_delete_file( $from );
		return true;
	}

	/**
	 * Convert a PNG to an 8-bit palette PNG with GD. Keeps the result only if smaller.
	 *
	 * @param string $file  PNG path.
	 * @param int    $bytes Current size.
	 * @return int Resulting file size.
	 */
	private static function quantize_png( $file, $bytes ) {
		if ( ! function_exists( 'imagecreatefrompng' ) || ! function_exists( 'imagetruecolortopalette' ) ) {
			return $bytes;
		}
		$im = imagecreatefrompng( $file );
		if ( ! $im ) {
			return $bytes;
		}
		if ( ! imageistruecolor( $im ) ) {
			imagedestroy( $im );
			return $bytes; // Already a palette image.
		}
		imagetruecolortopalette( $im, true, 256 );
		imagesavealpha( $im, true );
		$tmp = $file . '.q.png';
		$ok  = imagepng( $im, $tmp, 9 );
		imagedestroy( $im );
		if ( ! $ok || ! file_exists( $tmp ) ) {
			return $bytes;
		}
		clearstatcache( true, $tmp );
		$new = (int) filesize( $tmp );
		if ( $new && $new < $bytes && self::move_file( $tmp, $file ) ) {
			return $new;
		}
		wp_delete_file( $tmp );
		return $bytes;
	}

	/* ------------------------------------------------------------------ *
	 * Backups & restore
	 * ------------------------------------------------------------------ */

	/**
	 * Backup folder: uploads/vigyapan-image-compressor/backups-<random token>.
	 *
	 * The random token keeps the path unguessable (servers such as Nginx ignore
	 * .htaccess), and the folder is also protected with deny rules.
	 */
	public static function backup_dir() {
		$token = get_option( 'vigic_backup_token' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-z0-9]{24}$/', $token ) ) {
			$token = strtolower( wp_generate_password( 24, false, false ) );
			update_option( 'vigic_backup_token', $token, false );
		}
		return self::base_dir() . '/backups-' . $token;
	}

	/** Plugin folder inside uploads, named after the plugin slug. */
	public static function base_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . 'vigyapan-image-compressor';
	}

	/** Create the plugin's uploads folders with deny rules and blank index files. */
	private static function protect_dirs() {
		$base = self::base_dir();
		$dir  = self::backup_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( ! $wp_filesystem ) {
			return;
		}
		$deny = "# Mera Image Compressor: block direct access to backups.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\nOptions -Indexes\n";
		foreach ( array( $base, $dir ) as $d ) {
			if ( ! $wp_filesystem->exists( $d . '/.htaccess' ) ) {
				$wp_filesystem->put_contents( $d . '/.htaccess', $deny, FS_CHMOD_FILE );
			}
			if ( ! $wp_filesystem->exists( $d . '/index.php' ) ) {
				$wp_filesystem->put_contents( $d . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
			}
		}
	}

	/**
	 * Backup location for a file inside uploads.
	 *
	 * @param string $path File path.
	 */
	public static function backup_path( $path ) {
		$u    = wp_upload_dir( null, false );
		$base = trailingslashit( wp_normalize_path( $u['basedir'] ) );
		$p    = wp_normalize_path( $path );
		if ( 0 !== strpos( $p, $base ) ) {
			return false;
		}
		return self::backup_dir() . '/' . substr( $p, strlen( $base ) );
	}

	/**
	 * Copy a file to the backup folder (only the first time).
	 *
	 * @param string $path File path.
	 */
	private static function backup( $path ) {
		$b = self::backup_path( $path );
		if ( ! $b || file_exists( $b ) ) {
			return; // Never overwrite the first (true original) backup.
		}
		self::protect_dirs();
		wp_mkdir_p( dirname( $b ) );
		copy( $path, $b );
	}

	/**
	 * Main file plus WordPress's original_image, if any.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function attachment_main_paths( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return array();
		}
		$paths = array( $file );
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['original_image'] ) ) {
			$paths[] = path_join( dirname( $file ), $meta['original_image'] );
		}
		return $paths;
	}

	/**
	 * Whether a backup exists for this attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function has_backup( $attachment_id ) {
		foreach ( self::attachment_main_paths( $attachment_id ) as $p ) {
			$b = self::backup_path( $p );
			if ( $b && file_exists( $b ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Put the backed-up file back and regenerate thumbnails from it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return true|WP_Error
	 */
	public static function restore( $attachment_id ) {
		self::raise_limits();

		$file = get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! $file || ! is_array( $meta ) ) {
			return new WP_Error( 'vigic_missing', __( 'Attachment not found.', 'vigyapan-image-compressor' ) );
		}

		$restored = 0;
		$paths    = self::attachment_main_paths( $attachment_id );
		foreach ( $paths as $p ) {
			$b = self::backup_path( $p );
			if ( $b && file_exists( $b ) && copy( $b, $p ) ) {
				++$restored;
			}
		}
		if ( ! $restored ) {
			return new WP_Error( 'vigic_no_backup', __( 'No backup exists for this image.', 'vigyapan-image-compressor' ) );
		}

		// Remove compressed thumbnails, then rebuild them from the restored file.
		$dir = dirname( $file );
		if ( ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					wp_delete_file( path_join( $dir, $size['file'] ) );
				}
			}
		}
		$dims = wp_getimagesize( $file );
		if ( $dims ) {
			$meta['width']  = (int) $dims[0];
			$meta['height'] = (int) $dims[1];
		}
		clearstatcache( true, $file );
		$meta['filesize'] = (int) filesize( $file );
		$meta['sizes']    = array();

		self::$skip = true;
		wp_update_attachment_metadata( $attachment_id, $meta );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_image_subsizes( $attachment_id );
		self::$skip = false;

		foreach ( $paths as $p ) {
			$b = self::backup_path( $p );
			if ( $b ) {
				wp_delete_file( $b );
			}
		}

		// "restored" keeps the background job from re-compressing it straight away.
		self::set_status( $attachment_id, 'restored', array( 'time' => time() ) );
		delete_post_meta( $attachment_id, self::META_SAVED );
		return true;
	}

	/**
	 * Delete backups when an attachment is deleted.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function delete_backups( $attachment_id ) {
		foreach ( self::attachment_main_paths( $attachment_id ) as $p ) {
			$b = self::backup_path( $p );
			if ( $b ) {
				wp_delete_file( $b );
			}
		}
	}

	/**
	 * Delete every backup file.
	 *
	 * @return int Bytes freed.
	 */
	public static function purge_all_backups() {
		$dir   = self::backup_dir();
		$freed = self::backup_size();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( $wp_filesystem && $wp_filesystem->delete( $dir, true ) ) {
			return $freed;
		}
		// Fallback: delete the files one by one (empty folders may remain).
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			wp_delete_file( $f->getPathname() );
		}
		return $freed;
	}

	/** Total size of the backup folder in bytes. */
	public static function backup_size() {
		$dir = self::backup_dir();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$total = 0;
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			$total += (int) $f->getSize();
		}
		return $total;
	}

	/* ------------------------------------------------------------------ *
	 * Queries, status & stats
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the attachment is a supported image type.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function is_supported( $attachment_id ) {
		return in_array( get_post_mime_type( $attachment_id ), self::MIMES, true );
	}

	/**
	 * IDs of images that haven't been checked yet.
	 *
	 * @param int $limit Max IDs.
	 */
	public static function pending_ids( $limit = 5 ) {
		$q = new WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => self::MIMES,
				'posts_per_page'         => (int) $limit,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Needed to find unprocessed images; runs in small admin/cron batches.
					array(
						'key'     => self::META_STATUS,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		return array_map( 'intval', $q->posts );
	}

	/**
	 * Save status and report for an attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $status        Status key.
	 * @param array  $data          Report.
	 */
	public static function set_status( $attachment_id, $status, $data = array() ) {
		update_post_meta( $attachment_id, self::META_STATUS, $status );
		update_post_meta( $attachment_id, self::META_DATA, $data );
	}

	/**
	 * Status and report for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function get_result( $attachment_id ) {
		$data = get_post_meta( $attachment_id, self::META_DATA, true );
		return array(
			'id'     => (int) $attachment_id,
			'title'  => get_the_title( $attachment_id ),
			'status' => (string) get_post_meta( $attachment_id, self::META_STATUS, true ),
			'data'   => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Human-readable status.
	 *
	 * @param string $status Status key.
	 */
	public static function status_label( $status ) {
		$labels = array(
			'optimized'     => __( 'Compressed', 'vigyapan-image-compressor' ),
			'already_small' => __( 'Already under limit', 'vigyapan-image-compressor' ),
			'partial'       => __( 'Reduced, but still over limit', 'vigyapan-image-compressor' ),
			'error'         => __( 'Error', 'vigyapan-image-compressor' ),
			'skipped'       => __( 'Not supported', 'vigyapan-image-compressor' ),
			'restored'      => __( 'Restored', 'vigyapan-image-compressor' ),
			''              => __( 'Pending', 'vigyapan-image-compressor' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/** Library-wide counts and bytes saved. */
	public static function stats() {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( self::MIMES ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Aggregate count over all attachments; $placeholders only contains %s tokens. Shown live on the settings page, so not cached.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(pm.meta_value,'') AS status, COUNT(*) AS total
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				 WHERE p.post_type = 'attachment' AND p.post_mime_type IN ($placeholders)
				 GROUP BY pm.meta_value",
				array_merge( array( self::META_STATUS ), self::MIMES )
			)
		);
		$saved = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT SUM(meta_value+0) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_SAVED )
		);
		// phpcs:enable

		$out = array(
			'total'         => 0,
			'pending'       => 0,
			'optimized'     => 0,
			'already_small' => 0,
			'partial'       => 0,
			'error'         => 0,
			'restored'      => 0,
			'skipped'       => 0,
		);
		foreach ( (array) $rows as $r ) {
			$key           = '' === $r->status ? 'pending' : $r->status;
			$out[ $key ]   = ( isset( $out[ $key ] ) ? $out[ $key ] : 0 ) + (int) $r->total;
			$out['total'] += (int) $r->total;
		}
		$out['saved_bytes'] = $saved;
		return $out;
	}

	/** Forget results (except restored images) so every image is checked again. */
	public static function reset_all() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bulk reset of this plugin's own meta key; no core API deletes by key and value exclusion.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> 'restored'",
				self::META_STATUS
			)
		);
	}

	/** Give image processing more memory. */
	private static function raise_limits() {
		wp_raise_memory_limit( 'image' );
	}
}
