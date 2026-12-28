<?php
/**
 * File: includes/Core/LicenceKeys.php
 * Version: 0.1.16
 * Description: The licence keys a store keeps, in both editions: the key of a Gorilla Search plan, which connects the
 *              site to the search service. The free edition activates no license and checks none to unlock code; the
 *              rows an earlier version or Gorilla Search Pro left (the earlier plain-text option, the answers about
 *              new versions Pro kept, WordPress's own list of plugin versions) it only cleans up. One comparison of two keys, the
 *              licence kept after a disconnect (encrypted with the site's salts, autoload off) so connecting again
 *              needs nothing pasted, "Forget licence", the earlier version's plain-text option deleted once a
 *              connection holds the licence encrypted, and the wp-config.php constant. The option names live here, so
 *              activation and uninstall name every row from one place. A value sealed with the key as it was once
 *              made (a plugin's `salt` filter) is opened and sealed again with the key in use (unseal()). Nothing here makes
 *              a request.
 *              The license hooks do not hand the key to every listener: a hook is given a license's fingerprint(),
 *              and the licenses of the connections a connect or a Disconnect is about are held for that request only
 *              (hold()), so the module that acts on them reads them back (held()). This is hygiene against callbacks
 *              that record hook arguments, not a boundary against code running on the site, which can read the stored
 *              connection itself.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The licence keys kept on the site.
 */
final class LicenceKeys {

	/** The earlier version's licence option, in plain text (the network option on multisite). */
	const EARLIER_OPTION = 'gorilla_search_edd_license_key';

	/** The licence kept after a disconnect, for updates: encrypted (Crypto), autoload off. */
	const KEPT = 'gorilla_search_kept_licence';

	/** The context the kept licence is encrypted with. */
	const KEPT_CONTEXT = 'kept_licence';

	/**
	 * The prefix of the rows Gorilla Search Pro keeps about its new versions (their download addresses carry the
	 * license): deleted by forget_update_cache().
	 */
	const CACHE_PREFIX = 'gorilla_search_edd_';

	/** The earlier version's license status (the network option on multisite), named for the uninstall only. */
	const EARLIER_STATUS = self::CACHE_PREFIX . 'license_status';

	/**
	 * Gorilla Search Pro's record of this site's license activation: 'valid' (activated), one of REASONS (not
	 * activated, and why), or '' (never asked, or no own license). The free edition only empties it.
	 */
	const ACTIVATION = 'gorilla_search_licence_activation';

	/**
	 * Whether two licence keys are the same key: the store's keys are hex, and a form takes either case (a key pasted in
	 * another case is the same licence, never given back as another).
	 *
	 * @param string $a A licence key.
	 * @param string $b Another.
	 * @return bool
	 */
	public static function same_licence( $a, $b ) {
		$a = strtolower( trim( (string) $a ) );
		return '' !== $a && hash_equals( $a, strtolower( trim( (string) $b ) ) );
	}

	/**
	 * The licenses a connect or a Disconnect in this request is about (held()): fingerprint => license, as stored.
	 *
	 * @var array<string,string>
	 */
	private static $held = array();

