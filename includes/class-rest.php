<?php
/**
 * REST routes on the store's own site:
 *  - connect-check: answers the service's one-time ownership check;
 *  - context: the locked price + rule token for one product (or variation);
 *  - apply: verifies a deal with the service and returns a link that puts
 *    the product in the cart with a single-use coupon.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Rest {
	const NS = 'openhag/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * All three routes are public on purpose: the OpenHag service and logged-out
	 * shoppers call them. Each one checks its own proof instead of a login: a
	 * one-time connect code, the product being on sale, or a deal the service has
	 * verified.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/connect-check',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'connect_check' ),
			)
		);
		register_rest_route(
			self::NS,
			'/context',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'context' ),
				'args'                => array(
					'product'   => array( 'sanitize_callback' => 'absint' ),
					'variation' => array( 'sanitize_callback' => 'absint' ),
					'cart'      => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/apply',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'apply' ),
			)
		);
	}

	public static function connect_check( \WP_REST_Request $req ) {
		$nonce    = (string) $req->get_param( 'nonce' );
		$expected = get_transient( 'openhag_connect_nonce' );
		if ( ! $expected || ! hash_equals( (string) $expected, $nonce ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 404 );
		}
		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'nonce' => $nonce,
			),
			200
		);
	}

	private static function nocache( \WP_REST_Response $res ) {
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	/** Simple per-visitor limit using transients. */
	private static function limited( $bucket, $max, $seconds ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'openhag_rl_' . $bucket . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $seconds );
		return false;
	}

	public static function context( \WP_REST_Request $req ) {
		if ( self::limited( 'ctx', 60, 10 * MINUTE_IN_SECONDS ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'rate_limited' ), 429 ) );
		}
		$store = Api::store();
		if ( ! $store || ! Settings::visible_to_current_user() ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'disabled' ), 200 ) );
		}
		if ( $req->get_param( 'cart' ) ) {
			return self::cart_context( $store );
		}
		$product = wc_get_product( (int) $req->get_param( 'product' ) );
		if ( ! $product || 'publish' !== $product->get_status() || $product->is_type( 'variation' ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'not_found' ), 200 ) );
		}
		$variation = null;
		$vid       = (int) $req->get_param( 'variation' );
		if ( $vid ) {
			$variation = wc_get_product( $vid );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || $variation->get_parent_id() !== $product->get_id() ) {
				return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'not_found' ), 200 ) );
			}
		}
		$r = Rules::resolve( $product, $variation );
		if ( ! $r['ok'] ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => $r['reason'] ), 200 ) );
		}
		$token = Crypto::seal(
			array(
				'v'       => 1,
				'store'   => $store['store'],
				'exp'     => time() + HOUR_IN_SECONDS,
				'product' => array(
					'ref'       => $r['ref'],
					'name'      => mb_substr( $r['name'], 0, 80 ),
					'listPrice' => $r['list'],
					'cost'      => $r['cost'],
					'currency'  => get_woocommerce_currency(),
				),
				'rule'    => $r['rule'],
				// "Powered by OpenHag" shows in the chat window only if the store owner ticked it (off by default).
				'credit'  => ! empty( Settings::get()['credit'] ),
			),
			$store['secret'],
			$store['store']
		);
		if ( ! $token ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'crypto' ), 500 ) );
		}
		return self::nocache(
			new \WP_REST_Response(
				array(
					'ok'       => true,
					'ctx'      => $token,
					'store'    => $store['store'],
					'name'     => $r['name'],
					'price'    => $r['list'],
					'currency' => get_woocommerce_currency(),
				),
				200
			)
		);
	}

	/**
	 * The locked context for negotiating the whole cart: one price for the
	 * items that can be negotiated, with the sum of their lowest prices.
	 */
	private static function cart_context( array $store ) {
		$s = Settings::get();
		if ( ! in_array( $s['placement'], array( 'cart', 'both' ), true ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'disabled' ), 200 ) );
		}
		// REST requests do not load the shopper's cart by themselves.
		if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || null === WC()->cart ) ) {
			wc_load_cart();
		}
		$snap = Rules::cart_snapshot();
		if ( ! $snap ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'empty' ), 200 ) );
		}
		if ( ! Rules::cart_negotiable( $snap ) ) {
			$reason = empty( $snap['lines'] ) && 0 === $snap['excluded'] ? 'empty' : 'nothing_eligible';
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => $reason ), 200 ) );
		}
		$token = Crypto::seal(
			array(
				'v'       => 1,
				'store'   => $store['store'],
				'exp'     => time() + HOUR_IN_SECONDS,
				'product' => array(
					'ref'       => $snap['ref'],
					'name'      => mb_substr( $snap['name'], 0, 80 ),
					'listPrice' => $snap['list'],
					'cost'      => null,
					'currency'  => get_woocommerce_currency(),
				),
				'rule'    => $snap['rule'],
				'credit'  => ! empty( $s['credit'] ),
			),
			$store['secret'],
			$store['store']
		);
		if ( ! $token ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'reason' => 'crypto' ), 500 ) );
		}
		return self::nocache(
			new \WP_REST_Response(
				array(
					'ok'       => true,
					'ctx'      => $token,
					'store'    => $store['store'],
					'ref'      => $snap['ref'],
					'name'     => $snap['name'],
					'price'    => $snap['list'],
					'currency' => get_woocommerce_currency(),
					'covered'  => count( $snap['lines'] ),
					'excluded' => $snap['excluded'],
				),
				200
			)
		);
	}

	public static function apply( \WP_REST_Request $req ) {
		if ( self::limited( 'apply', 20, HOUR_IN_SECONDS ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => __( 'Too many attempts. Please try again later.', 'openhag' ) ), 429 ) );
		}
		$token = (string) $req->get_param( 'dealToken' );
		if ( '' === $token || strlen( $token ) > 4096 ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => __( 'Missing deal.', 'openhag' ) ), 400 ) );
		}
		$deal = Api::verify_deal( $token );
		if ( is_wp_error( $deal ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => $deal->get_error_message() ), 400 ) );
		}
		// A whole-cart deal: the coupon is made on the cart page, against the cart it was agreed for.
		if ( 0 === strpos( (string) ( $deal['ref'] ?? '' ), 'cart-' ) ) {
			$link = Coupons::apply_link_for_cart_deal( $deal );
			if ( is_wp_error( $link ) ) {
				return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => $link->get_error_message() ), 400 ) );
			}
			return self::nocache(
				new \WP_REST_Response(
					array(
						'ok'       => true,
						'redirect' => $link,
					),
					200
				)
			);
		}
		// The deal names the exact product (and variation) it was made for.
		$parts     = explode( ':', (string) ( $deal['ref'] ?? '' ) );
		$product   = wc_get_product( (int) $parts[0] );
		$variation = isset( $parts[1] ) ? wc_get_product( (int) $parts[1] ) : null;
		if ( ! $product || ( isset( $parts[1] ) && ( ! $variation || $variation->get_parent_id() !== $product->get_id() ) ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => __( 'This product is no longer available.', 'openhag' ) ), 400 ) );
		}
		$link = Coupons::apply_link_for_deal( $deal, $product, $variation );
		if ( is_wp_error( $link ) ) {
			return self::nocache( new \WP_REST_Response( array( 'ok' => false, 'error' => $link->get_error_message() ), 400 ) );
		}
		return self::nocache(
			new \WP_REST_Response(
				array(
					'ok'       => true,
					'redirect' => $link,
				),
				200
			)
		);
	}
}
