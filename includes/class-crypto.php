<?php
/**
 * Locks a product's price and pricing rule into a token the shopper's browser
 * can carry but not read or change (AES-256-GCM, key derived from the store
 * secret, bound to the store's domain).
 *
 * @package OpenHag
 */

namespace OpenHag;

defined( 'ABSPATH' ) || exit;

class Crypto {
	public static function seal( array $payload, $secret, $store ) {
		$key  = hash_hmac( 'sha256', 'ctx-key:v1', $secret, true );
		$iv   = random_bytes( 12 );
		$tag  = '';
		$json = wp_json_encode( $payload );
		$ct   = openssl_encrypt( $json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $store, 16 );
		if ( false === $ct ) {
			return null;
		}
		return rtrim( strtr( base64_encode( $iv . $ct . $tag ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
