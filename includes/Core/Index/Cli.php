<?php
/**
 * File: includes/Core/Index/Cli.php
 * Version: 0.1.14
 * Description: `wp gorilla-search`, loaded only under WP-CLI. Each
 *              subcommand goes through the code the queue uses: index (Queue::run_batch), rebuild (Indexer::start,
 *              then its batches run here), repair (Repair::run_range over every range) and status (reads only;
 *              never prints a key). On a hosted store that is stopped (Connection::get() null, Connection::stored() not), index, rebuild and repair
 *              say so and send nothing; so do they on a site without Action Scheduler, which they need (status
 *              still answers). The rebuild's help says the site's search goes on as it is now; a rebuild
 *              that did not start points to Problems on the Statistics tab where there is one (Pro), on the Tools tab
 *              otherwise.
 *              A store that refuses the claim (Action Scheduler's tables in use before its migration is finished, the
 *              group not yet known to its post store) ends the run here with a warning: the background work runs the
 *              queue instead.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Licence;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Indexes the store into Gorilla Search.
 */
final class Cli {

	/**
	 * Registers the command (cli_init).
	 */
	public static function register() {
		\WP_CLI::add_command( 'gorilla-search', self::class );
	}

	/**
	 * The sources a --source option names: every one, or the one named.
	 *
	 * @param array $assoc Options.
	 * @return array<string,Source>
	 */
	private function sources( array $assoc ) {
		$all = Sources::all();
		if ( ! isset( $assoc['source'] ) ) {
			return $all;
		}
		$name = (string) $assoc['source'];
		if ( ! isset( $all[ $name ] ) ) {
			\WP_CLI::error( sprintf( 'Unknown source "%s". Known: %s.', sanitize_key( $name ), implode( ', ', array_keys( $all ) ) ) );
		}
		return array( $name => $all[ $name ] );
	}

	/**
	 * Stops when Action Scheduler is not loaded: index, rebuild and repair queue their work and retries through it.
	 */
	private function background() {
		if ( ! Plugin::background() ) {
			\WP_CLI::error( 'Gorilla Search needs the Action Scheduler plugin for this command (WooCommerce includes it). Install and activate it, then run the command again.' );
		}
	}

	/**
	 * Stops when the site is not connected.
	 */
	private function connected() {
		$connection = Connection::stored();
		if ( null === $connection ) {
			\WP_CLI::error( 'Gorilla Search is not connected on this site.' );
		}
		if ( null === Connection::get() ) {
			\WP_CLI::error( sprintf( 'Gorilla Search is stopped on this site (%s), so the search server gets nothing from it. See the plugin\'s page.', sanitize_key( Licence::stop_reason( $connection ) ) ) );
		}
	}

	/**
	 * Indexes the given IDs now.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Post or product IDs.
	 *
	 * [--source=<source>]
	 * : products or content (default: products when WooCommerce is active).
	 *
	 * @param array $args  IDs.
	 * @param array $assoc Options.
	 */
	public function index( $args, $assoc ) {
		$this->background();
		$this->connected();
		$all  = Sources::all();
		$name = isset( $assoc['source'] ) ? (string) $assoc['source'] : ( isset( $all['products'] ) ? 'products' : 'content' );
		$this->sources( array( 'source' => $name ) );
		$ids = array_values( array_filter( array_map( 'intval', (array) $args ) ) );
		foreach ( array_chunk( $ids, Queue::BATCH ) as $chunk ) {
			try {
				Queue::run_batch( $name, $chunk );
			} catch ( \RuntimeException $e ) {
				\WP_CLI::warning( $e->getMessage() );
			}
		}
		\WP_CLI::success( sprintf( '%d sent to the %s index.', count( $ids ), $name ) );
	}

	/**
	 * Builds a new index (every source, or one); the site's search goes on as it is now until it is complete.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : products or content.
	 *
	 * [--queue]
	 * : Only queue it for Action Scheduler instead of running the batches here.
	 *
	 * [--force]
	 * : Start over even when a rebuild is running (one that stopped, for example).
	 *
	 * @param array $args  Unused.
	 * @param array $assoc Options.
	 */
	public function rebuild( $args, $assoc ) {
		$this->background();
		$this->connected();
		$sources = $this->sources( $assoc );
		// Where the problems are listed: Pro's Statistics tab, or Tools in the free edition.
		$tab = Page::statistics_tab() ? 'Statistics' : 'Tools';
		foreach ( array_keys( $sources ) as $name ) {
			\WP_CLI::log( Indexer::start( $name, ! empty( $assoc['force'] ) ) ? "{$name}: started." : "{$name}: not started (one is running, or it could not start: Problems on the {$tab} tab says why)." );
		}
		if ( ! empty( $assoc['queue'] ) ) {
			return;
		}
		$this->drain();
		foreach ( array_intersect_key( Indexer::state(), $sources ) as $name => $state ) {
			\WP_CLI::log( sprintf( '%s: %s, %d documents.', $name, isset( $state['status'] ) ? $state['status'] : '?', isset( $state['indexed'] ) ? (int) $state['indexed'] : 0 ) );
		}
	}

