<?php
/**
 * File: includes/Core/Crypto.php
 * Version: 0.1.6
 * Description: Encrypts the connection's keys at rest, so a copy of the database without wp-config.php reveals no
 *              key. libsodium XChaCha20-Poly1305 (PHP 7.2+, polyfilled by WordPress) with a key derived from
 *              wp-config.php's own AUTH and SECURE_AUTH keys and salts, read as the constants they are, so a plugin
 *              that changes wp_salt()'s answer on a schedule (the `salt` filter) never makes a stored key
 *              unreadable. Where one of those constants is missing, empty, WordPress's default phrase or shared by
 *              two of them, WordPress itself does not use it, and the key comes from wp_salt()'s answer instead
 *              (salts it keeps in the database, which protect nothing against a copy of it, and the filter's word
 *              on them). decrypt_old() opens what was sealed with wp_salt()'s answer on a site whose constants are
 *              sound, so its owner can seal it again. The caller binds each secret to its context (which field,
 *              which server): a database write that moves a key to another field or points the connection at
 *              another server makes the key stop decrypting instead of sending it there. When the secrets
 *              themselves change, stored keys stop decrypting and the store connects again. Output: "gs1:" and
 *              base64 of nonce plus ciphertext.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Symmetric encryption of secrets kept in the database.
 */
final class Crypto {

	const PREFIX = 'gs1:';

	/**
	 * Encrypts a secret.
	 *
	 * @param string $plain   The secret.
	 * @param string $context What the secret belongs to (authenticated, not secret).
	 * @return string|null Null before WordPress's pluggable functions load (no key then; nothing is stored).
	 */
	public static function encrypt( $plain, $context = '' ) {
		$keys = self::keys();
		if ( null === $keys ) {
			return null;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$box   = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( (string) $plain, (string) $context, $nonce, $keys[0] );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored as text.
	}

	/**
	 * Decrypts a secret, or null when it is not ours, was changed, or the site's secrets changed.
	 *
	 * @param mixed  $stored  What encrypt() returned.
	 * @param string $context The context it was encrypted with.
	 * @return string|null
	 */
	public static function decrypt( $stored, $context = '' ) {
		$keys = self::keys();
		return null === $keys ? null : self::open( $stored, $context, $keys[0] );
	}

	/**
	 * Decrypts a secret sealed with the key as it was once made: from wp_salt()'s answer, `salt` filter included. Null
	 * when that is the key in use (no filter changes the answer, or wp-config.php's constants are not sound and the
	 * key still follows it) or when it does not open the secret. For the one read that seals such a secret again
	 * with encrypt().
	 *
	 * @param mixed  $stored  What encrypt() once returned.
	 * @param string $context The context it was encrypted with.
	 * @return string|null
	 */
	public static function decrypt_old( $stored, $context = '' ) {
		$keys = self::keys();
		return null === $keys || $keys[0] === $keys[1] ? null : self::open( $stored, $context, $keys[1] );
	}

	/**
	 * Opens a sealed secret with a key.
	 *
	 * @param mixed  $stored  What encrypt() returned.
	 * @param string $context The context it was encrypted with.
	 * @param string $key     The 32-byte key.
	 * @return string|null
	 */
	private static function open( $stored, $context, $key ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext stored as text.
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
				substr( $raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ),
				(string) $context,
				substr( $raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ),
				$key
			);
		} catch ( \Exception $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * Whether the key can be made: null until wp_salt() is found (pluggable functions loaded); tests set it.
	 *
	 * @var bool|null
	 */
	private static $salts_ready = null;

	/**
	 * Whether wp_salt() is there to make the key from.
	 *
	 * @return bool
	 */
	private static function salts_ready() {
		if ( null === self::$salts_ready && function_exists( 'wp_salt' ) ) {
			// Kept once there: pluggable functions never unload. Not kept while missing, since they load later.
			self::$salts_ready = true;
		}
		return (bool) self::$salts_ready;
	}

	/**
	 * The two 32-byte keys, or null before pluggable functions load (no key at all then, never other material that
	 * would make a key no later request can read): the key in use, and the key as it was once made, from wp_salt()'s
	 * answer. They are the same key where wp-config.php's constants are not sound (constants()).
	 *
	 * @return array{0:string,1:string}|null
	 */
	private static function keys() {
		if ( ! self::salts_ready() ) {
			return null;
		}
		$answered = self::derive( wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) );
		$own      = self::constants();
		return array( null === $own ? $answered : self::derive( $own ), $answered );
	}

	/**
	 * The AUTH and SECURE_AUTH keys and salts of wp-config.php as one text, exactly what wp_salt() builds from them
	 * before its filter; null when one of the four is missing, empty, WordPress's default phrase or a value two of
	 * WordPress's key and salt constants share. WordPress does not use such a constant either: it takes a salt it
	 * generated and keeps in the database, and a key made from that could be computed from a copy of the database
	 * alone, so nothing kept under wp_salt()'s answer is moved to it.
	 *
	 * @return string|null
	 */
	private static function constants() {
		$seen = array();
		$weak = array( 'put your unique phrase here' => true );
		foreach ( array( 'AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE', 'SECRET' ) as $first ) {
			foreach ( array( 'KEY', 'SALT' ) as $second ) {
				$value = defined( $first . '_' . $second ) ? constant( $first . '_' . $second ) : null;
				if ( ! is_string( $value ) ) {
					continue;
				}
				if ( isset( $seen[ $value ] ) ) {
					$weak[ $value ] = true;
				}
				$seen[ $value ] = true;
			}
		}
		$own = array();
		foreach ( array( 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT' ) as $name ) {
			$value = defined( $name ) ? constant( $name ) : '';
			if ( ! is_string( $value ) || empty( $value ) || isset( $weak[ $value ] ) ) {
				return null;
			}
			$own[] = $value;
		}
		return $own[0] . $own[1] . '|' . $own[2] . $own[3];
	}

	/**
	 * A 32-byte key from the site's secrets.
	 *
	 * @param string $material The secrets.
	 * @return string
	 */
	private static function derive( $material ) {
		return hash_hkdf( 'sha256', $material, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'gorilla-search-keys' );
	}
}
