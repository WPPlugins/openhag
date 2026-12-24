<?php
/**
 * One-time move from the pilot plugin ("Price Negotiator", up to 0.2) to
 * OpenHag: settings, the store connection, and product, variation, category
 * and coupon data are copied under OpenHag's own names. The pilot's data is
 * left as it was, so nothing is lost if both are installed for a while.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Migrate {
	const DONE = 'openhag_migrated';
	const PILOT = 'price-negotiator/price-negotiator.php';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Copies the pilot's data once, on activation, when OpenHag has none of its own yet. */
	public static function from_pilot() {
		if ( false !== get_option( Settings::OPTION ) || false === get_option( 'pn_settings' ) ) {
			return;
		}
		global $wpdb;

		update_option( Settings::OPTION, get_option( 'pn_settings' ) );
		$store = get_option( 'pn_store' );
		if ( is_array( $store ) ) {
			update_option( Api::STORE_OPTION, $store, false );
		}

		// Product, variation and coupon details: _pn_* becomes _openhag_*.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time bulk copy on activation.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
				SELECT post_id, CONCAT(%s, SUBSTRING(meta_key, 5)), meta_value FROM {$wpdb->postmeta}
				WHERE meta_key LIKE %s",
				'_openhag_',
				$wpdb->esc_like( '_pn_' ) . '%'
			)
		);
		// Category rules: pn_* becomes openhag_*.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time bulk copy on activation.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->termmeta} (term_id, meta_key, meta_value)
				SELECT term_id, CONCAT(%s, SUBSTRING(meta_key, 4)), meta_value FROM {$wpdb->termmeta}
				WHERE meta_key LIKE %s",
				'openhag_',
				$wpdb->esc_like( 'pn_' ) . '%'
			)
		);
		wp_cache_flush();
		update_option( self::DONE, time(), false );
	}

	/** Tells the store manager when the pilot plugin is still switched on. */
	public static function notice() {
		if ( ! current_user_can( 'activate_plugins' ) || ! function_exists( 'is_plugin_active' ) || ! is_plugin_active( self::PILOT ) ) {
			return;
		}
		$text = get_option( self::DONE )
			? __( 'OpenHag has taken over the settings and rules of Price Negotiator, its pilot version. Please deactivate and delete Price Negotiator.', 'openhag' )
			: __( 'Price Negotiator, the pilot version of OpenHag, is still active. Please deactivate and delete it.', 'openhag' );
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
	}
}
