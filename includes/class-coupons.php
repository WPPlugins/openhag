<?php
/**
 * Turns a verified deal into a single-use coupon and puts the product in the
 * cart with it. Marks redemption when the order is paid, and cleans up
 * unused coupons after they expire.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Coupons {
	const APPLY_PARAM = 'openhag_apply';

	public static function init() {
		// Before WooCommerce's own add-to-cart handler (priority 20).
		add_action( 'wp_loaded', array( __CLASS__, 'handle_apply_link' ), 15 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'require_quantity' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'mark_redeemed' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'mark_redeemed' ) );
		add_action( 'openhag_daily_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	/** The coupon already made for a deal, if any. */
	private static function find_by_deal( $deal_id ) {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_openhag_deal_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $deal_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? new \WC_Coupon( $ids[0] ) : null;
	}

	/**
	 * Creates (once per deal) the coupon for a verified deal and returns a
	 * one-time link that adds the product to the cart with the coupon.
	 *
	 * @param array       $deal      Verified deal from the service.
	 * @param \WC_Product $product   Parent product.
	 * @param \WC_Product $variation Variation or null.
	 * @return string|\WP_Error Link to follow.
	 */
	public static function apply_link_for_deal( array $deal, $product, $variation ) {
		$factor = Rules::factor();
		if ( null === $factor || get_woocommerce_currency() !== ( $deal['currency'] ?? '' ) ) {
			return new \WP_Error( 'openhag_currency', __( 'This deal is in a different currency.', 'openhag' ) );
		}
		$target = $variation ? $variation : $product;
		$qty    = max( 1, min( 99, (int) $deal['quantity'] ) );
		$unit   = (int) $deal['unitPrice'];
		$now    = (int) round( (float) $target->get_price() * $factor );
		$off    = $now - $unit;

		$code = null;
		if ( $off > 0 ) {
			$coupon = self::find_by_deal( $deal['id'] );
			if ( $coupon && $coupon->get_usage_count() > 0 ) {
				return new \WP_Error( 'openhag_used', __( 'This deal has already been used.', 'openhag' ) );
			}
			if ( ! $coupon ) {
				$coupon = new \WC_Coupon();
				$coupon->set_code( 'oh-' . strtolower( wp_generate_password( 10, false, false ) ) );
				$coupon->set_discount_type( 'fixed_product' );
				$coupon->set_amount( wc_format_decimal( $off / $factor, wc_get_price_decimals() ) );
				$coupon->set_individual_use( true );
				$coupon->set_usage_limit( 1 );
				$coupon->set_usage_limit_per_user( 1 );
				$coupon->set_limit_usage_to_x_items( $qty );
				$coupon->set_product_ids( array( $target->get_id() ) );
				$coupon->set_date_expires( (int) floor( $deal['expiresAt'] / 1000 ) );
				/* translators: %s: deal id */
				$coupon->set_description( sprintf( __( 'OpenHag deal %s', 'openhag' ), $deal['id'] ) );
				$coupon->update_meta_data( '_openhag_deal_id', sanitize_text_field( $deal['id'] ) );
				$coupon->update_meta_data( '_openhag_min_qty', $qty );
				$coupon->update_meta_data( '_openhag_unit_price', $unit );
				$coupon->save();
			}
			$code = $coupon->get_code();
		}

		$token = wp_generate_password( 24, false, false );
		set_transient(
			'openhag_apply_' . $token,
			array(
				'product'   => $product->get_id(),
				'variation' => $variation ? $variation->get_id() : 0,
				'qty'       => $qty,
				'code'      => $code,
			),
			30 * MINUTE_IN_SECONDS
		);
		return add_query_arg( self::APPLY_PARAM, $token, wc_get_cart_url() );
	}

	/**
	 * A verified whole-cart deal: returns a one-time link to the cart page,
	 * where the coupon is made against the cart as it is then.
	 *
	 * @param array $deal Verified deal from the service.
	 * @return string|\WP_Error Link to follow.
	 */
	public static function apply_link_for_cart_deal( array $deal ) {
		if ( null === Rules::factor() || get_woocommerce_currency() !== ( $deal['currency'] ?? '' ) ) {
			return new \WP_Error( 'openhag_currency', __( 'This deal is in a different currency.', 'openhag' ) );
		}
		$token = wp_generate_password( 24, false, false );
		set_transient(
			'openhag_apply_' . $token,
			array(
				'cart_ref' => (string) $deal['ref'],
				'deal'     => array(
					'id'        => sanitize_text_field( (string) $deal['id'] ),
					'total'     => (int) $deal['unitPrice'] * max( 1, (int) $deal['quantity'] ),
					'expiresAt' => (int) $deal['expiresAt'],
				),
			),
			30 * MINUTE_IN_SECONDS
		);
		return add_query_arg( self::APPLY_PARAM, $token, wc_get_cart_url() );
	}

	/**
	 * Makes (once per deal) and applies the coupon for a whole-cart deal, but
	 * only if the cart still holds exactly what the price was agreed for.
	 */
	private static function apply_cart_deal( array $data ) {
		$snap = Rules::cart_snapshot();
		if ( ! Rules::cart_negotiable( $snap ) || $snap['ref'] !== $data['cart_ref'] ) {
			wc_add_notice( __( 'Your cart changed after you agreed the price, so that price no longer applies. Open the price chat again to agree a new one.', 'openhag' ), 'error' );
			return;
		}
		$deal   = $data['deal'];
		$total  = (int) $deal['total'];
		$factor = Rules::factor();
		if ( $total < $snap['floor'] ) {
			// The store's rules got stricter since the price was agreed.
			wc_add_notice( __( 'That price is no longer available. Open the price chat again for a new offer.', 'openhag' ), 'error' );
			return;
		}
		$off = (int) $snap['list'] - $total;
		if ( $off <= 0 ) {
			return;
		}
		$coupon = self::find_by_deal( $deal['id'] );
		if ( $coupon && $coupon->get_usage_count() > 0 ) {
			wc_add_notice( __( 'This deal has already been used.', 'openhag' ), 'error' );
			return;
		}
		if ( ! $coupon ) {
			$ids   = array();
			$lines = array();
			foreach ( $snap['lines'] as $l ) {
				$ids[]   = (int) $l['id'];
				$lines[] = array(
					'id'   => (int) $l['id'],
					'qty'  => (int) $l['qty'],
					'unit' => (int) $l['unit'],
				);
			}
			$coupon = new \WC_Coupon();
			$coupon->set_code( 'oh-' . strtolower( wp_generate_password( 10, false, false ) ) );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( wc_format_decimal( $off / $factor, wc_get_price_decimals() ) );
			$coupon->set_individual_use( true );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			// The discount is spread over the negotiated items only.
			$coupon->set_product_ids( array_values( array_unique( $ids ) ) );
			$coupon->set_date_expires( (int) floor( $deal['expiresAt'] / 1000 ) );
			/* translators: %s: deal id */
			$coupon->set_description( sprintf( __( 'OpenHag cart deal %s', 'openhag' ), $deal['id'] ) );
			$coupon->update_meta_data( '_openhag_deal_id', $deal['id'] );
			$coupon->update_meta_data( '_openhag_cart_lines', wp_json_encode( $lines ) );
			$coupon->update_meta_data( '_openhag_cart_total', $total );
			$coupon->save();
		}
		$code = $coupon->get_code();
		if ( ! WC()->cart->has_discount( $code ) ) {
			WC()->cart->apply_coupon( $code );
		}
	}

	/**
	 * Follows the one-time link: adds the product (or checks the cart), applies the coupon, shows the cart.
	 *
	 * Shoppers are usually logged out and product pages are often cached, so a WordPress nonce
	 * cannot protect this link. Instead the link carries a random, single-use token that this
	 * site creates only after the OpenHag service has verified the deal (REST route "apply").
	 * The token expires after 30 minutes and only ever adds the agreed item and coupon to the
	 * visitor's own cart.
	 */
	public static function handle_apply_link() {
		if ( empty( $_GET[ self::APPLY_PARAM ] ) || ! function_exists( 'WC' ) || null === WC()->cart ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- single-use token, see above.
			return;
		}
		$token = sanitize_key( wp_unslash( $_GET[ self::APPLY_PARAM ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- single-use token, see above.
		$data  = get_transient( 'openhag_apply_' . $token );
		delete_transient( 'openhag_apply_' . $token );
		if ( is_array( $data ) && ! empty( $data['cart_ref'] ) ) {
			self::apply_cart_deal( $data );
		} elseif ( is_array( $data ) ) {
			$product_id   = (int) $data['product'];
			$variation_id = (int) $data['variation'];
			$attributes   = array();
			if ( $variation_id ) {
				$v          = wc_get_product( $variation_id );
				$attributes = $v ? $v->get_variation_attributes() : array();
			}
			$in_cart = 0;
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( (int) $item['product_id'] === $product_id && (int) $item['variation_id'] === $variation_id ) {
					$in_cart += (int) $item['quantity'];
				}
			}
			if ( $in_cart < (int) $data['qty'] ) {
				WC()->cart->add_to_cart( $product_id, (int) $data['qty'] - $in_cart, $variation_id, $attributes );
			}
			if ( ! empty( $data['code'] ) && ! WC()->cart->has_discount( $data['code'] ) ) {
				WC()->cart->apply_coupon( $data['code'] );
			}
		}
		wp_safe_redirect( remove_query_arg( self::APPLY_PARAM ) );
		exit;
	}

	/**
	 * A negotiated price was agreed for a quantity. The coupon only works while
	 * at least that many units are in the cart (a bigger-quantity price must
	 * not apply to fewer units).
	 */
	public static function require_quantity( $valid, $coupon ) {
		if ( ! $valid ) {
			return $valid;
		}
		if ( $coupon->get_meta( '_openhag_cart_lines' ) ) {
			return self::require_cart_lines( $valid, $coupon );
		}
		$min = (int) $coupon->get_meta( '_openhag_min_qty' );
		if ( $min < 2 || ! WC()->cart ) {
			return $valid;
		}
		$ids = $coupon->get_product_ids();
		$qty = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$id = $item['variation_id'] ? (int) $item['variation_id'] : (int) $item['product_id'];
			if ( in_array( $id, $ids, true ) ) {
				$qty += (int) $item['quantity'];
			}
		}
		if ( $qty < $min ) {
			/* translators: %d: quantity */
			throw new \Exception( esc_html( sprintf( __( 'Your negotiated price is for %d units. Add them to the cart to use it.', 'openhag' ), $min ) ) );
		}
		return $valid;
	}

	/**
	 * A whole-cart price was agreed for certain items at certain prices. It
	 * only works while every one of them is still in the cart, in at least the
	 * same quantity and at no lower price. Adding other items is fine.
	 */
	private static function require_cart_lines( $valid, $coupon ) {
		$lines  = json_decode( (string) $coupon->get_meta( '_openhag_cart_lines' ), true );
		$factor = Rules::factor();
		if ( ! is_array( $lines ) || ! WC()->cart || null === $factor ) {
			return $valid;
		}
		$have = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			$id   = ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) $item['product_id'];
			$unit = (int) round( (float) $item['data']->get_price() * $factor );
			if ( ! isset( $have[ $id ] ) ) {
				$have[ $id ] = array(
					'qty'  => 0,
					'unit' => $unit,
				);
			}
			$have[ $id ]['qty'] += (int) $item['quantity'];
			$have[ $id ]['unit']  = min( $have[ $id ]['unit'], $unit );
		}
		foreach ( $lines as $l ) {
			$id = isset( $l['id'] ) ? (int) $l['id'] : 0;
			if ( empty( $have[ $id ] ) || $have[ $id ]['qty'] < (int) $l['qty'] || $have[ $id ]['unit'] < (int) $l['unit'] ) {
				throw new \Exception( esc_html__( 'Your negotiated cart price needs the same items in your cart. Put them back, or open the price chat again for a new price.', 'openhag' ) );
			}
		}
		return $valid;
	}

	public static function mark_redeemed( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_coupon_codes() as $code ) {
			$coupon = new \WC_Coupon( $code );
			if ( $coupon->get_id() && $coupon->get_meta( '_openhag_deal_id' ) && ! $coupon->get_meta( '_openhag_order' ) ) {
				$coupon->update_meta_data( '_openhag_order', $order->get_id() );
				$coupon->save();
			}
		}
	}

	/** Deletes unused negotiation coupons a day after they expire. */
	public static function cleanup() {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'meta_key'       => '_openhag_deal_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		foreach ( $ids as $id ) {
			$c       = new \WC_Coupon( $id );
			$expires = $c->get_date_expires();
			if ( $expires && $expires->getTimestamp() < time() - DAY_IN_SECONDS && 0 === $c->get_usage_count() ) {
				wp_delete_post( $id, true );
			}
		}
	}
}
