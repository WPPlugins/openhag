<?php
/**
 * Which pricing rule applies to a product.
 *
 * Layers, most specific first: variation lowest price, product rule, category
 * rule (walking up parent categories), store default. When a product is in
 * several categories with their own rules, the strictest one (highest lowest
 * price) applies. "Off" at product or any category level turns negotiation
 * off. The store-wide cap and exclusions always apply.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Rules {
	/** Currencies the engine supports, with their minor-unit factor. */
	const CURRENCIES = array(
		'INR' => 100,
		'USD' => 100,
		'EUR' => 100,
		'GBP' => 100,
		'AUD' => 100,
		'JPY' => 1,
	);

	const REASONS = array(
		'disabled'        => 'Switched off',
		'not_connected'   => 'Store not connected',
		'currency'        => 'Currency not supported',
		'not_purchasable' => 'Not purchasable or out of stock',
		'no_price'        => 'No price',
		'on_sale'         => 'On sale (excluded)',
		'low_stock'       => 'Stock below the minimum',
		'off_product'     => 'Off for this product',
		'off_category'    => 'Off for its category',
		'cost_missing'    => 'Cost + margin needs the product cost',
		'no_room'         => 'Lowest price is at or above the price',
		'variable'        => 'Choose a size or option first',
	);

	public static function factor() {
		$c = get_woocommerce_currency();
		return self::CURRENCIES[ $c ] ?? null;
	}

	public static function product_rule( $product_id ) {
		return array(
			'mode'        => get_post_meta( $product_id, '_openhag_mode', true ) ?: 'inherit',
			'floor_type'  => get_post_meta( $product_id, '_openhag_floor_type', true ) ?: 'percent_off',
			'floor_value' => get_post_meta( $product_id, '_openhag_floor_value', true ),
			'style'       => get_post_meta( $product_id, '_openhag_style', true ),
		);
	}

	public static function category_rule( $term_id ) {
		return array(
			'mode'        => get_term_meta( $term_id, 'openhag_mode', true ) ?: 'inherit',
			'floor_type'  => get_term_meta( $term_id, 'openhag_floor_type', true ) ?: 'percent_off',
			'floor_value' => get_term_meta( $term_id, 'openhag_floor_value', true ),
			'style'       => get_term_meta( $term_id, 'openhag_style', true ),
		);
	}

	/** The first category rule found walking up from a category to its parents. */
	public static function effective_category_rule( $term_id ) {
		$seen = 0;
		while ( $term_id && $seen < 10 ) {
			$r = self::category_rule( $term_id );
			if ( 'inherit' !== $r['mode'] ) {
				$r['term_id'] = $term_id;
				return $r;
			}
			$term    = get_term( $term_id, 'product_cat' );
			$term_id = ( $term && ! is_wp_error( $term ) ) ? (int) $term->parent : 0;
			++$seen;
		}
		return null;
	}

	/** Product cost in minor units, from our field or common cost-of-goods plugins. */
	public static function cost( $product, $variation = null ) {
		$factor = self::factor();
		foreach ( array( $variation, $product ) as $p ) {
			if ( ! $p ) {
				continue;
			}
			foreach ( array( '_openhag_cost', '_wc_cog_cost', '_alg_wc_cog_cost' ) as $key ) {
				$v = get_post_meta( $p->get_id(), $key, true );
				if ( '' !== $v && is_numeric( $v ) && (float) $v >= 0 ) {
					return (int) round( (float) $v * $factor );
				}
			}
		}
		return null;
	}

	private static function no( $reason ) {
		return array(
			'ok'     => false,
			'reason' => $reason,
		);
	}

	/** Lowest price a layer would allow, in minor units, before the cap. */
	private static function floor_minor( $type, $value, $list, $cost, $factor ) {
		$value = (float) $value;
		switch ( $type ) {
			case 'fixed':
				return (int) round( $value * $factor );
			case 'cost_plus':
				return null === $cost ? null : (int) ceil( $cost * ( 1 + $value / 100 ) );
			default:
				return (int) ceil( $list * ( 1 - $value / 100 ) );
		}
	}

	/**
	 * Resolves the rule for a product (and variation). Visibility (on/off,
	 * test mode) is checked separately so the admin preview can show rules
	 * while the chat is still switched off.
	 *
	 * Returns [ ok => true, rule => engine rule, list, cost, source, floor, name, ref ]
	 * or [ ok => false, reason ].
	 */
	public static function resolve( $product, $variation = null ) {
		$s      = Settings::get();
		$factor = self::factor();
		if ( null === $factor ) {
			return self::no( 'currency' );
		}
		if ( ! $variation && $product->is_type( 'variable' ) ) {
			return self::no( 'variable' );
		}
		$target = $variation ? $variation : $product;
		if ( ! $target->is_purchasable() || ! $target->is_in_stock() ) {
			return self::no( 'not_purchasable' );
		}
		$price = (float) $target->get_price();
		if ( $price <= 0 ) {
			return self::no( 'no_price' );
		}
		$list = (int) round( $price * $factor );
		if ( $target->is_on_sale() && ! $s['include_sale'] ) {
			return self::no( 'on_sale' );
		}
		if ( $s['min_stock'] > 0 && $target->managing_stock() && null !== $target->get_stock_quantity() && $target->get_stock_quantity() < $s['min_stock'] ) {
			return self::no( 'low_stock' );
		}

		$cost  = self::cost( $product, $variation );
		$layer = array(
			'source'      => 'store',
			'floor_type'  => $s['floor_type'],
			'floor_value' => $s['floor_value'],
			'style'       => $s['style'],
		);

		$pr = self::product_rule( $product->get_id() );
		if ( 'off' === $pr['mode'] ) {
			return self::no( 'off_product' );
		}
		if ( 'custom' === $pr['mode'] && is_numeric( $pr['floor_value'] ) ) {
			$layer = array(
				'source'      => 'product',
				'floor_type'  => in_array( $pr['floor_type'], array( 'percent_off', 'cost_plus', 'fixed' ), true ) ? $pr['floor_type'] : 'percent_off',
				'floor_value' => (float) $pr['floor_value'],
				'style'       => $pr['style'] ? $pr['style'] : $s['style'],
			);
		} else {
			$best       = null;
			$best_floor = -1;
			foreach ( wc_get_product_term_ids( $product->get_id(), 'product_cat' ) as $term_id ) {
				$cr = self::effective_category_rule( (int) $term_id );
				if ( ! $cr ) {
					continue;
				}
				if ( 'off' === $cr['mode'] ) {
					return self::no( 'off_category' );
				}
				if ( ! is_numeric( $cr['floor_value'] ) ) {
					continue;
				}
				$type = in_array( $cr['floor_type'], array( 'percent_off', 'cost_plus' ), true ) ? $cr['floor_type'] : 'percent_off';
				$f    = self::floor_minor( $type, $cr['floor_value'], $list, $cost, $factor );
				if ( null !== $f && $f > $best_floor ) {
					$best_floor = $f;
					$best       = array(
						'source'      => 'category:' . $cr['term_id'],
						'floor_type'  => $type,
						'floor_value' => (float) $cr['floor_value'],
						'style'       => $cr['style'] ? $cr['style'] : $s['style'],
					);
				}
			}
			if ( $best ) {
				$layer = $best;
			}
		}

		if ( $variation ) {
			$vf = get_post_meta( $variation->get_id(), '_openhag_floor', true );
			if ( '' !== $vf && is_numeric( $vf ) && (float) $vf > 0 ) {
				$layer['source']      = 'variation';
				$layer['floor_type']  = 'fixed';
				$layer['floor_value'] = (float) $vf;
			}
		}

		if ( 'cost_plus' === $layer['floor_type'] && null === $cost ) {
			return self::no( 'cost_missing' );
		}
		$floor = self::floor_minor( $layer['floor_type'], $layer['floor_value'], $list, $cost, $factor );
		if ( $s['cap'] > 0 ) {
			$floor = max( $floor, (int) ceil( $list * ( 1 - $s['cap'] / 100 ) ) );
		}
		if ( $floor >= $list ) {
			return self::no( 'no_room' );
		}

		if ( 'fixed' === $layer['floor_type'] ) {
			$engine_floor = array(
				'type'   => 'fixed',
				'amount' => max( 1, (int) round( $layer['floor_value'] * $factor ) ),
			);
		} else {
			$engine_floor = array(
				'type'    => $layer['floor_type'],
				'percent' => (float) $layer['floor_value'],
			);
		}
		$style = in_array( $layer['style'], array( 'firm', 'balanced', 'generous' ), true ) ? $layer['style'] : 'balanced';

		$rule = array(
			'id'                 => $layer['source'],
			'floor'              => $engine_floor,
			'style'              => $style,
			'maxRounds'          => (int) $s['max_rounds'],
			'quantityUnlock'     => ( $s['unlock_qty'] >= 2 && $s['unlock_pct'] > 0 ) ? array(
				'minQuantity'  => (int) $s['unlock_qty'],
				'extraPercent' => (float) $s['unlock_pct'],
			) : null,
			'maxDiscountPercent' => $s['cap'] > 0 ? (float) $s['cap'] : null,
			'validityMinutes'    => (int) $s['validity'],
		);

		return array(
			'ok'     => true,
			'rule'   => $rule,
			'list'   => $list,
			'cost'   => $cost,
			'source' => $layer['source'],
			'floor'  => $floor,
			'name'   => self::display_name( $product, $variation ),
			'ref'    => $variation ? $product->get_id() . ':' . $variation->get_id() : (string) $product->get_id(),
		);
	}

	/**
	 * The lowest price per unit the engine would allow at a quantity, in minor
	 * units, for a resolved rule. Mirrors effectiveFloor() in the service's
	 * engine, so a cart's lowest total is exactly the sum of what each product
	 * would allow on its own page (bulk-buy discount and the cap included).
	 *
	 * @param array $r   Result of resolve() with ok => true.
	 * @param int   $qty Units in the cart.
	 * @return int
	 */
	public static function unit_floor( array $r, $qty ) {
		$list = (int) $r['list'];
		$cost = $r['cost'];
		$rule = $r['rule'];
		$f    = $rule['floor'];
		if ( 'fixed' === $f['type'] ) {
			$base = (float) $f['amount'];
		} elseif ( 'cost_plus' === $f['type'] ) {
			$base = null !== $cost ? $cost * ( 1 + $f['percent'] / 100 ) : $list;
		} else {
			$base = $list * ( 1 - $f['percent'] / 100 );
		}
		$unlock = $rule['quantityUnlock'];
		if ( $unlock && $qty >= $unlock['minQuantity'] ) {
			$base = $base * ( 1 - $unlock['extraPercent'] / 100 );
		}
		$hard    = null !== $cost ? (float) $cost : 0.0;
		$cap     = $rule['maxDiscountPercent'];
		$cap_min = ( null !== $cap && $cap > 0 && $cap < 100 ) ? $list * ( 1 - $cap / 100 ) : 0.0;
		$floor   = (int) ceil( max( $base, $hard, $cap_min, 0 ) );
		return min( $floor, $list );
	}

	/**
	 * The shopper's cart as one thing to negotiate: the items that can be
	 * negotiated, their total price and the sum of their lowest prices. Items
	 * that cannot be negotiated keep their own price and are left out.
	 *
	 * Returns null without a cart, otherwise
	 * [ lines, list, floor, units, excluded, ref, name, rule ]; lines is empty
	 * when nothing in the cart can be negotiated. ref changes whenever an item,
	 * quantity or price changes, so a deal only applies to the cart it was made for.
	 */
	public static function cart_snapshot() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}
		$s        = Settings::get();
		$lines    = array();
		$list     = 0;
		$floor    = 0;
		$units    = 0;
		$excluded = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$qty = isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
			if ( $qty < 1 || empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			// Parts of bundles and composites are priced through their parent item.
			if ( ! empty( $item['bundled_by'] ) || ! empty( $item['composite_parent'] ) ) {
				continue;
			}
			$data    = $item['data']; // The product as priced in this cart.
			$product = wc_get_product( (int) $item['product_id'] );
			if ( ! $product ) {
				++$excluded;
				continue;
			}
			$is_var = ! empty( $item['variation_id'] ) && $data->is_type( 'variation' );
			$r      = $is_var ? self::resolve( $product, $data ) : self::resolve( $data );
			if ( ! $r['ok'] ) {
				++$excluded;
				continue;
			}
			$id      = $is_var ? (int) $item['variation_id'] : (int) $item['product_id'];
			$lines[] = array(
				'id'      => $id,
				'product' => (int) $item['product_id'],
				'qty'     => $qty,
				'unit'    => (int) $r['list'],
			);
			$list  += $r['list'] * $qty;
			$floor += self::unit_floor( $r, $qty ) * $qty;
			$units += $qty;
		}

		$parts = array();
		foreach ( $lines as $l ) {
			$parts[] = $l['product'] . ':' . $l['id'] . ':' . $l['qty'] . ':' . $l['unit'];
		}
		sort( $parts );
		$ref = 'cart-' . substr( hash( 'sha256', implode( '|', $parts ) . '|' . get_woocommerce_currency() ), 0, 16 );

		/* translators: %d: number of items */
		$name = sprintf( _n( 'Your cart (%d item)', 'Your cart (%d items)', $units, 'openhag' ), $units );

		return array(
			'lines'    => $lines,
			'list'     => $list,
			'floor'    => $floor,
			'units'    => $units,
			'excluded' => $excluded,
			'ref'      => $ref,
			'name'     => $name,
			'rule'     => array(
				'id'                 => 'cart',
				'floor'              => array(
					'type'   => 'fixed',
					'amount' => max( 1, $floor ),
				),
				'style'              => in_array( $s['style'], array( 'firm', 'balanced', 'generous' ), true ) ? $s['style'] : 'balanced',
				'maxRounds'          => (int) $s['max_rounds'],
				'quantityUnlock'     => null,
				'maxDiscountPercent' => null,
				'validityMinutes'    => (int) $s['validity'],
			),
		);
	}

	/** True when the cart has something to negotiate and room to move on price. */
	public static function cart_negotiable( $snap ) {
		return is_array( $snap ) && ! empty( $snap['lines'] ) && $snap['floor'] < $snap['list'];
	}

	/**
	 * The product as a shopper would say it: "IIM Rohtak Varsity Jacket (Black, M)"
	 * rather than the full SEO title with entities and the variation glued on.
	 */
	public static function display_name( $product, $variation = null ) {
		$name = html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' );
		$name = trim( preg_replace( '/\s+/u', ' ', $name ) );
		$cut = null;
		// Keep at least 12 characters, and never search past the end (PHP 8 throws).
		$seps = mb_strlen( $name ) > 12 ? array( ' | ', ' – ', ' — ', ' - ' ) : array();
		foreach ( $seps as $sep ) {
			$at = mb_strpos( $name, $sep, 12 );
			if ( false !== $at && ( null === $cut || $at < $cut ) ) {
				$cut = $at;
			}
		}
		if ( null !== $cut ) {
			$name = trim( mb_substr( $name, 0, $cut ) );
		}
		if ( $variation ) {
			$options = html_entity_decode( wp_strip_all_tags( wc_get_formatted_variation( $variation, true, false, false ) ), ENT_QUOTES, 'UTF-8' );
			if ( '' !== trim( $options ) ) {
				$name .= ' (' . trim( $options ) . ')';
			}
		}
		return mb_substr( $name, 0, 80 );
	}

	/** True if the product, or any of its variations, can be negotiated. */
	public static function product_available( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			foreach ( array_slice( $product->get_children(), 0, 60 ) as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v && self::resolve( $product, $v )['ok'] ) {
					return true;
				}
			}
			return false;
		}
		return self::resolve( $product )['ok'];
	}

	/** Human label for a rule source ("store", "category:12", "product", "variation"). */
	public static function source_label( $source ) {
		if ( 0 === strpos( $source, 'category:' ) ) {
			$term = get_term( (int) substr( $source, 9 ), 'product_cat' );
			/* translators: %s: category name */
			return $term && ! is_wp_error( $term ) ? sprintf( __( 'Category: %s', 'openhag' ), $term->name ) : __( 'Category', 'openhag' );
		}
		$labels = array(
			'store'     => __( 'Store default', 'openhag' ),
			'product'   => __( 'Product rule', 'openhag' ),
			'variation' => __( 'Variation lowest price', 'openhag' ),
		);
		return $labels[ $source ] ?? $source;
	}
}
