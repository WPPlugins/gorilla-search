<?php
/**
 * File: includes/Core/FailureRun.php
 * Version: 0.1.2
 * Description: The early status call: after three failed requests in a row to the search server of
 *              a store on a plan (no answer, a connection error, a 5xx; never a 4xx, a 429 or a refused key, which are
 *              answers), from searches or index updates, one status call is queued in the background, at most once an
 *              hour, so a store the service moved to another server learns its new address within minutes instead of
 *              at the next daily check. A success ends the run; a 4xx, a 429 or a refused key is an answer that
 *              neither counts nor ends it. The run is one count in an autoloaded option row that always exists
 *              (Activation::add_rows()), written only when it changes and never past the threshold: a request that
 *              succeeds after a success reads it from memory and writes nothing. A new connection starts a new run.
 *              Never for an own server, a stopped store, a copy, or a connection no longer stored (a request still in
 *              flight at a disconnect).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The run of failed requests to the search server.
 */
final class FailureRun {

	/**
	 * The count of failed requests in a row ('' when none), at most FAILURES. Autoloaded, unlike the plugin's other
	 * rows: it is read on every search, and changes only during a run of failures.
	 */
	const OPTION = 'gorilla_search_server_failures';

	/** Failures in a row that queue the early status call (the search breaker's count). */
	const FAILURES = 3;

	/** Besides Client::LOST (no answer, a connection error, a 5xx): a server whose address fails its check. */
	const UNREACHED = array( 'unsafe_host' );

	/**
	 * Takes one request's outcome (Client::request()).
	 *
	 * @param array $connection The connection the request was made with.
	 * @param array $answer     The client's answer (ok, status, error).
	 */
	public static function record( array $connection, array $answer ) {
		if ( ! isset( $connection['source'] ) || 'hosted' !== $connection['source'] ) {
			return;
		}
		if ( $answer['ok'] ) {
			// Only the stored connection's success ends its run (not a new store's key test); read only while a run is
			// counted.
			if ( 0 !== (int) get_option( self::OPTION, 0 ) && self::current( $connection ) ) {
				self::reset();
			}
			return;
		}
		// A 4xx, a 429 or a refused key is an answer, not a failure, and neither counts nor ends a run (a
		// node that no longer holds a moved store's keys answers 401 and must not hide its failures). A host
		// that fails its address check (its name removed from DNS) is no answer.
		if ( ! in_array( $answer['error'], Client::LOST, true ) && ! in_array( $answer['error'], self::UNREACHED, true ) ) {
			return;
		}
		if ( doing_action( Licence::HOOK ) || doing_action( Licence::RETRY_HOOK ) || ! self::current( $connection ) ) {
			// Inside a status check (its own key test of a handover: the check is already the call),
			// or not the stored connection (a new store's key test, a request still in flight at a disconnect): nothing
			// counted for the stored one.
			return;
		}
		$run = (int) get_option( self::OPTION, 0 );
		if ( $run < self::FAILURES ) {
			// Counted up to the threshold, then no more writes while the server stays down.
			++$run;
			update_option( self::OPTION, $run, true );
		}
		if ( $run >= self::FAILURES ) {
			// At most once an hour (Licence::EARLY), however long the run. A failing search past the threshold reads that
			// hour's transient; the search breaker opens after three failures, so such searches stay few.
			Licence::early();
		}
	}

	/** Ends the run (a success, an answer, a connection stored or ended). */
	public static function reset() {
		if ( 0 !== (int) get_option( self::OPTION, 0 ) ) {
			update_option( self::OPTION, '', true );
		}
	}

	/**
	 * Whether $connection is still this site's usable hosted connection (not stopped, not a copy, not replaced).
	 *
	 * @param array $connection The connection the request was made with.
	 * @return bool
	 */
	private static function current( array $connection ) {
		$now = Connection::get();
		// The same place (store, server, port, protocol, prefix): a request still going to a moved store's old server is
		// not the stored connection's.
		return null !== $now && 'hosted' === $now['source'] && Connection::same_place( $now, $connection );
	}
}
