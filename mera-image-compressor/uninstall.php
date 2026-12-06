<?php
/**
 * Uninstall: removes settings and tracking data.
 *
 * Compressed images stay compressed. The backups folder
 * (wp-content/uploads/vigyapan-image-compressor) is left in place so no image is
 * lost by accident; delete it manually if it is not needed.
 *
 * @package Mera_Image_Compressor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'vigic_settings' );
delete_option( 'vigic_backup_token' );
wp_clear_scheduled_hook( 'vigic_background_batch' );
delete_post_meta_by_key( '_vigic_status' );
delete_post_meta_by_key( '_vigic_data' );
delete_post_meta_by_key( '_vigic_saved' );
