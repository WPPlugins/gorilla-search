<?php
/**
 * File: includes/Core/Index/Queue.php
 * Version: 0.1.40
 * Description: The collector and the batch. During a request, changes only add IDs to an in-memory set; at
 *              shutdown priority 5 (before Action Scheduler's own dispatch at 10) they become unique actions of at
 *              most 100 sorted IDs, group gorilla-search, priority 5; nothing reaches Typesense during the request,
 *              a checkout included. The request that queued something then starts Action Scheduler's async runner
 *              itself under its own 5-second lock (an option row: no persistent object cache is needed), after the
 *              page is sent where the server can send it first (PHP-FPM, LiteSpeed), and never from a checkout, an
 *              AJAX or a REST request otherwise.
 *              The batch builds the documents when it runs and sends one import per collection (the alias, and
 *              the new collection while a rebuild runs); a failed request queues the IDs again, delayed, and fails
 *              the action (Action Scheduler never retries by itself). A batch that runs while the server is marked
 *              down (DOWN) calls nothing, queues nothing and does not fail: its IDs join the kept ones (DROPPED), as do
 *              those of a batch given up after its last attempt while the server is marked down (one that fails alone
 *              is left to the daily check, so retries end), and one resend (RESEND_HOOK) queues them again once the
 *              server answers (the newest DROPPED_MAX per source; past it Status lists a problem and the daily check
 *              sends the rest), forgetting them only once their batches are queued and resending those kept while it
 *              ran; without a usable connection it waits for a connect, an activation or the daily check
 *              (resend_kept()). stalled() and the admin fallback after a failed loopback probe keep a store without
 *              working background tasks moving.
 *              The connection comes from Connection::get(), so one the service stopped writes nothing; the
 *              admin fallback then runs only the due daily status check and its retry, and otherwise
 *              runs the licence group's due actions (gorilla-search-licence) before index batches; prepare_fallback()
 *              reads the loopback's verdict before it asks the queue anything.
 *              Each Action Scheduler queue run by WP-Cron or WP-CLI writes a heartbeat
 *              (option gorilla_search_heartbeat, at most once an hour); idle_since() says since when background work
 *              has not run (the heartbeat, or our oldest due action, more than two days old) for Status and the
 *              background-work notice. problem_again() keeps a repeated problem as one counted entry (afresh, when asked, once
 *              its detail changes); not_started() gives Status the latest could-not-start problem of each source.
 *              While the service says the index is full (Licence::index_full()) a batch builds
 *              nothing and sends its deletions only (the items the source no longer has), and an import the narrowed
 *              key refuses is expected: no retry, no problem entry (a refused deletion is still a refused key).
 *              On a plan's items cap (Index\Capped) a batch that sends items also deletes every item past the cap by
 *              its cut-off (one bounded deletion per collection, however many items newcomers pushed out; a failed one
 *              is left to the next batch or the daily check; one the server refuses with a 400 is one counted problem),
 *              also while the index is full (a deletion, which the narrowed key allows), and one that removed items
 *              from the index queues the items that entered the cap in their place, so the index holds the newest
 *              items without waiting for the daily check. trim() makes the same deletion once, outside a batch (the
 *              daily check, a plan change), so an index far past the cap comes down to it while full.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\Options;
use GorillaSearch\Core\Search\Fields;
use GorillaSearch\Plugin;

/**
 * The index queue.
 *
 * The problems list is Status's one list (the last 50, not autoloaded): indexing, search's fallbacks and the
 * breaker's openings, licence checks and background health write to it; problems() reads it newest first;
 * problem_once() adds an entry only when the same one is not already there. search_problem() keeps search's events
 * counted, one per error and at most SEARCH_KEPT, so they never push the others out (with a full list only a search
 * entry gives way, else the event is not kept); forget_all() empties the list on a disconnect (the row kept), and
 * forget_problems() takes one source or several.
 *
 * The kick's lock is Action Scheduler's own (type gorilla-search-kick, 5 s through action_scheduler_lock_duration),
 * taken inside the library's decision (its public filter action_scheduler_allow_async_request_runner, run last) only
 * when it allows the dispatch, so a refused kick writes nothing and the next kick still dispatches; a kick inside a
 * kick steps aside. At the end of a WP-Cron run that is not an AJAX request, with ours due, the async runner is asked
 * for without the kick's lock (the library still decides); everywhere else a kick is throttled.
 *
 * The admin fallback runs index work in a page it cannot send whole first only once it is INDEX_LATE overdue (a
 * rebuild's or a repair's next batch once CHAIN_WAIT old in the admin-ajax requests nobody waits on, note_quiet()), and
 * never an index start there (its clean-up and waits on the service may take a minute or more), and a licence action
 * only once it is LICENCE_LATE overdue, so a handover's retries still run within their day; its claim uses the cutoff its due check used; with no group to
 * run it asks nothing. It runs the licence group for an own server too (its daily licence activation check).
 */
final class Queue {

	const HOOK        = 'gorilla_search_index_batch';
	const GROUP       = 'gorilla-search';
	const BATCH       = 100;
	const PRIORITY    = 5;
	const KICK_LOCK   = 'gorilla-search-kick';
	const KICK_HOLD   = 5;
	const LOOPBACK    = 'gorilla_search_loopback';
	const STALL_AFTER = 600;

	/** How late a licence action must be before the admin fallback runs it in a page it cannot send first. */
	const LICENCE_LATE = HOUR_IN_SECONDS;

	/** How late index work must be before the admin fallback runs it in a page it cannot send first. */
	const INDEX_LATE = 5 * MINUTE_IN_SECONDS;

	/**
	 * How old the next batch of a rebuild or a repair (queued for "now" by the batch before it) must be before the admin
	 * fallback runs it in a background admin request nobody waits on (note_quiet(), note_heartbeat()): with the
	 * fallback's lock, one batch a minute while an editor has an admin screen open. Page loads keep INDEX_LATE.
	 */
	const CHAIN_WAIT = MINUTE_IN_SECONDS;

	/** The admin fallback's lock type (Action Scheduler's lock). */
	const FALLBACK_LOCK = 'gorilla-search-fallback';

	/** Seconds before a failed batch is tried again: one minute, five, then fifteen. */
	const RETRY = array( 60, 300, 900 );

	/** Failed attempts of one batch before it is left to the daily repair. */
	const MAX_ATTEMPTS = 5;

	/** Retries run after WooCommerce's own actions (priority 10). */
	const RETRY_PRIORITY = 20;

	/** Failed batches in a row after which batches wait without calling Typesense (two minutes after the last). */
	const DOWN       = 'gorilla_search_typesense_down';
	const DOWN_AFTER = 3;

	/** The errors that mean the server did not answer: they count toward DOWN, and a batch given up for one is kept. */
	const OUTAGE = array( 'unreachable', 'timeout', 'server_error', 'rate_limited' );

	/**
	 * The IDs of batches that ran while the server was marked down or were given up after their last attempt in an
	 * outage, by source (array( source => int[] ) in the order they were kept, not autoloaded): sent again by RESEND_HOOK
	 * once the server answers, so no change waits for the daily check.
	 */
	const DROPPED = 'gorilla_search_index_dropped';

	/** IDs kept per source at most (50 batches), the newest; past it Status lists a problem and the daily check sends the rest. */
	const DROPPED_MAX = 5000;

	/**
	 * The problem code of batches given up in an outage whose IDs were kept (its detail the cause's code): its own
	 * counted entry, so it never takes the place of a batch left to the daily check, and Status says they are sent
	 * again once the server answers.
	 */
	const KEPT_ERROR = 'kept';

	/** The action that queues the kept IDs again (one at a time, RESEND_AFTER after a batch was given up). */
	const RESEND_HOOK = 'gorilla_search_index_resend';

	/** Seconds before the kept IDs are sent again, and between two tries while the server stays down. */
	const RESEND_AFTER = 5 * MINUTE_IN_SECONDS;

	/** Status's problems list (the last PROBLEMS_KEPT entries, not autoloaded). */
	const PROBLEMS = 'gorilla_search_index_problems';

	/** How many problems the list keeps. */
	const PROBLEMS_KEPT = 50;

	/** How many of them search's events may be (one per error, counted), so they never push out the others. */
	const SEARCH_KEPT = 5;

	/** The time a WP-Cron or WP-CLI queue run last started (written at most once an hour; autoloaded). */
	const HEARTBEAT = 'gorilla_search_heartbeat';

	/** Seconds without background work before Status and the background-work notice say so. */
	const IDLE_AFTER = 2 * DAY_IN_SECONDS;

	/** When the idle state was first seen on an admin page (autoloaded); the line waits an hour after it. */
	const IDLE_SEEN = 'gorilla_search_idle_seen';

	const TERM_HOOK = 'gorilla_search_index_term';

	/** Child terms per term action: a term ID with its comma is at most 21 characters, so 300 stay well under 8,000. */
	const TERM_CHUNK = 300;

	/**
	 * A kick is under way in this request (a kick started inside it steps aside: the outer one dispatches).
	 *
	 * @var bool
	 */
	private static $kicking = false;

