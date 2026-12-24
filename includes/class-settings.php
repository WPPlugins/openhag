<?php
/**
 * Store-wide settings and the store default rule.
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Settings {
	const OPTION = 'openhag_settings';

	/** Defaults: off and in test mode until the merchant switches it on. */
	public static function defaults() {
		return array(
			'enabled'      => false,
			'test_mode'    => true,
			'floor_type'   => 'percent_off',
			'floor_value'  => 10,
			'style'        => 'balanced',
			'max_rounds'   => 4,
			'cap'          => 30,
			'validity'     => 30,
			'include_sale' => true,
			'min_stock'    => 0,
			'who'          => 'all',
			'placement'    => 'product',
			'unlock_qty'   => 0,
			'unlock_pct'   => 0,
			'label'        => '',
			'credit'       => false,
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/** Cleans submitted values; out-of-range numbers fall back to safe limits. */
	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array();

		$out['enabled']      = ! empty( $in['enabled'] );
		$out['test_mode']    = ! empty( $in['test_mode'] );
		$out['include_sale'] = ! empty( $in['include_sale'] );
		$out['floor_type']   = in_array( $in['floor_type'] ?? '', array( 'percent_off', 'cost_plus' ), true ) ? $in['floor_type'] : $d['floor_type'];
		$out['floor_value']  = self::num( $in['floor_value'] ?? null, 'cost_plus' === $out['floor_type'] ? 0 : 0.5, 'cost_plus' === $out['floor_type'] ? 500 : 90, $d['floor_value'] );
		$out['style']        = in_array( $in['style'] ?? '', array( 'firm', 'balanced', 'generous' ), true ) ? $in['style'] : $d['style'];
		$out['max_rounds']   = (int) self::num( $in['max_rounds'] ?? null, 1, 8, $d['max_rounds'] );
		$out['cap']          = self::num( $in['cap'] ?? null, 1, 90, $d['cap'] );
		$out['validity']     = (int) self::num( $in['validity'] ?? null, 5, 1440, $d['validity'] );
		$out['min_stock']    = (int) self::num( $in['min_stock'] ?? null, 0, 100000, 0 );
		$out['who']          = in_array( $in['who'] ?? '', array( 'all', 'logged_in' ), true ) ? $in['who'] : 'all';
		$out['placement']    = in_array( $in['placement'] ?? '', array( 'product', 'cart', 'both' ), true ) ? $in['placement'] : 'product';
		$out['unlock_qty']   = (int) self::num( $in['unlock_qty'] ?? null, 0, 99, 0 );
		$out['unlock_pct']   = self::num( $in['unlock_pct'] ?? null, 0, 50, 0 );
		$out['label']        = sanitize_text_field( (string) ( $in['label'] ?? '' ) );
		$out['credit']       = ! empty( $in['credit'] );
		if ( $out['unlock_qty'] < 2 ) {
			$out['unlock_qty'] = 0;
		}
		return $out;
	}

	public static function num( $v, $min, $max, $fallback ) {
		if ( ! is_numeric( $v ) ) {
			return $fallback;
		}
		$n = (float) $v;
		return ( $n < $min || $n > $max ) ? $fallback : $n;
	}

	/** True when shoppers (or, in test mode, store managers) should see the chat. */
	public static function visible_to_current_user() {
		$s = self::get();
		if ( ! $s['enabled'] ) {
			return false;
		}
		if ( $s['test_mode'] && ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		if ( 'logged_in' === $s['who'] && ! is_user_logged_in() ) {
			return false;
		}
		return true;
	}
}
