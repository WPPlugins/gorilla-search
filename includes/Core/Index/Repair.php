<?php
/**
 * File: includes/Core/Index/Repair.php
 * Version: 0.1.22
 * Description: The daily self-repair. Per range of 10,000 IDs: the source's fields hashes from one SQL query against a
 *              Typesense export of id, wp_id and fields_hash filtered to the range, compared by key. Missing and
 *              stale IDs go to the queue (their documents are built by the normal batch), stray documents are
 *              deleted. Each range is its own action, so no request holds the whole store (measured at about 0.55 s
 *              and 7 MB per range). The result per source, in the option gorilla_search_repair, is what Status shows;
 *              a run marks itself done after its last range, and Status shows products in search only from such a run.
 *              The daily action first adds back the rows Activation::add_rows() keeps, and an index missing on the
 *              server is built again when its source was done (Indexer::lost()), and a deletion a change to the free plan
 *              owes is tried again (Indexer::drop_owed()), and on a cap every item past it is deleted once (Queue::trim()),
 *              and changes kept from an outage get their resend when none waits (Queue::resend_kept()).
 *              catch_up() runs the repair again
 *              after a time with the plugin off. The connection comes from Connection::get(), so one the service
 *              stopped writes nothing.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Core\Activation;
use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Search\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * The self-repair.
 */
final class Repair {

	const OPTION     = 'gorilla_search_repair';
	const HOOK       = 'gorilla_search_repair';
	const RANGE_HOOK = 'gorilla_search_repair_range';
	const RANGE      = 10000;
	const PRIORITY   = 10;
	const MAX_STRAY  = 100;

	/**
	 * Wires the actions.
	 */
	public static function boot() {
		add_action( self::HOOK, array( __CLASS__, 'daily' ) );
		add_action( self::RANGE_HOOK, array( __CLASS__, 'range_action' ), 10, 2 );
	}

	/**
	 * After a time with the plugin off (deactivated, or deleted with its data kept): the daily check again, and
	 * one full run now, since no change reached the index meanwhile. A range left waiting from before (a chain cut off
	 * by the time off) goes on only from where it stopped, so it is cancelled and the run starts every source from
	 * its first range. No run is queued while one is already under way from the start: its run running or due within
	 * the minute (the daily one is a day away), or every source's first range running or due within the minute (a
	 * first range scheduled later, a lost alias's hourly recheck, counts for nobody; the run's own unique first
	 * ranges then leave that source's waiting one in place). The run is a unique action with its own argument, so
	 * two requests that both pass these checks queue it once. A range running beyond the first at that moment (only
	 * a stale row, or another site's request on a network) goes on beside the new run, so two chains of that source
	 * run side by side and reset each other's result (record() starts a new one for any range that is not the next):
	 * until the next daily run, Status may show a partial run, and a chain whose until was reset may stop early.
	 * Needs Action Scheduler initialised.
	 */
	public static function catch_up() {
		// Action Scheduler is a separate plugin: without it there is nothing to catch up.
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return;
		}
		self::schedule();
		self::cancel_cut_ranges();
		$under_way = self::any( self::HOOK, \ActionScheduler_Store::STATUS_RUNNING )
			|| self::any( self::HOOK, \ActionScheduler_Store::STATUS_PENDING, time() + MINUTE_IN_SECONDS )
			|| self::first_ranges();
		if ( ! $under_way ) {
			// The daily action has no arguments: the one-off run's argument keeps the unique check from seeing it.
			as_enqueue_async_action( self::HOOK, array( 'catch_up' ), Queue::GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * Cancels the waiting ranges that do not start a run (a chain cut off by the time off).
	 */
	private static function cancel_cut_ranges() {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::RANGE_HOOK,
				'group'    => Queue::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 100,
			),
			OBJECT
		);
		foreach ( (array) $waiting as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? array_values( (array) $action->get_args() ) : array();
			if ( isset( $args[0], $args[1] ) && (int) $args[1] > 0 ) {
				as_unschedule_action( self::RANGE_HOOK, $args, Queue::GROUP );
			}
		}
	}

