<?php
/**
 * Plugin Name:          OpenHag
 * Plugin URI:           https://wordpress.org/plugins/openhag/
 * Description:          Adds a Make an offer button to your store. Shoppers agree a price in a quick chat, by text or voice, and you set how low it may go.
 * Version:              2.0.2
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               OpenHag
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          openhag
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package OpenHag
 */

defined( 'ABSPATH' ) || exit;

define( 'OPENHAG_VERSION', '2.0.2' );
define( 'OPENHAG_FILE', __FILE__ );
define( 'OPENHAG_DIR', plugin_dir_path( __FILE__ ) );

// The OpenHag service. Override in wp-config.php for testing:
// define( 'OPENHAG_API_BASE', 'http://localhost:3000' );
if ( ! defined( 'OPENHAG_API_BASE' ) ) {
	define( 'OPENHAG_API_BASE', 'https://openhag.vercel.app' );
}

require_once OPENHAG_DIR . 'includes/class-settings.php';
require_once OPENHAG_DIR . 'includes/class-api.php';
require_once OPENHAG_DIR . 'includes/class-crypto.php';
require_once OPENHAG_DIR . 'includes/class-rules.php';
require_once OPENHAG_DIR . 'includes/class-coupons.php';
require_once OPENHAG_DIR . 'includes/class-rest.php';
require_once OPENHAG_DIR . 'includes/class-frontend.php';
require_once OPENHAG_DIR . 'includes/class-admin.php';
require_once OPENHAG_DIR . 'includes/class-migrate.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'OpenHag needs WooCommerce to be installed and active.', 'openhag' ) . '</p></div>';
				}
			);
			return;
		}
		OpenHag\Rest::init();
		OpenHag\Coupons::init();
		OpenHag\Frontend::init();
		if ( is_admin() ) {
			OpenHag\Admin::init();
			OpenHag\Migrate::init();
		}
	}
);

register_activation_hook(
	__FILE__,
	static function () {
		OpenHag\Migrate::from_pilot();
		if ( ! wp_next_scheduled( 'openhag_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'openhag_daily_cleanup' );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'openhag_daily_cleanup' );
		wp_clear_scheduled_hook( 'openhag_refresh_status' );
	}
);
