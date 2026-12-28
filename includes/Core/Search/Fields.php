<?php
/**
 * File: includes/Core/Search/Fields.php
 * Version: 0.1.10
 * Description: The attribute fields each products collection really has. The products schema declares the
 *              attributes as one pattern field, pa_.* (string[], facet, optional); Typesense makes a concrete field
 *              (pa_color, pa_color_lookup, pa_color_instock) only when a document carries it, and refuses a search,
 *              facet or embedded query_by naming one it lacks. So the plugin reads what Typesense reports
 *              (GET /collections/<alias>: the real collection's name and its fields) at the moments it knows something
 *              changed, never in a shopper's request: the key's refresh when nothing is known
 *              for the node (a connect, an update of the plugin), a rebuild's switch, an indexing batch whose
 *              documents carry a field the list lacks, the daily repair when nothing is known, and a background action
 *              queued by a results page whose answer names another collection than the one known or that Typesense
 *              refused for a field (the alias was switched elsewhere). A failed read backs off ten minutes; a change
 *              empties the page caches (cached pages hold keys naming the old list). What a read returned is kept per
 *              alias with the real collection's name and the node (the option gorilla_search_fields, autoloaded).
 *              The transient gorilla_search_missing_fields (an hour) holds what is not known for sure: the fields a
 *              search was refused for, with the collection they belong to (ignored for any other), the aliases
 *              whose read failed (read again only after it expires) and the back-off after a failed read. Before any read nothing is guessed (no
 *              attribute field is searched); after a failed one the store's attributes are tried and healed by the
 *              missing list. A new field list fires gorilla_search_fields_changed, where the products module clears the
 *              store's attribute list and its use (the browser key's fields).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\PageCache;

defined( 'ABSPATH' ) || exit;

/**
 * Each products collection's attribute fields.
 */
final class Fields {

	/** What reads returned, by alias: array( alias => array( 'collection', 'fields', 'node' ) ). */
	const OPTION = 'gorilla_search_fields';

	/** What is not known for sure (an hour): array( 'collection' => key, 'tried' => 'alias@node,...', 'wait' => until, field, ... ). */
	const MISSING = 'gorilla_search_missing_fields';

	/**
	 * An attribute field's name: pa_ and letters, combining marks or digits of any script, _ and - (WooCommerce keeps
	 * an attribute's slug in its own language: pa_цвет, pa_颜色, pa_रंग). Anything
	 * else is refused.
	 */
	const NAME = '/^pa_[\p{L}\p{M}\p{N}_-]+$/uD';

	/** At most this many attribute fields are kept for a collection. */
	const MAX = 500;

	/** The background read (an Action Scheduler action of the group gorilla-search: a shopper's request never reads). */
	const READ_HOOK = 'gorilla_search_fields_read';

	/** The back-off after a failed read, in seconds: no other read is tried meanwhile, whatever was known. */
	const WAIT_SECONDS = 600;

	/**
	 * Reads what Typesense says about the collection behind an alias and keeps its real name and attribute fields.
	 * A failed read forgets nothing that was known; with nothing known it is remembered for an hour.
	 *
	 * @param array  $connection A connection (its admin key reads the collection).
	 * @param string $alias      The alias (<prefix>products).
	 * @param int    $timeout    Seconds.
	 * @return bool Whether what is known changed.
	 */
	public static function read( array $connection, $alias, $timeout = 5 ) {
		$alias  = (string) $alias;
		$all    = self::all();
		$before = isset( $all[ $alias ] ) ? $all[ $alias ] : null;
		$entry  = self::entry( ( new Client( $connection ) )->get_collection( $alias, $timeout ) );
		$memo   = self::memo();
		if ( null === $entry ) {
			// Not asked again for some minutes, whatever was known.
			$memo['wait'] = time() + self::WAIT_SECONDS;
			if ( null === $before ) {
				$memo['tried'][ $alias ] = self::node( $connection );
			}
			self::save_memo( $memo );
			return false;
		}
		$memo['wait']  = 0;
		$entry['node'] = self::node( $connection );
		$all[ $alias ] = $entry;
		// Autoloaded: every page view with a search box reads it; a row saved earlier
		// without autoload is switched by this save.
		update_option( self::OPTION, $all, true );
		unset( $memo['tried'][ $alias ] );
		if ( $entry['collection'] === $memo['collection'] || $alias === $memo['collection'] ) {
			// Typesense's own list is the answer now.
			$memo['collection'] = '';
			$memo['fields']     = array();
		}
		self::save_memo( $memo );
		if ( null === $before || $entry['collection'] !== $before['collection'] || $entry['fields'] !== $before['fields'] ) {
			// The store's attribute list is read again with the new fields, then cached pages, whose keys name the old
			// list, are emptied.
			// The module that searches products clears the store's attribute list it keeps.
			do_action( 'gorilla_search_fields_changed' );
			PageCache::purge();
		}
		return $entry !== $before;
	}

