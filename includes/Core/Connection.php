<?php
/**
 * File: includes/Core/Connection.php
 * Version: 0.1.22
 * Description: The store's connection to its search server: where it is, the name prefix, the keys and, for
 *              hosted plans, the store and plan. A stop is not part of it: the licence code keeps it in its own
 *              option (Licence::stop_reason()), so no writer of the connection can undo one; get() is null while a
 *              stop applies to the stored place, so search is WordPress's and nothing more is written to the node
 *              with its keys, and stored() reads the connection regardless. One option, never autoloaded, with every
 *              key encrypted (Crypto).
 *              The rest of the plugin reads the connection here and nowhere else; public_view() is what a screen
 *              may show (never a key). A connection whose keys no longer decrypt, or that was made on another
 *              address (a copy of the site, such as staging), counts as not connected: a copy never writes to the
 *              live index. The site's address is the home option's host and path as stored (home()), whatever
 *              the scheme and whatever a filter makes of it for one request, so a language folder or an http
 *              against https difference is never a copy. site_url is the address a store was connected on, as
 *              the service was sent it: it is kept as it is for as long as the store is (every later call for the
 *              store sends it), and home() is taken only for a new connect or a copy's move. Keys only the key as
 *              it was once made opens are sealed again on the first read (reseal()). The connection and the stop keep their rows while the plugin
 *              is active (empty means none; clear() writes the empty value), so a stale notoptions list cannot
 *              hide them; they are read with get_option(), and fresh() and stop_reason( ..., true ) read past this
 *              request's copy (Options::fresh()) where another request may have written meanwhile.
 *              An own server reads no stop.
 *              store_token, the token that runs a store on the Gorilla Search service, is kept
 *              encrypted like the keys (bound to its field); a token that no longer decrypts makes the connection
 *              unreadable (not connected: the next connect is a fresh start). Never in public_view(). save() does not
 *              handle the kept licence (Licence::forget_plain_licence() does).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The stored connection.
 */
final class Connection {

	const OPTION = 'gorilla_search_connection';

	/** Fields kept encrypted. */
	const SECRETS = array( 'admin_key', 'search_key', 'licence_key', 'store_token' );

	/** The only shape a store token may have: exactly 43 characters of base64url. */
	const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

	/** Every field, with its default. */
	const FIELDS = array(
		'source'            => '',
		'host'              => '',
		'port'              => 443,
		'protocol'          => 'https',
		'search_host'       => '',
		'prefix'            => '',
		'admin_key'         => '',
		'search_key'        => '',
		'search_key_id'     => 0,
		'scoped_key'        => '',
		'licence_key'       => '',
		'store_id'          => '',
		'store_token'       => '',
		'limits'            => array(),
		'typesense_version' => '',
		'connected_at'      => 0,
		'site_url'          => '',
		'node'              => '',
	);

	/** The fields that make a place: a connection to the same place keeps its index, and a stop applies to it. */
	const PLACE = array( 'source', 'protocol', 'host', 'port', 'prefix', 'store_id' );

	/**
	 * The stop option: [ reason, place ], absent when there is no stop; written only by Core\Licence, through the
	 * options API, not autoloaded.
	 */
	const STOP = 'gorilla_search_licence_stop';

	/** The stop for keys that cannot be used while the old ones are retired. */
	const RECONNECT = 'reconnect';

	/**
	 * The service's refusals of a status call that stop the store, among them the ends after the 7
	 * days of site_removed (site_gone), licence_unknown (licence_gone) and licence_elsewhere (site_not_allowed).
	 */
	const SERVICE_STOPS = array( 'licence_ended', 'no_search_plan', 'store_unknown', 'site_gone', 'licence_gone', 'site_not_allowed' );

	/** Every reason a store may be stopped for: the one list (Core\Licence uses it); any other is no stop. */
	const STOP_REASONS = array( ...self::SERVICE_STOPS, self::RECONNECT );

	/**
	 * The connection search and the index use, with its keys decrypted: null when there is none, its keys no longer
	 * decrypt, or a stop applies to it (its keys are gone or about to go). A stopped store
	 * searches with WordPress at once and writes nothing to the node.
	 *
	 * @return array|null
	 */
	public static function get() {
		$connection = self::stored();
		return null === $connection || '' !== self::stop_reason( $connection ) ? null : $connection;
	}

