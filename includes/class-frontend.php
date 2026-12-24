<?php
/**
 * Loads the chat widget where the merchant wants the button: on product pages
 * (negotiate that product), on the cart page (negotiate the whole cart), or
 * both. The page carries no prices or rules: the widget asks the store for a
 * locked token when the shopper opens the chat. Whether a chat can run (for
 * example, the store's monthly chats) is decided by the OpenHag service.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Frontend {
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue() {
		if ( ! Api::connected() || ! Settings::visible_to_current_user() ) {
			return;
		}
		$s     = Settings::get();
		$where = $s['placement'];

		if ( is_product() && in_array( $where, array( 'product', 'both' ), true ) ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( ! $product || ! Rules::product_available( $product ) ) {
				return;
			}
			self::load(
				array(
					'mode'     => 'product',
					'product'  => $product->get_id(),
					'variable' => $product->is_type( 'variable' ),
				)
			);
			return;
		}

		if ( function_exists( 'is_cart' ) && is_cart() && in_array( $where, array( 'cart', 'both' ), true ) ) {
			if ( ! Rules::cart_negotiable( Rules::cart_snapshot() ) ) {
				return;
			}
			self::load( array( 'mode' => 'cart' ) );
		}
	}

	private static function load( array $extra ) {
		$s     = Settings::get();
		$store = Api::store();
		// The OpenHag service sends the chat window, or an empty script when the store's plan cannot run a chat on this kind of page.
		$src = add_query_arg(
			array(
				'store'     => rawurlencode( $store['store'] ),
				'placement' => 'cart' === ( $extra['mode'] ?? '' ) ? 'cart' : 'product',
			),
			Api::base() . '/api/v1/widget'
		);
		wp_enqueue_script( 'openhag', $src, array(), OPENHAG_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$config = array_merge(
			array(
				'api'      => Api::base(),
				'store'    => $store['store'],
				'rest'     => esc_url_raw( rest_url( Rest::NS . '/' ) ),
				'currency' => get_woocommerce_currency(),
				'locale'   => str_replace( '_', '-', get_locale() ),
				'label'    => $s['label'],
				'test'     => (bool) $s['test_mode'],
			),
			$extra
		);
		// Logged-in visitors need a REST nonce so the store recognises them
		// (test mode, and their own cart). Pages for logged-out visitors stay cacheable.
		if ( is_user_logged_in() ) {
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		wp_add_inline_script( 'openhag', 'window.OpenHagConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}
}