	/**
	 * What a hook is given in place of a license: 'fp_' and the first 32 characters of an HMAC-SHA256 of the key as
	 * stored, keyed with this site's auth salt, so sites sharing a license do not share a fingerprint and a
	 * fingerprint never looks like a key; '' for none. The key cannot be read back from it. On one site the same key
	 * gives the same fingerprint, so a hook can tell two connections' licenses apart; same_licence() compares the
	 * keys themselves.
	 *
	 * @param string $licence A license key.
	 * @return string
	 */
	public static function fingerprint( $licence ) {
		$licence = trim( (string) $licence );
		return '' === $licence ? '' : 'fp_' . substr( hash_hmac( 'sha256', $licence, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Holds a license for the rest of this request, while the hooks of a connect or a Disconnect run; returns its
	 * fingerprint, which those hooks are given.
	 *
	 * @param string $licence A license key.
	 * @return string
	 */
	public static function hold( $licence ) {
		$fingerprint = self::fingerprint( $licence );
		if ( '' !== $fingerprint ) {
			self::$held[ $fingerprint ] = (string) $licence;
		}
		return $fingerprint;
	}

	/**
	 * The hooks of a connect or a Disconnect have run, or one of their callbacks threw: nothing is held any more.
	 */
	public static function let_go() {
		self::$held = array();
	}

	/**
	 * The license held with this fingerprint while the hooks of a connect or a Disconnect run, for the module that acts
	 * on it within this request; '' for an unknown fingerprint, or once let go.
	 *
	 * @param string $fingerprint What the hook was given.
	 * @return string
	 */
	public static function held( $fingerprint ) {
		$fingerprint = (string) $fingerprint;
		return '' !== $fingerprint && isset( self::$held[ $fingerprint ] ) ? self::$held[ $fingerprint ] : '';
	}

	/**
	 * The license with this fingerprint among those that can serve updates (the wp-config.php constant, the
	 * connection's, the earlier version's), or '': how the shared screens read the license a module says serves
	 * updates (gorilla_search_updates_licence answers its fingerprint).
	 *
	 * @param string $fingerprint A fingerprint().
	 * @return string
	 */
	public static function updates_licence( $fingerprint ) {
		$fingerprint = (string) $fingerprint;
		if ( '' === $fingerprint ) {
			return '';
		}
		foreach ( array( self::constant_licence(), Connection::licence_key(), self::earlier_licence() ) as $licence ) {
			if ( hash_equals( self::fingerprint( $licence ), $fingerprint ) ) {
				return (string) $licence;
			}
		}
		return '';
	}

	/**
	 * The licence that serves updates without a connection: the wp-config.php constant, or the earlier version's
	 * option; '' when updates stop with the connection.
	 *
	 * @return string
	 */
	public static function licence_without_connection() {
		$constant = self::constant_licence();
		return '' !== $constant ? $constant : self::earlier_licence();
	}

	/**
	 * The licence a connect form left empty connects with: the one kept after a disconnect, while nothing is connected;
	 * otherwise ''.
	 *
	 * @return string
	 */
	public static function reconnect_licence() {
		return Connection::is_connected() ? '' : self::kept_licence();
	}

	/**
	 * GORILLA_SEARCH_LICENSE_KEY from wp-config.php, or ''.
	 *
	 * @return string
	 */
	public static function constant_licence() {
		return defined( 'GORILLA_SEARCH_LICENSE_KEY' ) && is_string( GORILLA_SEARCH_LICENSE_KEY ) ? trim( GORILLA_SEARCH_LICENSE_KEY ) : '';
	}

	/**
	 * The earlier version's licence option (the network option on multisite), or ''.
	 *
	 * @return string
	 */
	public static function earlier_licence() {
		$earlier = is_multisite() ? get_site_option( self::EARLIER_OPTION, '' ) : get_option( self::EARLIER_OPTION, '' );
		return is_string( $earlier ) ? trim( $earlier ) : '';
	}

	/**
	 * Deletes the earlier version's plain-text licence once a stored connection (of any source) holds a licence
	 * encrypted: the site's option, and on multisite the network's only when it is
	 * that same licence (another one may serve the network's other sites). Nothing writes it again.
	 *
	 * @param string $licence The licence now stored encrypted.
	 */
	public static function forget_earlier_licence( $licence ) {
		$licence = trim( (string) $licence );
		if ( '' === $licence ) {
			return;
		}
		if ( false !== get_option( self::EARLIER_OPTION, false ) ) {
			delete_option( self::EARLIER_OPTION );
		}
		if ( ! is_multisite() ) {
			return;
		}
		$network = get_site_option( self::EARLIER_OPTION, false );
		if ( is_string( $network ) && self::same_licence( $licence, $network ) ) {
			delete_site_option( self::EARLIER_OPTION );
		}
	}

	/**
	 * Keeps a disconnected connection's licence, so connecting again needs nothing pasted: encrypted
	 * with the site's salts, so a copy of the database with other salts reads none; autoload off. The row exists from
	 * activation (Activation::add_rows()), so a stale notoptions mark cannot hide it.
	 *
	 * @param string $licence The licence the connection held.
	 */
	public static function keep_licence( $licence ) {
		$licence = trim( (string) $licence );
		if ( '' === $licence ) {
			return;
		}
		$sealed = Crypto::encrypt( $licence, self::KEPT_CONTEXT );
		if ( null === $sealed ) {
			// No key yet (before pluggable functions load): the licence kept before stays.
			return;
		}
		update_option( self::KEPT, $sealed, false );
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::KEPT, false );
		}
	}

	/**
	 * The licence kept after a disconnect, or '' (none, or unreadable with this site's secrets). One sealed with the key
	 * as it was once made is sealed again with the key in use, written only while the row still holds what was read.
	 *
	 * @return string
	 */
	public static function kept_licence() {
		$raw                   = get_option( self::KEPT, '' );
		list( $plain, $again ) = self::unseal( $raw, self::KEPT_CONTEXT );
		if ( null !== $again && Options::fresh( self::KEPT, '' ) === $raw ) {
			update_option( self::KEPT, $again, false );
		}
		return null === $plain ? '' : trim( $plain );
	}

	/**
	 * Opens a value sealed with Crypto: with the key in use, or else with the key as it was once made (a `salt` filter
	 * changed wp_salt()'s answer), and then also answers it sealed again with the key in use, for the caller to store
	 * while its row still holds what it read.
	 *
	 * @param mixed  $sealed  What Crypto::encrypt() returned.
	 * @param string $context The context it was sealed with.
	 * @return array{0:string|null,1:string|null} The plain value (null when no key opens it), and the value sealed again
	 *                                            (null when the key in use opened it, or no key can be made).
	 */
	public static function unseal( $sealed, $context ) {
		$plain = Crypto::decrypt( $sealed, $context );
		if ( null !== $plain ) {
			return array( $plain, null );
		}
		$plain = Crypto::decrypt_old( $sealed, $context );
		return null === $plain ? array( null, null ) : array( $plain, Crypto::encrypt( $plain, $context ) );
	}

	/**
	 * Whether a kept licence exists and no connection holds a licence: Help then offers "Forget licence" (also while the
	 * wp-config constant serves updates in Pro, so the kept copy can always be removed from the screens).
	 *
	 * @return bool
	 */
	public static function kept_in_use() {
		return '' === Connection::licence_key() && '' !== self::kept_licence();
	}

	/**
	 * Empties the kept licence: "Forget licence" ($now = ''), or a connection now holds a licence ($now: the one source).
	 * The update caches go too, unless the connection holds the same licence (a reconnect with the same key keeps them).
	 *
	 * @param string $now The licence a connection holds now, or ''.
	 */
	public static function forget_kept_licence( $now = '' ) {
		$raw = get_option( self::KEPT, '' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return;
		}
		list( $plain ) = self::unseal( $raw, self::KEPT_CONTEXT );
		$kept          = null === $plain ? '' : trim( $plain );
		update_option( self::KEPT, '', false );
		if ( ! self::same_licence( $now, $kept ) ) {
			self::forget_update_cache();
		}
	}

	/**
	 * Deletes the rows Gorilla Search Pro kept about its new versions (CACHE_PREFIX), whose download addresses carry
	 * the license: whatever version or license wrote them, but the earlier version's license option, so leaving Pro or
	 * "Forget license" never leaves the license readable in a stored address. Then WordPress's own plugin caches are
	 * cleared with its core function, its list of plugin versions included, which can hold such an address: WordPress
	 * builds it again at its next check.
	 */
	public static function forget_update_cache() {
		global $wpdb;
		// Found by their start, not by a list: each name carries an md5 of the license or the address that wrote it (any
		// license, any version), and WordPress has no function that lists options by name.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the names only, to delete them through the options API; each carries an md5 of a license or address, so no list can name them.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::CACHE_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			if ( self::EARLIER_OPTION !== $name ) {
				delete_option( (string) $name );
			}
		}
		gorilla_search_admin_api( 'plugin' );
		wp_clean_plugins_cache( true );
	}
}