	/**
	 * IDs collected in this request: [ source => [ id => true ] ].
	 *
	 * @var array<string,array<int,bool>>
	 */
	private static $pending = array();

	/**
	 * Whether this request queued something (the kick then starts the runner).
	 *
	 * @var bool
	 */
	private static $queued = false;

	/**
	 * Whether the admin fallback already ran in this request.
	 *
	 * @var bool
	 */
	private static $fallback_done = false;

	/**
	 * Whether the page was already sent to the browser.
	 *
	 * @var bool
	 */
	private static $page_sent = false;

	/**
	 * Which admin-ajax request nobody waits on this is, once its handler accepted it: 'poll' (the plugin's progress
	 * poll, note_quiet()), 'heartbeat' (WordPress's heartbeat, note_heartbeat()), or '' for any other request.
	 *
	 * @var string
	 */
	private static $quiet = '';

	/**
	 * Whether the probe's answer is already known in this request.
	 *
	 * @var string|null
	 */
	private static $loopback = null;

	/**
	 * The fallback's groups, worked out once per request (fallback_targets()).
	 *
	 * @var string[]|null
	 */
	private static $targets = null;

	/**
	 * The fallback's due group, worked out once per request (fallback_due()); false until then.
	 *
	 * @var string|null|false
	 */
	private static $due = false;

	/**
	 * The due date's cutoff the group in $due was found with (the claim uses it).
	 *
	 * @var int|null
	 */
	private static $due_before = null;

	/**
	 * The hooks the claim may take (empty: any of the group's), found with $due.
	 *
	 * @var string[]
	 */
	private static $due_hooks = array();

