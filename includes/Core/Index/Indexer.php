<?php
/**
 * File: includes/Core/Index/Indexer.php
 * Version: 0.1.53
 * Description: The full index and the rebuild. start() creates
 *              <prefix><source>_<unix time> with the source's schema and queues batches of 250 by ID at priority 10
 *              (edits at 5 go first); search keeps answering from the alias <prefix><source> until the new collection
 *              holds exactly what the store has, then the alias is switched (on a shared node by the control plane:
 *              a store key has no aliases:* right) and the old collection dropped. Edits during a rebuild are written
 *              to both collections (Queue::run_batch, via targets()) and counted, so none is lost at the switch. The
 *              first complete index makes search live. State per source in the option gorilla_search_index (not
 *              autoloaded), read fresh and tied to the connection it started with, so a batch still running when the
 *              connection changes cannot bring an old rebuild back. A rebuild that stopped, failed or no longer fits
 *              the schema is started again by itself (recover(), on admin and cron requests), and one whose batches stop
 *              without a word at the same point is resumed at most MAX_STALLS times (stalled(): no move for
 *              STALLED_AFTER, the one rule the recovery and the Tools tab's Rebuild anyway read); abandoned collections of the
 *              store's prefix are removed when a new one starts. On a store's own server a new collection is linked to
 *              the synonym sets the live one is linked to (Typesense 30 applies a set only to a linked collection);
 *              when the server no longer has one (404), it is made again without sets. There every new collection
 *              carries this site's mark in its metadata (SiteMark, 1.0.1), so a second site connecting with the same
 *              prefix is asked first; a server that refuses the metadata (400) gets the collection without it, and
 *              remove_abandoned() never deletes a collection with another site's mark.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\Options;
use GorillaSearch\Core\Search\Fields;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\SiteMark;
use GorillaSearch\Plugin;

/**
 * The index builder.
 *
 * The name check is_ours() matches a collection name whole (a name a server lists with a trailing newline is not ours). A started
 * rebuild stores total, the count of what it will index, for Status's progress, but only from a Countable_Source;
 * the count is taken before the collection is made, a count that fails fails the start (retried), and the total is
 * never below 0. restarts() is the one rule for which stopped index recover() starts again; settle_live() makes
 * search live when two sources finish at once. queued_start_list() and starts_of() tell Status what is
 * queued; queue_rebuild() is the one forced start (Status, a changed setting, the recovery of a forced start).
 *
 * A hosted switch asks "empty": true only when the source counted 0 (or cannot count and the build sent 0) and the
 * new collection holds 0, so an empty source goes live; a refusal ends the rebuild with search on the collection it
 * had, and a switch that got no verdict keeps the complete collection and tries again. search_can_be_live() is the
 * one go-live rule (every chosen source done); rebuild_allowed_at() lets the admin's button start a source again
 * an hour after its last start unless it failed; stopped_for_good() is the one support-only rule for Status. A
 * rebuild keeps the serving index's finish time (this connection's only), so Status keeps its in-search figure.
 *
 * A hosted store's collection is made by the control plane (make()), never with the store's write key, which may
 * not create or change one. blocked, from the collection call or the alias switch, ends the connection
 * (Licence::block()). missing() starts a source again when the daily repair finds its alias gone, under the
 * recovery's back-off. running() counts only the sources this edition has; set_aside() marks the products' running
 * build incomplete and cancels their queued work on a switch to the free edition; deleted_plugin() forgets the
 * products' could-not-start entries when WooCommerce is deleted.
 *
 * While the service says the index is full (Licence::index_full()) no start runs, a capped one
 * included (the narrowed key would refuse a new collection's imports too): a start refused for it is wanted for later
 * (rebuild_wanted, as during a licence stop), and a rebuild batch the narrowed key refuses ends that rebuild without a
 * refused-key problem: the notice already says why. set_aside() also takes the products aside on a change to the free
 * plan (Licence::plan_changed()); on the same server drop_products() then deletes the products collection (only names
 * of ours: the one the alias names and the state's own) and clears the products state, so nothing stale stays readable
 * and a paid plan builds them from scratch. A deletion that failed is owed (DROP) and tried again by the daily check,
 * only while the store is on the free plan; a new connection owes nothing.
 */
final class Indexer {

	const OPTION       = 'gorilla_search_index';
	const EXTRA        = 'gorilla_search_index_extra';
	const START_HOOK   = 'gorilla_search_index_start';
	const REBUILD_HOOK = 'gorilla_search_index_rebuild';
	const BATCH        = 250;
	const PRIORITY     = 10;

	/**
	 * The sources whose collections a change to the free plan left on the same server to delete (drop_products()):
	 * tried again by the daily check. Read fresh, so its row always exists (Activation::add_rows()); not autoloaded.
	 */
	const DROP = 'gorilla_search_index_drop';

	/** The problem a deletion drop_products() could not make leaves (Status words it). */
	const LEFT_ON_SERVER = 'left_on_server';

	/** Failed attempts of one rebuild batch or start before the rebuild is left to recover() (daily or admin). */
	const MAX_ATTEMPTS = 5;

	/** A running rebuild without progress for this long and without a queued batch has stopped (a fatal, a timeout). */
	const STALLED_AFTER = 1800;

	/** Times the same stopped batch is queued again before the rebuild stops. */
	const MAX_STALLS = 3;

	/** The share (percent) of items a build may fail to make and still replace what search reads. */
	const UNBUILT_SHARE = 5;

	/** How many items a build could not make are kept to be queued again after the switch. */
	const UNBUILT_KEPT = 1000;

	/** Action Scheduler lock types that reserve a new collection's stamp: this, the source, '-', the stamp's row. */
	const STAMP_LOCK = 'gorilla-search-stamp-';

	/** Lock rows per source a stamp is reserved in (stamp modulo this). */
	const STAMP_ROWS = 4;

	/** Rebuild search index starts a source again at most once in this time, unless its last build failed. */
	const REBUILD_COOLDOWN = HOUR_IN_SECONDS;

	/** Errors no retry can fix: the key was removed, the collection is gone. */
	const PERMANENT = array( 'unauthorized', 'forbidden', 'not_found' );

	/**
	 * A start's errors no quick retry can fix: PERMANENT and the collection call's own (a schema
	 * refused, or too large to send). Not the rebuild batches'.
	 */
	const START_PERMANENT = array( ...self::PERMANENT, ...self::SCHEMA_CODES, ...self::STOP_CODES );

	/** The problems a start writes about itself (not about the key): a successful start forgets them. */
	const START_PROBLEMS = array( 'no_connection', 'no_source', 'schema_refused', 'not_on_plan', 'blocked' );

	/**
	 * A re-point's answers that say the collection itself cannot take the alias: only these rebuild a lost alias's
	 * index (named, not everything but a list).
	 */
	const UNUSABLE = array( 'not_found', 'refused', 'conflict', 'collection_empty', 'rejected' );

	/** A switch's answers that say nothing either way: the collection is kept and the switch tried again. */
	const NO_VERDICT = array( ...self::SAID_NOTHING, 'not_connected' );

	/** Answers that said nothing either way: the base of NO_VERDICT and HOURLY. */
	const SAID_NOTHING = array( ...Client::LOST, 'busy', 'rate_limited', 'no_answer' );

	/** The collection call's answers that its schema can never pass: Status says them for support (schema_refused). */
	const SCHEMA_CODES = array( 'bad_request', 'schema_too_large' );

	/**
	 * The service's stops answered to the collection call: the daily check handles the stop or the update; no quick
	 * retry sends the schema again meanwhile.
	 */
	const STOP_CODES = array( 'licence_ended', 'no_search_plan', 'store_unknown', 'contract' );