	/**
	 * Whether a read failed within the back-off.
	 *
	 * @return bool
	 */
	public static function waiting() {
		$memo = self::memo();
		return $memo['wait'] > time();
	}

	/**
	 * Queues a read of the collection behind an alias for the background (a shopper's request never reads with the
	 * write key), once.
	 *
	 * @param string $alias The alias.
	 */
	public static function queue( $alias ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || self::waiting() ) {
			return;
		}
		$args = array( (string) $alias );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::READ_HOOK, $args, 'gorilla-search' ) ) {
			return;
		}
		as_enqueue_async_action( self::READ_HOOK, $args, 'gorilla-search' );
	}

	/**
	 * The background read (READ_HOOK): the connection's own products alias only, never within the back-off.
	 *
	 * @param mixed $alias The alias.
	 */
	public static function read_queued( $alias ) {
		$connection = Connection::get();
		if ( null === $connection || self::waiting() || (string) $alias !== $connection['prefix'] . 'products' ) {
			return;
		}
		self::read( $connection, (string) $alias );
	}

	/**
	 * The key's refresh: reads the collection behind an alias unless it is known through this connection's node, or
	 * a read through it failed within the hour (a settings save asks nothing of the node then).
	 *
	 * @param array  $connection A connection.
	 * @param string $alias      The alias.
	 * @return bool Whether it was read.
	 */
	public static function ensure( array $connection, $alias ) {
		$all  = self::all();
		$memo = self::memo();
		$node = self::node( $connection );
		if ( self::waiting() || ( isset( $all[ $alias ]['node'] ) && $node === $all[ $alias ]['node'] ) || ( isset( $memo['tried'][ $alias ] ) && $node === $memo['tried'][ $alias ] ) ) {
			return false;
		}
		self::read( $connection, $alias );
		return true;
	}

	/**
	 * Which node a connection reaches (what is known holds for that node only).
	 *
	 * @param array $connection A connection.
	 * @return string
	 */
	private static function node( array $connection ) {
		return strtolower( ( isset( $connection['host'] ) ? (string) $connection['host'] : '' ) . ':' . ( isset( $connection['port'] ) ? (int) $connection['port'] : 0 ) );
	}

	/**
	 * The real name and the attribute fields from a GET /collections answer, or null when it says neither.
	 *
	 * @param array $answer The client's answer.
	 * @return array|null
	 */
	private static function entry( array $answer ) {
		if ( empty( $answer['ok'] ) || ! is_array( $answer['body'] ) || ! isset( $answer['body']['name'], $answer['body']['fields'] ) || ! is_array( $answer['body']['fields'] ) ) {
			return null;
		}
		$fields = array();
		foreach ( $answer['body']['fields'] as $field ) {
			$name = is_array( $field ) && isset( $field['name'] ) && is_string( $field['name'] ) ? strtolower( $field['name'] ) : '';
			// Concrete attribute fields only (not the pattern pa_.* itself).
			if ( preg_match( self::NAME, $name ) ) {
				$fields[ $name ] = true;
			}
		}
		return array(
			'collection' => (string) $answer['body']['name'],
			'fields'     => array_slice( array_keys( $fields ), 0, self::MAX ),
		);
	}

	/**
	 * What reads returned, by alias.
	 *
	 * @return array
	 */
	private static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * The transient, unpacked: array( 'collection' => key, 'fields' => list, 'tried' => array( alias => node ) ).
	 *
	 * @return array
	 */
	private static function memo() {
		$raw  = get_transient( self::MISSING );
		$memo = array(
			'collection' => '',
			'fields'     => array(),
			'tried'      => array(),
			'wait'       => 0,
		);
		if ( ! is_array( $raw ) ) {
			return $memo;
		}
		foreach ( $raw as $k => $v ) {
			if ( 'collection' === $k ) {
				$memo['collection'] = (string) $v;
			} elseif ( 'wait' === $k ) {
				$memo['wait'] = (int) $v;
			} elseif ( 'tried' === $k ) {
				foreach ( array_filter( explode( ',', (string) $v ) ) as $pair ) {
					$at = strrpos( $pair, '@' );
					if ( false !== $at ) {
						$memo['tried'][ substr( $pair, 0, $at ) ] = substr( $pair, $at + 1 );
					}
				}
			} elseif ( is_int( $k ) && is_string( $v ) ) {
				$memo['fields'][] = $v;
			}
		}
		return $memo;
	}

	/**
	 * Stores the transient as a flat list of field names with the two keys beside it (an hour), or deletes it.
	 *
	 * @param array $memo What memo() gives.
	 */
	private static function save_memo( array $memo ) {
		$tried = array();
		foreach ( $memo['tried'] as $alias => $node ) {
			$tried[] = $alias . '@' . $node;
		}
		$wait = $memo['wait'] > time() ? (int) $memo['wait'] : 0;
		if ( array() === $memo['fields'] && array() === $tried && 0 === $wait ) {
			delete_transient( self::MISSING );
			return;
		}
		$raw = array_values( array_slice( $memo['fields'], -200 ) );
		if ( '' !== $memo['collection'] ) {
			$raw['collection'] = $memo['collection'];
		}
		if ( array() !== $tried ) {
			$raw['tried'] = implode( ',', $tried );
		}
		if ( $wait > 0 ) {
			$raw['wait'] = (string) $wait;
		}
		set_transient( self::MISSING, $raw, HOUR_IN_SECONDS );
	}

	/**
	 * The real collection behind an alias as last read, or ''.
	 *
	 * @param string $alias Alias.
	 * @return string
	 */
	public static function collection( $alias ) {
		$all = self::all();
		if ( ! isset( $all[ $alias ]['collection'] ) || ! self::here( $all[ $alias ] ) ) {
			return '';
		}
		return (string) $all[ $alias ]['collection'];
	}

	/**
	 * Whether an entry was read through the stored connection's node: what another node had is nothing here.
	 *
	 * @param array $entry A stored entry.
	 * @return bool
	 */
	private static function here( array $entry ) {
		$connection = Connection::stored();
		return null !== $connection && isset( $entry['node'] ) && self::node( $connection ) === $entry['node'];
	}

	/**
	 * The attribute fields (every form) the alias's collection has, or null when they are not known.
	 *
	 * @param string $alias Alias.
	 * @return string[]|null
	 */
	public static function known( $alias ) {
		$all = self::all();
		if ( '' === self::collection( $alias ) || ! isset( $all[ $alias ]['fields'] ) || ! is_array( $all[ $alias ]['fields'] ) ) {
			return null;
		}
		return array_values( array_map( 'strval', $all[ $alias ]['fields'] ) );
	}

	/**
	 * Whether the alias's collection has been read, even without an answer.
	 *
	 * @param string $alias Alias.
	 * @return bool
	 */
	public static function tried( $alias ) {
		$memo = self::memo();
		return '' !== self::collection( $alias ) || isset( $memo['tried'][ (string) $alias ] );
	}

	/**
	 * What the missing list is kept under: the real collection when known, else the alias.
	 *
	 * @param string $alias Alias.
	 * @return string
	 */
	private static function key( $alias ) {
		$collection = self::collection( $alias );
		return '' !== $collection ? $collection : (string) $alias;
	}

	/**
	 * The fields Typesense refused for the alias's collection (an hour; another collection's never count).
	 *
	 * @param string $alias Alias.
	 * @return string[]
	 */
	public static function missing( $alias ) {
		$memo = self::memo();
		return self::key( $alias ) === $memo['collection'] ? $memo['fields'] : array();
	}

	/**
	 * Records fields Typesense said the alias's collection lacks: only names of our own attribute field forms.
	 *
	 * @param string   $alias  Alias.
	 * @param string[] $fields Field names.
	 * @return int How many were new (a second request is worth sending only then).
	 */
	public static function mark_missing( $alias, array $fields ) {
		$memo = self::memo();
		$key  = self::key( $alias );
		if ( $key !== $memo['collection'] ) {
			$memo['collection'] = $key;
			$memo['fields']     = array();
		}
		$added = 0;
		foreach ( $fields as $field ) {
			$field = strtolower( (string) $field );
			if ( preg_match( self::NAME, $field ) && ! in_array( $field, $memo['fields'], true ) ) {
				$memo['fields'][] = $field;
				++$added;
			}
		}
		if ( $added > 0 ) {
			self::save_memo( $memo );
		}
		return $added;
	}

	/**
	 * Whether documents written to the alias's collection carry an attribute field the list lacks (Typesense has
	 * just made it), or nothing has been read yet: then the collection is worth reading.
	 *
	 * @param string $alias Alias.
	 * @param array  $docs  Documents.
	 * @return bool
	 */
	public static function lacks( $alias, array $docs ) {
		if ( ! self::tried( $alias ) ) {
			return true;
		}
		$known = self::known( $alias );
		if ( null === $known ) {
			return false;
		}
		$known = array_flip( $known );
		foreach ( $docs as $doc ) {
			foreach ( is_array( $doc ) ? $doc : array() as $name => $value ) {
				if ( 0 === strpos( (string) $name, 'pa_' ) && array() !== $value && ! isset( $known[ $name ] ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
