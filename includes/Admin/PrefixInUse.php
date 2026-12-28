<?php
/**
 * File: includes/Admin/PrefixInUse.php
 * Version: 0.1.2
 * Description: The own-server connect that waits for a choice (1.0.1): when the prefix already holds
 *              another site's index (SiteMark::verdict()), Connect keeps the connect here, for its user, for ten
 *              minutes, its keys sealed (Crypto, bound to the user, the address and the prefix), and the page "This
 *              prefix is already in use" (views/prefix-in-use.php, ?tab=prefix) offers another prefix (suggested here,
 *              asked of the server first) or replacing that index. Nothing on the server or in the site's settings has
 *              changed by then. Each connect kept has a random id, which the page's forms post back: the choice's form
 *              posts to Connect::handle_prefix_choice() (administrators only, its nonce), which acts only when the id
 *              is the one waiting (matches()) and takes the connect once (take()). The page reads only what it shows
 *              (waiting()): the prefix, the suggestion, the form it came from and the id, never a key. Forgotten at the next own-server connect
 *              and at logout. The suggestion keeps the whole prefix in use and is '' when none fits or the key cannot
 *              reach it (suggest()).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Crypto;

/**
 * The connect that waits for the choice of a prefix.
 */
final class PrefixInUse {

	/** The admin-post action and nonce action of the choice. */
	const ACTION = 'gorilla_search_prefix_choice';

	/** The page's view (?tab=prefix). */
	const VIEW = 'prefix';

	/** The user transient (this prefix and the user's id) that keeps the waiting connect. */
	const KEPT = 'gorilla_search_prefix_';

	/** How long the connect waits for the choice: ten minutes. */
	const KEEP_FOR = 600;

	/** The context the keys are sealed with. */
	const CONTEXT = 'prefix_in_use';

	/** A kept connect's id: 32 lower-case hexadecimal characters. */
	const ID_SHAPE = '/^[a-f0-9]{32}$/D';

	/** A prefix as Connect::prefix() makes one. */
	const PREFIX_SHAPE = '/^[a-z0-9_]{2,24}$/D';

	/**
	 * Keeps a connect for this user until the choice: the address, the prefix, the suggestion and the form's view in
	 * the clear (the page shows them), the keys sealed. False when nothing can be sealed (before pluggable functions
	 * load).
	 *
	 * @param array  $connect    server_url, prefix, admin_key, search_key, licence_key, view.
	 * @param string $suggestion The prefix suggested.
	 * @return bool
	 */
	public static function keep( array $connect, $suggestion ) {
		$url    = (string) $connect['server_url'];
		$prefix = (string) $connect['prefix'];
		$keys   = wp_json_encode(
			array(
				'admin_key'   => (string) $connect['admin_key'],
				'search_key'  => (string) $connect['search_key'],
				'licence_key' => (string) $connect['licence_key'],
			)
		);
		$sealed = is_string( $keys ) ? Crypto::encrypt( $keys, self::context( get_current_user_id(), $url, $prefix ) ) : null;
		if ( null === $sealed ) {
			return false;
		}
		return set_transient(
			self::KEPT . get_current_user_id(),
			array(
				'server_url' => $url,
				'prefix'     => $prefix,
				'suggestion' => (string) $suggestion,
				'view'       => 'cloud' === $connect['view'] ? 'cloud' : 'own',
				'id'         => bin2hex( random_bytes( 16 ) ),
				'keys'       => $sealed,
			),
			self::KEEP_FOR
		);
	}

	/**
	 * What the page shows of this user's waiting connect: the prefix, the suggestion, the view and the id its forms
	 * post back; null for none. No key is read.
	 *
	 * @return array{prefix:string,suggestion:string,view:string,id:string}|null
	 */
	public static function waiting() {
		$kept = self::read();
		return null === $kept ? null : array(
			'prefix'     => $kept['prefix'],
			'suggestion' => $kept['suggestion'],
			'view'       => $kept['view'],
			'id'         => $kept['id'],
		);
	}

	/**
	 * Whether a posted id is the waiting connect's: both of the id's shape and equal (compared in constant time).
	 *
	 * @param string $kept   The waiting connect's id.
	 * @param string $posted The id the form posted.
	 * @return bool
	 */
	public static function matches( $kept, $posted ) {
		return 1 === preg_match( self::ID_SHAPE, (string) $kept ) && 1 === preg_match( self::ID_SHAPE, (string) $posted ) && hash_equals( (string) $kept, (string) $posted );
	}