	/**
	 * Wires the actions.
	 */
	public static function boot() {
		add_action( self::START_HOOK, array( __CLASS__, 'start_all' ), 10, 2 );
		add_action( self::REBUILD_HOOK, array( __CLASS__, 'run_rebuild_batch' ), 10, 3 );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		// A row added anew (deleted meanwhile, then saved): the same check against nothing saved before.
		add_action( 'add_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_added' ), 10, 2 );
		if ( is_admin() || wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'maybe_recover' ), 20 );
		}
	}

	/**
	 * The post types to search changed: the content index is built again, so a type no longer chosen leaves search
	 * at once, not at the next daily check. Only once an index exists.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $new_value New settings.
	 */
	public static function on_settings_saved( $old_value, $new_value ) {
		// A row never saved holds no post_types and reads as the default (activation writes the row), as
		// PageCache::on_settings_saved() reads it.
		if ( Settings::previous_write() ) {
			// An edition switch writing down what the previous edition searched: nothing indexed changes.
			return;
		}
		$default = Settings::defaults()['post_types'];
		// Only the content types decide the content index: products are their own source, so choosing Products (or not)
		// never rebuilds the content collection.
		$before = array_values( array_diff( (array) ( is_array( $old_value ) && isset( $old_value['post_types'] ) ? $old_value['post_types'] : $default ), array( 'product' ) ) );
		$after  = array_values( array_diff( (array) ( is_array( $new_value ) && isset( $new_value['post_types'] ) ? $new_value['post_types'] : $default ), array( 'product' ) ) );
		if ( ! Plugin::pro() ) {
			// The free edition reads a choice with no content type as its defaults (Settings::get()): compare what it
			// searches, so its first save after a switch from Pro rebuilds nothing already rebuilt.
			$before = array() === $before ? array( 'post', 'page' ) : $before;
			$after  = array() === $after ? array( 'post', 'page' ) : $after;
		}
		sort( $before );
		sort( $after );
		if ( $before === $after ) {
			return;
		}
		// Read fresh: a stale mark on the state must not hide the content index.
		$state = self::state( true );
		if ( isset( $state['content'] ) && null !== Connection::get() ) {
			if ( Plugin::background() ) {
				self::queue_rebuild( 'content' );
			} else {
				// Nothing runs background work now: the rebuild is owed, and the recovery starts it once something does.
				self::want_rebuild( 'content' );
			}
		}
	}

	/**
	 * The settings row added anew (add_option_gorilla_search): as a save over a row that held nothing.
	 *
	 * @param string $option The option's name.
	 * @param mixed  $value  The settings saved.
	 */
	public static function on_settings_added( $option, $value ) {
		self::on_settings_saved( array(), $value );
	}

	/**
	 * The state of every source: [ source => [ collection, previous, status, last, indexed, generation, schema, ... ] ].
	 *
	 * @param bool $fresh Read the database, not this request's cache (another process may have written it).
	 * @return array<string,array>
	 */
	public static function state( $fresh = false ) {
		$state = $fresh ? Options::fresh( self::OPTION, array() ) : get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Saves one source's state (over a fresh read of the others').
	 *
	 * @param string $name  Source.
	 * @param array  $state Its state.
	 */
	private static function save( $name, array $state ) {
		$all              = self::state( true );
		$state['updated'] = time();
		$all[ $name ]     = $state;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Which connection a state belongs to.
	 *
	 * @param array $connection Connection.
	 * @return string
	 */
	private static function generation( array $connection ) {
		return (string) $connection['prefix'] . '|' . (string) $connection['host'] . '|' . (int) $connection['connected_at'];
	}

	/**
	 * The version of a source's documents: its schema and what its hash covers. A change is a rebuild.
	 *
	 * @param Source $source Source.
	 * @return string
	 */
	public static function version( Source $source ) {
		// A source whose documents change without its schema says so with a DOCUMENT_VERSION constant (content's
		// excerpts come only from a manual excerpt), so an update rebuilds that source once.
		// A source kept to a plan's cap (Capped) builds the same documents as the source itself.
		$class     = get_class( $source instanceof Capped ? $source->uncapped() : $source );
		$documents = defined( $class . '::DOCUMENT_VERSION' ) ? '|' . constant( $class . '::DOCUMENT_VERSION' ) : '';
		return substr( md5( wp_json_encode( $source->schema() ) . '|' . Hash::VERSION . $documents ), 0, 12 );
	}

	/**
	 * Queues the first index of every source (a successful connect: Connect::store()); nothing is sent during the
	 * connect request itself. Without an Action Scheduler copy loaded nothing is queued (every admin screen says one is
	 * needed).
	 */
	public static function queue_start() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			Tables::ensure();
			as_enqueue_async_action( self::START_HOOK, array(), Queue::GROUP, true, self::PRIORITY );
		}
	}

	/**
	 * Forgets every index state and cancels every queued action (a new or no connection); search is not live until
	 * the new connection's index is complete.
	 */
	public static function reset() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Queue::GROUP );
		}
		// A lost alias's hourly checks belong to the connection that is going.
		delete_option( self::SOON );
		// The state's row stays, empty (none), so a stale notoptions list can never hide it.
		update_option( self::OPTION, array(), false );
		update_option( self::EXTRA, array(), false );
		// The old server's collections are the service's to drop (emptied, never deleted: read fresh).
		update_option( self::DROP, array(), false );
		delete_option( Sources::SKIPPED );
		delete_option( Repair::OPTION );
		// Changes kept from an outage belong to the old index (the new one is built whole). Emptied, never deleted: the
		// row is read fresh (Activation::add_rows()).
		update_option( Queue::DROPPED, array(), false );
		if ( Settings::get( 'live' ) ) {
			Settings::update( array( 'live' => false ) );
		}
	}

	/**
	 * A new connection to the same place (same server, port and prefix: a new key, the form saved again) keeps the
	 * index and its state; only the states' connection mark is renewed.
	 *
	 * @param array $connection The new connection.
	 */
	public static function adopt( array $connection ) {
		$all = self::state( true );
		foreach ( $all as $name => $state ) {
			if ( isset( $state['generation'] ) ) {
				$all[ $name ]['generation'] = self::generation( $connection );
			}
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Starts a new index of every source, or of one.
	 *
	 * @param string $only  One source, or '' for all.
	 * @param bool   $force Start even over a running one.
	 */
	public static function start_all( $only = '', $force = false ) {
		// One source asked for is started even when it is gone (WooCommerce deactivated): start() records why, and the
		// recovery starts it again when the source is back.
		// Blocked before this loop: each source says so on Overview; only a block during it ends the loop.
		$blocked_before = Licence::ended_by_block();
		foreach ( '' === (string) $only ? array_keys( Sources::all() ) : array( (string) $only ) as $name ) {
			self::start( $name, (bool) $force );
			if ( ! $blocked_before && Licence::ended_by_block() ) {
				// A source's start got "blocked" and the block ended the connection: the rest have nothing to start with.
				break;
			}
		}
	}

	/**
	 * Starts a new index of one source, unless one is running (or $force).
	 *
	 * @param string $name  Source.
	 * @param bool   $force Replace a running one (a changed setting, `wp gorilla-search rebuild --force`).
	 * @return bool Whether it started.
	 */
	public static function start( $name, $force = false ) {
		$name       = (string) $name;
		$connection = Connection::get();
		$source     = Sources::get( $name );
		if ( null === $connection ) {
			$stored = Connection::stored();
			if ( null !== $stored && '' !== Connection::stop_reason( $stored ) ) {
				// A licence stop: its own notice says why on the plugin's page, so no problem entry; a forced start is
				// remembered for when the stop ends.
				if ( $force ) {
					self::want_rebuild( $name );
				}
				return false;
			}
			if ( Licence::ended_by_block() ) {
				// The licence is blocked and its connection gone: Overview says that, never "no connection, it starts
				// again" (every caller, WP-CLI's loop included).
				Queue::problem_again( $name, 'blocked', 'This licence is blocked, so nothing is indexed. Contact support.' );
				return false;
			}
			return self::not_now( $name, 'no_connection', 'The index could not start: no usable connection was found. The recovery starts it again when the connection is back.', $force );
		}
		if ( 'hosted' === $connection['source'] && ! in_array( $name, Sources::ON_PLAN, true ) ) {
			// The service makes only the products and content collections: a source added
			// by a filter needs an own server; Sources::all() leaves it out on a plan, so only a start asked for by name gets here.
			self::note_not_on_plan( $name );
			return false;
		}
		if ( null === $source ) {
			return self::not_now( $name, 'no_source', 'The index could not start: this source is not available (is WooCommerce active?). The recovery starts it again when the source is back.', $force );
		}
		if ( Licence::index_full() ) {
			// The service's key may only delete now: a new index could not be filled, a capped one under a lower cap
			// included (its imports would be refused too). Its own notice says why; the start waits until the index has
			// room (the recovery starts it then). On a cap the cut-off deletions make that room: each batch's, the
			// daily check's and a plan change's (Queue::trim()), all allowed while full.
			self::want_rebuild( $name );
			return false;
		}
		$all   = self::state( true );
		$state = isset( $all[ $name ] ) ? $all[ $name ] : array();
		if ( ! $force && isset( $state['status'] ) && 'running' === $state['status'] && self::same_connection( $state, $connection ) ) {
			return false;
		}
		$client = new Client( $connection );
		$alias  = $connection['prefix'] . $name;
		// The collection the alias points at now (GET /collections/<alias> resolves it; no /aliases right needed).
		$current = $client->get_collection( $alias );
		if ( ! $current['ok'] && 'not_found' !== $current['error'] ) {
			// Not knowing what search answers from now, nothing is built (the live alias would be skipped).
			return self::failed( $name, (string) $current['error'], $state );
		}
		$previous = $current['ok'] && isset( $current['body']['name'] ) ? (string) $current['body']['name'] : '';
		if ( '' === $previous ) {
			// No index serves searches: neither this start nor a failed one carries the old finish time.
			unset( $state['finished'] );
		}
		if ( $previous === $alias ) {
			// A collection, not an alias, has the alias's name (the earlier version's naming): Typesense would refuse
			// the switch after the whole build.
			return self::failed( $name, 'alias_taken', $state, false );
		}
		$fields = array();
		// The total behind Status's "N of M", from a source that can count (Countable_Source: the built-in
		// ones, one COUNT query); any other source has no total, and a count() of its own is never called. Counted
		// before anything is made: a count the database did not answer fails the start (it is retried), never a total
		// of 0 that would make an empty index live.
		if ( $source instanceof Countable_Source ) {
			try {
				$fields['total'] = max( 0, (int) $source->count() );
			} catch ( \Throwable $e ) {
				// A database that did not answer (Sources::database_error()), or anything else a source's count()
				// throws (a missing function, a type error, another plugin's exception): the start fails, retried.
				return self::failed( $name, Sources::database_error( $e ) ? 'database' : 'count_failed', $state );
			}
		}
		$crowded = 'hosted' === $connection['source'] && isset( $state['error'] ) && 'too_many_collections' === $state['error'];
		if ( 'hosted' === $connection['source'] ) {
			// The clean-up below and up to two waits of 25 s on the service: time for all of it, from here.
			Client::extend_time( 90 );
		}
		$listed = null;
		if ( $crowded ) {
			// The node listed once for every source.
			$answer = $client->list_collections();
			if ( ! $answer['ok'] ) {
				// Without the list nothing can make room: tried again, still marked too_many_collections so the retry makes
				// room first.
				return self::failed( $name, 'too_many_collections', $state );
			}
			$listed = (array) $answer['body'];
		}
		self::remove_abandoned( $client, $alias, '' !== $previous ? array( $previous ) : array(), 'hosted' === $connection['source'], $listed );
		if ( $crowded ) {
			// The service's cap counts the whole store: the other sources' abandoned collections go too.
			self::remove_other_abandoned( $client, $connection, $name, $listed );
		}
		$collection = $alias . '_' . self::stamp( $name, array( $previous, isset( $state['collection'] ) ? (string) $state['collection'] : '' ) );
		$schema     = array(
			'name'             => $collection,
			'fields'           => self::with_kept_fields( $source->schema(), $current ),
			'token_separators' => array( '-' ),
		);
		// On a store's own server the new collection is linked to the synonym sets the live one is linked to (sets the
		// site owner made there): Typesense 30 applies a set only to a linked collection. A set the server no longer has
		// makes it refuse the collection (404): it is then asked for again without sets, so a rebuild never stops there.
		// A set an edition names through gorilla_search_synonym_sets_left_out is not linked again.
		$tries = array( array() );
		if ( 'hosted' !== $connection['source'] ) {
			$kept  = self::kept_synonym_sets( $current, $connection );
			$tries = array() !== $kept ? array( $kept, array() ) : $tries;
		}
		$created = array();
		foreach ( $tries as $sets ) {
			unset( $schema['synonym_sets'] );
			if ( array() !== $sets ) {
				$schema['synonym_sets'] = $sets;
			}
			$created = self::make( $connection, $client, $schema );
			if ( $created['ok'] || 'not_found' !== $created['error'] ) {
				break;
			}
		}
		if ( ! $created['ok'] ) {
			if ( 'blocked' === $created['error'] ) {
				// The licence is blocked: nothing more is sent, the connection that asked goes here. When
				// another connection was stored meanwhile, the start failed for this one and tries again with that one
				// (never dropped silently).
				if ( Licence::block( Licence::identity( $connection ) ) ) {
					return false;
				}
				// Another connection was stored meanwhile: what it wrote is left alone; else this start is retried with it.
				return self::other_connection_wrote( $name, $connection ) ? false : self::failed( $name, 'busy', $state );
			}
			if ( 'not_connected' === $created['error'] && self::other_connection_wrote( $name, $connection ) ) {
				// The connection changed while this start ran: the new one's state is its own.
				return false;
			}
			return self::failed( $name, (string) $created['error'], $state );
		}
		self::set_extra( $name, $collection, 0, true );
		self::save(
			$name,
			$fields + array(
				'collection' => $collection,
				'previous'   => $previous,
				'status'     => 'running',
				'last'       => 0,
				'indexed'    => 0,
				'failed'     => 0,
				'started'    => time(),
				'generation' => self::generation( $connection ),
				'schema'     => self::version( $source ),
				'done_once'  => ! empty( $state['done_once'] ),
				'recoveries' => isset( $state['recoveries'] ) ? (int) $state['recoveries'] : 0,
				// When the index that serves searches meanwhile was built (this connection's only), so Status keeps its
				// in-search figure during a rebuild.
				'finished'   => '' !== $previous && isset( $state['finished'] ) && self::same_connection( $state, $connection ) ? (int) $state['finished'] : 0,
			)
		);
		as_enqueue_async_action( self::REBUILD_HOOK, array( $name, 0 ), Queue::GROUP, true, self::PRIORITY );
		// Started: the earlier "could not start" entries of this source are no longer true.
		Queue::forget_problems( $name, self::START_PROBLEMS );
		return true;
	}

	/**
	 * Makes a new collection: a hosted store's through the control plane (its write key may not), an
	 * own server's with its admin key, carrying this site's mark (SiteMark). A hosted answer lost on the way (no answer at all, or a gateway's 502
	 * or 504, which may have passed the request on) is sent once more at once with the same name and schema, which the
	 * service answers 200 again; a 429 or another 5xx is the service asking to wait, and is not.
	 *
	 * @param array  $connection The usable connection.
	 * @param Client $client     A client for it.
	 * @param array  $schema     name, fields, token_separators.
	 * @return array The answer (ok, error).
	 */
	private static function make( array $connection, Client $client, array $schema ) {
		if ( 'hosted' !== $connection['source'] ) {
			// This site's mark beside the schema, never in it: the schema's version (version()) stays as it was.
			$made = $client->create_collection( $schema + array( 'metadata' => SiteMark::metadata() ) );
			if ( ! $made['ok'] && 400 === (int) $made['status'] ) {
				// A server that does not take a collection's metadata: made as before 1.0.1, unmarked.
				$made = $client->create_collection( $schema );
			}
			return $made;
		}
		$made = ControlPlane::collection( $schema, $connection );
		if ( ! $made['ok'] && ! empty( $made['lost'] ) ) {
			// Only an answer lost on the way (no answer, 502, 504); a 429 or another 5xx is the service asking to wait.
			$made = ControlPlane::collection( $schema, $connection );
		}
		return $made;
	}

	/**
	 * The daily repair found a source's alias missing on the server (an export answered not found, and so did a read
	 * of the alias): a node restored from a backup or emptied. A source whose index was done, under this connection,
	 * is marked incomplete (index_missing), so the recovery starts it again under its back-off (restarts()); search
	 * goes back to WordPress's own until the rebuild makes it live again. Anything else is left as it is.
	 *
	 * @param string $name Source.
	 * @return string 'pointed' (the alias pointed again), 'marked' (built again), or '' (left as it is).
	 */
	public static function lost( $name ) {
		$name       = (string) $name;
		$connection = Connection::get();
		$all        = self::state( true );
		$state      = isset( $all[ $name ] ) ? $all[ $name ] : array();
		if ( null === $connection || ! isset( $state['status'] ) || 'done' !== $state['status'] || ! self::same_connection( $state, $connection ) ) {
			return '';
		}
		$client = new Client( $connection );
		$alias  = $client->get_collection( $connection['prefix'] . $name );
		if ( $alias['ok'] || 'not_found' !== $alias['error'] ) {
			// There after all, or not known: nothing is called missing on that account. Not known because the node said
			// nothing: asked again within the hour, as for the listing and the re-point.
			if ( ! $alias['ok'] && in_array( (string) $alias['error'], self::HOURLY, true ) ) {
				self::check_again_soon( $name );
			}
			return '';
		}
		// A 404 from something in front of the node (a gateway, a deploy) is not Typesense's: the node must answer the
		// list. The alias lost while the collection it was built into stays: the alias is pointed
		// at it again, as finish() does (the control plane for a store on the service, the admin key on an own server),
		// and nothing is rebuilt; only when that fails is the index built again. Other
		// dated collections (a lost answer's, an old backup's) do not stop the rebuild, which removes them.
		$list = $client->list_collections();
		$rows = $list['ok'] && is_array( $list['body'] ) ? $list['body'] : null;
		if ( null === $rows ) {
			$error = (string) $list['error'];
			if ( in_array( $error, self::HOURLY, true ) ) {
				// The node said nothing (busy after a restore): asked again within the hour.
				self::check_again_soon( $name );
				return '';
			}
			// Any other answer (an own server's key limited to its prefix may not list; a list over the answer limit):
			// the one collection that matters is read by its name instead.
			$built = isset( $state['collection'] ) ? $client->get_collection( (string) $state['collection'] ) : array(
				'ok'    => false,
				'error' => 'not_found',
			);
			if ( $built['ok'] && is_array( $built['body'] ) ) {
				$rows = array( $built['body'] );
			} elseif ( 'not_found' === $built['error'] && 'hosted' !== $connection['source'] && in_array( $error, array( 'unauthorized', 'forbidden' ), true ) ) {
				// An own server that may not list: the alias, the export and the collection all not found are the
				// node's own word; built again.
				$rows = array();
			} else {
				if ( in_array( (string) $built['error'], self::HOURLY, true ) ) {
					self::check_again_soon( $name );
				}
				return '';
			}
		}
		foreach ( $rows as $collection ) {
			if ( is_array( $collection ) && isset( $collection['name'], $state['collection'] ) && (string) $state['collection'] === (string) $collection['name'] ) {
				// Empty on the node: pointed again only when it was meant to be empty (the build sent 0 and the source
				// counted 0, finish()'s rule); an index the node emptied is built again.
				$empty_now = isset( $collection['num_documents'] ) && 0 === (int) $collection['num_documents'];
				// Counted once: null for a source that cannot count, which finish() lets go live empty when the
				// build sent 0; -1 for a count that failed, which is no verdict and is asked again.
				$built_empty = 0 === (int) ( $state['indexed'] ?? 0 ) && 0 === (int) ( $state['total'] ?? 0 );
				$count       = $empty_now && $built_empty ? self::count_now( $name ) : null;
				if ( -1 === $count ) {
					self::check_again_soon( $name );
					return '';
				}
				$meant_empty = $built_empty && ( null === $count || 0 === $count );
				if ( $empty_now && ! $meant_empty ) {
					break;
				}
				$pointed = self::point_alias( $connection, $client, $connection['prefix'] . $name, (string) $state['collection'], false, $empty_now );
				if ( ! empty( $pointed['ok'] ) ) {
					self::forget_soon( $name );
					return 'pointed';
				}
				$error = isset( $pointed['error'] ) ? (string) $pointed['error'] : '';
				if ( 'blocked' === $error ) {
					// The licence is blocked: point_alias() ended the connection that asked.
					return '';
				}
				// On the service a forbidden answers "not this store's collection": a rebuild makes one that is.
				$unusable = in_array( $error, self::UNUSABLE, true ) || ( 'hosted' === $connection['source'] && 'forbidden' === $error );
				if ( ! $unusable ) {
					// Nothing says the collection itself cannot be used (busy, no answer, a stop, a refused key, an answer
					// that could not be read): a rebuild could not do better and would remove it. Tried again within the
					// hour, not only at the next daily check.
					// Pending ones only: this may run inside that very range action, which the library counts as scheduled
					// while it runs.
					// Only an answer that said nothing (busy, no answer, unreadable) is asked again within the hour; a stop or a refused
					// key waits for the daily check, never an hourly loop.
					// not_connected is a stop landing meanwhile: the daily check.
					if ( in_array( $error, self::HOURLY, true ) ) {
						self::check_again_soon( $name );
					}
					return '';
				}
				// The collection cannot take the alias (gone meanwhile, emptied, refused as such): built again below.
				break;
			}
		}
		// Read again after the waits: a rebuild started meanwhile (Rebuild, the recovery) is left alone.
		$all = self::state( true );
		if ( ! isset( $all[ $name ]['status'] ) || 'done' !== $all[ $name ]['status'] || ( $all[ $name ]['collection'] ?? '' ) !== ( $state['collection'] ?? '' ) || ! self::same_connection( $all[ $name ], $connection ) ) {
			// A hand-over meanwhile adopted the state for its own connection: its own to decide.
			return '';
		}
		$state = $all[ $name ];
		// Started now with its own start, so a second source found missing in the same repair is started too
		// (recover() returns while any start is queued). finish() leaves recoveries at 0, so the back-off
		// here holds only for a done state written otherwise (an older version's); an index lost after every rebuild
		// restarts once a day.
		$tries = isset( $state['recoveries'] ) ? (int) $state['recoveries'] : 0;
		// A start of this source queued already, with any arguments (the recovery queues ( name, false )), or of every
		// source, is enough.
		// Any pending start, due or later, as failed() counts them.
		$start           = 0 === $tries && ! self::start_pending( $name );
		$state['status'] = 'incomplete';
		$state['error']  = 'index_missing';
		$state['time']   = time();
		if ( $start ) {
			$state['recoveries'] = 1;
		}
		unset( $state['finished'] );
		self::save( $name, $state );
		if ( isset( Sources::chosen()[ $name ] ) && Settings::get( 'live' ) ) {
			// Every search would ask the server for an index it does not have: WordPress answers until it is back. Only for
			// a source search uses (the one go-live rule).
			Settings::update( array( 'live' => false ) );
		}
		if ( $start ) {
			as_enqueue_async_action( self::START_HOOK, array( $name ), Queue::GROUP, false, self::PRIORITY );
		}
		self::forget_soon( $name );
		return 'marked';
	}

	/** A lost alias's answers asked again within the hour (no verdict, unreadable; a stop waits a day). */
	const HOURLY = array( ...self::SAID_NOTHING, 'bad_answer' );

	/**
	 * Overview's line for a source a plan leaves out (one place for its words).
	 *
	 * @param string $name Source.
	 */
	private static function note_not_on_plan( $name ) {
		Queue::problem_again( $name, 'not_on_plan', 'This source cannot be indexed on a Gorilla Search plan; it needs your own Typesense server.' );
	}

	/**
	 * A source's count now (Countable_Source): null when it cannot count, -1 when its count failed. An empty collection
	 * is pointed again as meant empty only while the source counts 0 or cannot count.
	 *
	 * @param string $name Source.
	 * @return int|null
	 */
	private static function count_now( $name ) {
		$source = Sources::get( $name );
		if ( ! $source instanceof Countable_Source ) {
			return null;
		}
		try {
			return max( 0, (int) $source->count() );
		} catch ( \Throwable $e ) {
			return -1;
		}
	}

	/**
	 * The repair's first range of a source again in an hour, once (a lost alias whose re-point got no verdict).
	 *
	 * @param string $name Source.
	 */
	private static function check_again_soon( $name ) {
		// At most a day of hourly checks of one lost alias; then the daily check alone. A count
		// older than two days belongs to an incident that ended without a verdict here: it starts again.
		$tries = get_option( self::SOON, array() );
		$tries = is_array( $tries ) ? $tries : array();
		$entry = isset( $tries[ $name ] ) ? $tries[ $name ] : array( 0, time() );
		// A plain count, stored by an older version without its time, counts from now.
		$entry = is_array( $entry ) ? $entry : array( (int) $entry, time() );
		if ( time() - (int) ( $entry[1] ?? 0 ) > 2 * DAY_IN_SECONDS ) {
			$entry = array( 0, time() );
		}
		$count = (int) $entry[0];
		if ( $count >= self::SOON_MAX ) {
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) && ! self::pending( Repair::RANGE_HOOK, array( $name, 0 ) ) ) {
			$tries[ $name ] = array( $count + 1, (int) $entry[1] );
			update_option( self::SOON, $tries, false );
			as_schedule_single_action( time() + HOUR_IN_SECONDS, Repair::RANGE_HOOK, array( $name, 0 ), Queue::GROUP, false, self::PRIORITY );
		}
	}

	/** Hourly checks of a lost alias, by source: [ count, since ] (not autoloaded; forgotten once decided, on a reset). */
	const SOON = 'gorilla_search_lost_checks';

	/** At most this many hourly checks of a lost alias in a row. */
	const SOON_MAX = 24;

	/**
	 * A lost alias decided (pointed again, or marked for a rebuild): its hourly checks start from none next time.
	 *
	 * @param string $name Source.
	 */
	public static function forget_soon( $name ) {
		$tries = get_option( self::SOON, array() );
		if ( is_array( $tries ) && isset( $tries[ $name ] ) ) {
			unset( $tries[ $name ] );
			update_option( self::SOON, $tries, false );
		}
	}

	/**
	 * Whether a start of this source is pending, with any arguments (the recovery queues ( name, false ), a forced one
	 * ( name, true ), a retry ( name )): one is enough.
	 *
	 * @param string $name Source.
	 * @return bool
	 */
	private static function start_pending( $name ) {
		// A start of every source (a connect's queue_start(), no arguments) covers this one too. One query,
		// the arguments read here.
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return false;
		}
		try {
			$actions = as_get_scheduled_actions(
				array(
					'hook'     => self::START_HOOK,
					'group'    => Queue::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 50,
				),
				OBJECT
			);
		} catch ( \Exception $e ) {
			// Counted as pending, so nothing is queued twice (as pending() does).
			return true;
		}
		foreach ( (array) $actions as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
			if ( array() === $args || ( isset( $args[0] ) && $name === $args[0] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an action of this hook and these arguments is pending in the index's group: pending ones only, since the
	 * library also counts the running action, which may be the caller itself.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Arguments.
	 * @return bool
	 */
	private static function pending( $hook, array $args ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return false;
		}
		try {
			return (bool) as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => Queue::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);
		} catch ( \Exception $e ) {
			// The scheduler's store failed: counted as pending, so nothing is queued twice.
			return true;
		}
	}

	/**
	 * Points an alias at a collection: on the service through the control plane (a store key may not), on an
	 * own server with its admin key. A blocked answer ends the connection that asked (Licence::block(); 'blocked_acted'
	 * says whether it did). One place for finish() and lost().
	 *
	 * @param array  $connection The connection the call is for.
	 * @param Client $client     A client for it.
	 * @param string $alias      Alias.
	 * @param string $collection Collection.
	 * @param bool   $drop       The service drops the collection the alias pointed at before.
	 * @param bool   $is_empty   The collection is meant to be empty.
	 * @return array The answer (ok, error, blocked_acted for a blocked one).
	 */
	private static function point_alias( array $connection, Client $client, $alias, $collection, $drop, $is_empty ) {
		// ControlPlane::alias() sends only while this is still the usable connection, read fresh, with its token as
		// stored now.
		$answer = 'hosted' === $connection['source']
			? ControlPlane::alias( $alias, $collection, $drop, $is_empty, $connection )
			: $client->upsert_alias( $alias, $collection );
		if ( empty( $answer['ok'] ) && isset( $answer['error'] ) && 'blocked' === $answer['error'] ) {
			$answer['blocked_acted'] = Licence::block( Licence::identity( $connection ) );
		}
		return $answer;
	}

	/**
	 * Whether another connection than this one has written the source's state since (a build it started, or one it
	 * finished): a start of the old connection then leaves it alone.
	 *
	 * @param string $name       Source.
	 * @param array  $connection The connection this start ran for.
	 * @return bool
	 */
	private static function other_connection_wrote( $name, array $connection ) {
		// Another place stored now (a connect to another store or server), even before it has written anything;
		// the same place with new keys (a hand-over) is this one's to retry.
		$stored = Connection::fresh();
		if ( null === $stored || ! Connection::same_place( $stored, $connection ) ) {
			return true;
		}
		// The same place: only a build the hand-over's connection started is its own; a state it merely adopted (a new
		// generation, any other status) is this start's to retry.
		$now = self::state( true );
		return isset( $now[ $name ]['status'], $now[ $name ]['generation'] ) && 'running' === $now[ $name ]['status'] && ! self::same_connection( $now[ $name ], $connection );
	}

	/**
	 * The daily repair found a source's alias missing (lost()): whether the source was marked for a rebuild.
	 *
	 * @param string $name Source.
	 * @return bool
	 */
	public static function missing( $name ) {
		return 'marked' === self::lost( $name );
	}


	/**
	 * The schema of a rebuilt collection with every attribute field (pa_*) the collection behind the alias had,
	 * declared optional: a field never disappears from a collection a cached page's key may name.
	 *
	 * @param array $schema  The source's schema.
	 * @param array $current The answer to GET /collections/<alias>.
	 * @return array
	 */
	private static function with_kept_fields( array $schema, array $current ) {
		if ( empty( $current['ok'] ) || ! isset( $current['body']['fields'] ) || ! is_array( $current['body']['fields'] ) ) {
			return $schema;
		}
		$declared = array();
		foreach ( $schema as $field ) {
			$declared[ (string) $field['name'] ] = true;
		}
		$kept = 0;
		foreach ( $current['body']['fields'] as $field ) {
			$name = is_array( $field ) && isset( $field['name'] ) && is_string( $field['name'] ) ? $field['name'] : '';
			// At most 255 bytes a name: the control plane refuses a longer one for good.
			if ( isset( $declared[ $name ] ) || strlen( $name ) > 255 || ! preg_match( Fields::NAME, $name ) || $kept >= Fields::MAX ) {
				continue;
			}
			$schema[]          = array(
				'name'     => $name,
				'type'     => 'string[]',
				'facet'    => true,
				'optional' => true,
			);
			$declared[ $name ] = true;
			++$kept;
		}
		return $schema;
	}

	/**
	 * The synonym sets the collection behind the alias is linked to (the site owner's own), plain names only (letters,
	 * digits, _ . -, at most 128), each once, at most 20, so the rebuilt collection keeps them from its start; less the
	 * sets an edition leaves out (the filter gorilla_search_synonym_sets_left_out: names of sets this version no longer
	 * writes, whose words would change results with no screen to see or undo them).
	 *
	 * @param array $current    The answer to GET /collections/<alias>.
	 * @param array $connection The connection.
	 * @return string[]
	 */
	private static function kept_synonym_sets( array $current, array $connection ) {
		if ( empty( $current['ok'] ) || ! isset( $current['body']['synonym_sets'] ) || ! is_array( $current['body']['synonym_sets'] ) ) {
			return array();
		}
		/**
		 * The synonym sets a rebuild on the store's own server does not link its new collection to, though the live
		 * one is linked to them.
		 *
		 * @param string[] $sets       Set names; none by default.
		 * @param array    $connection The connection (its prefix names the store's sets).
		 */
		$left = array_filter( (array) apply_filters( 'gorilla_search_synonym_sets_left_out', array(), $connection ), 'is_string' );
		$out  = array();
		foreach ( $current['body']['synonym_sets'] as $set ) {
			if ( is_string( $set ) && 1 === preg_match( '/^[a-zA-Z0-9_.-]{1,128}$/D', $set ) && ! in_array( $set, $out, true ) && ! in_array( $set, $left, true ) ) {
				$out[] = $set;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * A start that cannot run now (no usable connection, or no such source) records why: one problem entry counting
	 * the attempts. Its status is never changed: a running rebuild, a done or failed index stays as it is, and a
	 * source never indexed stays without state. A forced start (a changed setting, a rebuild asked for) marks
	 * rebuild_wanted on the source's existing state, so the recovery starts it forced, not only what looks
	 * unfinished. The recovery starts it again when the connection or the source is back (a start once
	 * returned without a trace).
	 *
	 * @param string $name   Source.
	 * @param string $error  no_connection or no_source.
	 * @param string $detail Plain words for Status.
	 * @param bool   $force  Whether the start was forced.
	 * @return false
	 */
	private static function not_now( $name, $error, $detail, $force ) {
		Queue::problem_again( $name, $error, $detail );
		if ( $force ) {
			self::want_rebuild( $name );
		}
		return false;
	}

	/**
	 * WooCommerce deleted from the Plugins screen or by WP-CLI (deleted_plugin): the products will not come
	 * back by themselves, so their could-not-start entries and any queued start of theirs go, and Status stops saying
	 * the index starts again. A wanted rebuild is kept (a reinstall runs it); a deactivation
	 * keeps everything (WooCommerce may come back). Nothing is sent to the search server.
	 *
	 * @param string $plugin_file The deleted plugin's file, relative to the plugins folder.
	 * @param bool   $deleted     Whether its files were deleted.
	 */
	public static function deleted_plugin( $plugin_file, $deleted = true ) {
		if ( true !== $deleted || 'woocommerce/woocommerce.php' !== $plugin_file ) {
			return;
		}
		// A queued start of the products would only write the no_source line back; a forced one is a rebuild the
		// owner asked for, kept as the wanted rebuild a reinstall runs.
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::START_HOOK, array( 'products', true ), Queue::GROUP ) ) {
			self::want_rebuild( 'products' );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( array( 'products' ), array( 'products', true ), array( 'products', false ) ) as $args ) {
				as_unschedule_all_actions( self::START_HOOK, $args, Queue::GROUP );
			}
		}
		// Both could-not-start reasons: an older no_connection entry would otherwise become the line Status shows.
		Queue::forget_problems( 'products', array( 'no_connection', 'no_source' ) );
	}

	/**
	 * Marks rebuild_wanted on a source's existing state (a forced start that could not run, or a rebuild owed while
	 * nothing runs the background work), so the recovery starts it forced once it can; a successful start writes a new
	 * state without it.
	 *
	 * @param string $name Source.
	 */
	public static function want_rebuild( $name ) {
		$all = self::state( true );
		if ( isset( $all[ $name ] ) && empty( $all[ $name ]['rebuild_wanted'] ) ) {
			// Only the field: its status and its time (the stall check reads "updated") stay as they are.
			$all[ $name ]['rebuild_wanted'] = true;
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Records a start that failed and, for an error that may pass, tries again later (at most MAX_ATTEMPTS times;
	 * then recover() does on an admin or cron request).
	 *
	 * @param string $name  Source.
	 * @param string $error Error code.
	 * @param array  $state The state before.
	 * @param bool   $retry Whether waiting may help.
	 * @return false
	 */
	private static function failed( $name, $error, array $state, $retry = true ) {
		$attempts = isset( $state['status'] ) && 'failed' === $state['status'] && isset( $state['attempts'] ) ? (int) $state['attempts'] + 1 : 1;
		// The serving index's finish time and its connection stay through a failed start, so Status keeps its in-search
		// figure and the next start carries it on.
		self::save(
			$name,
			array(
				'status'     => 'failed',
				'error'      => sanitize_key( $error ),
				'attempts'   => $attempts,
				'time'       => time(),
				'done_once'  => ! empty( $state['done_once'] ),
				'recoveries' => isset( $state['recoveries'] ) ? (int) $state['recoveries'] : 0,
			) + array_intersect_key( $state, array_flip( array( 'finished', 'generation' ) ) )
		);
		if ( in_array( $error, self::SCHEMA_CODES, true ) ) {
			// The service refused this index's layout, or it is too large to send: no wait fixes it, so Status says so.
			// Its own code, so Status words it as one for support. Only the collection call's codes: Client's too_large
			// (an answer over its limit) stays an ordinary error, tried again.
			Queue::problem_again( $name, 'schema_refused', 'The Gorilla Search service did not accept the layout of this search index. Contact support.' );
		}
		if ( $retry && $attempts < self::MAX_ATTEMPTS && ! in_array( $error, self::START_PERMANENT, true ) ) {
			// Not "unique": the library counts this very start as scheduled while it runs, and would refuse its own
			// retry; one pending retry is enough.
			if ( ! self::start_pending( $name ) ) {
				as_schedule_single_action( time() + Queue::RETRY[ min( $attempts - 1, count( Queue::RETRY ) - 1 ) ], self::START_HOOK, array( $name ), Queue::GROUP, false, self::PRIORITY );
			}
		}
		return false;
	}

	/** Seconds a new dated collection is left alone by remove_abandoned(): another start may still be saving it (its two waits of 25 s; the first retry comes at 60). */
	const FRESH_COLLECTION = 60;

	/**
	 * Deletes the store's own dated collections of a source that search does not use (an abandoned rebuild): on a
	 * shared node each would be a whole copy of the store in memory. One rule for the started source and, after
	 * too_many_collections, the others. A collection with another site's mark (SiteMark) is never deleted.
	 *
	 * @param Client     $client Client.
	 * @param string     $alias  The source's alias.
	 * @param string[]   $keep   Collections that stay (where the alias points, a running build, the previous one).
	 * @param bool       $hosted A store on the service: one made in the last minute may be another start's.
	 * @param array|null $listed The node's collections when already listed, else listed here.
	 */
	private static function remove_abandoned( Client $client, $alias, array $keep, $hosted = false, $listed = null ) {
		if ( null === $listed ) {
			$answer = $client->list_collections();
			if ( ! $answer['ok'] ) {
				return;
			}
			$listed = (array) $answer['body'];
		}
		foreach ( $listed as $collection ) {
			$c = isset( $collection['name'] ) ? (string) $collection['name'] : '';
			if ( ! self::is_ours( $c, $alias ) || in_array( $c, $keep, true ) ) {
				continue;
			}
			// Another site's collection under the same prefix (its mark in the metadata), such as its first build still
			// running before its alias exists: never deleted here.
			$mark = SiteMark::of( $collection );
			if ( '' !== $mark && ! hash_equals( SiteMark::mark(), $mark ) ) {
				continue;
			}
			// On the service one made in the last minute may be another start's, still waiting on its answer to save
			// its state: left for a later start (an own server's start does not wait).
			$age = time() - (int) substr( $c, strlen( $alias ) + 1 );
			// A few seconds in the future counts too (another web node's clock); far ahead does not.
			if ( ! ( $hosted && abs( $age ) < self::FRESH_COLLECTION ) ) {
				$client->delete_collection( $c );
			}
		}
	}

	/**
	 * After too_many_collections: the other sources' abandoned collections, keeping each one's live collection (where
	 * its alias points), its running build and its previous one, and any made in the last minute.
	 *
	 * @param Client $client     Client.
	 * @param array  $connection The usable connection.
	 * @param string $name       The source being started (done by remove_abandoned()).
	 * @param array  $listed     The node's collections, listed once by start().
	 */
	private static function remove_other_abandoned( Client $client, array $connection, $name, array $listed ) {
		$all = self::state( true );
		// The plan's own collections, whatever is active (products while WooCommerce is off too).
		foreach ( Sources::ON_PLAN as $other ) {
			if ( $other === $name ) {
				continue;
			}
			$alias = $connection['prefix'] . $other;
			$any   = false;
			foreach ( $listed as $row ) {
				$any = $any || ( is_array( $row ) && isset( $row['name'] ) && self::is_ours( (string) $row['name'], $alias ) );
			}
			if ( ! $any ) {
				// Nothing of this source's to remove: no need to ask where its alias points.
				continue;
			}
			$now = $client->get_collection( $alias );
			if ( ! $now['ok'] && 'not_found' !== $now['error'] ) {
				// Where its alias points is not known: nothing of it is removed.
				continue;
			}
			$live = $now['ok'] && isset( $now['body']['name'] ) ? (string) $now['body']['name'] : '';
			$keep = array_values( array_filter( array( $live, $all[ $other ]['collection'] ?? '', $all[ $other ]['previous'] ?? '' ) ) );
			self::remove_abandoned( $client, $alias, $keep, true, $listed );
		}
	}

	/**
	 * Whether a collection name is one this plugin makes for an alias: <alias>_<digits>.
	 *
	 * @param string $collection Collection.
	 * @param string $alias      Alias.
	 * @return bool
	 */
	private static function is_ours( $collection, $alias ) {
		return (bool) preg_match( '/^' . preg_quote( $alias, '/' ) . '_[0-9]+$/D', (string) $collection );
	}

	/**
	 * Whether a state was started by this connection.
	 *
	 * @param array $state      State.
	 * @param array $connection Connection.
	 * @return bool
	 */
	private static function same_connection( array $state, array $connection ) {
		return isset( $state['generation'] ) && self::generation( $connection ) === $state['generation'];
	}

	/**
	 * One rebuild batch: the next 250 indexable IDs into the new collection, then the next batch or the switch.
	 *
	 * @param string $name    Source.
	 * @param int    $last    Last ID done.
	 * @param int    $attempt Failures before.
	 * @throws \RuntimeException When the batch did not go through (it is queued again first, while attempts remain).
	 */
	public static function run_rebuild_batch( $name, $last, $attempt = 0 ) {
		$name       = (string) $name;
		$last       = (int) $last;
		$connection = Connection::get();
		$source     = Sources::get( $name );
		$all        = self::state( true );
		$state      = isset( $all[ $name ] ) ? $all[ $name ] : array();
		if ( null === $connection || null === $source || ! isset( $state['status'] ) || 'running' !== $state['status'] || $last !== (int) $state['last'] || ! self::same_connection( $state, $connection ) ) {
			return;
		}
		$collection = (string) $state['collection'];
		$failed     = array();
		try {
			$ids   = $source->next_ids( $last, self::BATCH );
			$built = $ids ? Sources::build( $source, $ids, $failed ) : array();
		} catch ( \Throwable $e ) {
			if ( Sources::database_error( $e ) ) {
				// A database that did not answer is no end of the store: this batch runs again.
				self::again( $name, $last, $attempt, 'database', $collection );
			}
			// The source cannot say what comes next (a missing function, a type error): no item to leave out, so the
			// rebuild stops (recover() starts it again later, less often each time).
			Queue::problem_again( $name, 'build_stopped', sprintf( 'The rebuild could not read what comes after ID %d (%s: %s).', $last, get_class( $e ), $e->getMessage() ) );
			self::again( $name, $last, $attempt, 'build_stopped', $collection );
		}
		if ( ! $ids ) {
			self::finish( $name, $attempt );
			return;
		}
		$docs = array();
		foreach ( $built as $doc ) {
			if ( is_array( $doc ) ) {
				$docs[] = $doc;
			}
		}
		$sent = 0;
		$bad  = 0;
		if ( $docs ) {
			$answer = ( new Client( $connection ) )->import( $collection, $docs );
			if ( ! $answer['ok'] ) {
				self::again( $name, $last, $attempt, (string) $answer['error'], $collection );
			}
			foreach ( (array) $answer['body'] as $result ) {
				if ( is_array( $result ) && ! empty( $result['success'] ) ) {
					++$sent;
				} else {
					++$bad;
				}
			}
			if ( $bad ) {
				Queue::problem( $name, 'rejected', $bad, 'rebuild' );
			}
		}
		// Read again, fresh: the connection may have changed (reset) while this batch ran; then it stops here.
		$all = self::state( true );
		if ( ! isset( $all[ $name ]['status'], $all[ $name ]['collection'] ) || 'running' !== $all[ $name ]['status'] || $collection !== $all[ $name ]['collection'] ) {
			return;
		}
		$state            = $all[ $name ];
		$state['last']    = (int) max( $ids );
		$state['indexed'] = (int) $state['indexed'] + $sent;
		$state['failed']  = (int) $state['failed'] + $bad + count( $failed );
		if ( $failed ) {
			// Items that could not be built: counted against the switch, and queued again once search reads the new
			// collection (at most UNBUILT_KEPT of them; the daily check finds the rest).
			$state['unbuilt']     = ( isset( $state['unbuilt'] ) ? (int) $state['unbuilt'] : 0 ) + count( $failed );
			$kept                 = isset( $state['unbuilt_ids'] ) ? (array) $state['unbuilt_ids'] : array();
			$state['unbuilt_ids'] = array_slice( array_merge( $kept, array_map( 'intval', $failed ) ), 0, self::UNBUILT_KEPT );
		}
		self::save( $name, $state );
		if ( self::refused_already( $state ) ) {
			// Whatever the rest builds, this build will not replace what search reads: it ends here, not at the end.
			self::refuse( $name, $state, true );
			return;
		}
		wp_cache_flush_runtime();
		as_enqueue_async_action( self::REBUILD_HOOK, array( $name, $state['last'] ), Queue::GROUP, true, self::PRIORITY );
	}

	/**
	 * Queues a rebuild batch again, later, and fails the running action; after MAX_ATTEMPTS, or on an error waiting
	 * cannot fix, the rebuild stops as incomplete (search stays on the old collection; recover() starts it again).
	 *
	 * @param string $name       Source.
	 * @param int    $last       Last ID done.
	 * @param int    $attempt    Failures before.
	 * @param string $error      Error code.
	 * @param string $collection The rebuild's collection (a newer rebuild of the source is left alone).
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function again( $name, $last, $attempt, $error, $collection ) {
		if ( in_array( $error, array( 'unauthorized', 'forbidden' ), true ) && ! Licence::index_full() ) {
			// A refused key stops the rebuild: Status lists it (and shows the refused-key state) for its source. Not while
			// the service says the index is full: its key may then only delete, as expected.
			Queue::problem( $name, $error, 0, 'A rebuild batch was refused.' );
		}
		if ( (int) $attempt + 1 >= self::MAX_ATTEMPTS || in_array( $error, self::PERMANENT, true ) || 'build_stopped' === $error ) {
			self::stop( $name, $collection, 'batch_' . sanitize_key( $error ) );
			throw new \RuntimeException( sprintf( 'Gorilla Search: a rebuild batch did not go through (%s); the rebuild stops and starts again later.', sanitize_key( $error ) ) );
		}
		$delay = Queue::RETRY[ min( (int) $attempt, count( Queue::RETRY ) - 1 ) ];
		as_schedule_single_action( time() + $delay, self::REBUILD_HOOK, array( $name, (int) $last, (int) $attempt + 1 ), Queue::GROUP, false, self::PRIORITY );
		throw new \RuntimeException( sprintf( 'Gorilla Search: a rebuild batch did not go through (%s); it runs again in %d seconds.', sanitize_key( $error ), (int) $delay ) );
	}

	/**
	 * Ends a rebuild as incomplete and deletes its collection (search stays on the old one). Only the rebuild that
	 * writes to $collection: when another start replaced it meanwhile, the newer rebuild's state and collection are
	 * left alone, and this one's collection goes unless search reads it or the newer state names it.
	 *
	 * @param string $name       Source.
	 * @param string $collection The rebuild's collection.
	 * @param string $error      Why.
	 * @param array  $more       More to record.
	 */
	private static function stop( $name, $collection, $error, array $more = array() ) {
		$all        = self::state( true );
		$state      = isset( $all[ $name ] ) ? $all[ $name ] : array();
		$collection = (string) $collection;
		$mine       = isset( $state['collection'] ) && $collection === (string) $state['collection'];
		$connection = Connection::get();
		$kept       = $mine ? array() : array( isset( $state['collection'] ) ? (string) $state['collection'] : '', isset( $state['previous'] ) ? (string) $state['previous'] : '' );
		if ( null !== $connection && '' !== $collection && ! in_array( $collection, $kept, true ) && self::is_ours( $collection, $connection['prefix'] . $name ) ) {
			// Deleted only when the alias is known to point elsewhere: a switch whose answer was lost may have made
			// it the collection search reads.
			$client = new Client( $connection );
			$now    = $client->get_collection( $connection['prefix'] . $name );
			$there  = $now['ok'] && isset( $now['body']['name'] ) ? (string) $now['body']['name'] : '';
			if ( ( $now['ok'] || 'not_found' === $now['error'] ) && $there !== $collection ) {
				$client->delete_collection( $collection );
			}
		}
		if ( ! $mine ) {
			return;
		}
		$state['status'] = 'incomplete';
		$state['error']  = sanitize_key( $error );
		$state['time']   = time();
		self::save( $name, array_merge( $state, $more ) );
	}

	/**
	 * Switches the alias when the new collection holds exactly what was sent (and what edits added or removed).
	 *
	 * @param string $name    Source.
	 * @param int    $attempt Failures before (a count that could not be read is tried again, never a mismatch).
	 * @return bool Whether it switched.
	 */
	public static function finish( $name, $attempt = 0 ) {
		$name       = (string) $name;
		$connection = Connection::get();
		$all        = self::state( true );
		$state      = isset( $all[ $name ] ) ? $all[ $name ] : array();
		if ( null === $connection || ! isset( $state['status'] ) || 'running' !== $state['status'] || ! self::same_connection( $state, $connection ) ) {
			return false;
		}
		if ( self::too_many_unbuilt( $state ) ) {
			self::refuse( $name, $state );
			return false;
		}
		$client = new Client( $connection );
		$info   = $client->get_collection( $state['collection'] );
		if ( ! $info['ok'] || ! isset( $info['body']['num_documents'] ) ) {
			// One failed read must not throw a whole rebuild away: the switch is tried again.
			self::again( $name, (int) $state['last'], $attempt, $info['ok'] ? 'bad_answer' : (string) $info['error'], (string) $state['collection'] );
		}
		$count    = (int) $info['body']['num_documents'];
		$expected = (int) $state['indexed'] + self::extra( $name, (string) $state['collection'] );
		if ( $count !== $expected ) {
			self::stop(
				$name,
				(string) $state['collection'],
				'count',
				array(
					'count'    => $count,
					'expected' => $expected,
				)
			);
			return false;
		}
		$alias = $connection['prefix'] . $name;
		if ( 'hosted' === $connection['source'] ) {
			// An empty collection goes live only when it is meant to be empty.
			// Empty: it holds 0, the build sent 0, and the source counted 0 at the start or cannot count; never after a
			// counted total above 0.
			$empty    = 0 === $count && 0 === (int) $state['indexed'] && ( ! isset( $state['total'] ) || 0 === (int) $state['total'] );
			$switched = self::point_alias( $connection, $client, $alias, (string) $state['collection'], true, $empty );
			$ok       = ! empty( $switched['ok'] );
			if ( ! $ok && isset( $switched['error'] ) && 'blocked' === $switched['error'] ) {
				// The licence is blocked: nothing more is sent. When another connection was stored
				// meanwhile (the block did not act), the switch is tried again with it.
				if ( empty( $switched['blocked_acted'] ) ) {
					self::again( $name, (int) $state['last'], $attempt, 'alias', (string) $state['collection'] );
				}
				return false;
			}
		} else {
			$switched = self::point_alias( $connection, $client, $alias, (string) $state['collection'], true, false );
			$ok       = ! empty( $switched['ok'] );
		}
		if ( ! $ok ) {
			// The switch may have happened with its answer lost: where the alias points decides.
			$now   = $client->get_collection( $alias );
			$there = $now['ok'] && isset( $now['body']['name'] ) ? (string) $now['body']['name'] : '';
			// A switch that got no verdict (the service busy or away, the node not answering) keeps the complete new
			// collection and tries again later, rather than throwing a whole rebuild away.
			$pending = in_array( isset( $switched['error'] ) ? (string) $switched['error'] : '', self::NO_VERDICT, true );
			if ( $there !== $state['collection'] ) {
				if ( ! $pending && ( $now['ok'] || 'not_found' === $now['error'] ) ) {
					self::stop( $name, (string) $state['collection'], 'alias' );
				} else {
					// Not knowing, the new collection is kept (search may answer from it); the switch is tried again.
					self::again( $name, (int) $state['last'], $attempt, 'alias', (string) $state['collection'] );
				}
				return false;
			}
		}
		// The alias names the new collection (its answer, or a lost answer the read confirmed): on an own server the
		// previous collection goes, only one this plugin made (an unrestricted admin key could point elsewhere; the
		// control plane drops a hosted store's itself).
		if ( 'hosted' !== $connection['source'] && '' !== $state['previous'] && $state['previous'] !== $state['collection'] && self::is_ours( $state['previous'], $alias ) ) {
			$client->delete_collection( $state['previous'] );
		}
		if ( 'hosted' !== $connection['source'] ) {
			// Made with this site's mark: a refused mark's line goes once every index under the prefix carries it.
			SiteMark::settle( $client, (string) $connection['prefix'] );
		}
		if ( 'products' === $name ) {
			// Search answers from the new collection now: its attribute fields are what pages and keys use.
			Fields::read( $connection, $alias );
		}
		$state['status']     = 'done';
		$state['previous']   = '';
		$state['finished']   = time();
		$state['done_once']  = true;
		$state['recoveries'] = 0;
		self::save( $name, $state );
		self::set_extra( $name, (string) $state['collection'], 0, true );
		if ( ! Settings::get( 'live' ) && self::search_can_be_live() ) {
			Settings::update( array( 'live' => true ) );
		}
		Repair::schedule();
		if ( ! empty( $state['unbuilt_ids'] ) ) {
			// The few items the build could not make are tried again against the collection search now reads.
			Queue::add( $name, array_map( 'intval', (array) $state['unbuilt_ids'] ) );
			Queue::flush();
		}
		return true;
	}

	/**
	 * Whether a build left out too many items to go live: any build that indexed nothing; with an index serving
	 * searches (previous), more than UNBUILT_SHARE percent of what it went through. A first index goes live with what
	 * it could build, and the rest is queued again after the switch.
	 *
	 * @param array $state The source's state.
	 * @return bool
	 */
	private static function too_many_unbuilt( array $state ) {
		$unbuilt = isset( $state['unbuilt'] ) ? (int) $state['unbuilt'] : 0;
		if ( $unbuilt <= 0 ) {
			return false;
		}
		$indexed = isset( $state['indexed'] ) ? (int) $state['indexed'] : 0;
		if ( 0 === $indexed ) {
			return true;
		}
		return '' !== (string) ( isset( $state['previous'] ) ? $state['previous'] : '' ) && $unbuilt * 100 > ( $indexed + $unbuilt ) * self::UNBUILT_SHARE;
	}

	/**
	 * Whether a rebuild under way is refused whatever the rest builds: an index serves searches, the source counted
	 * its items at the start, and those it could not make are already more than UNBUILT_SHARE percent of that count.
	 * Items run in ID order and failures often sit together, so a share of the items done so far says nothing about
	 * the whole store; every other case waits for finish().
	 *
	 * @param array $state The source's state.
	 * @return bool
	 */
	private static function refused_already( array $state ) {
		$unbuilt = isset( $state['unbuilt'] ) ? (int) $state['unbuilt'] : 0;
		return $unbuilt > 0 && '' !== (string) ( isset( $state['previous'] ) ? $state['previous'] : '' ) && isset( $state['total'] ) && $unbuilt * 100 > (int) $state['total'] * self::UNBUILT_SHARE;
	}

	/**
	 * Ends a build that left out too many items (too_many_unbuilt(), or early by refused_already()), with a problem
	 * that says what search does now.
	 *
	 * @param string $name  Source.
	 * @param array  $state Its state.
	 * @param bool   $early Ended before its last batch (refused_already()).
	 */
	private static function refuse( $name, array $state, $early = false ) {
		$unbuilt = (int) $state['unbuilt'];
		// Ended early: of the store's whole count, not of the part gone through.
		$of     = $early ? (int) $state['total'] : $unbuilt + (int) $state['indexed'];
		$detail = '' !== (string) $state['previous']
			? sprintf( 'The rebuild could not build %d of %d items, so search keeps the index it had.', $unbuilt, $of )
			: sprintf( 'The first index could not build any of its %d items, so this source is not searched yet.', $of );
		Queue::problem_again( $name, 'build_refused', $detail, false, $unbuilt );
		self::stop( $name, (string) $state['collection'], 'build_refused' );
	}

	/**
	 * The time part of a new collection's name: now, or one more than the newest of these collections of the
	 * source, so a build never takes the name of the one search reads or the one being built; and reserved, so two
	 * starts of the source within the same second (a WP-CLI start beside a queued one, before either saved its
	 * state) never share a collection. A stamp is reserved with Action Scheduler's lock (one insert, or an update of
	 * the expired value read: atomic across requests) in the row of the stamp modulo STAMP_ROWS, held until two
	 * seconds past the stamp, after which no start asks for it again (a stamp is never below now); a stamp whose row
	 * is held goes to the next one.
	 *
	 * @param string   $name  Source.
	 * @param string[] $names Collections of the source.
	 * @return int
	 */
	private static function stamp( $name, array $names ) {
		$stamp = time();
		foreach ( $names as $collection ) {
			if ( preg_match( '/_([0-9]+)$/D', (string) $collection, $m ) && (int) $m[1] >= $stamp ) {
				$stamp = (int) $m[1] + 1;
			}
		}
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return $stamp;
		}
		for ( $next = $stamp; $next < $stamp + 2 * self::STAMP_ROWS; $next++ ) {
			$type = self::STAMP_LOCK . $name . '-' . ( $next % self::STAMP_ROWS );
			$hold = static function ( $duration, $lock_type = '' ) use ( $type, $next ) {
				return $type === $lock_type ? max( 1, $next - time() + 2 ) : $duration;
			};
			add_filter( 'action_scheduler_lock_duration', $hold, PHP_INT_MAX, 2 );
			$reserved = (bool) \ActionScheduler::lock()->set( $type );
			remove_filter( 'action_scheduler_lock_duration', $hold, PHP_INT_MAX );
			if ( $reserved ) {
				return $next;
			}
		}
		// Every row held: more starts of one source within a few seconds than it has rows; the first stamp, unreserved.
		return $stamp;
	}

	/**
	 * Every start queued and due now (a connect, a rebuild, a changed setting): [ name ('*' for every source) =>
	 * whether it replaces what is there: a start of every source, or a forced one ] (one query). A retry scheduled
	 * later is not counted.
	 *
	 * @return array<string,bool>
	 */
	public static function queued_start_list() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return array();
		}
		try {
			// Actions, not ARRAY_A rows: the library's rows carry no arguments.
			$actions = as_get_scheduled_actions(
				array(
					'hook'         => self::START_HOOK,
					'group'        => Queue::GROUP,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => as_get_datetime_object( time() ),
					'date_compare' => '<=',
					'per_page'     => 20,
				),
				OBJECT
			);
		} catch ( \Exception $e ) {
			return array();
		}
		$list = array();
		foreach ( (array) $actions as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
			$name = isset( $args[0] ) && is_string( $args[0] ) && '' !== $args[0] ? $args[0] : '*';
			// A start of every source (a connect) replaces what is there, as a forced one does.
			$list[ $name ] = ( isset( $list[ $name ] ) && $list[ $name ] ) || '*' === $name || ! empty( $args[1] );
		}
		return $list;
	}

	/**
	 * The names of a queued_start_list(): all, or with $replacing only the starts that replace what is there.
	 *
	 * @param array<string,bool> $starts    A queued_start_list().
	 * @param bool               $replacing Only the forced starts and the start of every source.
	 * @return array<string,bool> [ name => true ].
	 */
	public static function starts_of( array $starts, $replacing = false ) {
		$names = array();
		foreach ( $starts as $name => $forced ) {
			if ( ! $replacing || $forced ) {
				$names[ $name ] = true;
			}
		}
		return $names;
	}

	/**
	 * Queues a forced rebuild of one source (Rebuild search index, a changed setting, a forced start that could not
	 * run): search goes on as it is now until the new index is complete.
	 *
	 * @param string $name Source.
	 * @return bool Whether it was queued (false when the same start is already queued).
	 */
	public static function queue_rebuild( $name ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		Tables::ensure();
		return (bool) as_enqueue_async_action( self::START_HOOK, array( (string) $name, true ), Queue::GROUP, true, self::PRIORITY );
	}

	/**
	 * When Rebuild search index may start a source again: an hour after its last build started, while that
	 * build runs or is done; at once (0) when it failed, ended incomplete or never started here. Only the admin's
	 * button reads it: WP-CLI's rebuild and the plugin's own forced starts are not limited.
	 *
	 * @param string     $name Source.
	 * @param array|null $all  The index state the caller already read fresh (null: read here).
	 * @return int Unix time, or 0 for now.
	 */
	public static function rebuild_allowed_at( $name, $all = null ) {
		$all   = null === $all ? self::state( true ) : $all;
		$state = isset( $all[ $name ] ) ? $all[ $name ] : array();
		if ( ! isset( $state['status'], $state['started'] ) || ! in_array( $state['status'], array( 'running', 'done' ), true ) ) {
			return 0;
		}
		$at = (int) $state['started'] + self::REBUILD_COOLDOWN;
		// A start time ahead of this server's clock (a copied database, a clock moved back) never holds it longer.
		return $at > time() && $at - time() <= self::REBUILD_COOLDOWN ? $at : 0;
	}

	/**
	 * Whether a source's running build has stopped moving: nothing has saved its state for STALLED_AFTER (a fatal
	 * error, a time limit, background work that does not run). The one rule for recover(), which resumes such a build
	 * when no batch of it is queued, and for the Tools tab, which offers Rebuild anyway for it (Status::stalled()).
	 *
	 * @param array $state The source's state.
	 * @return bool
	 */
	public static function stalled( array $state ) {
		return isset( $state['status'] ) && 'running' === $state['status'] && time() - ( isset( $state['updated'] ) ? (int) $state['updated'] : 0 ) > self::STALLED_AFTER;
	}

	/**
	 * Whether any source's index is being built: only the sources this edition has count (the products' state left
	 * by Pro says nothing in the free edition).
	 *
	 * @param array|null $all The index state the caller already read (null: this request's copy).
	 * @return bool
	 */
	public static function running( $all = null ) {
		$sources = Sources::all();
		foreach ( null === $all ? self::state() : (array) $all as $name => $state ) {
			if ( isset( $sources[ $name ], $state['status'] ) && 'running' === $state['status'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sets a source aside that this edition does not have (the products, on a switch to the free edition): a build
	 * still running is marked incomplete as it stands, its collection kept, so nothing says indexing forever and
	 * Rebuild is not held back by it; and the source's queued work in the plugin's group (starts, rebuild batches,
	 * repair ranges, index batches) is cancelled, so none of it runs without its source. Pro's recovery starts it again.
	 *
	 * @param string $name Source.
	 * @param string $why  What took it away: edition (a switch to the free edition) or plan (a change to the free plan).
	 */
	public static function set_aside( $name, $why = 'edition' ) {
		$name = (string) $name;
		$all  = self::state( true );
		if ( isset( $all[ $name ]['status'] ) && 'running' === $all[ $name ]['status'] ) {
			$state           = $all[ $name ];
			$state['status'] = 'incomplete';
			$state['error']  = sanitize_key( (string) $why );
			$state['time']   = time();
			self::save( $name, $state );
		}
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_all_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return;
		}
		foreach ( array( self::START_HOOK, self::REBUILD_HOOK, Repair::RANGE_HOOK, Queue::HOOK ) as $hook ) {
			try {
				// Every pending one, once on the switch: the library's per_page -1 has no limit.
				$actions = as_get_scheduled_actions(
					array(
						'hook'     => $hook,
						'group'    => Queue::GROUP,
						'status'   => \ActionScheduler_Store::STATUS_PENDING,
						'per_page' => -1,
					),
					OBJECT
				);
			} catch ( \Exception $e ) {
				continue;
			}
			$done = array();
			foreach ( (array) $actions as $action ) {
				$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
				$key  = (string) wp_json_encode( $args );
				if ( isset( $args[0] ) && $name === $args[0] && ! isset( $done[ $key ] ) ) {
					$done[ $key ] = true;
					as_unschedule_all_actions( $hook, $args, Queue::GROUP );
				}
			}
		}
	}

	/**
	 * After a change to the free plan on the same server: the products collection is deleted and the products state
	 * cleared (drop_now()). Owed until done; the daily check tries again (drop_owed()). Never blocks the plan change.
	 */
	public static function drop_products() {
		self::owe_drop( 'products' );
		self::drop_now( 'products' );
	}

	/**
	 * Records a source's collections as owed for deletion, without a request (drop_owed() and the daily check send
	 * it): a connect records it inside its local writes and sends it after them (Licence::plan_sent()).
	 *
	 * @param string $name The source (products only).
	 */
	public static function owe_drop( $name ) {
		$owed = self::owed();
		if ( 'products' === $name && ! in_array( 'products', $owed, true ) ) {
			$owed[] = 'products';
			update_option( self::DROP, $owed, false );
		}
	}

	/**
	 * A paid plan again: nothing is owed (its products are built again behind the alias), and the problem goes.
	 */
	public static function forget_drop() {
		if ( array() !== Options::fresh( self::DROP, array() ) ) {
			// Emptied, never deleted: the row is read fresh (Activation::add_rows()).
			update_option( self::DROP, array(), false );
		}
		Queue::forget_problems( 'products', array( self::LEFT_ON_SERVER ) );
	}

	/**
	 * The daily check: each owed deletion tried again.
	 */
	public static function drop_owed() {
		foreach ( self::owed() as $name ) {
			self::drop_now( $name );
		}
	}

	/**
	 * The owed deletions.
	 *
	 * @return string[]
	 */
	private static function owed() {
		$owed = Options::fresh( self::DROP, array() );
		return is_array( $owed ) ? array_values( array_intersect( array( 'products' ), $owed ) ) : array();
	}

	/**
	 * Deletes a source's collections on the store's server (only while the store is on the free plan, which has no
	 * such collection), then clears its state and the owed mark. Only names of ours (<alias>_<digits>): the one the
	 * alias names (GET /collections/<alias> resolves it) and the state's collection and previous one. A failed read or
	 * deletion is recorded as a problem and stays owed.
	 *
	 * @param string $name Source.
	 * @return bool Whether it is done (or no longer owed).
	 */
	private static function drop_now( $name ) {
		// The stored plan as it is now, past this request's copy: another process may have stored a paid plan.
		Connection::fresh();
		$connection = Connection::get();
		if ( ! Cap::free_plan() ) {
			if ( Cap::plan_known() ) {
				// A paid plan: its collection serves it.
				self::forget_drop();
				return true;
			}
			// The plan cannot be read now (a copy of the site, limits missing): owed until it can.
			return false;
		}
		if ( null === $connection ) {
			// Nothing writes now (a stop, a copy of the site): owed until it does.
			return false;
		}
		$client = new Client( $connection );
		$alias  = $connection['prefix'] . $name;
		$now    = $client->get_collection( $alias );
		if ( ! $now['ok'] && 'not_found' !== $now['error'] ) {
			Queue::problem_again( $name, self::LEFT_ON_SERVER, sanitize_key( (string) $now['error'] ) );
			return false;
		}
		$all   = self::state( true );
		$state = isset( $all[ $name ] ) ? $all[ $name ] : array();
		$names = array( $now['ok'] && isset( $now['body']['name'] ) ? (string) $now['body']['name'] : '' );
		foreach ( array( 'collection', 'previous' ) as $key ) {
			$names[] = isset( $state[ $key ] ) ? (string) $state[ $key ] : '';
		}
		foreach ( array_unique( $names ) as $collection ) {
			if ( ! self::is_ours( $collection, $alias ) ) {
				continue;
			}
			$answer = $client->delete_collection( $collection );
			if ( ! $answer['ok'] && 'not_found' !== $answer['error'] ) {
				Queue::problem_again( $name, self::LEFT_ON_SERVER, sanitize_key( (string) $answer['error'] ) );
				return false;
			}
		}
		$all = self::state( true );
		if ( isset( $all[ $name ] ) ) {
			unset( $all[ $name ] );
			update_option( self::OPTION, $all, false );
		}
		self::set_extra( $name, '', 0, true );
		update_option( self::DROP, array_values( array_diff( self::owed(), array( $name ) ) ), false );
		Queue::forget_problems( $name, array( self::LEFT_ON_SERVER ) );
		return true;
	}

	/**
	 * On admin and cron requests (at most every ten minutes): starts what should be building and is not, so no index
	 * stays running forever: a connected source with no index yet (an update from an older version,
	 * WooCommerce activated later), one whose schema changed, one that failed or ended incomplete, and resumes a
	 * running one whose batches stopped.
	 */
	public static function maybe_recover() {
		// The throttle first: at most one connection read every 10 minutes, connected or not; recover() reads the
		// connection fresh itself, so a stale "missing" mark on it does not stop the recovery.
		if ( wp_doing_ajax() || ! function_exists( 'as_has_scheduled_action' ) || get_transient( 'gorilla_search_recover' ) ) {
			return;
		}
		set_transient( 'gorilla_search_recover', 1, 10 * MINUTE_IN_SECONDS );
		self::recover();
	}

	/**
	 * What maybe_recover() does, without its throttle (the daily repair calls it too).
	 */
	public static function recover() {
		$connection = Connection::get();
		if ( null === $connection ) {
			return;
		}
		// The library's tables first: without them nothing below could be found or queued.
		Tables::ensure();
		// A built index keeps its daily repair (schedule() adds it only when none is queued): one skipped while nothing
		// ran the background work, a copied site's for example, comes back here.
		if ( Repair::built() ) {
			Repair::schedule();
		}
		// The connection is usable and the sources present: their "could not start" entries are no longer true (one
		// read, one write at most). A source that is gone keeps its no_source entry and its rebuild_wanted until it
		// is back and starts, or until WooCommerce is deleted (deleted_plugin()).
		$left_out = Sources::left_out();
		// A left-out source's could-not-start lines are no longer true either.
		// A working connection: a blocked line from before is no longer true either.
		Queue::forget_problems( array_merge( array_keys( Sources::all() ), $left_out ), array( 'no_connection', 'no_source', 'blocked' ) );
		$offered = array_flip( array_map( 'sanitize_key', $left_out ) );
		$known   = array();
		$gone    = array();
		// Read only on a plan: every other site keeps the one read.
		foreach ( 'hosted' === Connection::source() ? Queue::problems() : array() as $entry ) {
			$known[ $entry['source'] . '|' . $entry['error'] ] = true;
			if ( 'not_on_plan' === $entry['error'] && ! isset( $offered[ $entry['source'] ] ) ) {
				// Its source went away (the filter removed): the line goes too.
				$gone[] = $entry['source'];
			}
		}
		if ( $gone ) {
			Queue::forget_problems( $gone, array( 'not_on_plan' ) );
		}
		foreach ( $left_out as $left ) {
			// A source added by a filter, on a plan: Overview says it is not indexed there, written once, not
			// every ten minutes.
			// Queue keeps a source's name through sanitize_key().
			if ( ! isset( $known[ sanitize_key( $left ) . '|not_on_plan' ] ) ) {
				self::note_not_on_plan( $left );
			}
		}
		self::settle_live();
		if ( as_has_scheduled_action( self::START_HOOK, null, Queue::GROUP ) ) {
			return;
		}
		$all = self::state( true );
		foreach ( Sources::all() as $name => $source ) {
			$state  = isset( $all[ $name ] ) ? $all[ $name ] : array();
			$status = isset( $state['status'] ) ? $state['status'] : '';
			if ( ! empty( $state['rebuild_wanted'] ) ) {
				// A forced start that could not run: started forced now (its successful start clears the field).
				self::queue_rebuild( $name );
				continue;
			}
			if ( 'running' === $status && self::same_connection( $state, $connection ) ) {
				if ( self::stalled( $state ) && ! as_has_scheduled_action( self::REBUILD_HOOK, null, Queue::GROUP ) ) {
					self::resume( $name, $state );
				}
				continue;
			}
			$wrong_schema = 'done' === $status && ( ! isset( $state['schema'] ) || self::version( $source ) !== $state['schema'] );
			// The repair held back strays it would not delete in bulk: a rebuild removes them safely.
			$repair  = Repair::result();
			$held    = 'done' === $status && ! empty( $repair[ $name ]['held'] ) && (int) $repair[ $name ]['time'] > (int) ( isset( $state['finished'] ) ? $state['finished'] : 0 );
			$stopped = self::restarts( $state );
			if ( $stopped ) {
				// A failure that keeps coming back must not become an endless loop of full rebuilds:
				// the first restart at once, then after 20 minutes, 40, ... at most a day.
				$tries = isset( $state['recoveries'] ) ? (int) $state['recoveries'] : 0;
				$wait  = $tries > 0 ? min( DAY_IN_SECONDS, 600 * ( 2 ** min( $tries, 8 ) ) ) : 0;
				if ( time() - ( isset( $state['time'] ) ? (int) $state['time'] : 0 ) < $wait ) {
					continue;
				}
				$state['recoveries'] = $tries + 1;
				self::save( $name, $state );
			}
			if ( '' === $status || 'running' === $status || $wrong_schema || $stopped || $held ) {
				as_enqueue_async_action( self::START_HOOK, array( $name, 'running' === $status ), Queue::GROUP, true, self::PRIORITY );
			}
		}
	}

	/**
	 * Queues a running rebuild's next batch again after its batches stopped without a word (a fatal error, a time
	 * limit: nothing a batch can catch). The same batch is resumed at most MAX_STALLS times; then the rebuild stops
	 * with a problem for Status, and recover() starts it again later, less often each time.
	 *
	 * @param string $name  Source.
	 * @param array  $state Its state, read fresh.
	 */
	private static function resume( $name, array $state ) {
		$last   = (int) $state['last'];
		$stalls = isset( $state['stall_last'], $state['stalls'] ) && (int) $state['stall_last'] === $last ? (int) $state['stalls'] + 1 : 1;
		if ( $stalls > self::MAX_STALLS ) {
			Queue::problem_again( $name, 'stalled', sprintf( 'The rebuild stopped %d times at the batch after ID %d without an error it could catch.', $stalls - 1, $last ) );
			self::stop( $name, (string) $state['collection'], 'stalled' );
			return;
		}
		$state['stalls']     = $stalls;
		$state['stall_last'] = $last;
		self::save( $name, $state );
		as_enqueue_async_action( self::REBUILD_HOOK, array( $name, $last ), Queue::GROUP, true, self::PRIORITY );
	}

	/**
	 * The one go-live rule: search can be live when at least one source is chosen (Sources::chosen(): content
	 * only while a content type is chosen) and every chosen source is done. A source still running, failed or
	 * stopped for good (alias_taken) keeps search from going live. Reads the state fresh.
	 *
	 * @return bool
	 */
	public static function search_can_be_live() {
		$all    = self::state( true );
		$chosen = Sources::chosen();
		foreach ( array_keys( $chosen ) as $name ) {
			if ( ! isset( $all[ $name ]['status'] ) || 'done' !== $all[ $name ]['status'] ) {
				return false;
			}
		}
		return array() !== $chosen;
	}

	/**
	 * Makes search live when search_can_be_live() and search is not live and not paused: finish() makes it live after
	 * the last build, but two builds finishing at once may each see the other still running, and neither would.
	 * Called by recover().
	 */
	private static function settle_live() {
		$settings = Settings::get();
		if ( ! empty( $settings['live'] ) || ! empty( $settings['paused'] ) ) {
			return;
		}
		if ( self::search_can_be_live() ) {
			Settings::update( array( 'live' => true ) );
		}
	}

	/**
	 * Whether a source's index stopped (failed or ended incomplete) in a way recover() starts again by itself: every
	 * failure but alias_taken (a collection has the alias's name; only support can clear it). Status says the same.
	 *
	 * @param array $state The source's state.
	 * @return bool
	 */
	public static function restarts( array $state ) {
		return isset( $state['status'] ) && in_array( $state['status'], array( 'failed', 'incomplete' ), true ) && ! self::stopped_for_good( $state );
	}

	/**
	 * Whether a source's index stopped in the one way restarts() leaves alone, so only support can clear it: the one
	 * rule for Status's card and its first line.
	 *
	 * @param array $state The source's state.
	 * @return bool
	 */
	public static function stopped_for_good( array $state ) {
		return isset( $state['status'], $state['error'] ) && in_array( $state['status'], array( 'failed', 'incomplete' ), true ) && 'alias_taken' === $state['error'];
	}

	/**
	 * Where a batch of a source writes: the alias search reads (unless the first index is still being built), and
	 * the new collection while a rebuild runs.
	 *
	 * @param string $name       Source.
	 * @param array  $connection Connection.
	 * @return array<int,array{collection:string,rebuild:bool,last:int}>
	 */
	public static function targets( $name, array $connection ) {
		$all     = self::state( true );
		$state   = isset( $all[ $name ] ) ? $all[ $name ] : array();
		$running = isset( $state['status'] ) && 'running' === $state['status'] && self::same_connection( $state, $connection );
		$targets = array();
		if ( ! $running || '' !== (string) $state['previous'] ) {
			$targets[] = array(
				'collection' => $connection['prefix'] . $name,
				'rebuild'    => false,
				'last'       => 0,
			);
		}
		if ( $running ) {
			$targets[] = array(
				'collection' => (string) $state['collection'],
				'rebuild'    => true,
				'last'       => (int) $state['last'],
			);
		}
		return $targets;
	}

	/**
	 * Adds to what a rebuild's collection must hold (an edit added or removed an ID the rebuild already passed). Kept
	 * apart from the state, so an edit never writes the rebuild's progress back over a newer one.
	 *
	 * @param string $name       Source.
	 * @param string $collection The rebuild's collection.
	 * @param int    $delta      Change.
	 */
	public static function adjust( $name, $collection, $delta ) {
		if ( 0 !== (int) $delta ) {
			self::set_extra( $name, $collection, (int) $delta );
		}
	}

	/**
	 * What edits added to a rebuild's collection.
	 *
	 * @param string $name       Source.
	 * @param string $collection Collection.
	 * @return int
	 */
	private static function extra( $name, $collection ) {
		$extra = Options::fresh( self::EXTRA, array() );
		return isset( $extra[ $name ][ $collection ] ) ? (int) $extra[ $name ][ $collection ] : 0;
	}

	/**
	 * Changes (or sets) what edits added to a rebuild's collection.
	 *
	 * @param string $name       Source.
	 * @param string $collection Collection.
	 * @param int    $value      Delta, or the value when $set.
	 * @param bool   $set        Set instead of add (a new or a finished rebuild: 0).
	 */
	private static function set_extra( $name, $collection, $value, $set = false ) {
		$extra = Options::fresh( self::EXTRA, array() );
		$extra = is_array( $extra ) ? $extra : array();
		if ( $set ) {
			$extra[ $name ] = 0 === (int) $value ? array() : array( $collection => (int) $value );
		} else {
			$extra[ $name ][ $collection ] = ( isset( $extra[ $name ][ $collection ] ) ? (int) $extra[ $name ][ $collection ] : 0 ) + (int) $value;
		}
		update_option( self::EXTRA, $extra, false );
	}
}
