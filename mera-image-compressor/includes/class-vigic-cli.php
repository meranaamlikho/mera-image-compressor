<?php
/**
 * WP-CLI commands.
 *
 * @package Mera_Image_Compressor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compress Media Library images from the command line.
 *
 * ## EXAMPLES
 *
 *     wp vigic compress
 *     wp vigic compress --recheck
 *     wp vigic compress --id=123
 *     wp vigic stats
 */
class VIGIC_CLI {

	/**
	 * Compress images.
	 *
	 * [--id=<id>]
	 * : Only this attachment ID.
	 *
	 * [--recheck]
	 * : Reset results first so every image is checked again.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Named args.
	 */
	public function compress( $args, $assoc ) {
		if ( ! empty( $assoc['id'] ) ) {
			$r = VIGIC_Compressor::optimize_attachment( (int) $assoc['id'] );
			WP_CLI::success( '#' . $r['id'] . ': ' . VIGIC_Compressor::status_label( $r['status'] ) );
			return;
		}
		if ( ! empty( $assoc['recheck'] ) ) {
			VIGIC_Compressor::reset_all();
		}
		$stats    = VIGIC_Compressor::stats();
		$progress = \WP_CLI\Utils\make_progress_bar( 'Compressing images', $stats['pending'] );
		$ids      = VIGIC_Compressor::pending_ids( 20 );
		while ( $ids ) {
			foreach ( $ids as $id ) {
				VIGIC_Compressor::optimize_attachment( $id );
				$progress->tick();
			}
			$ids = VIGIC_Compressor::pending_ids( 20 );
		}
		$progress->finish();
		$this->stats();
	}

	/**
	 * Show compression stats.
	 */
	public function stats() {
		$st = VIGIC_Compressor::stats();
		WP_CLI::log(
			sprintf(
				'Total: %d | Compressed: %d | Already small: %d | Still over limit: %d | Errors: %d | Pending: %d | Saved: %s',
				$st['total'],
				$st['optimized'],
				$st['already_small'],
				$st['partial'],
				$st['error'],
				$st['pending'],
				size_format( $st['saved_bytes'], 1 )
			)
		);
	}
}

WP_CLI::add_command( 'vigic', 'VIGIC_CLI' );