	/**
	 * Wires the collector, the batch action and the fallback.
	 */
	public static function boot() {
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'trashed_post', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ), 10, 2 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'on_post' ), 10, 1 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'on_term_deleting' ), 10, 2 );
		add_action( self::TERM_HOOK, array( __CLASS__, 'expand_term' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		add_action( 'shutdown', array( __CLASS__, 'finish' ), 1000 );
		// A kick skipped because a runner was at work: when that runner ends with ours still due, the async runner
		// starts (a WP-Cron runner past its last claim would otherwise leave them waiting).
		add_action( 'action_scheduler_after_process_queue', array( __CLASS__, 'after_runner' ) );
		add_action( 'action_scheduler_before_process_queue', array( __CLASS__, 'heartbeat' ) );
		// Last, so a site's own duration for every lock type leaves the kick's 5 seconds.
		add_filter( 'action_scheduler_lock_duration', array( __CLASS__, 'lock_duration' ), PHP_INT_MAX, 2 );
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ), 10, 3 );
		add_action( self::RESEND_HOOK, array( __CLASS__, 'resend' ) );
		add_action( 'wp_ajax_' . self::LOOPBACK, array( __CLASS__, 'answer_probe' ) );
		add_action( 'wp_ajax_nopriv_' . self::LOOPBACK, array( __CLASS__, 'answer_probe' ) );
		if ( is_admin() ) {
			// Before WordPress closes the output buffers (shutdown priority 1): where the server can send the answer
			// and let PHP go on, the page goes out first, then the batch runs. The plugin opens no output buffer.
			add_action( 'shutdown', array( __CLASS__, 'prepare_fallback' ), 0 );
			add_action( 'shutdown', array( __CLASS__, 'maybe_fallback' ), 20 );
			// WordPress's heartbeat, once its own nonce check let it through (heartbeat_tick fires only then; the
			// request is never read). The progress poll marks itself after its checks (Admin\Page::handle_progress()).
			add_action( 'heartbeat_tick', array( __CLASS__, 'note_heartbeat' ), 10, 0 );
		}
	}

	/**
	 * The plugin's progress poll, after its capability and nonce checks: a request nobody waits on, at whose end the
	 * fallback may run a rebuild's or a repair's next batch.
	 */
	public static function note_quiet() {
		self::$quiet = 'poll';
	}

	/**
	 * WordPress's heartbeat, after its nonce check (heartbeat_tick): a request nobody waits on, but one WordPress gives
	 * up on after 30 seconds, so it carries a batch only where the server sends its answer first.
	 */
	public static function note_heartbeat() {
		if ( '' === self::$quiet ) {
			self::$quiet = 'heartbeat';
		}
	}

	/**
	 * Whether this request is an AJAX one the fallback never runs in: every AJAX request but those nobody waits on.
	 *
	 * @return bool
	 */
	private static function busy_ajax() {
		return wp_doing_ajax() && '' === self::$quiet;
	}

	// --- the collector ------------------------------------------------------------------------------------------------

	/**
	 * A post changed (saved, trashed, untrashed, its terms set).
	 *
	 * @param int $id Post ID.
	 */
	public static function on_post( $id ) {
		self::add_posts( array( (int) $id ) );
	}

	/**
	 * A post was deleted: its row is gone, so the post object WordPress passes tells where it belonged.
	 *
	 * @param int           $id   Post ID.
	 * @param \WP_Post|null $post The deleted post.
	 */
	public static function on_deleted( $id, $post = null ) {
		if ( $post instanceof \WP_Post ) {
			self::route( (int) $id, (string) $post->post_type, (int) $post->post_parent );
		}
	}

	/**
	 * A term was edited (renamed, moved): its posts, and those of its children, carry its slug or name.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term( $term_id, $tt_id = 0, $taxonomy = '' ) {
		// Action Scheduler is a separate plugin: without it nothing is queued.
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		// A category of 50,000 products is expanded in the background, never in the editor's request.
		if ( as_enqueue_async_action( self::TERM_HOOK, array( (string) $taxonomy, (int) $term_id ), self::GROUP, true, Indexer::PRIORITY ) ) {
			self::$queued = true;
		}
	}

	/**
	 * A term is about to be deleted: WordPress then moves its children up, so they no longer say they were below it
	 * once it is gone. Its child terms are read now and their posts are updated in the background (the term's own
	 * posts come through deleted_term_relationships).
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term_deleting( $term_id, $taxonomy = '' ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! is_taxonomy_hierarchical( (string) $taxonomy ) ) {
			return;
		}
		$children = get_term_children( (int) $term_id, (string) $taxonomy );
		if ( ! is_array( $children ) || ! $children ) {
			return;
		}
		$children = array_values( array_unique( array_map( 'intval', $children ) ) );
		sort( $children );
		// In chunks, so each action's arguments stay well inside Action Scheduler's 8,000 characters.
		foreach ( array_chunk( $children, self::TERM_CHUNK ) as $chunk ) {
			if ( as_enqueue_async_action( self::TERM_HOOK, array( (string) $taxonomy, $chunk ), self::GROUP, true, Indexer::PRIORITY ) ) {
				self::$queued = true;
			}
		}
	}

	/**
	 * The term action: every post of the term (or terms) and of their children, routed with one query per thousand.
	 *
	 * @param string    $taxonomy Taxonomy.
	 * @param int|int[] $term_ids Term ID, or the child terms of a deleted term.
	 */
	public static function expand_term( $taxonomy, $term_ids ) {
		global $wpdb;
		$terms = array_map( 'intval', (array) $term_ids );
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			foreach ( $terms as $term_id ) {
				$children = get_term_children( $term_id, $taxonomy );
				$terms    = is_array( $children ) ? array_merge( $terms, array_map( 'intval', $children ) ) : $terms;
			}
		}
		$objects = get_objects_in_term( array_values( array_unique( $terms ) ), $taxonomy );
		if ( ! is_array( $objects ) ) {
			return;
		}
		foreach ( array_chunk( array_map( 'intval', $objects ), 1000 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no function that gives the type and parent of many posts without loading each in full (WP_Query's id=>parent has no type, and runs other plugins' query hooks); read once in a background action; a cached row could give a type or parent that has changed since.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_type, post_parent FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ), ARRAY_N );
			foreach ( (array) $rows as $row ) {
				self::route( (int) $row[0], (string) $row[1], (int) $row[2] );
			}
		}
		self::flush();
	}

	/**
	 * Routes posts to their source: products and variations (as their parent) to products, the chosen post types
	 * to content, anything else nowhere.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function add_posts( array $ids ) {
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post ) {
				self::route( (int) $post->ID, (string) $post->post_type, (int) $post->post_parent );
			}
		}
	}

	/**
	 * One post into the set of its source.
	 *
	 * @param int    $id     Post ID.
	 * @param string $type   Post type.
	 * @param int    $parent_id Parent ID.
	 */
	private static function route( $id, $type, $parent_id ) {
		if ( 'product_variation' === $type ) {
			if ( $parent_id > 0 ) {
				self::add( 'products', array( $parent_id ) );
			}
			return;
		}
		if ( 'product' === $type ) {
			self::add( 'products', array( $id ) );
			return;
		}
		if ( in_array( $type, Content::post_types(), true ) ) {
			self::add( 'content', array( $id ) );
		}
	}

	/**
	 * Adds IDs of a source to this request's set.
	 *
	 * @param string $source_name Source.
	 * @param int[]  $ids         IDs.
	 */
	public static function add( $source_name, array $ids ) {
		foreach ( $ids as $id ) {
			if ( (int) $id > 0 ) {
				self::$pending[ (string) $source_name ][ (int) $id ] = true;
			}
		}
	}

	/**
	 * The request ends: the set becomes actions (no Typesense request here).
	 */
	public static function flush() {
		$pending       = self::$pending;
		self::$pending = array();
		if ( ! $pending || ! function_exists( 'as_enqueue_async_action' ) || null === Connection::get() ) {
			return;
		}
		$sources = Sources::all();
		foreach ( $pending as $name => $set ) {
			if ( ! isset( $sources[ $name ] ) ) {
				continue;
			}
			$ids = array_keys( $set );
			sort( $ids );
			foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
				// Unique on hook, group and args: the same pending batch is not added twice.
				if ( as_enqueue_async_action( self::HOOK, array( $name, $chunk ), self::GROUP, true, self::PRIORITY ) ) {
					self::$queued = true;
				}
			}
		}
	}

	// --- the kick -----------------------------------------------------------------------------------------------------

	/**
	 * After everything else at shutdown: starts the runner when this request queued something.
	 */
	public static function finish() {
		if ( ! self::$queued ) {
			return;
		}
		self::$queued = false;
		$defer        = (bool) apply_filters( 'gorilla_search_defer_kick', wp_doing_ajax() || self::rest_request() );
		if ( self::can_finish_request() ) {
			// The shopper or the admin has the page; the loopback's second is nobody's wait.
			self::finish_request();
		} elseif ( $defer ) {
			// A checkout, an AJAX or a REST request would wait for it: the cron or the next request starts the runner.
			return;
		}
		self::kick();
	}

	/**
	 * Whether this is a REST API request (a product saved through the API, a block checkout).
	 *
	 * @return bool
	 */
	private static function rest_request() {
		if ( function_exists( 'wp_is_serving_rest_request' ) ) {
			return (bool) wp_is_serving_rest_request();
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Whether the server can send the answer and let PHP go on (PHP-FPM, LiteSpeed).
	 *
	 * @return bool
	 */
	private static function can_finish_request() {
		return function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );
	}

	/**
	 * Sends the answer to the browser and goes on, where the server allows it (can_finish_request()).
	 */
	private static function finish_request() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * A runner ended: kicks again when Gorilla Search's actions are still due.
	 */
	public static function after_runner() {
		// Inside a kick: that kick dispatches.
		if ( self::$kicking || ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$due = \ActionScheduler::store()->query_actions(
			array(
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() ),
				'date_compare' => '<=',
				'per_page'     => 1,
			)
		);
		if ( ! $due ) {
			return;
		}
		// Action Scheduler ends a run with its 30 seconds almost spent; the dispatch below (WordPress turns the async
		// request's 0.01 second timeout into 1 second) would cross the limit where PHP counts wall-clock time. This
		// restarts the time limit at the larger of 10 seconds and max_execution_time, never lowers it, and does nothing where
		// set_time_limit is disabled.
		if ( class_exists( 'ActionScheduler_Compatibility' ) ) {
			\ActionScheduler_Compatibility::raise_time_limit( 10 );
		}
		// The end of a WP-Cron run (wp-cron.php, `wp cron event run`, or a run a cron event starts outside Action
		// Scheduler's own hook) has no follow-up of its own, so it asks Action Scheduler to start the async runner
		// whatever the kick's 5-second lock says (the library still decides): a save queued while that lock held is not
		// left for the next WP-Cron. Everywhere else (the async runner, any other
		// AJAX runner, a direct `wp action-scheduler run`, a page or REST request that runs the queue): a throttled kick.
		if ( wp_doing_cron() && ! wp_doing_ajax() ) {
			self::$kicking = true;
			try {
				self::start_runner();
			} finally {
				self::$kicking = false;
			}
			return;
		}
		self::kick();
	}

	/**
	 * Starts Action Scheduler's async runner, at most once every 5 seconds across requests.
	 *
	 * @return bool Whether it dispatched.
	 */
	public static function kick() {
		if ( self::$kicking || ! class_exists( 'ActionScheduler_AsyncRequest_QueueRunner' ) || ! class_exists( 'ActionScheduler' ) ) {
			return false;
		}
		// Within another kick's 5 seconds: that dispatch's runner takes what is due (one read, no queue query).
		if ( \ActionScheduler::lock()->is_locked( self::KICK_LOCK ) ) {
			return false;
		}
		// Action Scheduler decides inside maybe_dispatch() (a runner already at work, nothing due, its filter) and
		// says nothing back. The lock is taken in its own public filter, last in line, only when it allows the
		// dispatch, with its own lock (one insert, or an update only of the expired value read: atomic across
		// requests), so a refused kick writes nothing and the next kick, a save a second later or a runner's end,
		// still dispatches (a refused kick that kept the lock would leave a saved product waiting for WP-Cron).
		$claimed = false;
		$asked   = false;

		// Only this kick's own decision: a later run of the filter during the dispatch (another plugin's async request)
		// gets its decision back unchanged.
		$claim = static function ( $allow ) use ( &$claimed, &$asked ) {
			if ( $asked ) {
				return $allow;
			}
			$asked = true;
			if ( ! $allow ) {
				return false;
			}
			$claimed = (bool) \ActionScheduler::lock()->set( self::KICK_LOCK );
			return $claimed;
		};

		self::$kicking = true;
		add_filter( 'action_scheduler_allow_async_request_runner', $claim, PHP_INT_MAX );
		try {
			self::start_runner();
		} finally {
			remove_filter( 'action_scheduler_allow_async_request_runner', $claim, PHP_INT_MAX );
			self::$kicking = false;
		}
		return $claimed;
	}

	/**
	 * Asks Action Scheduler to start its async runner (its own allow() and filter decide).
	 */
	private static function start_runner() {
		if ( class_exists( 'ActionScheduler_AsyncRequest_QueueRunner' ) ) {
			( new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler::store() ) )->maybe_dispatch();
		}
	}

	/**
	 * The kick's lock lasts 5 seconds (Action Scheduler's other locks keep their own duration).
	 *
	 * @param int    $duration  Seconds.
	 * @param string $lock_type The lock.
	 * @return int
	 */
	public static function lock_duration( $duration, $lock_type = '' ) {
		return self::KICK_LOCK === $lock_type ? self::KICK_HOLD : $duration;
	}

	// --- the batch ----------------------------------------------------------------------------------------------------

	/**
	 * The action: builds the documents now and writes them where search reads (and where a rebuild writes).
	 *
	 * @param string $source_name Source.
	 * @param int[]  $ids         IDs.
	 * @param int    $attempt     How many times this batch failed before.
	 * @throws \RuntimeException When Typesense did not take it (the IDs are queued again first, while attempts remain).
	 */
	public static function run_batch( $source_name, $ids, $attempt = 0 ) {
		$connection = Connection::get();
		$source     = Sources::get( (string) $source_name );
		$ids        = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( null === $connection || null === $source || ! $ids ) {
			return;
		}
		if ( (int) get_transient( self::DOWN ) >= self::DOWN_AFTER ) {
			// Typesense failed several batches in a row: the batch calls nothing, schedules nothing and does not fail.
			// Its IDs are kept with the others and the one resend sends them once the server answers, so a long outage
			// leaves one waiting action, not a batch that waits and fails again every few minutes.
			self::keep_dropped( $source->name(), $ids );
			return;
		}
		$client = new Client( $connection );
		if ( $source instanceof Capped ) {
			// Each batch reads the cap's edge afresh once (a runner may take the next batch within the same second): its
			// documents, what it pushed out and its recheck share that read. The whole list a rebuild batch read stays.
			Capped::forget_edge();
		}
		if ( Licence::index_full() ) {
			// The service's key may only delete while the index is full: nothing is built, and only what the source no
			// longer has (no hash: deleted, unpublished, past the cap) is deleted, which may make room. New and changed
			// items are sent by the daily check the end of the notice brings forward (Licence::keep_notices()).
			try {
				$have = $source->hashes( $ids );
			} catch ( \RuntimeException $e ) {
				self::retry( $source->name(), $ids, $attempt, 'database' );
			}
			$gone = array_values( array_diff( $ids, array_map( 'intval', array_keys( $have ) ) ) );
			// A capped source also deletes every item past the cap: the only way a full index far past it (a paid plan
			// that became free on the same server) comes down to it.
			$cut = $source instanceof Capped ? self::cut_of( $source ) : '';
			if ( $gone || '' !== $cut ) {
				self::send( $source, $connection, $client, $ids, (int) $attempt, array(), $gone, $cut );
			}
			return;
		}
		$failed = array();
		try {
			$docs = Sources::build( $source, $ids, $failed );
		} catch ( \RuntimeException $e ) {
			self::retry( $source->name(), $ids, $attempt, 'database' );
		}
		$upsert = array();
		$delete = array();
		$failed = array_flip( $failed );
		foreach ( $ids as $id ) {
			if ( isset( $failed[ $id ] ) ) {
				// Not built (Sources::build() recorded why): what the index holds for it stays until the daily check.
				continue;
			}
			if ( isset( $docs[ $id ] ) ) {
				$upsert[ $id ] = $docs[ $id ];
			} else {
				$delete[] = $id;
			}
		}
		// Newcomers push the oldest items past the cap: every item past it is deleted in the same batch by the
		// cut-off, so the index never holds more than the cap, whichever batch runs first and however many came.
		$cut     = $upsert && $source instanceof Capped ? self::cut_of( $source ) : '';
		$removed = self::send( $source, $connection, $client, $ids, (int) $attempt, $upsert, $delete, $cut );
		if ( $delete && $removed > 0 && $source instanceof Capped ) {
			// Items left the index (trashed, unpublished, given a password, dated back): as many items enter the cap in
			// their place, queued now rather than at the daily check.
			try {
				self::add( $source->name(), array_diff( $source->tail( min( count( $delete ), $removed ) ), $ids ) );
			} catch ( \RuntimeException $e ) {
				// The database did not answer: the daily check fills the cap instead.
				unset( $e );
			}
		}
		// A change made while this batch ran was not queued (Action Scheduler's unique check counts the running
		// action): it is compared and queued now. A failed batch needs no recheck: its retry builds every item
		// afresh, and a batch given up (a refused key, too many attempts) is left to the daily check whole.
		self::recheck( $source, $upsert );
	}

	/**
	 * A capped source's cut-off filter, or '' when the database did not answer (the next batch or the daily check
	 * deletes them instead).
	 *
	 * @param Capped $source The source.
	 * @return string
	 */
	private static function cut_of( Capped $source ) {
		try {
			return $source->cut_off();
		} catch ( \RuntimeException $e ) {
			return '';
		}
	}

	/**
	 * Deletes every content item past the plan's cap from where search reads (and from a running rebuild's
	 * collection), once, outside a batch: the daily check and a plan change. A deletion, so it also runs while the
	 * index is full. Best effort: nothing is thrown.
	 */
	public static function trim() {
		$connection = Connection::get();
		$source     = Sources::get( 'content' );
		if ( null === $connection || ! $source instanceof Capped ) {
			return;
		}
		Capped::forget();
		$cut = self::cut_of( $source );
		if ( '' === $cut ) {
			return;
		}
		try {
			self::send( $source, $connection, new Client( $connection ), array(), 0, array(), array(), $cut );
		} catch ( \RuntimeException $e ) {
			// Nothing here retries: the next batch's cut-off or the next daily check deletes them.
			unset( $e );
		}
	}

	/**
	 * Writes a built batch where search reads and where a rebuild writes.
	 *
	 * @param Source $source     Source.
	 * @param array  $connection Connection.
	 * @param Client $client     Client.
	 * @param int[]  $ids        Every ID of the batch (a retry queues them all again).
	 * @param int    $attempt    Failures before.
	 * @param array  $upsert     Documents by ID.
	 * @param int[]  $delete     IDs to remove.
	 * @param string $cut        A capped source's cut-off filter (Capped::cut_off()), or ''.
	 * @return int How many documents the deletion of $delete removed where search reads now (0 without a live index).
	 * @throws \RuntimeException When Typesense did not take it.
	 */
	private static function send( Source $source, array $connection, Client $client, array $ids, $attempt, array $upsert, array $delete, $cut = '' ) {
		$removed = 0;
		foreach ( Indexer::targets( $source->name(), $connection ) as $target ) {
			$known = array();
			if ( $target['rebuild'] ) {
				$known = self::existing( $client, $target['collection'], array_keys( $upsert ), $target['last'] );
				if ( null === $known ) {
					self::retry( $source->name(), $ids, $attempt, 'export' );
				}
			}
			$accepted = array();
			if ( $upsert ) {
				$answer = $client->import( $target['collection'], array_values( $upsert ) );
				if ( ! $answer['ok'] && ! $target['rebuild'] && 'not_found' === $answer['error'] ) {
					// No live index yet (the first one failed or is not built): nothing to update there.
					continue;
				}
				if ( ! $answer['ok'] ) {
					self::retry( $source->name(), $ids, $attempt, $answer['error'], true );
				}
				$accepted = self::accepted( array_keys( $upsert ), (array) $answer['body'], $source->name() );
				if ( 'products' === $source->name() && ! $target['rebuild'] && array() !== $accepted && ! Fields::waiting() && Fields::lacks( $target['collection'], $upsert ) ) {
					// Typesense made a field for an attribute search did not know (or nothing was read yet): the
					// collection is read, so pages and keys search it at once. Not while reads back off after a
					// failure, nor when Typesense refused every document (no field was made).
					Fields::read( $connection, $target['collection'] );
				}
				$rejected = array();
				foreach ( array_diff_key( $upsert, array_flip( $accepted ) ) as $id => $doc ) {
					$rejected[ $id ] = isset( $doc['fields_hash'] ) ? (string) $doc['fields_hash'] : '';
				}
				Sources::skip( $source->name(), $rejected );
				Sources::unskip( $source->name(), $accepted );
			}
			$deleted = 0;
			// During a rebuild, a delete counts only for IDs the rebuild already passed (what it counted); one ahead of
			// it removes something it never counted.
			$groups = array( $delete );
			if ( $target['rebuild'] ) {
				$passed = array();
				$ahead  = array();
				foreach ( $delete as $id ) {
					if ( $id <= $target['last'] ) {
						$passed[] = $id;
					} else {
						$ahead[] = $id;
					}
				}
				$groups = array( $passed, $ahead );
			}
			foreach ( $groups as $n => $group ) {
				if ( ! $group ) {
					continue;
				}
				$answer = $client->delete_documents( $target['collection'], 'id:[' . implode( ',', $group ) . ']' );
				if ( ! $answer['ok'] && 'not_found' !== $answer['error'] ) {
					self::retry( $source->name(), $ids, $attempt, $answer['error'] );
				}
				if ( 0 === $n ) {
					$deleted = $answer['ok'] && isset( $answer['body']['num_deleted'] ) ? (int) $answer['body']['num_deleted'] : 0;
				}
				if ( ! $target['rebuild'] ) {
					$removed = $deleted;
				}
			}
			if ( '' !== (string) $cut ) {
				// Every item past the cap, after the import: one deletion where search reads; in a rebuild's collection
				// one for the items it passed (counted) and one for those ahead of it. Best effort: a failure leaves them
				// to the next batch's cut-off or the daily check, never fails the batch.
				$parts = $target['rebuild'] ? array( '(' . $cut . ') && wp_id:<=' . (int) $target['last'], '(' . $cut . ') && wp_id:>' . (int) $target['last'] ) : array( (string) $cut );
				foreach ( $parts as $n => $filter ) {
					$answer = $client->delete_documents( $target['collection'], $filter );
					if ( 0 === $n && $target['rebuild'] && $answer['ok'] && isset( $answer['body']['num_deleted'] ) ) {
						$deleted += (int) $answer['body']['num_deleted'];
					}
					if ( ! $answer['ok'] && isset( $answer['status'] ) && 400 === (int) $answer['status'] ) {
						// The server could not read the filter: nothing past the cap would ever leave by it, so it is seen
						// (one counted entry), and the daily check still removes them.
						self::problem_again( $source->name(), 'http_400', 'The cut-off deletion of items past the plan\'s cap was refused.' );
					}
				}
			}
			if ( $target['rebuild'] ) {
				// IDs the rebuild already passed: a new one adds to what the new collection must hold, a deleted
				// one takes away. IDs ahead of it are counted when the rebuild reaches them.
				$added = 0;
				foreach ( $accepted as $id ) {
					if ( $id <= $target['last'] && ! isset( $known[ $id ] ) ) {
						++$added;
					}
				}
				Indexer::adjust( $source->name(), $target['collection'], $added - $deleted );
			}
		}
		delete_transient( self::DOWN );
		return max( 0, $removed );
	}

	/**
	 * The IDs whose line Typesense accepted; the rejected ones are recorded for Status (Typesense answers 200 even
	 * when single documents fail).
	 *
	 * @param int[]  $ids         IDs in the order sent.
	 * @param array  $results     One result per line.
	 * @param string $source_name Source.
	 * @return int[]
	 */
	private static function accepted( array $ids, array $results, $source_name ) {
		$ok     = array();
		$failed = 0;
		$first  = '';
		foreach ( $ids as $i => $id ) {
			$result = isset( $results[ $i ] ) && is_array( $results[ $i ] ) ? $results[ $i ] : array();
			if ( ! empty( $result['success'] ) ) {
				$ok[] = (int) $id;
			} else {
				++$failed;
				$first = '' !== $first ? $first : ( isset( $result['error'] ) ? (string) $result['error'] : 'rejected' );
			}
		}
		if ( $failed ) {
			self::problem( $source_name, 'rejected', $failed, $first );
		}
		return $ok;
	}

	/**
	 * A product changed again while its batch ran (Action Scheduler's unique check also counts running actions, so
	 * that change was not queued): what was sent is compared with the store now and queued again where it differs.
	 *
	 * @param Source $source Source.
	 * @param array  $sent   The documents sent, by ID.
	 */
	private static function recheck( Source $source, array $sent ) {
		if ( ! $sent ) {
			return;
		}
		try {
			$now = $source->hashes( array_keys( $sent ) );
		} catch ( \Throwable $e ) {
			return;
		}
		$changed = array();
		foreach ( $sent as $id => $doc ) {
			$hash = isset( $doc['fields_hash'] ) ? (string) $doc['fields_hash'] : '';
			if ( ! isset( $now[ $id ] ) || $now[ $id ] !== $hash ) {
				$changed[] = (int) $id;
			}
		}
		if ( $changed ) {
			self::add( $source->name(), $changed );
		}
	}

	/**
	 * Which of some IDs the rebuild already passed are in its collection.
	 *
	 * @param Client $client     Client.
	 * @param string $collection Collection.
	 * @param int[]  $ids        IDs.
	 * @param int    $last       The rebuild's last ID.
	 * @return array<int,bool>|null Null when Typesense did not answer.
	 */
	private static function existing( Client $client, $collection, array $ids, $last ) {
		$passed = array();
		foreach ( $ids as $id ) {
			if ( $id <= $last ) {
				$passed[] = (int) $id;
			}
		}
		if ( ! $passed ) {
			return array();
		}
		$answer = $client->export( $collection, 'id:[' . implode( ',', $passed ) . ']', array( 'id' ) );
		if ( ! $answer['ok'] ) {
			return null;
		}
		$out = array();
		foreach ( (array) $answer['body'] as $doc ) {
			if ( isset( $doc['id'] ) ) {
				$out[ (int) $doc['id'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Queues a failed batch again, later, then fails the running action so Action Scheduler logs it. At most
	 * MAX_ATTEMPTS times, after WooCommerce's own actions, and never for a key that no longer works: what is left
	 * over the daily repair finds, so retries always end. Only in an outage (the server marked down, this failure
	 * included) are the IDs of a batch given up kept for the resend; a batch that fails alone while the server
	 * answers others is left to the daily check, so no batch goes round the retries and the resend for ever.
	 *
	 * @param string $source_name Source.
	 * @param int[]  $ids         IDs.
	 * @param int    $attempt     Failures so far.
	 * @param string $error       Client error code.
	 * @param bool   $import      Whether the import was refused (not a deletion or a read).
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function retry( $source_name, array $ids, $attempt, $error, $import = false ) {
		$attempt = (int) $attempt;
		$error   = sanitize_key( (string) $error );
		// Only a node that did not answer pauses the batches (a redirect or an answer too large is the node's own
		// fault, not an outage).
		if ( in_array( $error, self::OUTAGE, true ) ) {
			set_transient( self::DOWN, (int) get_transient( self::DOWN ) + 1, 2 * MINUTE_IN_SECONDS );
		}
		if ( $import && in_array( $error, array( 'unauthorized', 'forbidden' ), true ) && Licence::index_full() ) {
			// An import is expected to be refused while the index is full (the key may only delete): nothing retried or
			// recorded; the daily check sends it once the index has room. A refused deletion is a refused key, recorded.
			throw new \RuntimeException( 'Gorilla Search: the search index is full for the plan, so the batch was not taken; the daily check sends it once there is room.' );
		}
		if ( in_array( $error, array( 'unauthorized', 'forbidden' ), true ) || $attempt + 1 >= self::MAX_ATTEMPTS ) {
			$kept = in_array( $error, self::OUTAGE, true ) && (int) get_transient( self::DOWN ) >= self::DOWN_AFTER;
			if ( $kept ) {
				// The server is down (other batches failed too): its IDs wait on the site and go again once it answers
				// (resend()), which the problem's line says.
				self::keep_dropped( $source_name, $ids );
			}
			// One counted entry per source and error, however many batches are given up; the kept ones have their own.
			if ( $kept ) {
				self::problem_again( $source_name, self::KEPT_ERROR, $error, false, count( $ids ) );
			} else {
				self::problem_again( $source_name, $error, 'not queued again', false, count( $ids ) );
			}
			throw new \RuntimeException( sprintf( $kept ? 'Gorilla Search: Typesense did not take the batch (%s); it is sent again once the server answers.' : 'Gorilla Search: Typesense did not take the batch (%s); the daily check will send it.', sanitize_key( $error ) ) );
		}
		$delay = self::RETRY[ min( $attempt, count( self::RETRY ) - 1 ) ];
		// The attempt is part of the arguments, so the unique check does not see the running action as a duplicate.
		as_schedule_single_action( time() + $delay, self::HOOK, array( $source_name, $ids, $attempt + 1 ), self::GROUP, false, self::RETRY_PRIORITY );
		throw new \RuntimeException( sprintf( 'Gorilla Search: Typesense did not take the batch (%s); it runs again in %d seconds.', sanitize_key( $error ), (int) $delay ) );
	}

	/**
	 * Keeps the IDs of a batch that ran while the server was marked down or was given up in an outage (DROPPED, the
	 * newest DROPPED_MAX per source) and schedules one resend RESEND_AFTER from now. An ID kept again moves to the
	 * end, so the oldest go first when the list is full; those that do not fit are not lost in silence: Status lists
	 * them as a problem and the daily check sends them. Two runners keeping batches in the same instant can lose one's
	 * IDs to the other's write (the daily check sends them; KNOWN_LIMITATIONS). The list is read past this request's
	 * option cache, so a long runner never writes back a copy it read before another runner or the resend changed it.
	 *
	 * @param string $source_name Source.
	 * @param int[]  $ids         IDs.
	 */
	private static function keep_dropped( $source_name, array $ids ) {
		$kept  = Options::fresh( self::DROPPED, array() );
		$kept  = is_array( $kept ) ? $kept : array();
		$name  = (string) $source_name;
		$have  = isset( $kept[ $name ] ) && is_array( $kept[ $name ] ) ? array_map( 'intval', $kept[ $name ] ) : array();
		$order = array();
		foreach ( array_merge( $have, array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 ) {
				unset( $order[ $id ] );
				$order[ $id ] = true;
			}
		}
		$all  = array_keys( $order );
		$over = count( $all ) - self::DROPPED_MAX;
		if ( $over > 0 ) {
			$all = array_slice( $all, $over );
			// One counted entry however many batches overflow (problem_again()): its line says the daily check sends them.
			self::problem_again( $name, 'down', 'not kept for the resend', false, $over );
		}
		$kept[ $name ] = $all;
		update_option( self::DROPPED, $kept, false );
		self::schedule_resend();
	}

	/**
	 * How many changes wait in the kept IDs for the resend (Status counts them as waiting to reach search).
	 *
	 * @return int
	 */
	public static function kept_count() {
		$kept  = get_option( self::DROPPED, array() );
		$count = 0;
		foreach ( is_array( $kept ) ? $kept : array() as $ids ) {
			$count += is_array( $ids ) ? count( $ids ) : 0;
		}
		return $count;
	}

	/**
	 * Schedules the resend RESEND_AFTER from now, unless one waits already (or runs: the library counts it).
	 */
	private static function schedule_resend() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::RESEND_HOOK, array(), self::GROUP ) ) {
			as_schedule_single_action( time() + self::RESEND_AFTER, self::RESEND_HOOK, array(), self::GROUP, true, self::RETRY_PRIORITY );
		}
	}

	/**
	 * Schedules the resend when kept IDs wait and none is scheduled: after connecting again (Admin\Connect), an
	 * activation or the catch-up after a time with the plugin off, and each daily check (the backstop for a resend
	 * that ended without a usable connection, or one a clean-up removed).
	 */
	public static function resend_kept() {
		$kept = Options::fresh( self::DROPPED, array() );
		if ( is_array( $kept ) && array() !== $kept ) {
			self::schedule_resend();
		}
	}

	/**
	 * Schedules one more resend from inside the running one (which the library's unique check and
	 * as_has_scheduled_action() count): without that check, so exactly one waits.
	 */
	private static function resend_again() {
		as_schedule_single_action( time() + self::RESEND_AFTER, self::RESEND_HOOK, array(), self::GROUP, false, self::RETRY_PRIORITY );
	}

	/**
	 * The resend action: once the server is no longer marked down, the kept IDs are queued again as new batches (each
	 * with its own attempts, built afresh, so a deletion made in the outage is sent too) and only then forgotten; while
	 * it is marked down, or when the batches could not be queued, they stay and the resend waits RESEND_AFTER more.
	 * IDs kept while it ran (another runner gave a batch up) get one more resend. Without a usable connection (none,
	 * or one the service stopped) nothing could send them: they stay kept and no resend waits; connecting again, an
	 * activation or the daily check schedules it (resend_kept()), so nothing reschedules itself for ever. The list is
	 * read past this request's option cache each time.
	 */
	public static function resend() {
		$kept = Options::fresh( self::DROPPED, array() );
		if ( ! is_array( $kept ) || array() === $kept ) {
			update_option( self::DROPPED, array(), false );
			return;
		}
		if ( null === Connection::get() ) {
			return;
		}
		if ( (int) get_transient( self::DOWN ) >= self::DOWN_AFTER || ! self::queue_kept( $kept ) ) {
			self::resend_again();
			return;
		}
		// Only the IDs now in batches are forgotten: a batch of this run may have kept others since they were read.
		$now = Options::fresh( self::DROPPED, array() );
		$now = is_array( $now ) ? $now : array();
		foreach ( $now as $name => $ids ) {
			if ( ! is_array( $ids ) ) {
				// Not a list of IDs: nothing could send it.
				unset( $now[ $name ] );
				continue;
			}
			if ( isset( $kept[ $name ] ) && is_array( $kept[ $name ] ) ) {
				$left = array_values( array_diff( array_map( 'intval', $ids ), array_map( 'intval', $kept[ $name ] ) ) );
				if ( $left ) {
					$now[ $name ] = $left;
				} else {
					unset( $now[ $name ] );
				}
			}
		}
		if ( $now ) {
			update_option( self::DROPPED, $now, false );
			// Kept while this resend ran: their keep_dropped() found it scheduled (it was running) and scheduled none.
			self::resend_again();
		} else {
			update_option( self::DROPPED, array(), false );
		}
	}

	/**
	 * Queues the kept IDs as batches now, as flush() does (unique on hook, group and arguments: a batch that waits
	 * already holds them). False when nothing could take them (no connection, no Action Scheduler, its store failed),
	 * so the resend keeps them. The library answers 0 both for a batch already waiting and for an insert that failed
	 * (it catches the store's error): a 0 counts as queued only when a batch with those IDs waits or runs.
	 *
	 * @param array $kept array( source => int[] ).
	 * @return bool
	 */
	private static function queue_kept( array $kept ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) || null === Connection::get() ) {
			return false;
		}
		$sources = Sources::all();
		try {
			foreach ( $kept as $name => $ids ) {
				if ( ! is_string( $name ) || ! is_array( $ids ) || ! isset( $sources[ $name ] ) ) {
					// A source no longer chosen: nothing to send (its IDs are forgotten with the rest).
					continue;
				}
				$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
				sort( $ids );
				foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
					if ( as_enqueue_async_action( self::HOOK, array( $name, $chunk ), self::GROUP, true, self::PRIORITY ) ) {
						self::$queued = true;
					} elseif ( ! as_has_scheduled_action( self::HOOK, array( $name, $chunk ), self::GROUP ) ) {
						// Not inserted and not waiting: what was queued runs, the rest stays kept.
						return false;
					}
				}
			}
		} catch ( \Exception $e ) {
			// An older library's store throws on a database error: what was queued runs, the rest stays kept.
			return false;
		}
		return true;
	}

	/**
	 * Records a problem for Status's list: indexing (a source's name), search (source "search"), the licence check
	 * ("licence") or background health ("background").
	 *
	 * @param string $source_name Source.
	 * @param string $error       Error code.
	 * @param int    $count       Documents.
	 * @param string $detail      Typesense's message or what happened (never a key: Client strips it).
	 */
	public static function problem( $source_name, $error, $count, $detail ) {
		// Read fresh: another request (a runner) may have added an entry since this one read the list.
		$list   = Options::fresh( self::PROBLEMS, array() );
		$list   = is_array( $list ) ? $list : array();
		$list[] = self::problem_entry( $source_name, $error, $count, $detail );
		self::save_problems( $list );
	}

	/**
	 * One problem entry: its words sanitized and cut to 200 characters (the one place entries are built).
	 *
	 * @param string $source_name Source.
	 * @param string $error       Error code.
	 * @param int    $count       Documents affected.
	 * @param string $detail      Plain words for Status.
	 * @return array{time:int,source:string,error:string,count:int,detail:string}
	 */
	private static function problem_entry( $source_name, $error, $count, $detail ) {
		return array(
			'time'   => time(),
			'source' => sanitize_key( $source_name ),
			'error'  => sanitize_key( $error ),
			'count'  => (int) $count,
			'detail' => substr( sanitize_text_field( $detail ), 0, 200 ),
		);
	}

	/**
	 * Saves the problems list: the last PROBLEMS_KEPT entries, not autoloaded.
	 *
	 * @param array $entries Entries, oldest first.
	 */
	private static function save_problems( array $entries ) {
		update_option( self::PROBLEMS, array_slice( array_values( $entries ), -self::PROBLEMS_KEPT ), false );
	}

	/**
	 * A search event (a fallback's first failure, the breaker's opening): one entry per error, its repeats counted in
	 * attempts and its time the last one, and at most SEARCH_KEPT of them, the oldest search entries going first, so
	 * a burst of failing searches never pushes indexing, licence or could-not-start entries out of the list.
	 *
	 * @param string $error  Error code.
	 * @param string $detail Plain words.
	 */
	public static function search_problem( $error, $detail ) {
		$list     = Options::fresh( self::PROBLEMS, array() );
		$list     = array_values( is_array( $list ) ? $list : array() );
		$entry    = self::problem_entry( 'search', $error, 0, $detail );
		$attempts = 1;
		$search   = array();
		foreach ( $list as $i => $earlier ) {
			if ( ! is_array( $earlier ) || ! isset( $earlier['source'] ) || 'search' !== $earlier['source'] ) {
				continue;
			}
			if ( isset( $earlier['error'] ) && $entry['error'] === $earlier['error'] ) {
				$attempts = ( isset( $earlier['attempts'] ) ? (int) $earlier['attempts'] : 1 ) + 1;
				unset( $list[ $i ] );
				continue;
			}
			$search[] = $i;
		}
		// Room for this one: the oldest other search entries go (at most SEARCH_KEPT search entries).
		$drop = max( 0, count( $search ) - ( self::SEARCH_KEPT - 1 ) );
		foreach ( array_slice( $search, 0, $drop ) as $i ) {
			unset( $list[ $i ] );
		}
		$search = array_slice( $search, $drop );
		if ( count( $list ) >= self::PROBLEMS_KEPT ) {
			// A full list: only a search entry may give way; without one, this event is not kept (it never pushes
			// out an indexing, licence or could-not-start entry).
			if ( ! $search ) {
				return;
			}
			unset( $list[ reset( $search ) ] );
		}
		$entry['attempts'] = $attempts;
		$list[]            = $entry;
		self::save_problems( $list );
	}

	/**
	 * A problem recorded once while it lasts (background health, seen on every admin page): nothing is written when
	 * the list already holds an entry of this source, error and detail.
	 *
	 * @param string $source_name Source.
	 * @param string $error       Error code.
	 * @param string $detail      Plain words (the detail tells one spell from the next).
	 */
	public static function problem_once( $source_name, $error, $detail ) {
		$entry = self::problem_entry( $source_name, $error, 0, $detail );
		foreach ( self::problems() as $earlier ) {
			if ( $entry['source'] === $earlier['source'] && $entry['error'] === $earlier['error'] && $entry['detail'] === $earlier['detail'] ) {
				return;
			}
		}
		self::problem_again( $source_name, $error, $detail );
	}

	/**
	 * The problems list, newest first: each entry an array with time, source, error, count, detail and maybe
	 * attempts (entries that are not arrays are left out).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function problems() {
		$list = get_option( self::PROBLEMS, array() );
		$out  = array();
		foreach ( array_values( is_array( $list ) ? $list : array() ) as $i => $entry ) {
			if ( is_array( $entry ) ) {
				$out[] = array( (int) ( isset( $entry['time'] ) ? $entry['time'] : 0 ), $i, $entry );
			}
		}
		// Newest first; of two at the same second, the one written later.
		usort(
			$out,
			function ( $a, $b ) {
				return $a[0] === $b[0] ? $b[1] - $a[1] : $b[0] - $a[0];
			}
		);
		$defaults = array(
			'time'   => 0,
			'source' => '',
			'error'  => '',
			'count'  => 0,
			'detail' => '',
		);
		return array_map(
			function ( $row ) use ( $defaults ) {
				return array_merge( $defaults, $row[2] );
			},
			$out
		);
	}

	/**
	 * A problem that repeats (a start that cannot run): one entry for its source and error, its attempts counted in
	 * its own field (count stays the documents) and its time the last one, so real problems stay in the list.
	 *
	 * @param string $source_name Source.
	 * @param string $error       Error code.
	 * @param string $detail      Plain words for Status.
	 * @param bool   $by_detail   Count on only while the detail is the same; another detail replaces the entry and
	 *                            counts afresh (the licence check's kind).
	 * @param int    $count       Items affected this time (the latest time's count is kept).
	 */
	public static function problem_again( $source_name, $error, $detail, $by_detail = false, $count = 0 ) {
		$list     = Options::fresh( self::PROBLEMS, array() );
		$list     = is_array( $list ) ? $list : array();
		$entry    = self::problem_entry( $source_name, $error, $count, $detail );
		$attempts = 1;
		foreach ( $list as $i => $earlier ) {
			if ( is_array( $earlier ) && isset( $earlier['source'], $earlier['error'] ) && $entry['source'] === $earlier['source'] && $entry['error'] === $earlier['error'] ) {
				// One entry per source and error: the earlier one gives way, its attempts carried on (unless its detail
				// differs where that counts).
				unset( $list[ $i ] );
				$same     = ! $by_detail || ( isset( $earlier['detail'] ) && $entry['detail'] === $earlier['detail'] );
				$attempts = $same ? ( isset( $earlier['attempts'] ) ? (int) $earlier['attempts'] : 1 ) + 1 : 1;
				break;
			}
		}
		$entry['attempts'] = $attempts;
		$list[]            = $entry;
		self::save_problems( $list );
	}

	/**
	 * Why each source's start could not run, for Status: the error code of the latest no_connection or no_source
	 * entry of each source (Admin\Page words it; the stored detail is never shown).
	 *
	 * @return array<string,string> [ source => no_connection|no_source ].
	 */
	public static function not_started() {
		$list   = get_option( self::PROBLEMS, array() );
		$latest = array();
		$times  = array();
		foreach ( is_array( $list ) ? $list : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['source'], $entry['error'] ) || ! in_array( $entry['error'], array( 'no_connection', 'no_source' ), true ) ) {
				continue;
			}
			$time   = isset( $entry['time'] ) ? (int) $entry['time'] : 0;
			$source = (string) $entry['source'];
			if ( ! isset( $times[ $source ] ) || $time >= $times[ $source ] ) {
				$times[ $source ]  = $time;
				$latest[ $source ] = (string) $entry['error'];
			}
		}
		return $latest;
	}

	/**
	 * Empties the problems list, its row kept (a disconnect: every entry was the old connection's).
	 */
	public static function forget_all() {
		update_option( self::PROBLEMS, array(), false );
	}

	/**
	 * Removes the entries of the given errors of one source or several (a start that succeeded: its no_connection
	 * and no_source entries go, so a later incident counts from one). One read, and one write only when something
	 * goes.
	 *
	 * @param string|string[] $source_names Source, or sources.
	 * @param string[]        $errors       Error codes.
	 */
	public static function forget_problems( $source_names, array $errors ) {
		$list = Options::fresh( self::PROBLEMS, array() );
		if ( ! is_array( $list ) || ! $list ) {
			return;
		}
		$sources = array_flip( array_map( 'sanitize_key', (array) $source_names ) );
		$kept    = array_values(
			array_filter(
				$list,
				function ( $entry ) use ( $sources, $errors ) {
					return ! ( is_array( $entry ) && isset( $entry['source'], $entry['error'] ) && is_string( $entry['source'] ) && isset( $sources[ $entry['source'] ] ) && in_array( $entry['error'], $errors, true ) );
				}
			)
		);
		if ( count( $kept ) !== count( $list ) ) {
			update_option( self::PROBLEMS, $kept, false );
		}
	}

	/**
	 * Removes every entry of one source (a source this version no longer writes: Upgrade::remove_older_rows()). One
	 * read, and one write only when something goes.
	 *
	 * @param string $source_name Source.
	 */
	public static function forget_source( $source_name ) {
		$list = Options::fresh( self::PROBLEMS, array() );
		if ( ! is_array( $list ) || ! $list ) {
			return;
		}
		$source = sanitize_key( $source_name );
		$kept   = array_values(
			array_filter(
				$list,
				function ( $entry ) use ( $source ) {
					return ! ( is_array( $entry ) && isset( $entry['source'] ) && $source === $entry['source'] );
				}
			)
		);
		if ( count( $kept ) !== count( $list ) ) {
			update_option( self::PROBLEMS, $kept, false );
		}
	}

	// --- stalled ------------------------------------------------------------------------------------------------------

	/**
	 * When an Action Scheduler queue run starts (action_scheduler_before_process_queue), whatever the queue holds:
	 * the heartbeat, at most once an hour, counted from the stored time, and only for a run by WP-Cron or WP-CLI, the
	 * runners that work without anyone on an admin page. The async runner (admin-ajax, started from page loads) and
	 * the admin fallback write none, so a site whose cron does not run still shows the warning. Nothing of ours runs
	 * inside each action.
	 */
	public static function heartbeat() {
		if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( time() - (int) get_option( self::HEARTBEAT, 0 ) >= HOUR_IN_SECONDS ) {
			// Autoloaded: the background-work check reads it on every admin page.
			update_option( self::HEARTBEAT, time(), true );
			// Work runs again: the next idle spell is seen afresh (the hour starts again).
			self::forget_idle_seen();
		}
	}

	/**
	 * Forgets when an idle spell was first seen (work ran, or nothing is idle): one read, a delete only when it is
	 * set. The heartbeat and Admin\Page's idle check share it.
	 */
	public static function forget_idle_seen() {
		if ( false !== get_option( self::IDLE_SEEN, false ) ) {
			delete_option( self::IDLE_SEEN );
		}
	}

	/**
	 * Since when background work has not run, or 0 when it ran within two days: the heartbeat when it is more than two
	 * days old; without one, our oldest action due for more than two days (a site without working cron).
	 *
	 * @return int A Unix time, or 0.
	 */
	public static function idle_since() {
		$beat = (int) get_option( self::HEARTBEAT, 0 );
		if ( $beat > 0 ) {
			return time() - $beat > self::IDLE_AFTER ? $beat : 0;
		}
		return self::oldest_due( array( self::GROUP, Licence::GROUP ), time() - self::IDLE_AFTER );
	}

	/**
	 * When our oldest action due before $before was due, or 0: one query per group. An action that another request
	 * completes, claims, cancels or deletes between the query and the read of its date is skipped (a date that is not
	 * before $before or not positive is not a pending action's): the group is asked again for its next one (at most
	 * three tries), and no exception reaches a page. Shared by stalled() and idle_since().
	 *
	 * @param string[] $groups Action Scheduler groups.
	 * @param int      $before Only actions due before this time.
	 * @return int A Unix time, or 0.
	 */
	private static function oldest_due( array $groups, $before ) {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return 0;
		}
		$oldest = 0;
		$store  = \ActionScheduler::store();
		foreach ( $groups as $group ) {
			$tried = array();
			for ( $try = 0; $try < 3; $try++ ) {
				// The actions already tried are passed over: an action whose date cannot be read stays pending.
				$ids = $store->query_actions(
					array(
						'group'        => $group,
						'status'       => \ActionScheduler_Store::STATUS_PENDING,
						'date'         => as_get_datetime_object( (int) $before ),
						'date_compare' => '<',
						'orderby'      => 'date',
						'order'        => 'ASC',
						'per_page'     => count( $tried ) + 1,
					)
				);
				$id  = null;
				foreach ( (array) $ids as $candidate ) {
					if ( ! isset( $tried[ (int) $candidate ] ) ) {
						$id = (int) $candidate;
						break;
					}
				}
				if ( null === $id ) {
					break;
				}
				$tried[ $id ] = true;
				try {
					$since = (int) $store->get_date( $id )->getTimestamp();
				} catch ( \Exception $e ) {
					// Gone since the query, or a date the store cannot read: the next overdue action of the group.
					continue;
				}
				if ( $since <= 0 || $since >= (int) $before ) {
					// No longer pending since the query: the library then gives its last attempt (a completion or a
					// claim, at or after the cutoff) or, never attempted (canceled), the zero date. The next one.
					continue;
				}
				$oldest = 0 === $oldest ? $since : min( $oldest, $since );
				break;
			}
		}
		return $oldest;
	}

	/**
	 * Whether the queue is stalled: ours more than 10 minutes past due and no action of any
	 * group completed in the last 10 minutes.
	 *
	 * @return array{pending:int,since:int}|null
	 */
	public static function stalled() {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return null;
		}
		$store  = \ActionScheduler::store();
		$cutoff = time() - self::STALL_AFTER;
		$oldest = self::oldest_due( array( self::GROUP ), $cutoff );
		if ( 0 === $oldest ) {
			return null;
		}
		$recent = $store->query_actions(
			array(
				'status'           => \ActionScheduler_Store::STATUS_COMPLETE,
				'modified'         => as_get_datetime_object( $cutoff ),
				'modified_compare' => '>=',
				'per_page'         => 1,
			)
		);
		if ( $recent ) {
			return null;
		}
		$waiting = (int) $store->query_actions(
			array(
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() ),
				'date_compare' => '<=',
			),
			'count'
		);
		return array(
			'pending' => $waiting,
			'since'   => $oldest,
		);
	}

	// --- the admin fallback -------------------------------------------------------------------------------------------

	/**
	 * At shutdown priority 0: when the fallback will run (the probe failed already, our actions are due, an editor's
	 * page), the page is sent first where the server can (can_finish_request()). Elsewhere the page is held while a
	 * batch runs, so due_now() offers only work that is already late.
	 */
	public static function prepare_fallback() {
		// The loopback's verdict first: a healthy site (or one not probed yet) asks the queue nothing.
		// A logged-out request reads nothing either.
		if ( ! self::may_run_fallback() || 'failed' !== get_transient( self::LOOPBACK ) || null === self::fallback_due( self::fallback_targets() ) ) {
			return;
		}
		self::send_page();
	}

	/**
	 * Which of our groups' due actions the fallback may run, in order: while the connection is active
	 * the licence group (the daily check and its retry, gorilla-search-licence), then the index's group; while a
	 * hosted connection is stopped only the licence group's due actions (they are what bring the store back); none
	 * otherwise.
	 *
	 * @return string[] Action Scheduler group names.
	 */
	private static function fallback_targets() {
		if ( null === self::$targets ) {
			self::$targets = self::targets_now();
		}
		return self::$targets;
	}

	/**
	 * What fallback_targets() keeps for the request.
	 *
	 * @return string[]
	 */
	private static function targets_now() {
		$active = Connection::get();
		if ( null !== $active ) {
			// The licence group first: its daily check and the handover's retry wait for nothing. A hosted store's
			// status check, or an own server's daily licence activation check (a site without WP-Cron runs it here
			// too).
			return array( Licence::GROUP, self::GROUP );
		}
		$connection = Connection::stored();
		if ( null === $connection || 'hosted' !== $connection['source'] ) {
			return array();
		}
		return array( Licence::GROUP );
	}

	/**
	 * The first fallback group with a due action, when this request may run the fallback's batch now (everything
	 * but the probe), or null.
	 *
	 * @param string[] $targets The groups, in order (fallback_targets()).
	 * @return string|null
	 */
	private static function fallback_due( array $targets ) {
		if ( ! $targets || self::$fallback_done || ! is_admin() || self::busy_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) || ! class_exists( 'ActionScheduler' ) || ! self::may_run_fallback() ) {
			// No group to run (nothing connected): the runner, the lock and the queue are not asked.
			return null;
		}
		if ( false === self::$due ) {
			// Asked once per request: prepare_fallback() and maybe_fallback() share the answer.
			self::$due = self::due_now( $targets );
		}
		return self::$due;
	}

	/**
	 * What fallback_due() asks the queue: the first group with a due action, or null.
	 *
	 * @param string[] $targets The groups, in order.
	 * @return string|null
	 */
	private static function due_now( array $targets ) {
		if ( \ActionScheduler::runner()->has_maximum_concurrent_batches() || \ActionScheduler::lock()->is_locked( self::FALLBACK_LOCK ) ) {
			return null;
		}
		foreach ( $targets as $group ) {
			// The licence group's status call and probe may take half a minute: while the editor's page cannot be sent
			// first, they run here only once LICENCE_LATE overdue (the daily check once a day, a handover's retries every
			// two hours within its day; never starved on a site whose cron and loopback both fail).
			// In a page that cannot be sent first, only work already late runs: index work once INDEX_LATE overdue (just
			// queued work, a Rebuild press, waits for a page sent first or the background), the licence group's once
			// LICENCE_LATE overdue. A host whose pages can never be sent first still moves, minutes late: a rebuild's or
			// a repair's next batch too in a page load, so a held editor's page never runs a whole batch before it is sent
			// while the chain is young; the chain moves a batch a minute in the requests nobody waits on (below). Where the
			// page is sent first, everything due runs at once.
			$first  = self::can_finish_request();
			$late   = Licence::GROUP === $group ? self::LICENCE_LATE : self::INDEX_LATE;
			$cutoff = $first ? time() : time() - $late;
			$store  = \ActionScheduler::store();
			$query  = array(
				'group'        => $group,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( $cutoff ),
				'date_compare' => '<=',
				'per_page'     => 1,
			);
			if ( '' !== self::$quiet ) {
				// A request nobody waits on (the progress poll; the heartbeat only where its answer is sent first, since
				// WordPress gives up on a heartbeat after 30 seconds): only a rebuild's or a repair's next batch, once
				// CHAIN_WAIT old, so a long chain moves one batch a minute while an editor has an admin screen open; never
				// an index start, other index work or the licence group, whatever the host.
				if ( self::GROUP !== $group || ( 'heartbeat' === self::$quiet && ! $first ) ) {
					continue;
				}
				$chain = time() - self::CHAIN_WAIT;
				$early = array_merge( $query, array( 'date' => as_get_datetime_object( $chain ) ) );
				foreach ( self::chain_hooks() as $hook ) {
					if ( $store->query_actions( array_merge( $early, array( 'hook' => $hook ) ) ) ) {
						self::$due_before = $chain;
						self::$due_hooks  = self::chain_hooks();
						return $group;
					}
				}
				continue;
			}
			$due   = $store->query_actions( $query );
			$hooks = array();
			if ( $due && ! $first && self::GROUP === $group ) {
				// An index start never runs in a page that cannot be sent first (its clean-up and up to two waits on
				// the service would hold the editor's page): only the group's other work, when some is late too.
				$starts = (int) $store->query_actions( array_merge( $query, array( 'hook' => Indexer::START_HOOK ) ), 'count' );
				if ( $starts > 0 && $starts >= (int) $store->query_actions( $query, 'count' ) ) {
					continue;
				}
				$hooks = self::held_page_hooks();
			}
			if ( $due ) {
				// The claim takes the same cutoff, so it never picks a licence action that is due but not late, and the
				// same hooks, so never a start in a page that cannot be sent first.
				self::$due_before = $cutoff;
				self::$due_hooks  = $hooks;
				return $group;
			}
		}
		return null;
	}

	/**
	 * After an admin page: when our actions are due and the site cannot start its own background tasks (the probe
	 * failed), runs one batch. A safety net, not the usual way.
	 */
	public static function maybe_fallback() {
		if ( self::$fallback_done || ! is_admin() || self::busy_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) || ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		// Probed at most once an hour on an editor's page load of a connected site, waiting or not, so Status knows;
		// never for an anonymous request to admin-post.php.
		if ( ! self::may_run_fallback() ) {
			// A logged-out request (admin-post.php is "admin" too) reads nothing: not the connection, not the stop.
			return;
		}
		// A request nobody waits on never probes, and reads nothing more on a healthy site: it runs only where a page
		// load already found the loopback failing.
		if ( '' !== self::$quiet && 'failed' !== get_transient( self::LOOPBACK ) ) {
			return;
		}
		$targets = self::fallback_targets();
		if ( ! $targets || ( '' === self::$quiet && self::loopback_works() ) ) {
			return;
		}
		// Only an editor's page load runs a batch, at most one a minute and never beside a working runner: a
		// visitor's request to admin-post.php is "admin" too.
		$group = self::fallback_due( $targets );
		if ( null === $group ) {
			return;
		}
		// The lock is taken, not only asked: another request that passed the same check a moment ago runs instead.
		if ( ! \ActionScheduler::lock()->set( self::FALLBACK_LOCK ) ) {
			return;
		}
		self::$fallback_done = true;
		self::send_page();
		ignore_user_abort( true );
		$store = \ActionScheduler::store();
		$claim = $store->stake_claim( 1, as_get_datetime_object( null === self::$due_before ? time() : self::$due_before ), self::$due_hooks, $group );
		foreach ( $claim->get_actions() as $action_id ) {
			\ActionScheduler::runner()->process_action( $action_id, 'Gorilla Search admin' );
		}
		$store->release_claim( $claim );
	}

	/**
	 * The index group's chained batches: a rebuild's next batch and a repair's next range.
	 *
	 * @return string[]
	 */
	private static function chain_hooks() {
		return array( Indexer::REBUILD_HOOK, Repair::RANGE_HOOK );
	}

	/**
	 * The index group's hooks the fallback may run in a page that cannot be sent first: all but the start.
	 *
	 * @return string[]
	 */
	private static function held_page_hooks() {
		return array( self::HOOK, self::TERM_HOOK, self::RESEND_HOOK, Indexer::REBUILD_HOOK, Repair::HOOK, Repair::RANGE_HOOK, Fields::READ_HOOK );
	}

	/**
	 * Whether this page load is someone's who works in the admin.
	 *
	 * @return bool
	 */
	private static function may_run_fallback() {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Sends the page to the browser before the batch, where the server lets PHP do so (can_finish_request()).
	 */
	private static function send_page() {
		if ( self::$page_sent || ! self::can_finish_request() ) {
			return;
		}
		self::$page_sent = true;
		self::finish_request();
	}

	/**
	 * Whether the site can reach itself (its own admin-ajax.php answers): kept for an hour.
	 *
	 * @return bool
	 */
	public static function loopback_works() {
		if ( null === self::$loopback ) {
			$known = get_transient( self::LOOPBACK );
			if ( 'ok' === $known || 'failed' === $known ) {
				self::$loopback = $known;
			} else {
				$response       = wp_remote_post(
					admin_url( 'admin-ajax.php' ),
					array(
						'timeout'   => 5,
						'blocking'  => true,
						'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests to itself.
						'body'      => array( 'action' => self::LOOPBACK ),
					)
				);
				$ok             = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) && false !== strpos( (string) wp_remote_retrieve_body( $response ), 'gorilla-search-ok' );
				self::$loopback = $ok ? 'ok' : 'failed';
				set_transient( self::LOOPBACK, self::$loopback, HOUR_IN_SECONDS );
			}
		}
		return 'ok' === self::$loopback;
	}

	/**
	 * The probe's answer (no state is changed, so it may answer anyone).
	 */
	public static function answer_probe() {
		echo 'gorilla-search-ok';
		wp_die();
	}
}
