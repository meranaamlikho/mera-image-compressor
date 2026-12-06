<?php
/**
 * Admin screen, Media Library column and AJAX handlers.
 *
 * @package Mera_Image_Compressor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class VIGIC_Admin {

	/** Register hooks. */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VIGIC_FILE ), array( __CLASS__, 'action_links' ) );

		add_filter( 'manage_media_columns', array( __CLASS__, 'media_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'media_column_content' ), 10, 2 );

		add_action( 'wp_ajax_vigic_bulk', array( __CLASS__, 'ajax_bulk' ) );
		add_action( 'wp_ajax_vigic_one', array( __CLASS__, 'ajax_one' ) );
		add_action( 'wp_ajax_vigic_restore', array( __CLASS__, 'ajax_restore' ) );
		add_action( 'wp_ajax_vigic_reset', array( __CLASS__, 'ajax_reset' ) );
		add_action( 'wp_ajax_vigic_stats', array( __CLASS__, 'ajax_stats' ) );
		add_action( 'wp_ajax_vigic_purge', array( __CLASS__, 'ajax_purge' ) );

		add_action( 'update_option_' . VIGIC_Compressor::OPTION, array( 'VIGIC_Compressor', 'maybe_schedule' ) );
	}

	/** Add Media > Image Compressor. */
	public static function menu() {
		add_media_page(
			__( 'Mera Image Compressor', 'vigyapan-image-compressor' ),
			__( 'Image Compressor', 'vigyapan-image-compressor' ),
			'manage_options',
			'vigic',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'upload.php?page=vigic' ) ) . '">' . esc_html__( 'Settings', 'vigyapan-image-compressor' ) . '</a>' );
		return $links;
	}

	/** Register the option. */
	public static function register_settings() {
		register_setting(
			'vigic',
			VIGIC_Compressor::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => VIGIC_Compressor::defaults(),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $in Raw input.
	 */
	public static function sanitize( $in ) {
		$d   = VIGIC_Compressor::defaults();
		$in  = is_array( $in ) ? $in : array();
		$int = function ( $key, $min, $max ) use ( $in, $d ) {
			$v = isset( $in[ $key ] ) ? absint( $in[ $key ] ) : $d[ $key ];
			return min( $max, max( $min, $v ) );
		};

		$out                  = array();
		$out['target_kb']     = $int( 'target_kb', 20, 5000 );
		$out['max_width']     = $int( 'max_width', 0, 10000 );
		$out['start_quality'] = $int( 'start_quality', 10, 100 );
		$out['min_quality']   = min( $out['start_quality'], $int( 'min_quality', 10, 100 ) );
		$out['min_width']     = $int( 'min_width', 100, 5000 );
		$out['batch_size']    = $int( 'batch_size', 1, 50 );
		foreach ( array( 'on_upload', 'background', 'backup', 'png_quantize', 'delete_originals' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		return $out;
	}

	/**
	 * Load CSS/JS on our page and the Media Library.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ) {
		if ( 'media_page_vigic' !== $hook && 'upload.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'vigic-admin', VIGIC_URL . 'assets/admin.css', array(), VIGIC_VERSION );
		wp_enqueue_script( 'vigic-admin', VIGIC_URL . 'assets/admin.js', array(), VIGIC_VERSION, true );
		wp_localize_script(
			'vigic-admin',
			'VIGIC',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'vigic' ),
				'i18n'  => array(
					/* translators: 1: images checked, 2: total images, 3: percent, 4: images left. */
					'working'      => __( 'Working… %1$s of %2$s checked (%3$s%%). %4$s left.', 'vigyapan-image-compressor' ),
					/* translators: %s: number of images. */
					'pending'      => __( '%s image(s) pending.', 'vigyapan-image-compressor' ),
					'done'         => __( 'All done! Every image has been checked.', 'vigyapan-image-compressor' ),
					'nothing'      => __( 'Nothing pending. All images have already been checked.', 'vigyapan-image-compressor' ),
					'stopped'      => __( 'Stopped. Click "Compress all images now" to continue.', 'vigyapan-image-compressor' ),
					/* translators: %s: error message. */
					'failed'       => __( 'Stopped after repeated errors: %s. Try a smaller batch size.', 'vigyapan-image-compressor' ),
					'confirmReset' => __( 'Mark every image as pending so it gets checked again against the current settings?', 'vigyapan-image-compressor' ),
					/* translators: %s: number of images. */
					'queued'       => __( '%s image(s) queued. Click "Compress all images now" to start.', 'vigyapan-image-compressor' ),
					'confirmPurge' => __( 'Permanently delete ALL backup copies? Images can no longer be restored after this.', 'vigyapan-image-compressor' ),
					'deleting'     => __( 'Deleting…', 'vigyapan-image-compressor' ),
					/* translators: %s: amount of disk space, e.g. "12 MB". */
					'freed'        => __( 'Freed %s', 'vigyapan-image-compressor' ),
					'error'        => __( 'Something went wrong.', 'vigyapan-image-compressor' ),
					'confirmRest'  => __( 'Restore the backed-up image and rebuild its thumbnails?', 'vigyapan-image-compressor' ),
					'files'        => __( 'files', 'vigyapan-image-compressor' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Settings page
	 * ------------------------------------------------------------------ */

	/** Render the settings page. */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = VIGIC_Compressor::settings();
		$st    = VIGIC_Compressor::stats();
		$o     = VIGIC_Compressor::OPTION;
		$bsize = VIGIC_Compressor::backup_size();

		$engine = '';
		if ( wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) ) ) {
			$engine = ( extension_loaded( 'imagick' ) && class_exists( 'Imagick', false ) ) ? 'Imagick' : 'GD';
		}
		?>
		<div class="wrap vigic-wrap">
			<div class="vigic-header">
				<h1><?php esc_html_e( 'Mera Image Compressor', 'vigyapan-image-compressor' ); ?></h1>
				<p>
					<?php
					printf(
						/* translators: %s: size limit, e.g. "200 KB". */
						esc_html__( 'Compresses every JPEG, PNG and WebP file in your Media Library, including all thumbnail sizes, towards %s.', 'vigyapan-image-compressor' ),
						'<strong>' . esc_html( (int) $s['target_kb'] . ' KB' ) . '</strong>'
					);
					?>
				</p>
			</div>

			<?php if ( ! $engine ) : ?>
				<div class="notice notice-error"><p><strong><?php esc_html_e( 'No image library found.', 'vigyapan-image-compressor' ); ?></strong> <?php esc_html_e( 'Ask your host to enable the PHP Imagick or GD extension. Compression can\'t run without one.', 'vigyapan-image-compressor' ); ?></p></div>
			<?php else : ?>
				<p class="vigic-engine"><?php esc_html_e( 'Image engine:', 'vigyapan-image-compressor' ); ?> <code><?php echo esc_html( $engine ); ?></code></p>
			<?php endif; ?>

			<div class="vigic-stats" id="vigic-stats">
				<?php
				self::stat_box( 'total', __( 'Total images', 'vigyapan-image-compressor' ), number_format_i18n( $st['total'] ) );
				self::stat_box( 'pending', __( 'Pending', 'vigyapan-image-compressor' ), number_format_i18n( $st['pending'] ) );
				self::stat_box( 'optimized', __( 'Compressed', 'vigyapan-image-compressor' ), number_format_i18n( $st['optimized'] ) );
				self::stat_box( 'already_small', __( 'Already under limit', 'vigyapan-image-compressor' ), number_format_i18n( $st['already_small'] ) );
				self::stat_box( 'partial', __( 'Still over limit', 'vigyapan-image-compressor' ), number_format_i18n( $st['partial'] ) );
				self::stat_box( 'error', __( 'Errors', 'vigyapan-image-compressor' ), number_format_i18n( $st['error'] ) );
				self::stat_box( 'saved', __( 'Space saved', 'vigyapan-image-compressor' ), self::bytes( $st['saved_bytes'] ) );
				?>
			</div>

			<div class="vigic-card">
				<h2><?php esc_html_e( 'Compress existing images', 'vigyapan-image-compressor' ); ?></h2>
				<p><?php esc_html_e( 'Works through every image that hasn\'t been checked yet. Keep this tab open while it runs. If you close it, the background job carries on every 5 minutes (when enabled below).', 'vigyapan-image-compressor' ); ?></p>
				<p>
					<button type="button" class="button vigic-btn" id="vigic-start"><?php esc_html_e( 'Compress all images now', 'vigyapan-image-compressor' ); ?></button>
					<button type="button" class="button" id="vigic-stop" disabled><?php esc_html_e( 'Stop', 'vigyapan-image-compressor' ); ?></button>
					<button type="button" class="button-link" id="vigic-reset"><?php esc_html_e( 'Re-check all images (use after changing the size limit)', 'vigyapan-image-compressor' ); ?></button>
				</p>
				<div class="vigic-progress"><div class="vigic-bar" id="vigic-bar"></div></div>
				<p id="vigic-progress-text"></p>
				<ol class="vigic-log" id="vigic-log"></ol>
			</div>

			<form method="post" action="options.php" class="vigic-card">
				<?php settings_fields( 'vigic' ); ?>
				<h2><?php esc_html_e( 'Settings', 'vigyapan-image-compressor' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="vigic-target"><?php esc_html_e( 'Maximum file size', 'vigyapan-image-compressor' ); ?></label></th>
						<td><input type="number" id="vigic-target" name="<?php echo esc_attr( $o ); ?>[target_kb]" value="<?php echo esc_attr( $s['target_kb'] ); ?>" min="20" max="5000" class="small-text"> KB
							<p class="description"><?php esc_html_e( 'Every image file (the main image and every thumbnail) is compressed until it is at or below this size.', 'vigyapan-image-compressor' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="vigic-maxw"><?php esc_html_e( 'Resize images wider than', 'vigyapan-image-compressor' ); ?></label></th>
						<td><input type="number" id="vigic-maxw" name="<?php echo esc_attr( $o ); ?>[max_width]" value="<?php echo esc_attr( $s['max_width'] ); ?>" min="0" max="10000" class="small-text"> px
							<p class="description"><?php esc_html_e( 'Very large photos are resized to this width first, which gives the best quality at a small file size. Set to 0 to turn this off.', 'vigyapan-image-compressor' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Quality range', 'vigyapan-image-compressor' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Start at', 'vigyapan-image-compressor' ); ?> <input type="number" name="<?php echo esc_attr( $o ); ?>[start_quality]" value="<?php echo esc_attr( $s['start_quality'] ); ?>" min="10" max="100" class="small-text"></label>
							<label><?php esc_html_e( 'and go no lower than', 'vigyapan-image-compressor' ); ?> <input type="number" name="<?php echo esc_attr( $o ); ?>[min_quality]" value="<?php echo esc_attr( $s['min_quality'] ); ?>" min="10" max="100" class="small-text"></label>
							<p class="description"><?php esc_html_e( 'JPEG/WebP quality is lowered step by step, only as far as needed to reach the size limit.', 'vigyapan-image-compressor' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="vigic-minw"><?php esc_html_e( 'Never shrink below', 'vigyapan-image-compressor' ); ?></label></th>
						<td><input type="number" id="vigic-minw" name="<?php echo esc_attr( $o ); ?>[min_width]" value="<?php echo esc_attr( $s['min_width'] ); ?>" min="100" max="5000" class="small-text"> px
							<p class="description"><?php esc_html_e( 'If minimum quality isn\'t enough, the image is scaled down, but never narrower than this. Images that still can\'t fit are marked "Still over limit".', 'vigyapan-image-compressor' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'PNG images', 'vigyapan-image-compressor' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[png_quantize]" value="1" <?php checked( $s['png_quantize'] ); ?>> <?php esc_html_e( 'Reduce PNGs to 256 colours when they\'re over the limit (keeps transparency)', 'vigyapan-image-compressor' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automation', 'vigyapan-image-compressor' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[on_upload]" value="1" <?php checked( $s['on_upload'] ); ?>> <?php esc_html_e( 'Compress new uploads automatically', 'vigyapan-image-compressor' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[background]" value="1" <?php checked( $s['background'] ); ?>> <?php esc_html_e( 'Compress existing images in the background (every 5 minutes)', 'vigyapan-image-compressor' ); ?></label><br>
							<label><?php esc_html_e( 'Background batch size:', 'vigyapan-image-compressor' ); ?> <input type="number" name="<?php echo esc_attr( $o ); ?>[batch_size]" value="<?php echo esc_attr( $s['batch_size'] ); ?>" min="1" max="50" class="small-text"></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Big original files', 'vigyapan-image-compressor' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[delete_originals]" value="1" <?php checked( $s['delete_originals'] ); ?>> <?php esc_html_e( 'Delete the big original after compressing', 'vigyapan-image-compressor' ); ?></label>
							<p class="description"><?php esc_html_e( 'When you upload a large photo, WordPress keeps the full-size original next to the copy your website actually shows. Visitors never see it. Tick this to delete it and save disk space. This cannot be undone. The compressed copy your site shows can still be restored from its backup.', 'vigyapan-image-compressor' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Backups', 'vigyapan-image-compressor' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[backup]" value="1" <?php checked( $s['backup'] ); ?>> <?php esc_html_e( 'Keep a backup of each image before compressing, so it can be restored', 'vigyapan-image-compressor' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: 1: folder path, 2: disk space used. */
									esc_html__( 'Stored in a protected folder inside %1$s. Backups currently use %2$s.', 'vigyapan-image-compressor' ),
									'<code>wp-content/uploads/vigyapan-image-compressor/</code>',
									'<strong id="vigic-backup-size">' . esc_html( self::bytes( $bsize ) ) . '</strong>'
								);
								?>
							</p>
							<?php if ( $bsize > 0 ) : ?>
								<p><button type="button" class="button" id="vigic-purge"><?php esc_html_e( 'Delete all backups now', 'vigyapan-image-compressor' ); ?></button></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'vigyapan-image-compressor' ), 'primary vigic-btn' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * One stat tile.
	 *
	 * @param string $key   Stat key.
	 * @param string $label Label.
	 * @param string $value Display value.
	 */
	private static function stat_box( $key, $label, $value ) {
		printf(
			'<div class="vigic-stat vigic-stat-%1$s"><span class="vigic-num" data-key="%1$s">%2$s</span><span class="vigic-label">%3$s</span></div>',
			esc_attr( $key ),
			esc_html( $value ),
			esc_html( $label )
		);
	}

	/**
	 * Format bytes, never empty.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function bytes( $bytes ) {
		$f = size_format( (int) $bytes, 1 );
		return $f ? $f : '0 B';
	}

	/* ------------------------------------------------------------------ *
	 * Media Library column
	 * ------------------------------------------------------------------ */

	/**
	 * Add the column.
	 *
	 * @param array $cols Columns.
	 */
	public static function media_column( $cols ) {
		$cols['vigic'] = __( 'Compression', 'vigyapan-image-compressor' );
		return $cols;
	}

	/**
	 * Column content.
	 *
	 * @param string $col Column key.
	 * @param int    $id  Attachment ID.
	 */
	public static function media_column_content( $col, $id ) {
		if ( 'vigic' !== $col ) {
			return;
		}
		echo '<div class="vigic-cell" data-id="' . esc_attr( $id ) . '">' . wp_kses_post( self::cell_html( $id ) ) . '</div>';
	}

	/**
	 * Column HTML for one attachment (all values escaped).
	 *
	 * @param int $id Attachment ID.
	 */
	public static function cell_html( $id ) {
		if ( ! VIGIC_Compressor::is_supported( $id ) ) {
			return '<span class="vigic-muted">' . esc_html__( 'Not supported', 'vigyapan-image-compressor' ) . '</span>';
		}
		$file   = get_attached_file( $id );
		$size   = ( $file && file_exists( $file ) ) ? filesize( $file ) : 0;
		$status = (string) get_post_meta( $id, VIGIC_Compressor::META_STATUS, true );
		$data   = get_post_meta( $id, VIGIC_Compressor::META_DATA, true );
		$data   = is_array( $data ) ? $data : array();

		$html  = '<strong class="vigic-s vigic-s-' . esc_attr( $status ? $status : 'pending' ) . '">' . esc_html( VIGIC_Compressor::status_label( $status ) ) . '</strong>';
		$html .= '<br><span class="vigic-muted">' . esc_html(
			/* translators: %s: file size. */
			sprintf( __( 'Main file: %s', 'vigyapan-image-compressor' ), self::bytes( $size ) )
		) . '</span>';

		if ( ! empty( $data['before'] ) && $data['after'] < $data['before'] ) {
			$html .= '<br><span class="vigic-muted">' . esc_html(
				sprintf(
					/* translators: 1: space saved, 2: percent saved, 3: number of files. */
					__( 'Saved %1$s (%2$d%%) across %3$d files', 'vigyapan-image-compressor' ),
					self::bytes( $data['before'] - $data['after'] ),
					(int) round( ( 1 - $data['after'] / $data['before'] ) * 100 ),
					(int) $data['files']
				)
			) . '</span>';
		}
		if ( ! empty( $data['deleted'] ) ) {
			$html .= '<br><span class="vigic-muted">' . esc_html__( 'Big original deleted', 'vigyapan-image-compressor' ) . '</span>';
		}
		if ( ! empty( $data['error'] ) ) {
			$html .= '<br><span class="vigic-err">' . esc_html( $data['error'] ) . '</span>';
		}

		$html .= '<br><a href="#" class="vigic-act" data-act="vigic_one">' . esc_html( $status ? __( 'Compress again', 'vigyapan-image-compressor' ) : __( 'Compress now', 'vigyapan-image-compressor' ) ) . '</a>';
		if ( VIGIC_Compressor::has_backup( $id ) ) {
			$html .= ' · <a href="#" class="vigic-act" data-act="vigic_restore">' . esc_html__( 'Restore backup', 'vigyapan-image-compressor' ) . '</a>';
		}
		return $html;
	}

	/* ------------------------------------------------------------------ *
	 * AJAX
	 * ------------------------------------------------------------------ */

	/**
	 * Verify nonce and capability.
	 *
	 * @param string $cap Capability.
	 */
	private static function guard( $cap = 'manage_options' ) {
		check_ajax_referer( 'vigic', 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'vigyapan-image-compressor' ) ), 403 );
		}
	}

	/** Attachment ID from the request, checked against the user's permissions. */
	private static function request_id() {
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in guard().
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid image.', 'vigyapan-image-compressor' ) ) );
		}
		return $id;
	}

	/** Process one batch of pending images. */
	public static function ajax_bulk() {
		self::guard();
		$s       = VIGIC_Compressor::settings();
		$results = array();
		$start   = time();
		foreach ( VIGIC_Compressor::pending_ids( min( 10, max( 1, (int) $s['batch_size'] ) ) ) as $id ) {
			$r                 = VIGIC_Compressor::optimize_attachment( $id );
			$r['status_label'] = VIGIC_Compressor::status_label( $r['status'] );
			$results[]         = $r;
			if ( time() - $start > 20 ) {
				break; // Keep each request short to avoid server timeouts.
			}
		}
		wp_send_json_success(
			array(
				'results' => $results,
				'stats'   => self::stats_payload(),
			)
		);
	}

	/** Compress one image. */
	public static function ajax_one() {
		self::guard( 'upload_files' );
		$id = self::request_id();
		VIGIC_Compressor::optimize_attachment( $id );
		wp_send_json_success( array( 'html' => self::cell_html( $id ) ) );
	}

	/** Restore one image. */
	public static function ajax_restore() {
		self::guard( 'upload_files' );
		$id = self::request_id();
		$r  = VIGIC_Compressor::restore( $id );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'html' => self::cell_html( $id ) ) );
	}

	/** Mark every image as pending. */
	public static function ajax_reset() {
		self::guard();
		VIGIC_Compressor::reset_all();
		wp_send_json_success( array( 'stats' => self::stats_payload() ) );
	}

	/** Delete all backups. */
	public static function ajax_purge() {
		self::guard();
		$freed = VIGIC_Compressor::purge_all_backups();
		wp_send_json_success( array( 'freed' => self::bytes( $freed ) ) );
	}

	/** Current stats. */
	public static function ajax_stats() {
		self::guard();
		wp_send_json_success( array( 'stats' => self::stats_payload() ) );
	}

	/** Stats for the JS UI. */
	private static function stats_payload() {
		$st          = VIGIC_Compressor::stats();
		$st['saved'] = self::bytes( $st['saved_bytes'] );
		return $st;
	}
}