	/**
	 * Why $connection's place is stopped: the reason in the stop option (written only by Core\Licence) when its place
	 * is $connection's, else ''. Read here directly, so get() needs nothing from the licence code.
	 *
	 * @param array $connection A connection.
	 * @param bool  $fresh      Read the stop past this request's copy (another request may have written it while
	 *                          this one waited: the licence code's compare points).
	 * @return string
	 */
	public static function stop_reason( array $connection, $fresh = false ) {
		$stop = self::stop_of( $connection, $fresh );
		return null === $stop ? '' : $stop['reason'];
	}

	/**
	 * The stop that applies to $connection's place, decoded (stop_row()), or null: one read gives the reason and the
	 * handover mark together.
	 *
	 * @param array $connection A connection.
	 * @param bool  $fresh      Read the stop past this request's copy.
	 * @return array{reason:string,place:array,handover:bool,at:int}|null
	 */
	public static function stop_of( array $connection, $fresh = false ) {
		if ( ! isset( $connection['source'] ) || 'hosted' !== $connection['source'] ) {
			// Only the licence code stops a store, and only a hosted one: an own server reads no stop (one
			// SELECT saved on every request without a persistent object cache).
			return null;
		}
		$stop = self::stop_row( self::stop_raw( $fresh ) );
		return null !== $stop && self::same_place( $stop['place'], self::place( $connection ) ) ? $stop : null;
	}

	/**
	 * The stop option's value as stored ('' or false when there is none).
	 *
	 * @phpstan-impure
	 * @param bool $fresh Read past this request's copy (Options::fresh()).
	 * @return mixed
	 */
	public static function stop_raw( $fresh = false ) {
		return $fresh ? Options::fresh( self::STOP, false ) : get_option( self::STOP, false );
	}