	/**
	 * Whether every source's first range (ID 0) runs or is due within the minute: such runs cover everything from the
	 * start.
	 *
	 * @return bool
	 */
	private static function first_ranges() {
		$names = array_keys( Sources::all() );
		if ( ! $names ) {
			return false;
		}
		foreach ( $names as $name ) {
			$args    = array( (string) $name, 0 );
			$near    = array(
				'hook'         => self::RANGE_HOOK,
				'group'        => Queue::GROUP,
				'args'         => $args,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() + MINUTE_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => 1,
			);
			$running = array(
				'hook'     => self::RANGE_HOOK,
				'group'    => Queue::GROUP,
				'args'     => $args,
				'status'   => \ActionScheduler_Store::STATUS_RUNNING,
				'per_page' => 1,
			);
			if ( array() === (array) as_get_scheduled_actions( $near, 'ids' ) && array() === (array) as_get_scheduled_actions( $running, 'ids' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an action of the hook in the plugin's group has the status (due by $before, when given).
	 *
	 * @param string   $hook   Hook.
	 * @param string   $status Action Scheduler status.
	 * @param int|null $before Only actions due by this time.
	 * @return bool
	 */
	private static function any( $hook, $status, $before = null ) {
		$query = array(
			'hook'     => $hook,
			'group'    => Queue::GROUP,
			'status'   => $status,
			'per_page' => 1,
		);
		if ( null !== $before ) {
			$query['date']         = as_get_datetime_object( (int) $before );
			$query['date_compare'] = '<=';
		}
		return array() !== (array) as_get_scheduled_actions( $query, 'ids' );
	}

	/**
	 * Whether any source has finished a build: the daily repair exists from then on (Indexer schedules it there),
	 * whether or not search went live.
	 *
	 * @return bool
	 */
	public static function built() {
		foreach ( Indexer::state() as $state ) {
			if ( ! empty( $state['done_once'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedules the daily check once (after the first complete index). Without an Action Scheduler copy loaded nothing
	 * is scheduled (every admin screen says one is needed).
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, null, Queue::GROUP ) ) {
			as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), Queue::GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * The daily action: the first range of every source, each chaining its next.
	 */
	public static function daily() {
		// Rows a clean-up plugin deleted while the plugin is active come back empty, so no stale notoptions mark can
		// hide them: one primary-key read per row.
		Activation::add_rows();
		// Whatever should be building and is not (a stopped rebuild, a changed schema) starts first.
		Indexer::recover();
		$connection = Connection::get();
		if ( null !== $connection ) {
			self::drop_old_content( $connection );
		}
		// The products collection a change to the free plan left on the server, when its deletion failed.
		Indexer::drop_owed();
		// Every content item past the plan's cap, once: also while the index is full (a deletion), where the ranges
		// below hold back a large number of strays.
		Queue::trim();
		// Changes kept from an outage whose resend ended without a usable connection (or was removed): it is scheduled
		// again, and waits as long as nothing can send them.
		Queue::resend_kept();
		if ( null !== $connection && isset( Sources::all()['products'] ) && null === Fields::known( $connection['prefix'] . 'products' ) && ! Fields::waiting() ) {
			// The products collection's fields are not known (a read failed at the switch): attribute search is off
			// until they are.
			Fields::read( $connection, $connection['prefix'] . 'products' );
		}
		foreach ( array_keys( Sources::all() ) as $name ) {
			as_enqueue_async_action( self::RANGE_HOOK, array( $name, 0 ), Queue::GROUP, true, self::PRIORITY );
		}
	}

	/** Seconds a dated collection is left alone by drop_old_content(): a start may have just made it. */
	const YOUNG_COLLECTION = 3600;

	/**
	 * The content collections this site made (the index state's collection and previous, as each state was saved;
	 * note_made()), so the daily check deletes only its own (drop_old_content()), never another site's on the same
	 * server and prefix. Not autoloaded.
	 */
	const MADE = 'gorilla_search_content_made';

	/** The most names MADE keeps: the oldest go first (a server that never answers a delete). */
	const MADE_MAX = 50;

	/**
	 * The index state was saved (update_option_gorilla_search_index): the content state's collection and previous
	 * are names this site made.
	 *
	 * @param mixed $old   The state before.
	 * @param mixed $value The state now.
	 */
	public static function note_made( $old, $value ) {
		$state = is_array( $value ) && isset( $value['content'] ) && is_array( $value['content'] ) ? $value['content'] : array();
		$made  = self::made();
		$added = false;
		foreach ( array( 'collection', 'previous' ) as $key ) {
			$name = isset( $state[ $key ] ) && is_string( $state[ $key ] ) ? $state[ $key ] : '';
			if ( '' !== $name && ! in_array( $name, $made, true ) ) {
				$made[] = $name;
				$added  = true;
			}
		}
		if ( $added ) {
			update_option( self::MADE, array_slice( $made, -self::MADE_MAX ), false );
		}
	}

	/**
	 * The content collections this site made (MADE).
	 *
	 * @return string[]
	 */
	private static function made() {
		$made = get_option( self::MADE, array() );
		return is_array( $made ) ? array_values( array_filter( $made, 'is_string' ) ) : array();
	}

	/**
	 * An own server's content collections this site made that search no longer uses: a rebuild that went live
	 * deletes the collection before it once, and when that failed the old one stays on the server, where it may hold
	 * the text of posts from before the text was switched off. Tried again here each day until they are gone. Only
	 * names in MADE (never one by its pattern alone: another site may use the same server and prefix), only while the
	 * content index is complete (no rebuild runs), where the alias answers which collection is live, and never one
	 * made within the last hour; the state's own collections stay. A name the server no longer lists is forgotten.
	 * On the service the control plane drops them.
	 *
	 * @param array $connection The usable connection.
	 */
	private static function drop_old_content( array $connection ) {
		$made = self::made();
		if ( 'hosted' === $connection['source'] || ! isset( Sources::all()['content'] ) || array() === $made ) {
			return;
		}
		$client = new Client( $connection );
		$alias  = $connection['prefix'] . 'content';
		$live   = $client->get_collection( $alias );
		if ( ! $live['ok'] || ! isset( $live['body']['name'] ) ) {
			return;
		}
		$listed = $client->list_collections();
		if ( ! $listed['ok'] ) {
			return;
		}
		// Read after the list: a rebuild started meanwhile shows here, and nothing is deleted while one runs.
		$all   = Indexer::state( true );
		$state = isset( $all['content'] ) ? $all['content'] : array();
		if ( ! isset( $state['status'] ) || 'done' !== $state['status'] ) {
			return;
		}
		$keep   = array( (string) $live['body']['name'], isset( $state['collection'] ) ? (string) $state['collection'] : '', isset( $state['previous'] ) ? (string) $state['previous'] : '' );
		$on     = array();
		$remain = array();
		foreach ( (array) $listed['body'] as $collection ) {
			if ( is_array( $collection ) && isset( $collection['name'] ) ) {
				$on[] = (string) $collection['name'];
			}
		}
		foreach ( $made as $name ) {
			if ( ! in_array( $name, $on, true ) ) {
				// Gone from the server (deleted, or another server's): forgotten.
				continue;
			}
			// Only a name this plugin makes for this alias, <alias>_<unix time>, and not one search may use.
			if ( in_array( $name, $keep, true ) || 1 !== preg_match( '/^' . preg_quote( $alias, '/' ) . '_([0-9]+)$/D', $name, $time ) || abs( time() - (int) $time[1] ) < self::YOUNG_COLLECTION ) {
				$remain[] = $name;
				continue;
			}
			$deleted = $client->delete_collection( $name );
			if ( ! $deleted['ok'] && 404 !== (int) $deleted['status'] ) {
				$remain[] = $name;
			}
		}
		if ( $remain !== $made ) {
			update_option( self::MADE, $remain, false );
		}
	}

	/**
	 * The last check's result per source: missing, stale, stray, checked, ranges, time.
	 *
	 * @return array<string,array>
	 */
	public static function result() {
		$result = get_option( self::OPTION, array() );
		return is_array( $result ) ? $result : array();
	}

	/**
	 * The range action.
	 *
	 * @param string $name Source.
	 * @param int    $lo   First ID of the range.
	 */
	public static function range_action( $name, $lo ) {
		self::run_range( $name, $lo );
	}

	/**
	 * Checks one range and, unless told not to, queues the next one.
	 *
	 * @param string $name  Source.
	 * @param int    $lo    First ID of the range.
	 * @param bool   $chain Queue the next range as its own action.
	 * @param bool   $again Checked again after its alias was pointed again (once only).
	 * @return bool Whether the range was checked.
	 */
	public static function run_range( $name, $lo, $chain = true, $again = false ) {
		$name       = (string) $name;
		$lo         = max( 0, (int) $lo );
		$hi         = $lo + self::RANGE;
		$connection = Connection::get();
		$source     = Sources::get( $name );
		if ( null === $connection || null === $source ) {
			return false;
		}
		$client = new Client( $connection );
		$alias  = $connection['prefix'] . $name;
		if ( 0 === $lo ) {
			// Read again when the range is checked again after a re-point: the first read met no index.
			self::$until = self::index_max( $client, $alias );
		}
		$export = $client->export( $alias, 'wp_id:[' . $lo . '..' . ( $hi - 1 ) . ']', array( 'id', 'wp_id', 'fields_hash' ) );
		if ( ! $export['ok'] ) {
			// The index could not be read: nothing is called missing on that account; any other failure skips this
			// range only. No index at all: nothing to check, and a source that was done has lost its index on the
			// server (a node restored or emptied), so it is built again (Indexer::lost()).
			if ( 'not_found' !== $export['error'] ) {
				self::record( $name, $lo, 0, 0, 0, 0, 0, 1 );
				self::next( $name, $hi, $chain, $source, true );
			} elseif ( ! $again && 'pointed' === Indexer::lost( $name ) ) {
				// The alias was pointed again: this range is checked now, once, and the chain goes on from it (a node
				// that still answers not found is not asked again today). No index at all still checks and chains nothing.
				return self::run_range( $name, $lo, $chain, true );
			}
			return false;
		}
		if ( 0 === $lo ) {
			// The alias answers: a lost alias's hourly checks are over, by itself or not.
			Indexer::forget_soon( $name );
		}
		$index  = array();
		$doc_of = array();
		foreach ( (array) $export['body'] as $doc ) {
			if ( isset( $doc['wp_id'], $doc['id'] ) ) {
				$index[ (int) $doc['wp_id'] ]  = isset( $doc['fields_hash'] ) ? (string) $doc['fields_hash'] : '';
				$doc_of[ (int) $doc['wp_id'] ] = (string) $doc['id'];
			}
		}
		try {
			$store = $source->range( $lo, $hi );
		} catch ( \RuntimeException $e ) {
			// The store could not be read: nothing is called stray on that account.
			self::record( $name, $lo, 0, 0, 0, 0, 0, 1 );
			self::next( $name, $hi, $chain, $source, true );
			return false;
		}
		$missing = array();
		$skipped = Sources::skipped( $name );
		foreach ( array_diff_key( $store, $index ) as $id => $hash ) {
			// Left out on purpose (the document filter, a rejected line) and not changed since: not missing.
			if ( ! isset( $skipped[ $id ] ) || $skipped[ $id ] !== $hash ) {
				$missing[] = $id;
			}
		}
		$stray = array_keys( array_diff_key( $index, $store ) );
		$stale = array();
		foreach ( array_intersect_key( $store, $index ) as $id => $hash ) {
			if ( $hash !== $index[ $id ] ) {
				$stale[] = $id;
			}
		}
		if ( $missing || $stale ) {
			Queue::add( $name, array_merge( $missing, $stale ) );
		}
		if ( count( $stray ) > self::MAX_STRAY && count( $stray ) * 2 > count( $index ) ) {
			// Most of a range gone at once is no drift but a failure somewhere: a rebuild sorts it out safely.
			$held  = count( $stray );
			$stray = array();
		}
		$removed = 0;
		foreach ( array_chunk( $stray, 100 ) as $chunk ) {
			$ids = array();
			foreach ( $chunk as $id ) {
				$ids[] = (int) $doc_of[ $id ];
			}
			$answer   = $client->delete_documents( $alias, 'id:[' . implode( ',', $ids ) . ']' );
			$removed += $answer['ok'] && isset( $answer['body']['num_deleted'] ) ? (int) $answer['body']['num_deleted'] : 0;
		}
		self::record( $name, $lo, count( $store ), count( $missing ), count( $stale ), $removed, isset( $held ) ? $held : 0 );
		self::next( $name, $hi, $chain, $source );
		return true;
	}

	/**
	 * The highest wp_id in the index, found at a run's first range: documents of a post type no longer chosen can
	 * lie above the store's own highest ID and must still be reached.
	 *
	 * @var int
	 */
	private static $until = 0;

	/** Failed MAX(ID) reads in one run after which one no longer carries the chain on. */
	const MAX_FAILED = 3;

	/**
	 * How many documents the index held at a run's first range (the same request as $until; -1 when unknown): Status
	 * shows it as the products in search.
	 *
	 * @var int
	 */
	private static $documents = -1;

	/**
	 * When $documents was read (Status compares it with the last build's finish).
	 *
	 * @var int
	 */
	private static $counted_at = 0;

	/**
	 * Queues the next range while the store or the index has IDs beyond this one.
	 *
	 * @param string $name   Source.
	 * @param int    $hi     The next range's first ID.
	 * @param bool   $chain  Whether to queue it.
	 * @param Source $source Source.
	 * @param bool   $failed Whether this range was already counted as unreadable.
	 */
	private static function next( $name, $hi, $chain, Source $source, $failed = false ) {
		if ( ! $chain ) {
			return;
		}
		$result = self::result();
		$until  = isset( $result[ $name ]['until'] ) ? (int) $result[ $name ]['until'] : 0;
		try {
			$max = $source->max_id();
		} catch ( \RuntimeException $e ) {
			// The store's highest ID could not be read: the run counts it as unreadable and goes on to the next
			// range, whose own read decides, never treating the failure as "no higher ID"; after MAX_FAILED unreadable
			// reads in one run it goes on only as far as the index's own highest ID requires.
			$misses = ( isset( $result[ $name ]['max_failed'] ) ? (int) $result[ $name ]['max_failed'] : 0 ) + 1;
			if ( isset( $result[ $name ] ) ) {
				// Counted on its own for the bound, and in failed (the run's unreadable ranges; not on Status yet) unless
				// this range was counted there already: one range, one count.
				$result[ $name ]['max_failed'] = $misses;
				if ( ! $failed ) {
					$result[ $name ]['failed'] = ( isset( $result[ $name ]['failed'] ) ? (int) $result[ $name ]['failed'] : 0 ) + 1;
				}
				update_option( self::OPTION, $result, false );
			}
			$max = $misses <= self::MAX_FAILED ? $hi : -1;
		}
		if ( $hi <= $max || $hi <= $until ) {
			as_enqueue_async_action( self::RANGE_HOOK, array( $name, $hi ), Queue::GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * The index's highest wp_id (0 when unknown).
	 *
	 * @param Client $client Client.
	 * @param string $alias  Alias.
	 * @return int
	 */
	private static function index_max( Client $client, $alias ) {
		$answer = $client->search(
			$alias,
			array(
				'q'                => '*',
				'query_by'         => 'title',
				'sort_by'          => 'wp_id:desc',
				'per_page'         => 1,
				'include_fields'   => 'wp_id',
				// No curation hides or pins a document here: both names of the one switch, as text in the address.
				'enable_curations' => 'false',
				'enable_overrides' => 'false',
			)
		);

		self::$counted_at = time();
		self::$documents  = $answer['ok'] && isset( $answer['body']['found'] ) && is_numeric( $answer['body']['found'] ) ? max( 0, (int) $answer['body']['found'] ) : -1;
		return $answer['ok'] && isset( $answer['body']['hits'][0]['document']['wp_id'] ) ? (int) $answer['body']['hits'][0]['document']['wp_id'] : 0;
	}

	/**
	 * Adds one range to the source's result. The range that follows the last one continues its run; any other range
	 * (0 included) starts a new result.
	 *
	 * @param string $name    Source.
	 * @param int    $lo      First ID of the range.
	 * @param int    $checked Indexable IDs in the range.
	 * @param int    $missing Missing.
	 * @param int    $stale   Stale.
	 * @param int    $stray   Stray (deleted).
	 * @param int    $held    Stray not deleted (too many at once).
	 * @param int    $failed  Ranges that could not be read.
	 */
	private static function record( $name, $lo, $checked, $missing, $stale, $stray, $held = 0, $failed = 0 ) {
		$all          = self::result();
		$prev         = 0 !== $lo && isset( $all[ $name ]['next'] ) && (int) $all[ $name ]['next'] === $lo ? $all[ $name ] : array();
		$sum          = function ( $key, $add ) use ( $prev ) {
			return ( isset( $prev[ $key ] ) ? (int) $prev[ $key ] : 0 ) + (int) $add;
		};
		$all[ $name ] = array(
			'checked'    => $sum( 'checked', $checked ),
			'missing'    => $sum( 'missing', $missing ),
			'stale'      => $sum( 'stale', $stale ),
			'stray'      => $sum( 'stray', $stray ),
			'held'       => $sum( 'held', $held ),
			'failed'     => $sum( 'failed', $failed ),
			'until'      => 0 === $lo ? self::$until : ( isset( $prev['until'] ) ? (int) $prev['until'] : 0 ),
			'documents'  => 0 === $lo ? self::$documents : ( isset( $prev['documents'] ) ? (int) $prev['documents'] : -1 ),
			'counted'    => 0 === $lo ? self::$counted_at : ( isset( $prev['counted'] ) ? (int) $prev['counted'] : 0 ),
			'ranges'     => $sum( 'ranges', 1 ),
			'max_failed' => isset( $prev['max_failed'] ) ? (int) $prev['max_failed'] : 0,
			'started'    => isset( $prev['started'] ) ? (int) $prev['started'] : time(),
			'time'       => time(),
			'next'       => $lo + self::RANGE,
		);
		update_option( self::OPTION, $all, false );
	}
}