	/**
	 * Takes this user's waiting connect, once: only the request whose delete removed it gets it (a second post sends
	 * nothing). Null for none, one that no longer opens, or one another request took.
	 *
	 * @return array{server_url:string,prefix:string,suggestion:string,view:string,id:string,admin_key:string,search_key:string,licence_key:string}|null
	 */
	public static function take() {
		$kept = self::read();
		if ( null === $kept || ! delete_transient( self::KEPT . get_current_user_id() ) ) {
			return null;
		}
		$plain = Crypto::decrypt( $kept['keys'], self::context( get_current_user_id(), $kept['server_url'], $kept['prefix'] ) );
		$keys  = null === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $keys ) ) {
			return null;
		}
		foreach ( array( 'admin_key', 'search_key', 'licence_key' ) as $field ) {
			if ( ! isset( $keys[ $field ] ) || ! is_string( $keys[ $field ] ) ) {
				return null;
			}
			$kept[ $field ] = $keys[ $field ];
		}
		if ( '' === $kept['admin_key'] ) {
			return null;
		}
		unset( $kept['keys'] );
		return $kept;
	}

	/**
	 * Forgets a user's waiting connect (the current user's by default).
	 *
	 * @param int $user_id The user's ID, or 0 for the current user.
	 */
	public static function forget( $user_id = 0 ) {
		$user_id = (int) $user_id > 0 ? (int) $user_id : get_current_user_id();
		delete_transient( self::KEPT . $user_id );
	}

	/**
	 * A prefix to suggest: the whole prefix in use, then up to four letters or digits and "_", so a key limited to the
	 * prefix in use (myshop_.*) still reaches it; the tail is as long as the 24 characters of a prefix allow
	 * (Connect::prefix()). Asked of the server first: a candidate whose products and content names are both not found
	 * is free; after three tries the last one is offered, and the connect checks it again. None ('') when no tail fits
	 * (a prefix of 24 characters) or the key may not read the candidate (401 or 403): a name the key cannot reach is
	 * never offered, and the page asks for one.
	 *
	 * @param Client $client The admin key's client.
	 * @param string $prefix The prefix in use.
	 * @return string
	 */
	public static function suggest( Client $client, $prefix ) {
		$base = (string) $prefix;
		$base = '' === trim( $base, '_' ) ? 'store_' : rtrim( $base, '_' ) . '_';
		$room = min( 4, 24 - strlen( $base ) - 1 );
		if ( $room < 1 ) {
			return '';
		}
		$candidate = '';
		for ( $try = 0; $try < 3; $try++ ) {
			$tail = '';
			for ( $i = 0; $i < $room; $i++ ) {
				$tail .= substr( 'abcdefghijklmnopqrstuvwxyz0123456789', wp_rand( 0, 35 ), 1 );
			}
			$candidate = $base . $tail . '_';
			$free      = true;
			foreach ( array( 'products', 'content' ) as $name ) {
				$read = $client->get_collection( $candidate . $name );
				if ( ! $read['ok'] && Client::refused( $read['error'] ) ) {
					return '';
				}
				if ( $read['ok'] || 'not_found' !== $read['error'] ) {
					$free = false;
					break;
				}
			}
			if ( $free ) {
				break;
			}
		}
		return $candidate;
	}

	/**
	 * This user's waiting connect as stored, checked; null for none.
	 *
	 * @return array{server_url:string,prefix:string,suggestion:string,view:string,id:string,keys:string}|null
	 */
	private static function read() {
		$kept = get_transient( self::KEPT . get_current_user_id() );
		if ( ! is_array( $kept ) ) {
			return null;
		}
		foreach ( array( 'server_url', 'prefix', 'suggestion', 'view', 'id', 'keys' ) as $field ) {
			if ( ! isset( $kept[ $field ] ) || ! is_string( $kept[ $field ] ) ) {
				return null;
			}
		}
		if ( 1 !== preg_match( self::PREFIX_SHAPE, $kept['prefix'] ) || ( '' !== $kept['suggestion'] && 1 !== preg_match( self::PREFIX_SHAPE, $kept['suggestion'] ) ) || ! in_array( $kept['view'], array( 'own', 'cloud' ), true ) || 1 !== preg_match( self::ID_SHAPE, $kept['id'] ) ) {
			return null;
		}
		return array(
			'server_url' => $kept['server_url'],
			'prefix'     => $kept['prefix'],
			'suggestion' => $kept['suggestion'],
			'view'       => $kept['view'],
			'id'         => $kept['id'],
			'keys'       => $kept['keys'],
		);
	}

	/**
	 * The context the keys are sealed with: the waiting connect, the user, the address and the prefix, so they open for
	 * nothing else (another user's transient, a changed address or prefix).
	 *
	 * @param int    $user_id The user's ID.
	 * @param string $url     The server's address.
	 * @param string $prefix  The prefix.
	 * @return string
	 */
	private static function context( $user_id, $url, $prefix ) {
		return self::CONTEXT . '|' . (int) $user_id . '|' . $url . '|' . $prefix;
	}
}