	/**
	 * The stop option's value decoded: [ reason, place, handover, at ] for a known reason, else null (no stop).
	 *
	 * @param mixed $raw The option's value (an array, or a JSON string from an earlier build).
	 * @return array{reason:string,place:array,handover:bool,at:int}|null
	 */
	public static function stop_row( $raw ) {
		// An array as stored; a JSON string as an earlier build stored it.
		$stop = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $stop ) || ! isset( $stop['reason'], $stop['place'] ) || ! is_array( $stop['place'] ) || ! in_array( $stop['reason'], self::STOP_REASONS, true ) ) {
			return null;
		}
		return array(
			'reason'   => (string) $stop['reason'],
			'place'    => $stop['place'],
			// A reconnect stop written because a key handover never worked: the daily check's unchanged
			// answer lifts it. Never set on any other stop.
			'handover' => self::RECONNECT === $stop['reason'] && ! empty( $stop['handover'] ),
			// When the stop was written (0 for a row written before this was kept).
			'at'       => isset( $stop['at'] ) ? max( 0, (int) $stop['at'] ) : 0,
		);
	}

	/**
	 * The stored connection whether a stop applies to it or not, with its keys decrypted, or null when there is none
	 * or its keys no longer decrypt. Only the licence, connect and disconnect code, the status page, ControlPlane,
	 * uninstall and WP-CLI's messages read it this way; everything that searches or writes the index uses get().
	 *
	 * @return array|null
	 */
	public static function stored() {
		return self::remembered( get_option( self::OPTION, array() ) );
	}

	/**
	 * The connection as stored now, read past this request's copy (another request may have written it meanwhile;
	 * the licence code's and the scoped key's compare and swap).
	 *
	 * @phpstan-impure
	 * @return array|null
	 */
	public static function fresh() {
		return self::remembered( Options::fresh( self::OPTION, array() ) );
	}

	/**
	 * The stored value read into a connection, once per stored value per request: a page asks often, the keys are
	 * derived and decrypted once.
	 *
	 * @param mixed $stored The option's value.
	 * @return array|null
	 */
	private static function remembered( $stored ) {
		static $memo = array();
		$key         = md5( (string) wp_json_encode( $stored ) . '|' . self::home() );
		if ( ! array_key_exists( $key, $memo ) ) {
			// One read per stored value per request: a page asks often, the keys are derived and decrypted once. A few
			// values kept, so the stored row and a copy's view of it (copied()) do not push each other out; the
			// oldest goes past four.
			$memo[ $key ] = self::read( $stored );
			if ( count( $memo ) > 4 ) {
				array_shift( $memo );
			}
		}
		return $memo[ $key ];
	}

	/**
	 * Decrypts a stored connection.
	 *
	 * @param mixed $stored The option's value.
	 * @return array|null
	 */
	private static function read( $stored ) {
		if ( ! is_array( $stored ) || empty( $stored['host'] ) ) {
			return null;
		}
		$connection = array_merge( self::FIELDS, array_intersect_key( $stored, self::FIELDS ) );
		if ( self::site_moved( $connection ) ) {
			return null;
		}
		$old = false;
		foreach ( self::SECRETS as $field ) {
			if ( '' === (string) $connection[ $field ] ) {
				continue;
			}
			$context = self::context( $connection, $field );
			$plain   = Crypto::decrypt( (string) $connection[ $field ], $context );
			if ( null === $plain ) {
				$plain = Crypto::decrypt_old( (string) $connection[ $field ], $context );
				$old   = $old || null !== $plain;
			}
			if ( null === $plain ) {
				return null;
			}
			$connection[ $field ] = $plain;
		}
		if ( '' === $connection['admin_key'] ) {
			return null;
		}
		if ( $old ) {
			self::reseal();
		}
		return $connection;
	}

	/**
	 * Seals the stored connection's keys again with the key in use, where only the key as it was once made opens them
	 * (Crypto::decrypt_old()): one write, after which a `salt` filter that changes its answer no longer makes the
	 * connection unreadable. The row as stored now is the one rewritten, and only its sealed fields, and only when
	 * every one of them opens: a copy's view of the row (copied()) is never what is written, and a copy stays a copy.
	 * The row is read again just before the write and written only while it is still the row that was sealed again:
	 * a connect or disconnect another request stored meanwhile stays.
	 */
	private static function reseal() {
		$row = Options::fresh( self::OPTION, array() );
		if ( ! is_array( $row ) || empty( $row['host'] ) ) {
			return;
		}
		$read    = $row;
		$fields  = array_merge( self::FIELDS, $row );
		$changed = false;
		foreach ( self::SECRETS as $field ) {
			if ( ! is_string( $fields[ $field ] ) || '' === $fields[ $field ] ) {
				continue;
			}
			$context = self::context( $fields, $field );
			if ( null !== Crypto::decrypt( $fields[ $field ], $context ) ) {
				continue;
			}
			$plain  = Crypto::decrypt_old( $fields[ $field ], $context );
			$sealed = null === $plain ? null : Crypto::encrypt( $plain, $context );
			if ( null === $sealed ) {
				return;
			}
			$row[ $field ] = $sealed;
			$changed       = true;
		}
		if ( $changed && Options::fresh( self::OPTION, array() ) === $read ) {
			update_option( self::OPTION, $row, false );
		}
	}

	/**
	 * The hosted connection a copy of the site carries (made on another address, its keys still decrypting), or null.
	 * Read only for the owner's Connect on this copy: its licence and store token let the
	 * service move the store here when the old address no longer uses it, so staging pushed to production keeps its
	 * store and index. Nothing automatic reads it: a copy never searches or writes with these keys.
	 *
	 * @return array|null
	 */
	public static function copied() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['host'] ) || ! self::site_moved( $stored ) || ! isset( $stored['source'] ) || 'hosted' !== $stored['source'] ) {
			return null;
		}
		// read() refuses a moved connection: the same decryption, with this site's address in place of the copied one,
		// through the one memo (decrypted once per request).
		return self::remembered( array_merge( $stored, array( 'site_url' => self::home() ) ) );
	}

	/**
	 * The address a copy of the site was connected on (the old address, without its scheme), for the move button's
	 * words; '' when this site carries no hosted connection made elsewhere.
	 *
	 * @return string
	 */
	public static function copied_from() {
		if ( null === self::copied() ) {
			return '';
		}
		$stored = get_option( self::OPTION, array() );
		return (string) preg_replace( '#^https?://#i', '', untrailingslashit( (string) $stored['site_url'] ) );
	}

	/**
	 * The stored connection's kind ('hosted', 'own'), read without decrypting anything: '' when none, or on a copy.
	 * For rules that need only the kind (Sources::all()).
	 *
	 * @return string
	 */
	public static function source() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['host'] ) || self::site_moved( $stored ) ) {
			return '';
		}
		return isset( $stored['source'] ) ? (string) $stored['source'] : '';
	}

	/**
	 * Whether the connection was made on another address than this site's (a copy of the site): another host or
	 * another path than home()'s. The scheme and the letter case are not part of it.
	 *
	 * @param array|null $connection A stored connection, or null to read it.
	 * @return bool
	 */
	public static function site_moved( $connection = null ) {
		if ( null === $connection ) {
			$connection = get_option( self::OPTION, array() );
		}
		if ( ! is_array( $connection ) || empty( $connection['site_url'] ) ) {
			return false;
		}
		return ! self::same_site( (string) $connection['site_url'], self::home() );
	}

	/**
	 * This site's address, without a trailing slash: the home option as stored, before any filter. A translation plugin
	 * answers home_url() with a language folder or another host on some requests, and that is still this site.
	 * WP_HOME in wp-config.php stands for the option on a single site, as in WordPress itself. The address a new
	 * connection is made on (and the service sent as its site_url), and the one a stored connection's is compared
	 * with.
	 *
	 * @return string
	 */
	public static function home() {
		if ( defined( 'WP_HOME' ) && ! is_multisite() ) {
			$home = constant( 'WP_HOME' );
		} else {
			$options = wp_load_alloptions();
			$home    = isset( $options['home'] ) ? $options['home'] : '';
		}
		// No stored address to read (the option not loaded with the others): the address of this request.
		return untrailingslashit( is_string( $home ) && '' !== trim( $home ) ? trim( $home ) : home_url() );
	}

	/**
	 * Whether two addresses are the same site: the same host and path, whatever the scheme, the letter case or a
	 * trailing slash.
	 *
	 * @param string $a An address.
	 * @param string $b Another.
	 * @return bool
	 */
	private static function same_site( $a, $b ) {
		$bare = static function ( $url ) {
			return strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', trim( (string) $url ) ) ) );
		};
		return $bare( $a ) === $bare( $b );
	}

	/**
	 * The place of a connection: its PLACE fields, as text.
	 *
	 * @param array $connection A connection.
	 * @return array<string,string>
	 */
	public static function place( array $connection ) {
		$place = array();
		foreach ( self::PLACE as $field ) {
			$place[ $field ] = isset( $connection[ $field ] ) ? (string) $connection[ $field ] : '';
		}
		return $place;
	}

	/**
	 * Whether a connection option is stored at all, readable or not (the daily check tells an unreadable connection,
	 * the site moved or its keys no longer decrypting, from no connection).
	 *
	 * @return bool
	 */
	public static function exists() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) && ! empty( $stored['host'] );
	}

	/**
	 * Whether a value is a store token of the contract's shape (TOKEN_PATTERN).
	 *
	 * @param mixed $token The value.
	 * @return bool
	 */
	public static function is_token( $token ) {
		return is_string( $token ) && 1 === preg_match( self::TOKEN_PATTERN, $token );
	}

	/**
	 * Whether a working connection is stored.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::stored();
	}

	/**
	 * Stores a connection (keys encrypted, autoload off).
	 *
	 * @param array $connection Fields of FIELDS; unknown ones are dropped.
	 * @return bool
	 */
	public static function save( array $connection ) {
		$clean = array_merge( self::FIELDS, array_intersect_key( $connection, self::FIELDS ) );
		foreach ( array( 'source', 'host', 'protocol', 'search_host', 'prefix', 'scoped_key', 'store_id', 'typesense_version', 'site_url' ) as $field ) {
			$clean[ $field ] = sanitize_text_field( (string) $clean[ $field ] );
		}
		$clean['port']          = max( 1, min( 65535, (int) $clean['port'] ) );
		$clean['search_key_id'] = max( 0, (int) $clean['search_key_id'] );
		$clean['limits']        = is_array( $clean['limits'] ) ? $clean['limits'] : array();
		$clean['connected_at']  = (int) $clean['connected_at'] ? (int) $clean['connected_at'] : time();
		$clean['node']          = is_string( $clean['node'] ) && preg_match( ControlPlane::NODE, $clean['node'] ) ? $clean['node'] : '';
		$before                 = get_option( self::OPTION, array() );
		if ( '' === $clean['site_url'] ) {
			// No address given: the same store on the service keeps the address it is known by there (new keys from a
			// status check are the same store); anything else is stored on this site's address.
			$same_store        = 'hosted' === $clean['source'] && '' !== $clean['store_id'] && is_array( $before ) && isset( $before['source'], $before['store_id'], $before['site_url'] )
				&& 'hosted' === $before['source'] && $clean['store_id'] === $before['store_id'] && is_string( $before['site_url'] ) && '' !== $before['site_url'];
			$clean['site_url'] = $same_store ? $before['site_url'] : self::home();
		}
		if ( '' === $clean['node'] ) {
			// An answer without the server's id (an older service, a full answer that leaves it out), to the same server:
			// the stored id stays. The one place for it.
			if ( is_array( $before ) && isset( $before['host'], $before['node'] ) && (string) $before['host'] === $clean['host'] && is_string( $before['node'] ) && preg_match( ControlPlane::NODE, $before['node'] ) ) {
				$clean['node'] = $before['node'];
			}
		}
		// A store token of any other shape is not kept (the control plane's answers are checked before this).
		$clean['store_token'] = self::is_token( $clean['store_token'] ) ? $clean['store_token'] : '';
		foreach ( self::SECRETS as $field ) {
			if ( '' === (string) $clean[ $field ] ) {
				continue;
			}
			$sealed = Crypto::encrypt( (string) $clean[ $field ], self::context( $clean, $field ) );
			if ( null === $sealed ) {
				// No key yet (before pluggable functions load): nothing is stored rather than a connection without its
				// keys.
				return false;
			}
			$clean[ $field ] = $sealed;
		}
		$saved = update_option( self::OPTION, $clean, false );
		if ( $saved && ( ! is_array( $before ) || ! self::same_place( $before, $clean ) || ! isset( $before['site_url'] ) || ! self::same_site( (string) $before['site_url'], $clean['site_url'] ) ) ) {
			// Another store, server or site (a copy's move keeps the store and server): its own
			// run of failures and its own early call.
			self::new_run();
		}
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			// An option once stored with autoload on (by an older copy) is switched off too.
			wp_set_option_autoload( self::OPTION, false );
		}
		return $saved || get_option( self::OPTION ) === $clean;
	}

	/**
	 * Whether two connections (stored or not) go to the same place: every field of PLACE equal.
	 *
	 * @param array $a A connection.
	 * @param array $b Another.
	 * @return bool
	 */
	public static function same_place( array $a, array $b ) {
		foreach ( self::PLACE as $field ) {
			if ( ! isset( $a[ $field ], $b[ $field ] ) || (string) $a[ $field ] !== (string) $b[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What a key is bound to: its field and the server it may be sent to.
	 *
	 * @param array  $connection The connection.
	 * @param string $field      The key's field.
	 * @return string
	 */
	private static function context( array $connection, $field ) {
		return $field . '|' . strtolower( (string) $connection['protocol'] ) . '://' . strtolower( (string) $connection['host'] ) . ':' . (int) $connection['port'] . '|' . strtolower( (string) $connection['search_host'] );
	}

	/**
	 * Whether a connection is stored but cannot be read (the site's secrets changed, or it was changed in the
	 * database).
	 *
	 * @return bool
	 */
	public static function unreadable() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) && ! empty( $stored['host'] ) && ! self::site_moved( $stored ) && null === self::stored();
	}

	/**
	 * Forgets the connection.
	 */
	public static function clear() {
		// The row stays, empty (none): a stale notoptions list can then never hide the next connect.
		update_option( self::OPTION, array(), false );
		self::new_run();
	}

	/**
	 * A connection stored or ended starts a new run of failures and may make its own early status call (FailureRun: a
	 * new connection inherits nothing, as with the search breaker).
	 */
	public static function new_run() {
		FailureRun::reset();
		delete_transient( Licence::EARLY );
	}

	/**
	 * What a screen may show about the connection: never a key.
	 *
	 * @return array
	 */
	public static function public_view() {
		$connection = self::stored();
		if ( null === $connection ) {
			return array();
		}
		return array(
			'source'       => $connection['source'],
			'host'         => $connection['host'],
			'address'      => self::base_url( $connection ),
			'prefix'       => $connection['prefix'],
			'store_id'     => $connection['store_id'],
			'connected_at' => (int) $connection['connected_at'],
			'plan'         => isset( $connection['limits']['plan'] ) ? (string) $connection['limits']['plan'] : '',
			// Whether Gorilla Search made the search-only key on the server (the switch's words; never the key).
			'made_key'     => (int) $connection['search_key_id'] > 0,
			// The server's short id, for support; '' when the service sent none.
			'node'         => (string) $connection['node'],
		);
	}

	/**
	 * The licence key, or ''.
	 *
	 * @return string
	 */
	public static function licence_key() {
		// Updates go on while a store is stopped (renewing is how it comes back).
		$connection = self::stored();
		return null === $connection ? '' : (string) $connection['licence_key'];
	}

	/**
	 * The address requests go to: protocol, host and port.
	 *
	 * @param array  $connection A connection.
	 * @param string $which      'host' for the server, 'search_host' for the browser's address.
	 * @return string
	 */
	public static function base_url( array $connection, $which = 'host' ) {
		$host = 'search_host' === $which && '' !== (string) $connection['search_host'] ? $connection['search_host'] : $connection['host'];
		$host = false !== strpos( (string) $host, ':' ) ? '[' . $host . ']' : $host;
		$port = (int) $connection['port'];
		$port = ( 'https' === $connection['protocol'] && 443 === $port ) || ( 'http' === $connection['protocol'] && 80 === $port ) ? '' : ':' . $port;
		return $connection['protocol'] . '://' . $host . $port;
	}
}
