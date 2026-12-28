<?php
/**
 * File: includes/Core/Index/Sources.php
 * Version: 0.1.15
 * Description: The active sources keyed by name: the core's content always, the WooCommerce part's products when
 *              WooCommerce is active (it adds itself through the filter gorilla_search_index_sources, wired in
 *              Plugin.php, so this file never names it). chosen() gives the sources that index now (content only
 *              while a content type is chosen); on a Gorilla Search plan only ON_PLAN, the collections the service
 *              makes, while a source added by a filter needs a server of its own; then the plan's cap (Cap::apply():
 *              content kept to the newest items, and content only on the free plan).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Core\Connection;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The registry of sources.
 */
final class Sources {

	const SKIPPED = 'gorilla_search_index_skipped';

	/**
	 * Every active source, keyed by name.
	 *
	 * @return array<string,Source>
	 */
	public static function all() {
		$out = self::offered();
		if ( 'hosted' === Connection::source() ) {
			// On a plan only these are made: a source added by a filter is not indexed there, so nothing
			// starts, queues or checks it; left_out() names it for Overview.
			$out = Cap::apply( array_intersect_key( $out, array_flip( self::ON_PLAN ) ) );
		}
		return $out;
	}

	/**
	 * The sources a plan leaves out (added by a filter, not products or content); none on an own server.
	 *
	 * @return string[]
	 */
	public static function left_out() {
		if ( 'hosted' !== Connection::source() ) {
			return array();
		}
		return array_keys( array_diff_key( self::offered(), array_flip( self::ON_PLAN ) ) );
	}

	/**
	 * Every source offered (the built-in ones and those added by gorilla_search_index_sources), before the plan's rule.
	 *
	 * @return array<string,Source>
	 */
	private static function offered() {
		$sources = apply_filters( 'gorilla_search_index_sources', array( 'content' => new Content() ) );
		$out     = array();
		foreach ( (array) $sources as $source ) {
			if ( $source instanceof Source ) {
				$out[ $source->name() ] = $source;
			}
		}
		return $out;
	}

	/**
	 * A source's documents as a logged-out visitor sees them, whoever runs the queue (an admin in the fallback, a
	 * shopper's cookies on the async runner): role prices and member-only text never reach the index. The
	 * filter gorilla_search_index_document may change a document or drop it (null), for example
	 * for a membership plugin's protected posts. Under a plan's items cap (Capped) a document's date and wp_id are the
	 * source's own whatever the filter answers: the cap deletes by them (Capped::cut_off()), so a changed one would take
	 * an item within the cap out of search.
	 *
	 * An item whose build fails with anything but a database error (a missing function, a type error in a filter)
	 * does not hold back the others: a batch that fails as a whole is split in halves until the failing items are
	 * found, those are left out of the answer and listed in $failed, and one counted problem names them for Status.
	 * The caller leaves those items as they are in the index (never deleted for it), and the daily check tries them
	 * again. A database error (database_error()) stops the batch; any other exception, another plugin's
	 * RuntimeException included, plain or not, is an item's failure.
	 *
	 * @param Source $source Source.
	 * @param int[]  $ids    IDs.
	 * @param int[]  $failed Set to the IDs that could not be built.
	 * @return array<int,array|null>
	 * @throws \RuntimeException When the database did not answer (from the source).
	 */
	public static function build( Source $source, array $ids, &$failed = array() ) {
		$failed  = array();
		$errors  = array();
		$docs    = self::documents_or_split( $source, array_values( array_map( 'intval', $ids ) ), $errors );
		$skipped = array();
		foreach ( $docs as $id => $doc ) {
			if ( is_array( $doc ) ) {
				$hash = isset( $doc['fields_hash'] ) ? (string) $doc['fields_hash'] : '';
				try {
					$doc = apply_filters( 'gorilla_search_index_document', $doc, (int) $id, $source->name() );
				} catch ( \Throwable $e ) {
					$errors[ (int) $id ] = $e;
					unset( $docs[ $id ] );
					continue;
				}
				if ( is_array( $doc ) && $source instanceof Capped ) {
					// The fields the cap deletes by stay the source's own.
					foreach ( array( 'date', 'wp_id' ) as $field ) {
						if ( array_key_exists( $field, $docs[ $id ] ) ) {
							$doc[ $field ] = $docs[ $id ][ $field ];
						}
					}
				}
				$docs[ $id ] = is_array( $doc ) ? $doc : null;
				if ( null === $docs[ $id ] ) {
					$skipped[ (int) $id ] = $hash;
				}
			}
		}
		self::skip( $source->name(), $skipped );
		if ( $errors ) {
			$failed = array_keys( $errors );
			$first  = reset( $errors );
			// One entry per source, counted, so a filter failing on every item never pushes other problems out.
			Queue::problem_again(
				$source->name(),
				'build_failed',
				sprintf( 'Could not be built: ID %s (%s: %s).', implode( ', ', array_slice( $failed, 0, 10 ) ), get_class( $first ), $first->getMessage() ),
				false,
				count( $errors )
			);
		}
		return $docs;
	}

