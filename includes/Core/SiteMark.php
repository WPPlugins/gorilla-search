<?php
/**
 * File: includes/Core/SiteMark.php
 * Version: 0.1.5
 * Description: This site's mark on its own server's index (1.0.1): a hash of the site's address (never
 *              the address itself), kept in the metadata of every collection the plugin makes on an own server or
 *              Typesense Cloud (Indexer::make()). Typesense 30.2 answers a collection's metadata through the alias,
 *              but keeps metadata only when it is written by the collection's own name (a PATCH through an alias
 *              answers 200 and is lost at the server's restart). So the own-server connect reads which site an index
 *              under the prefix belongs to: this one, another one, or none known (an index made before 1.0.1).
 *              verdict() says whether another site's index is there; claim() marks the collections this site now
 *              uses, once its connection is stored: each by its real name, which the read through the alias answers
 *              (unmarked()), never through the alias. A refused mark is one line in the problems list
 *              (PROBLEM_SOURCE); the connect goes on, and a later claim whose every mark is kept removes that line, as
 *              does a rebuild after which every index under the prefix carries the mark (settle()), a Disconnect and a
 *              connect to a hosted plan (Admin\Connect). The service's stores are not marked: the control plane gives
 *              each store its own prefix.
 *              A leading "www." is not part of the mark, so a site that moves from example.com
 *              to www.example.com (or back) keeps its mark.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The site's mark in a collection's metadata.
 */
final class SiteMark {

	/** The metadata field that holds the mark. */
	const FIELD = 'gorilla_search_site';

	/** The problems list's source of a mark the server refused (Admin\Status::problem_line()). */
	const PROBLEM_SOURCE = 'site_mark';

	/** The source names whose collections sit behind the prefix. */
	const NAMES = array( 'products', 'content' );

	/**
	 * This site's mark: a sha256 of its address without the scheme, the letter case, a leading "www." or a trailing
	 * slash, so http and https, www.example.com and example.com, or a trailing slash, are the same site.
	 *
	 * @return string 64 hex characters.
	 */
	public static function mark() {
		$bare = strtolower( untrailingslashit( (string) preg_replace( '#^(?:https?://)?(?:www\.)?#i', '', Connection::home() ) ) );
		return hash( 'sha256', 'gorilla-search-site|' . $bare );
	}

	/**
	 * The metadata a new collection carries.
	 *
	 * @return array<string,string>
	 */
	public static function metadata() {
		return array( self::FIELD => self::mark() );
	}

	/**
	 * The mark a collection's answer carries, or '' for none (no metadata, or not ours in shape).
	 *
	 * @param mixed $collection The body of GET /collections/<name>.
	 * @return string
	 */
	public static function of( $collection ) {
		if ( ! is_array( $collection ) || ! isset( $collection['metadata'] ) || ! is_array( $collection['metadata'] ) ) {
			return '';
		}
		$mark = isset( $collection['metadata'][ self::FIELD ] ) ? $collection['metadata'][ self::FIELD ] : '';
		return is_string( $mark ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $mark ) ? $mark : '';
	}

	/**
	 * What the reads of the names under a prefix say: 'other' when one carries another site's mark, else 'mine'
	 * when one carries this site's, else 'none' (nothing there, or only indexes made before the mark: they cannot be
	 * told apart, and are connected as before). An answer that is not a found collection says nothing.
	 *
	 * @param array<string,mixed> $reads Client::get_collection() answers by name.
	 * @return string other, mine or none.
	 */
	public static function verdict( array $reads ) {
		$mine = false;
		foreach ( $reads as $read ) {
			if ( ! is_array( $read ) || empty( $read['ok'] ) ) {
				continue;
			}
			$mark = self::of( isset( $read['body'] ) ? $read['body'] : null );
			if ( '' === $mark ) {
				continue;
			}
			if ( ! hash_equals( self::mark(), $mark ) ) {
				return 'other';
			}
			$mine = true;
		}
		return $mine ? 'mine' : 'none';
	}

	/**
	 * The collections among the reads that exist without this site's mark: the ones claim() marks. A read through an
	 * alias answers the collection behind it, so each is given by the real name its answer carries (the name read, or
	 * that name with the plugin's "_<digits>" ending); an answer without such a name gives the name read.
	 *
	 * @param array<string,mixed> $reads Client::get_collection() answers by name.
	 * @return string[]
	 */
	public static function unmarked( array $reads ) {
		$names = array();
		foreach ( $reads as $name => $read ) {
			if ( ! is_array( $read ) || empty( $read['ok'] ) ) {
				continue;
			}
			$body = isset( $read['body'] ) ? $read['body'] : null;
			if ( hash_equals( self::mark(), self::of( $body ) ) ) {
				continue;
			}
			$name = (string) $name;
			$real = is_array( $body ) && isset( $body['name'] ) && is_string( $body['name'] ) ? $body['name'] : '';
			if ( '' !== $real && 1 === preg_match( '/^' . preg_quote( $name, '/' ) . '(?:_[0-9]+)?$/D', $real ) ) {
				$name = $real;
			}
			$names[] = $name;
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Marks collections, by their real names (unmarked()), as this site's, once its connection is stored: an index made before the
	 * mark, or another site's index this site chose to replace. At best effort: a refusal or a server that does not
	 * keep metadata leaves the index as it is, and the next build is made with the mark. When every mark is kept (none
	 * needed included), the line an earlier refusal left goes.
	 *
	 * @param Client   $client The stored connection's client.
	 * @param string[] $names  The collections' real names.
	 */
	public static function claim( Client $client, array $names ) {
		$kept = true;
		foreach ( $names as $name ) {
			$answer = $client->update_collection( (string) $name, array( 'metadata' => self::metadata() ) );
			if ( empty( $answer['ok'] ) ) {
				// At best effort, never an error on the screen: one line in the problems list says it.
				Index\Queue::problem_once( self::PROBLEM_SOURCE, isset( $answer['error'] ) ? (string) $answer['error'] : 'bad_answer', '' );
				$kept = false;
			}
		}
		if ( $kept ) {
			// Every collection now carries the mark (or already did): an earlier refusal's line no longer holds.
			Index\Queue::forget_source( self::PROBLEM_SOURCE );
		}
	}

	/**
	 * After a rebuild on an own server made a collection live (Index\Indexer::finish()): when an earlier refusal left
	 * its line, and every index under the prefix now carries this site's mark (a collection the plugin makes carries
	 * it), the line goes. Sends nothing without such a line; an index it cannot read keeps the line.
	 *
	 * @param Client $client The stored connection's client.
	 * @param string $prefix The connection's prefix.
	 */
	public static function settle( Client $client, $prefix ) {
		$line = false;
		foreach ( Index\Queue::problems() as $entry ) {
			if ( self::PROBLEM_SOURCE === $entry['source'] ) {
				$line = true;
				break;
			}
		}
		if ( ! $line ) {
			return;
		}
		foreach ( self::NAMES as $name ) {
			$read = $client->get_collection( (string) $prefix . $name );
			if ( empty( $read['ok'] ) ? 'not_found' !== $read['error'] : ! hash_equals( self::mark(), self::of( $read['body'] ) ) ) {
				return;
			}
		}
		Index\Queue::forget_source( self::PROBLEM_SOURCE );
	}
}
