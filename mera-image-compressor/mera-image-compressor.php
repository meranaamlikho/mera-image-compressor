<?php
/**
 * Plugin Name:       Mera Image Compressor
 * Description:       Set a maximum file size in KB (default 200 KB) and compress new and existing JPEG, PNG and WebP images towards it. Runs on your own server, no API key needed.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Vigyapan Waale
 * Author URI:        https://vigyapanwaale.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vigyapan-image-compressor
 *
 * @package Mera_Image_Compressor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VIGIC_VERSION', '1.0.0' );
define( 'VIGIC_FILE', __FILE__ );
define( 'VIGIC_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIGIC_URL', plugin_dir_url( __FILE__ ) );

require_once VIGIC_DIR . 'includes/class-vigic-compressor.php';
require_once VIGIC_DIR . 'includes/class-vigic-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once VIGIC_DIR . 'includes/class-vigic-cli.php';
}

register_activation_hook( __FILE__, array( 'VIGIC_Compressor', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VIGIC_Compressor', 'deactivate' ) );

VIGIC_Compressor::init();

if ( is_admin() ) {
	VIGIC_Admin::init();
}