	/**
	 * The documents of some IDs; when the source fails on them with anything but a database error, each half is
	 * built on its own, down to the single items that fail (recorded in $errors).
	 *
	 * @param Source                $source Source.
	 * @param int[]                 $ids    IDs.
	 * @param array<int,\Throwable> $errors The failing items, by ID.
	 * @return array<int,array|null>
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function documents_or_split( Source $source, array $ids, array &$errors ) {
		if ( ! $ids ) {
			return array();
		}
		try {
			return self::documents( $source, $ids );
		} catch ( \RuntimeException $e ) {
			if ( self::database_error( $e ) ) {
				throw $e;
			}
			$error = $e;
		} catch ( \Throwable $e ) {
			$error = $e;
		}
		if ( 1 === count( $ids ) ) {
			$errors[ (int) $ids[0] ] = $error;
			return array();
		}
		$half = (int) ceil( count( $ids ) / 2 );
		return self::documents_or_split( $source, array_slice( $ids, 0, $half ), $errors ) + self::documents_or_split( $source, array_slice( $ids, $half ), $errors );
	}

	/**
	 * Whether a source's exception says the database did not answer: the built-in sources' own (Hash::no_answer(), a
	 * RuntimeException with the code Hash::NO_ANSWER), or the database extensions' (mysqli with its exceptions
	 * turned on, PDO). Any other RuntimeException, a plain one from another plugin's code included, is not.
	 *
	 * @param \Throwable $e The exception.
	 * @return bool
	 */
	public static function database_error( \Throwable $e ) {
		return ( \RuntimeException::class === get_class( $e ) && Hash::NO_ANSWER === $e->getCode() ) || $e instanceof \mysqli_sql_exception || $e instanceof \PDOException;
	}

	/**
	 * The source's documents, built with no user signed in.
	 *
	 * @param Source $source Source.
	 * @param int[]  $ids    IDs.
	 * @return array<int,array|null>
	 */
	private static function documents( Source $source, array $ids ) {
		$user = get_current_user_id();
		if ( $user && function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( 0 );
		}
		try {
			return (array) $source->documents( $ids );
		} finally {
			if ( $user && function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $user );
			}
		}
	}

	/**
	 * Remembers documents left out on purpose (dropped by the filter, rejected by Typesense) with the hash they had,
	 * so the daily check does not call them missing again until they change. At most 20,000 per source.
	 *
	 * @param string            $name    Source.
	 * @param array<int,string> $skipped Hash by ID; an empty hash forgets the ID.
	 */
	public static function skip( $name, array $skipped ) {
		if ( ! $skipped ) {
			return;
		}
		$all  = get_option( self::SKIPPED, array() );
		$all  = is_array( $all ) ? $all : array();
		$list = isset( $all[ $name ] ) ? (array) $all[ $name ] : array();
		foreach ( $skipped as $id => $hash ) {
			$list[ (int) $id ] = (string) $hash;
		}
		$all[ $name ] = array_slice( $list, -20000, null, true );
		update_option( self::SKIPPED, $all, false );
	}

	/**
	 * Forgets documents that are in the index now (accepted by Typesense).
	 *
	 * @param string $name Source.
	 * @param int[]  $ids  IDs.
	 */
	public static function unskip( $name, array $ids ) {
		$all = get_option( self::SKIPPED, array() );
		if ( ! $ids || ! is_array( $all ) || empty( $all[ $name ] ) ) {
			return;
		}
		$left = array_diff_key( (array) $all[ $name ], array_flip( array_map( 'intval', $ids ) ) );
		if ( count( $left ) !== count( $all[ $name ] ) ) {
			$all[ $name ] = $left;
			update_option( self::SKIPPED, $all, false );
		}
	}

	/**
	 * The documents left out on purpose, with their hash.
	 *
	 * @param string $name Source.
	 * @return array<int,string>
	 */
	public static function skipped( $name ) {
		$all = get_option( self::SKIPPED, array() );
		return isset( $all[ $name ] ) && is_array( $all[ $name ] ) ? $all[ $name ] : array();
	}

	/**
	 * The sources that index now: every active one, content only while a content type is chosen.
	 *
	 * @return array<string,Source>
	 */
	public static function chosen() {
		$all = self::all();
		if ( isset( $all['content'] ) && ! Content::post_types() ) {
			unset( $all['content'] );
		}
		return $all;
	}

	/** The sources a Gorilla Search plan indexes: the service makes only their collections. */
	const ON_PLAN = array( 'products', 'content' );

	/**
	 * One source by name, or null.
	 *
	 * @param string $name Source name.
	 * @return Source|null
	 */
	public static function get( $name ) {
		$all = self::all();
		return isset( $all[ $name ] ) ? $all[ $name ] : null;
	}
}