	/**
	 * Runs the daily check now, every range, and queues what differs.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : products or content.
	 *
	 * @param array $args  Unused.
	 * @param array $assoc Options.
	 */
	public function repair( $args, $assoc ) {
		$this->background();
		$this->connected();
		foreach ( $this->sources( $assoc ) as $name => $source ) {
			try {
				$max = (int) $source->max_id();
			} catch ( \RuntimeException $e ) {
				// The store's highest ID unknown: the index's own highest still decides after the first range.
				\WP_CLI::warning( "{$name}: the store's highest ID could not be read; checking as far as the index reaches, so IDs above the index's highest are not checked. Run it again." );
				$max = 0;
			}
			for ( $lo = 0; $lo <= $max; $lo += Repair::RANGE ) {
				if ( ! Repair::run_range( $name, $lo, false ) ) {
					\WP_CLI::warning( "{$name}: the index could not be read for IDs from {$lo}." );
				}
				if ( 0 === $lo ) {
					// The index may hold IDs above the store's own highest (a post type no longer chosen).
					$first = Repair::result();
					$max   = max( $max, isset( $first[ $name ]['until'] ) ? (int) $first[ $name ]['until'] : 0 );
				}
			}
			$result = Repair::result();
			$r      = isset( $result[ $name ] ) ? $result[ $name ] : array();
			\WP_CLI::log( sprintf( '%s: missing %d, stale %d, stray %d.', $name, isset( $r['missing'] ) ? (int) $r['missing'] : 0, isset( $r['stale'] ) ? (int) $r['stale'] : 0, isset( $r['stray'] ) ? (int) $r['stray'] : 0 ) );
		}
		Queue::flush();
		$this->drain();
	}

	/**
	 * Shows each index's state, the queue and the last check (it takes no arguments).
	 */
	public function status() {
		$connection = Connection::stored();
		if ( null === $connection ) {
			\WP_CLI::log( 'Connection: none.' );
		} else {
			$reason = Licence::stop_reason( $connection );
			\WP_CLI::log( '' === $reason ? 'Connection: connected.' : sprintf( 'Connection: stopped (%s).', sanitize_key( $reason ) ) );
		}
		$state  = Indexer::state();
		$result = Repair::result();
		foreach ( array_keys( Sources::all() ) as $name ) {
			$s = isset( $state[ $name ] ) ? $state[ $name ] : array();
			$r = isset( $result[ $name ] ) ? $result[ $name ] : array();
			\WP_CLI::log(
				sprintf(
					'%s: index %s (%s, %d documents); last check %s: missing %d, stale %d, stray %d.',
					$name,
					isset( $s['collection'] ) ? sanitize_key( $s['collection'] ) : 'none',
					isset( $s['status'] ) ? sanitize_key( $s['status'] ) : 'not built',
					isset( $s['indexed'] ) ? (int) $s['indexed'] : 0,
					isset( $r['time'] ) ? gmdate( 'Y-m-d H:i', (int) $r['time'] ) . ' UTC' : 'never',
					isset( $r['missing'] ) ? (int) $r['missing'] : 0,
					isset( $r['stale'] ) ? (int) $r['stale'] : 0,
					isset( $r['stray'] ) ? (int) $r['stray'] : 0
				)
			);
		}
		$stalled = Queue::stalled();
		\WP_CLI::log( null === $stalled ? 'Queue: moving.' : sprintf( 'Queue: stalled, %d waiting since %s UTC.', (int) $stalled['pending'], gmdate( 'Y-m-d H:i', (int) $stalled['since'] ) ) );
	}

	/**
	 * Runs Gorilla Search's due actions here until none is left. A store that refuses the claim (its migration not
	 * finished, the group not yet known to it) has nothing to claim here: one warning, and the background work runs
	 * the queue instead; only a claim that was made is released.
	 */
	private function drain() {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$store = \ActionScheduler::store();
		for ( $round = 0; $round < 100000; $round++ ) {
			try {
				$claim = $store->stake_claim( 10, null, array(), Queue::GROUP );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::warning( 'The queue could not be run here (Action Scheduler is still moving its data). The background work will run it instead.' );
				return;
			}
			$ids = $claim->get_actions();
			foreach ( $ids as $action_id ) {
				\ActionScheduler::runner()->process_action( $action_id, 'WP-CLI gorilla-search' );
			}
			$store->release_claim( $claim );
			if ( ! $ids ) {
				return;
			}
			Queue::flush();
			wp_cache_flush_runtime();
		}
	}
}
