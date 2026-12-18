<?php
/**
 * Plugin Name: SEDS Conversion Bridge
 * Plugin URI: https://sedstech.com/
 * Description: All-in-one WordPress & WooCommerce GA4 dataLayer, Google Tag Manager, Meta Pixel, and direct server-side Meta Conversions API (CAPI) bridge — no external server required.
 * Version: 2.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: SEDS Tech
 * Author URI: https://sedstech.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: seds-conversion-bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPCB_VERSION', '2.1.0' );
define( 'WPCB_PLUGIN_FILE', __FILE__ );
define( 'WPCB_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WPCB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPCB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once WPCB_PLUGIN_DIR . 'includes/class-wpcb-settings.php';
require_once WPCB_PLUGIN_DIR . 'includes/class-wpcb-user-data.php';
require_once WPCB_PLUGIN_DIR . 'includes/class-wpcb-capi.php';
require_once WPCB_PLUGIN_DIR . 'includes/class-wpcb-bridge.php';

add_action( 'plugins_loaded', array( 'WPCB_Bridge', 'boot' ), 20 );
