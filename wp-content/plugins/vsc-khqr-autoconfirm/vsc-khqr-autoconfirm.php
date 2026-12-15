<?php
/**
 * Plugin Name: VSC KHQR Auto-confirm
 * Description: KHQR payments (ABA, ACLEDA, any bank) confirmed automatically from the PayWay by ABA payment alert in a Telegram group.
 * Version: 1.0.0
 * Author: vStoreCenter
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 */

defined( 'ABSPATH' ) || exit;

define( 'VSC_KHQR_VERSION', '1.0.0' );
define( 'VSC_KHQR_FILE', __FILE__ );
define( 'VSC_KHQR_DIR', plugin_dir_path( __FILE__ ) );
define( 'VSC_KHQR_URL', plugin_dir_url( __FILE__ ) );
define( 'VSC_KHQR_GATEWAY_ID', 'vsc_khqr' );

require_once VSC_KHQR_DIR . 'vendor/autoload.php';
require_once VSC_KHQR_DIR . 'includes/class-khqr.php';
require_once VSC_KHQR_DIR . 'includes/class-parser.php';
require_once VSC_KHQR_DIR . 'includes/class-qr.php';
require_once VSC_KHQR_DIR . 'includes/class-plugin.php';
require_once VSC_KHQR_DIR . 'includes/class-db.php';
require_once VSC_KHQR_DIR . 'includes/class-log.php';
require_once VSC_KHQR_DIR . 'includes/class-telegram.php';
require_once VSC_KHQR_DIR . 'includes/class-matcher.php';
require_once VSC_KHQR_DIR . 'includes/class-slip.php';
require_once VSC_KHQR_DIR . 'includes/class-rest.php';
require_once VSC_KHQR_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'VSC_KHQR_DB', 'install' ) );
// No deactivation hook: deactivating leaves tables, options and order meta in place.

add_action( 'plugins_loaded', array( 'VSC_KHQR_DB', 'maybe_upgrade' ) );
add_action( 'plugins_loaded', array( 'VSC_KHQR_Plugin', 'init' ), 20 );

// Declare HPOS compatibility (the store uses posts today; this keeps it safe if that changes).
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
