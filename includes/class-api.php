<?php
/**
 * Calls to the negotiation service (server to server).
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Api {
	const STORE_OPTION = 'openhag_store';

	public static function base() {
		return untrailingslashit( OPENHAG_API_BASE );
	}

	/** The connected store: [ 'store' => 'junoix.com', 'secret' => '...', 'connected' => time ] or null. */
	public static function store() {
		$s = get_option( self::STORE_OPTION );
		return ( is_array( $s ) && ! empty( $s['secret'] ) && ! empty( $s['store'] ) ) ? $s : null;
	}

	public static function connected() {
		return null !== self::store();
	}

	/**
	 * Connects this site, with the grant the merchant approved on the OpenHag
	 * website. The service also fetches a one-time code from this site (REST
	 * route connect-check) to confirm we control the domain, then returns the
	 * store's secret key. The key stays on this server and is never shown.
	 *
	 * @param string $grant Signed grant from the OpenHag website (10 minutes).
	 * @param string $state The one-time state this admin was given.
	 */
	public static function connect( $grant, $state ) {
		$nonce = wp_generate_password( 32, false, false );
		set_transient( 'openhag_connect_nonce', $nonce, 10 * MINUTE_IN_SECONDS );
		$res = wp_remote_post(
			self::base() . '/api/v1/stores/connect',
			array(
				'timeout' => 25,
				'headers' => array( 'content-type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'site'  => home_url( '/' ),
						'nonce' => $nonce,
						'route' => Rest::NS,
						'grant' => $grant,
						'state' => $state,
					)
				),
			)
		);
		delete_transient( 'openhag_connect_nonce' );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'openhag_connect', $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || empty( $body['secret'] ) || empty( $body['store'] ) ) {
			$msg = is_array( $body ) && ! empty( $body['error'] ) ? $body['error'] : __( 'The service did not accept the connection.', 'openhag' );
			return new \WP_Error( 'openhag_connect', $msg );
		}
		update_option(
			self::STORE_OPTION,
			array(
				'store'     => sanitize_text_field( $body['store'] ),
				'secret'    => sanitize_text_field( $body['secret'] ),
				'connected' => time(),
			),
			false
		);
		delete_transient( self::STATUS_CACHE );
		return true;
	}

	public static function disconnect() {
		delete_option( self::STORE_OPTION );
		delete_transient( self::STATUS_CACHE );
	}

	const STATUS_CACHE = 'openhag_status';

	/**
	 * The store's plan and this month's use, from the service, for the settings
	 * page. Cached for ten minutes (two after a failure). Returns an array, or
	 * null if unknown.
	 *
	 * Every plan limit is applied by the OpenHag service; the plugin only shows
	 * the merchant where they stand.
	 */
	public static function status( $force = false ) {
		$store = self::store();
		if ( ! $store ) {
			return null;
		}
		$cached = get_transient( self::STATUS_CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return ! empty( $cached['plan'] ) ? $cached : null;
		}
		$res  = wp_remote_post(
			self::base() . '/api/v1/stores/status',
			array(
				'timeout' => 8,
				'headers' => array(
					'content-type'       => 'application/json',
					'authorization'      => 'Bearer ' . $store['secret'],
					'x-negotiator-store' => $store['store'],
				),
				'body'    => '{}',
			)
		);
		$body = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		$clean = ( is_array( $body ) && 200 === wp_remote_retrieve_response_code( $res ) ) ? self::clean_status( $body ) : null;
		if ( ! $clean ) {
			set_transient( self::STATUS_CACHE, array(), 2 * MINUTE_IN_SECONDS );
			return null;
		}
		set_transient( self::STATUS_CACHE, $clean, 10 * MINUTE_IN_SECONDS );
		return $clean;
	}

	/**
	 * Keeps only the values the settings page shows, each sanitized and
	 * validated, before the service's answer is cached.
	 *
	 * @param array $body Decoded response from the service.
	 * @return array|null
	 */
	private static function clean_status( array $body ) {
		$plan = isset( $body['plan'] ) && is_array( $body['plan'] ) ? $body['plan'] : array();
		$id   = isset( $plan['id'] ) ? sanitize_key( (string) $plan['id'] ) : '';
		if ( '' === $id ) {
			return null;
		}
		$usage   = isset( $body['usage'] ) && is_array( $body['usage'] ) ? $body['usage'] : array();
		$billing = isset( $body['billing'] ) && is_array( $body['billing'] ) ? $body['billing'] : array();
		$account = isset( $body['account'] ) && is_array( $body['account'] ) ? $body['account'] : array();
		$date    = static function ( $v ) {
			$v = is_string( $v ) ? sanitize_text_field( $v ) : '';
			return ( '' !== $v && false !== strtotime( $v ) ) ? $v : '';
		};
		$url     = static function ( $v ) {
			return is_string( $v ) ? esc_url_raw( $v, array( 'https', 'http' ) ) : '';
		};
		return array(
			'plan'       => array(
				'id'         => $id,
				'name'       => isset( $plan['name'] ) ? sanitize_text_field( (string) $plan['name'] ) : '',
				'chats'      => isset( $plan['chats'] ) ? absint( $plan['chats'] ) : 0,
				'voiceChats' => isset( $plan['voiceChats'] ) ? absint( $plan['voiceChats'] ) : 0,
			),
			'usage'      => array(
				'chats'      => isset( $usage['chats'] ) ? absint( $usage['chats'] ) : 0,
				'voiceChats' => isset( $usage['voiceChats'] ) ? absint( $usage['voiceChats'] ) : 0,
			),
			'metered'    => ! empty( $body['metered'] ),
			'resetsAt'   => $date( $body['resetsAt'] ?? '' ),
			'pricingUrl' => $url( $body['pricingUrl'] ?? '' ),
			'manageUrl'  => $url( $body['manageUrl'] ?? '' ),
			'account'    => array( 'linked' => ! empty( $account['linked'] ) ),
			'billing'    => array(
				'summary'           => isset( $billing['summary'] ) ? sanitize_text_field( (string) $billing['summary'] ) : '',
				'warn'              => ! empty( $billing['warn'] ),
				'active'            => ! empty( $billing['active'] ),
				'interval'          => ( isset( $billing['interval'] ) && 'year' === $billing['interval'] ) ? 'year' : 'month',
				'renewsAt'          => $date( $billing['renewsAt'] ?? '' ),
				'cancelAtPeriodEnd' => ! empty( $billing['cancelAtPeriodEnd'] ),
			),
		);
	}

	/** Checks a deal with the service. Returns the deal array, or WP_Error. */
	public static function verify_deal( $token ) {
		$store = self::store();
		if ( ! $store ) {
			return new \WP_Error( 'openhag_not_connected', __( 'This store is not connected.', 'openhag' ) );
		}
		$res = wp_remote_post(
			self::base() . '/api/v1/deals/verify',
			array(
				'timeout' => 15,
				'headers' => array(
					'content-type'       => 'application/json',
					'authorization'      => 'Bearer ' . $store['secret'],
					'x-negotiator-store' => $store['store'],
				),
				'body'    => wp_json_encode( array( 'dealToken' => $token ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'openhag_verify', __( 'Could not reach the negotiation service.', 'openhag' ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$deal = ( is_array( $body ) && ! empty( $body['valid'] ) && isset( $body['deal'] ) && is_array( $body['deal'] ) ) ? self::clean_deal( $body['deal'] ) : null;
		if ( ! $deal ) {
			return new \WP_Error( 'openhag_invalid_deal', __( 'This deal is not valid or has expired.', 'openhag' ) );
		}
		return $deal;
	}

	/**
	 * Keeps only the fields a deal needs, sanitized and validated, before the
	 * plugin uses them or stores them in a coupon.
	 *
	 * @param array $d Deal from the service.
	 * @return array|null
	 */
	private static function clean_deal( array $d ) {
		$id       = isset( $d['id'] ) ? sanitize_text_field( (string) $d['id'] ) : '';
		$ref      = isset( $d['ref'] ) ? sanitize_text_field( (string) $d['ref'] ) : '';
		$currency = isset( $d['currency'] ) ? strtoupper( sanitize_key( (string) $d['currency'] ) ) : '';
		$unit     = isset( $d['unitPrice'] ) && is_numeric( $d['unitPrice'] ) ? (int) $d['unitPrice'] : -1;
		$qty      = isset( $d['quantity'] ) ? absint( $d['quantity'] ) : 0;
		$expires  = isset( $d['expiresAt'] ) && is_numeric( $d['expiresAt'] ) ? (int) $d['expiresAt'] : 0;
		if ( '' === $id || '' === $ref || ! preg_match( '/^[A-Z]{3}$/', $currency ) || $unit < 0 || $qty < 1 || $expires <= 0 ) {
			return null;
		}
		return array(
			'id'        => $id,
			'ref'       => $ref,
			'currency'  => $currency,
			'unitPrice' => $unit,
			'quantity'  => min( 99, $qty ),
			'expiresAt' => $expires,
		);
	}
}
