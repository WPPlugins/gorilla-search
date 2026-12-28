<?php
/**
 * File: includes/Core/Licence.php
 * Version: 0.1.61
 * Description: The daily status check of a store connected by licence.
 *              One recurring Action Scheduler action, gorilla_search_status in its own group gorilla-search-licence
 *              (Indexer::reset() leaves it; deactivation and uninstall remove it), every day, only while the
 *              connection is hosted: scheduled by a hosted connect, on admin_init and after an update (a connection
 *              made by an earlier version), removed for an own server, on disconnect and when nothing is connected.
 *              At most one status call an hour (transient gorilla_search_status_wait; a connect clears it), so running
 *              the action by hand from Scheduled Actions sends nothing more. It posts /v1/status with key_hint
 *              (ControlPlane::status(), 25 s) and, only when the stored connection is still the one it read (an
 *              admin may disconnect, change it or uninstall meanwhile):
 *                - unchanged: keeps the answer's known notices (licence_expired and its date, and the service's
 *                  index_near_full and index_full with their percent); a store the service
 *                  stopped is active again (the service answers unchanged only for live keys) and its index starts
 *                  again, since changes made meanwhile were not sent;
 *                - a full connection (a rotation, a plan change, a renewal): its keys are tested on the node first
 *                  (probe(), the same test as the connect), then it is stored. When the test fails it is kept
 *                  encrypted as a candidate (option gorilla_search_licence_candidate, with the time it came) and
 *                  tried again hourly (action gorilla_search_status_retry, no status call); 24 hours after it was
 *                  first kept it is given up and the store is stopped for a reconnect, which says so;
 *                - 402 licence_ended or no_search_plan: the connection is kept and its place
 *                  stopped (the option gorilla_search_licence_stop, written only here; stop_reason()), so the
 *                  index writes nothing more with its keys and search is WordPress's (Connection::get()); the
 *                  check stays, so a renewal comes back by itself;
 *                - anything else (busy, a page from the network, no answer): nothing changes until tomorrow.
 *              A reconnect stop (keys that cannot be used while the old ones are retired) outranks the service's
 *              stops: neither a service stop nor unchanged replaces it; only a full answer that passes the probe, or a
 *              successful connect (clear_stop()), ends it.
 *              A full answer whose search key can do more than search its own store (probe() bad_answer) stops the
 *              store for a reconnect at once. Never during a page view, never in the search path. maintain()
 *              (admin_init) costs nothing on a site with nothing hosted and no check scheduled: the option
 *              gorilla_search_status_scheduled says whether one is.
 *              A module's checks of the connection's license follow its hooks: gorilla_search_connection_cleared when
 *              a block clears the connection, gorilla_search_schedule_checks whenever the checks are set again for
 *              what is stored now.
 *              A replacement of an old free key whose result is not known here (its answer lost, or the service
 *              accepted it and the new keys failed their test or were not saved: Admin\Connect) leaves its key sealed in
 *              the option gorilla_search_licence_adopt (keep_adopt()), bound to the store and the stored connection
 *              (identity()), for two days. The status check sends that key first: an answer for the store adopts it
 *              (the stored connection takes it; a full answer is tested and stored with it), a refusal forgets it and
 *              the check asks again with the stored key, no answer keeps it for the next check. It is never printed
 *              or logged, and goes with any new connection, a disconnect and uninstall.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Search\FoundNothing;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Core\Search\SearchCount;
use GorillaSearch\Plugin;

/**
 * The daily status check.
 *
 * Besides the cases the file header lists:
 * - an unchanged answer also keeps the notices of the 7 days before the service disconnects a store,
 *   by cause (ENDING: site_removed, licence_unknown, licence_elsewhere, with their dates); the ends after them (403
 *   site_removed, 402 licence_unknown, 403 site_not_allowed) stop the store as licence_ended does (site_gone,
 *   licence_gone, site_not_allowed). A 503 of any reason and a 429 change nothing: an outage never stops a working
 *   connection.
 * - 401 unknown_store is not a stop but a fresh start (fresh_start()): from this background
 *   check only, at most once a day (option gorilla_search_fresh_start) and only with a licence it can read, a
 *   connect without the store token makes a new store, whose keys are tested (probe()) and stored, and its first
 *   index is queued; the old keys keep searching until then. A fresh start that stores nothing writes no stop: the
 *   store_unknown notice shows until a fresh start or a connect succeeds. The day's stamp is written before a fresh
 *   start's connect and by every connect that made a new store, and deleted only by a disconnect (unschedule()). A
 *   connect that made a new store queues the status check to run once now (new_store()), so the service marks the
 *   new store in use at once. An unchanged answer with a valid store_token stores it (compare and swap).
 * - probe() takes the prefix rule as a parameter (RULE_OWN for an own server), so the own-server connect shares it.
 * - A daily check that got no usable answer is one counted entry in Status's problems list (source licence, the
 *   error code only), however often it fails.
 * - A missing store number is refused before any request and is no verdict (no_answer), never a reconnect stop.
 * - A handover that never worked writes a marked reconnect stop, which the daily check's unchanged answer lifts
 *   (resume(), only for the connection the check read). A stop only gets stricter: an unmarked reconnect takes a
 *   handover's mark away, and no mark is ever added.
 * - blocked, on the status call, a fresh start's connect or any call of the index, ends the
 *   connection here (block()): the service has blocked the licence and revoked its keys, so the connection, the
 *   index's state and work, the daily check and the page caches go, search is WordPress's, and a notice says so
 *   until a connect succeeds.
 * - early() is the early status call: queued in the background, at most once an hour, never twice.
 * - region_owed(): after an update, a hosted store connected before regions existed (none stored) gets its status
 *   check queued to run soon in the background, never twice, so where it is hosted shows without waiting a day.
 * - index_full(): while the last status carried index_full the service's write key may only delete,
 *   so the index sends no new or changed items, starts no rebuild (a capped one included) and
 *   takes a refused import as expected (Index\Queue, Index\Indexer); the next status without the notice ends it and
 *   queues the daily check's run at once, which sends what waited. It is honored only on a plan with an items cap
 *   and with a percent of at least 100 (or none): any other answer cannot silence indexing. The time it began is
 *   kept, so the notice says how long it has lasted.
 * - plan_changed(): a new connection to the same place on another items_cap keeps the index that serves searches and
 *   rebuilds content behind the alias under the new cap (search never goes offline for it); a change to the free
 *   plan sets the products aside (their running build, queued work and problems), as a switch to the free edition
 *   does, and on the same server deletes their collection and state (Index\Indexer::drop_products(), owed and tried
 *   again daily when it fails); a change across the free plan either way empties the page caches: the free plan neither indexes nor searches products (Plugin::products()); a change from it to a paid plan
 *   offers Products on Overview once their index is built (Upgrade::PRODUCTS_OFFER), as a switch to Pro does.
 * - The service's own JSON wait answers (503 unavailable, 429 too_many_requests) with a Retry-After hold the next
 *   status call: WAIT is the plain retry wait, never past a pending daily run; SERVICE_WAIT is only the seconds the
 *   service asked, at most two hours, and alone holds the early call. The daily check's first run is a day plus up
 *   to an hour away, so stores connected together do not call the service together.
 */
final class Licence {

	const HOOK = 'gorilla_search_status';

	/** The hourly retry of a full answer whose keys did not work yet. */
	const RETRY_HOOK = 'gorilla_search_status_retry';

	/**
	 * The Action Scheduler group of the daily check and its retry: its own, so Indexer::reset() (which cancels the
	 * index's group, gorilla-search) leaves them alone.
	 */
	const GROUP = 'gorilla-search-licence';

	/** The control plane's notices kept for the plugin's page (not autoloaded): [ code => data ]. */
	const NOTICES = 'gorilla_search_licence_notices';

	/**
	 * The notices of the 7 days before the service disconnects a store, each with its date (disconnect_after), each
	 * by its cause: the licence expired, the site removed from the key, a key the licence server no
	 * longer knows, the key running its limit on other sites.
	 */
	const ENDING = array( 'licence_expired', 'site_removed', 'licence_unknown', 'licence_elsewhere' );

	/** A full answer kept until its keys work: [ since, base, data (encrypted) ], not autoloaded. */
	const CANDIDATE = 'gorilla_search_licence_candidate';

	/** Set (autoloaded) while the daily check is scheduled, or when the queue must be looked at once (an update). */
	const FLAG = 'gorilla_search_status_scheduled';

	/** FLAG's value while the check is scheduled: maintain() then asks nothing on an ordinary admin page. */
	const FLAG_SCHEDULED = 'scheduled';

	/** FLAG's value when the next admin page should look at the queue once (an update, a connection cleared). */
	const FLAG_LOOK = 'look';

	/**
	 * FLAG's value a delete that kept the data leaves: the site's first admin or cron request after a reinstall
	 * schedules the check and catches up the repair (Upgrade::maybe_run()), then the flag says look.
	 */
	const FLAG_REPAIR = 'repair';

	/** FLAG's value when no check is scheduled and none is needed (an own server, nothing connected). */
	const FLAG_NONE = 'none';

	/**
	 * Set (not autoloaded) when the service answered that the licence is blocked: the time it did. The plugin's page
	 * says so until a connect succeeds (Admin\Connect deletes it).
	 */
	const BLOCKED = 'gorilla_search_blocked';

	/** Set for an hour by each status call. */
	const WAIT = 'gorilla_search_status_wait';

	/**
	 * The seconds the service's own wait answer asked for (Retry-After), at most SERVICE_HOLD: its value the
	 * Unix time it ends. While it exists the early call is not made.
	 */
	const SERVICE_WAIT = 'gorilla_search_service_wait';

	/** The longest the service's wait holds the early call: search recovers sooner. */
	const SERVICE_HOLD = 2 * HOUR_IN_SECONDS;

	/** How long a kept candidate is tried before it is given up, well inside the service's 48-hour overlap. */
	const HANDOVER = DAY_IN_SECONDS;

	/**
	 * When the last fresh start was tried or a new store was made (Unix time, not autoloaded): at most one fresh start
	 * in FRESH_EVERY seconds. Set by every connect that made a new store and before each fresh start's connect;
	 * deleted only by a disconnect (unschedule()).
	 */
	const FRESH = 'gorilla_search_fresh_start';

	/**
	 * At most one fresh start a day, with an hour's margin: the daily check runs a little early
	 * or late, so a day's gap is not missed by minutes.
	 */
	const FRESH_EVERY = DAY_IN_SECONDS - HOUR_IN_SECONDS;

	/**
	 * The key a replacement of an old free key sent while its result is not known here (keep_adopt()): [ key (sealed),
	 * store, base (identity() of the stored connection), until ], not autoloaded.
	 */
	const ADOPT = 'gorilla_search_licence_adopt';

	/** How long that key is tried: two days, so the next daily check sees it even when the first try finds no answer. */
	const ADOPT_FOR = 2 * DAY_IN_SECONDS;

	/**
	 * The status call's errors that are no verdict on the key it sent (no answer, a page, a wait, no service set): the
	 * kept key stays for the next check. Any other error is the service's refusal of it, but blocked_key (a blocked
	 * answer that does not name this store), which adopt_refused() counts as a page.
	 */
	const ADOPT_UNSURE = array( 'busy', 'not_available', 'unsafe_host', 'not_connected' );

	/**
	 * The answers in a row to the kept replacement's key that arrived and are no verdict (a 4xx but 429 without a code
	 * the service's table lists: a page from something in front of the service), after which it is forgotten. No
	 * answer, a 5xx and a wait never count: the stored key would learn nothing more, and ADOPT_FOR bounds them.
	 */
	const ADOPT_TRIES = 2;

	/** The statuses at which an error code the refusal table does not list is still the service's refusal. */
	const ADOPT_REFUSING = array( 400, 401, 409, 422 );

	/** The rule of probe() for a store on the Gorilla Search service: the names next to its store number. */
	const RULE_STORE = 'store';

	/** The rule of probe() for an own server: the outside name and <prefix without its final _>0_. */
	const RULE_OWN = 'own';

	/**
	 * The action (gorilla_search_status), run by Action Scheduler from cron, its async runner or the admin fallback.
	 */
	public static function check() {
		$connection = Connection::stored();
		if ( null === $connection && Connection::exists() ) {
			// A connection is stored but cannot be read (the site moved, the keys no longer decrypt): not a
			// disconnect. Nothing is sent and nothing kept is dropped: the stop, a candidate, the notices and this
			// check stay.
			return;
		}
		if ( null === $connection || 'hosted' !== $connection['source'] ) {
			// Action Scheduler makes this recurring action again after its run: the next admin page removes it.
			self::unschedule( self::FLAG_LOOK );
			return;
		}
		// A hosted store keeps its daily check, whoever ran this one (Action Scheduler, the fallback, a hand).
		self::schedule();
		if ( false !== get_transient( self::WAIT ) ) {
			return;
		}
		set_transient( self::WAIT, 1, HOUR_IN_SECONDS );
		$read = self::identity( $connection );
		// A replacement's key whose result is not known here goes first: the service may hold the store under it now,
		// and the stored key's own answer could then stop search.
		$adopt  = self::adopt_key( $connection );
		$answer = ControlPlane::status( self::documents(), $adopt );
		if ( '' !== $adopt && ! $answer['ok'] && self::still( $read ) ) {
			if ( self::adopt_refused( $answer ) ) {
				// The service refused that key for this store: the replacement did not go through, and the stored key is
				// still the store's. Forgotten, and the check asks again with the stored key.
				self::forget_adopt();
				$adopt  = '';
				$answer = ControlPlane::status( self::documents() );
			} else {
				// No verdict: tried again at the next check (a page in front of the service at most twice in a row).
				self::adopt_unsure( $answer );
			}
		}
		if ( ! self::still( $read ) ) {
			// Disconnected, changed or uninstalled while the call waited: nothing is written back.
			return;
		}
		if ( ! $answer['ok'] ) {
			self::wait_as_asked( $answer );
			if ( 'store_unknown' === $answer['error'] ) {
				// The service does not know this store's token: connect again as a new store. When
				// that stores nothing and was not a refusal handled as on this check (held back by the day's stamp,
				// busy or no answer, an answer without a token, a failed key probe, no readable licence), no stop is
				// written: the old connection keeps searching and indexing, and the store_unknown notice shows until a
				// fresh start or a connect succeeds (forget()).
				if ( 'failed' === self::fresh_start( $connection, $read ) ) {
					// The service's reason goes with the notice: not_built (a free store released because its index
					// was never built) has its own words.
					self::note_store_unknown( isset( $answer['reason'] ) ? (string) $answer['reason'] : '' );
				}
				return;
			}
			if ( ! self::refusal( (string) $answer['error'], $read ) ) {
				// No answer the check could act on (busy, unreachable, a page): Status lists it; the check runs again.
				// One entry for the check, however it failed; the service's own wait answer names its words in the detail.
				$words = self::problem_code( $answer );
				// A change of kind (busy, or one of the two wait codes) counts afresh, so the count and the words match.
				Queue::problem_again( 'licence', (string) $answer['error'], $words !== $answer['error'] ? $words : 'The daily license check got no usable answer.', true );
			}
			return;
		}
		$body = is_array( $answer['body'] ) ? $answer['body'] : array();
		if ( isset( $body['unchanged'] ) && true === $body['unchanged'] ) {
			if ( '' !== $adopt ) {
				// The service answered for the store under the replacement's key: the stored connection takes it.
				self::adopt( $adopt, $read );
			}
			self::keep_token( $body, $read );
			self::keep_notices( $body );
			self::forget_candidate();
			// The store works: an automatic reconnect's failure no longer says anything; the owner's stays.
			ControlPlane::forget_failure( ControlPlane::BY_AUTOMATIC );
			// resume() reads the stop as stored and ends a service stop, or a reconnect stop of a handover that never
			// worked (unchanged answers the stored keys' key_hint, so the service kept them); any other reconnect
			// stop ends with a full answer that works or a connect (no cached pre-check).
			self::resume( $read );
			return;
		}
		// The answer's shape first; its addresses are checked with the keys, so an answer whose node does not resolve
		// now (or resolves to a filtered address) is kept and tried again, never asked. The
		// store token held is kept when the answer carries none.
		// Asked with a replacement's key, the answer is that key's: the connection is stored, or kept as a candidate, with it.
		$new = ControlPlane::connection_from( $body, '' !== $adopt ? $adopt : (string) $connection['licence_key'], (string) $connection['store_token'], (string) $connection['store_id'] );
		if ( null === $new ) {
			// Neither unchanged nor a sound connection (a page, a malformed answer): nothing changes, notices
			// included.
			return;
		}
		if ( '' !== $adopt && ! hash_equals( (string) $connection['store_id'], (string) $new['store_id'] ) ) {
			// Asked with the replacement's key, the answer names another store: the key is bound to this store, so it is
			// forgotten and nothing is stored or kept as a candidate.
			self::forget_adopt();
			return;
		}
		self::keep_notices( $body );
		$problem = self::test( $new );
		if ( ! self::still( $read ) ) {
			return;
		}
		if ( '' === $problem ) {
			if ( ! self::replace( $new ) ) {
				// Not saved: kept as a candidate, tried again within the hour.
				self::keep_candidate( $new, $connection );
			} elseif ( '' !== $adopt ) {
				// Stored with the replacement's key: adopted.
				self::forget_adopt();
			}
		} elseif ( 'bad_answer' === $problem ) {
			// The service handed over keys that must never be used, and retires the old ones: a reconnect is needed.
			self::forget_candidate();
			self::stop( Connection::RECONNECT, $read );
		} else {
			// The old keys work until the service retires them: the new ones are tried again hourly.
			self::keep_candidate( $new, $connection );
		}
	}

	/**
	 * The code Status's problem line words for a status call that got no usable answer: the service's own wait
	 * answers (503 unavailable, 429 too_many_requests) by their code, so the line says the service asked to
	 * wait rather than that it was busy; anything else by its error (busy, a page, no answer).
	 *
	 * @param array $answer The status call's answer.
	 * @return string
	 */
	private static function problem_code( array $answer ) {
		$status = isset( $answer['status'] ) ? (int) $answer['status'] : 0;
		$code   = isset( $answer['code'] ) ? (string) $answer['code'] : '';
		// The code is only ever the service's own JSON error, so the pair is its own wait answer, on the status call
		// (error busy) or on a connect (error the same code).
		if ( ( 503 === $status && 'unavailable' === $code ) || ( 429 === $status && 'too_many_requests' === $code ) ) {
			return $code;
		}
		return (string) $answer['error'];
	}

	/**
	 * The service's own 503 unavailable or 429 too_many_requests with a Retry-After, two things:
	 *  - SERVICE_WAIT for the seconds asked but at most SERVICE_HOLD (two hours): the early call is not made while it
	 *    exists;
	 *  - WAIT, the daily check's plain retry wait (plain_wait()): the seconds asked (at most 23 hours) but at least the
	 *    hour; with a pending run more than a minute ahead, ending a minute before that run even under the hour (that
	 *    run always calls); with a run due now or overdue, the hour; never under a second.
	 * Any other answer (a page from something in front of the service included) keeps the hour set before the call,
	 * which the early call may lift.
	 *
	 * @param array $answer The status call's answer.
	 */
	private static function wait_as_asked( array $answer ) {
		$after = isset( $answer['retry_after'] ) ? (int) $answer['retry_after'] : 0;
		if ( ! in_array( self::problem_code( $answer ), array( 'unavailable', 'too_many_requests' ), true ) || $after < 1 ) {
			return;
		}
		$asked = min( ControlPlane::RETRY_MAX, $after );
		$now   = time();
		// The early call waits as asked, but at most two hours; the daily check's plain wait below keeps its rules.
		$hold = min( self::SERVICE_HOLD, $asked );
		set_transient( self::SERVICE_WAIT, $now + $hold, $hold );
		set_transient( self::WAIT, 1, self::plain_wait( $asked, self::next_run(), self::run_due(), $now ) );
	}

	/**
	 * The daily check's plain retry wait in seconds, from one clock reading.
	 *
	 * @param int  $asked The seconds the service asked (at most 23 hours).
	 * @param int  $next  The next pending run more than a minute ahead (next_run()), or 0.
	 * @param bool $due   Whether a run is due now or overdue (run_due()).
	 * @param int  $now   The time it is worked out for.
	 * @return int At least 1.
	 */
	private static function plain_wait( $asked, $next, $due, $now ) {
		if ( $next > 0 ) {
			// At least the hour, but never past that run: it always calls (the run wins over the hour's floor).
			$wait = min( max( HOUR_IN_SECONDS, $asked ), $next - $now - MINUTE_IN_SECONDS );
		} elseif ( $due ) {
			// A run due now or overdue: the hour, never the full Retry-After.
			$wait = HOUR_IN_SECONDS;
		} else {
			$wait = max( HOUR_IN_SECONDS, $asked );
		}
		// Never 0 (a transient of 0 seconds never expires) nor less, whatever the clock did meanwhile.
		return max( 1, (int) $wait );
	}

	/**
	 * Whether a status check is pending and due now or overdue (within the next minute), for the plain wait.
	 *
	 * @return bool
	 */
	private static function run_due() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler', false ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'         => self::HOOK,
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() + MINUTE_IN_SECONDS ),
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		return (bool) $ids;
	}

	/**
	 * When the next status check is due: the earliest pending action of the check more than a minute ahead (the daily
	 * one, or one queued for later), as a Unix time, or 0 when none is (inside the daily run itself, Action Scheduler
	 * schedules the next one only after it, a day on). Pending only: as_next_scheduled_action() answers true for the
	 * run in progress. An action due now or overdue (an early or new store's run queued, a late daily run) is not a
	 * limit: it runs within the wait and finds it.
	 *
	 * @return int
	 */
	private static function next_run() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler', false ) ) {
			return 0;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'         => self::HOOK,
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() + MINUTE_IN_SECONDS ),
				'date_compare' => '>',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'per_page'     => 1,
			),
			'ids'
		);
		if ( ! $ids ) {
			return 0;
		}
		try {
			$date = \ActionScheduler::store()->get_date( (int) reset( $ids ) );
		} catch ( \Exception $e ) {
			return 0;
		}
		return $date instanceof \DateTime ? (int) $date->getTimestamp() : 0;
	}

	/**
	 * After a connect that made a new store (a new store_token stored: a connect by hand or a fresh start), the status
	 * check runs once now, in the background, so the service marks the new store in use at once: the
	 * normal check, queued to run now unless a run is already due (the recurring one waits a day, so
	 * Action Scheduler's own unique rule would refuse this one). The connect lifted the hourly limit (forget()), and
	 * it calls nothing itself. The day's fresh-start stamp is set: a new store was made.
	 *
	 * @param bool $made A store made now (the stamp is set); false for a copy's store moved here.
	 */
	public static function new_store( $made = true ) {
		if ( $made ) {
			// A store made now: the day's fresh-start stamp. A store moved here (a copy's) is not new.
			update_option( self::FRESH, time(), false );
		}
		self::queue_now();
	}

	/** The transient that holds the hour after an early status call was queued. */
	const EARLY = 'gorilla_search_early_status';

	/**
	 * The early status call (FailureRun): the search server failed three times in a row, so the status
	 * call is made now in the background (the service may have moved the store to another server), at most once an
	 * hour, never inline.
	 */
	public static function early() {
		if ( doing_action( self::HOOK ) || doing_action( self::RETRY_HOOK ) || false !== get_transient( self::EARLY ) ) {
			// Never from inside a status check (its own key test of a handover may fail on a silent node: the check is
			// already the call), and at most once an hour.
			return;
		}
		$ends = get_transient( self::SERVICE_WAIT );
		if ( false !== $ends && (int) $ends - time() > self::SERVICE_HOLD ) {
			// A longer wait saved before the two hours' cap existed: cut to two hours from now, once, so it never
			// holds the early call again in two-hour steps.
			$ends = time() + self::SERVICE_HOLD;
			set_transient( self::SERVICE_WAIT, $ends, self::SERVICE_HOLD );
		}
		if ( false !== $ends ) {
			// Not while the service asked to wait; EARLY set until that wait ends, so the next failing requests
			// stop at their first read and the early call is free again with it; after it, the early call lifts the
			// plain WAIT.
			set_transient( self::EARLY, time(), max( 1, min( self::SERVICE_HOLD, (int) $ends - time() ) ) );
			return;
		}
		set_transient( self::EARLY, time(), HOUR_IN_SECONDS );
		// The early call is made even within the hour after the last check: EARLY is its own limit.
		delete_transient( self::WAIT );
		self::queue_now();
	}


	/**
	 * Queues the status call to run now in the background, unless one is due already.
	 */
	private static function queue_now() {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$due = as_get_scheduled_actions(
			array(
				'hook'         => self::HOOK,
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( time() ),
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);
		if ( ! $due ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP, false );
		}
	}


	/**
	 * Stores the store_token an unchanged answer carries (a store made before the service gave tokens gets its token on the
	 * status call): only a valid one, only when it differs, and only while the stored connection is still the one the
	 * check read (compare and swap, read fresh).
	 *
	 * @param array  $body The answer.
	 * @param string $read identity() of the connection the check read.
	 */
	private static function keep_token( array $body, $read ) {
		$token = isset( $body['store_token'] ) && Connection::is_token( $body['store_token'] ) ? (string) $body['store_token'] : '';
		// The server's short id too, so a store connected by an earlier version shows it from its
		// next check.
		$node = ControlPlane::node_of( $body );
		$none = '' === $token && '' === $node;
		if ( $none ) {
			return;
		}
		$now = Connection::fresh();
		if ( null === $now || ! hash_equals( $read, self::identity( $now ) ) ) {
			return;
		}
		$changed = false;
		if ( '' !== $token && ! hash_equals( (string) $now['store_token'], $token ) ) {
			$now['store_token'] = $token;
			$changed            = true;
		}
		if ( '' !== $node && $node !== (string) $now['node'] ) {
			$now['node'] = $node;
			$changed     = true;
		}
		if ( $changed ) {
			Connection::save( $now );
		}
	}

	/**
	 * A refusal from the service, handled the same way for the status call and for a fresh start's connect:
	 * licence_ended and no_search_plan stop the store with their notice (a candidate kept is dropped). Any other
	 * failure is not handled here (a fresh start refused with site_not_allowed shows the store_unknown notice).
	 *
	 * @param string $error   The error code (ControlPlane).
	 * @param string $read    identity() of the connection the check read.
	 * @param bool   $connect Whether the answer was a connect's (the fresh start): a block keeps its line.
	 * @return bool Whether it was such a refusal.
	 */
	private static function refusal( $error, $read, $connect = false ) {
		if ( 'blocked' === $error ) {
			// The licence is blocked and its keys revoked: the connection the check read goes here.
			// From inside the check: its flag says to look once (Action Scheduler makes the check again after this run).
			self::block( $read, '', self::FLAG_LOOK, $connect );
			return true;
		}
		// The service's stops (Connection::SERVICE_STOPS) but store_unknown, which the caller answers with a fresh start.
		// A fresh start's connect refused with site_not_allowed is the connect's answer, not the status call's end: it
		// shows the store_unknown notice, as before.
		if ( $connect && 'site_not_allowed' === $error ) {
			return false;
		}
		if ( 'store_unknown' !== $error && in_array( $error, Connection::SERVICE_STOPS, true ) ) {
			self::forget_candidate();
			self::stop( $error, $read );
			return true;
		}
		return false;
	}

	/**
	 * The licence is blocked (the service found a collection that could read another
	 * shop's data, or support blocked it), and the service has disconnected the store and revoked its keys.
	 * Everything of the connection goes here, as a disconnect does without its call: the connection and its keys, the
	 * index's state and queued work, the daily check, what searches learned, the page caches (they hold the old key).
	 * Search is WordPress's. The blocked licence is not kept for a later connect (the welcome screen would offer it),
	 * and one kept from before goes when it is that licence; the rows Gorilla Search Pro kept with it, whose addresses carry it, go too. A
	 * notice says so until a connect succeeds; nothing is sent to the service and nothing tries again by itself.
	 *
	 * Only for the connection that made the refused call: with $read, nothing happens when the stored connection is no
	 * longer that one (another licence connected while the call waited).
	 *
	 * @param string $read    identity() of the connection the refused call was made for; NO_CONNECTION for a connect
	 *                        that found none usable (then nothing is done if one is usable after the wait); or '' (no
	 *                        check: tests and callers that hold none).
	 * @param string $licence The licence the service refused, when no usable connection holds it (a connect), or ''.
	 * @param string $flag    The daily check's flag afterwards: FLAG_LOOK from inside the check (Action Scheduler makes
	 *                        it again after the run), FLAG_NONE otherwise.
	 * @param bool   $connect Whether a connect was blocked: its failed connect's line is kept; any other block that
	 *                        ends a connection forgets both reasons.
	 * @return bool Whether it acted.
	 */
	public static function block( $read, $licence = '', $flag = self::FLAG_NONE, $connect = false ) {
		if ( ! self::may_block( (string) $read ) ) {
			// Another connection was made while the refused call waited: it is not this licence's to end.
			return false;
		}
		// The connection goes right after the check, before anything else is written (the less
		// between them, the less another request can store meanwhile).
		// Read past this request's caches, as may_block() did.
		$connection = Connection::fresh();
		// Nothing connected at all (a connect from scratch with a blocked key): only the notice, and that key not kept;
		// no teardown of what was never there.
		$raw = Options::fresh( Connection::OPTION, array() );
		$had = is_array( $raw ) && ! empty( $raw['host'] );
		Connection::clear();
		$licence = null !== $connection && '' !== (string) $connection['licence_key'] ? (string) $connection['licence_key'] : (string) $licence;
		if ( ! $had ) {
			// A key only tried: nothing was ended, so the caller says only that the key is blocked (blocked_key)
			// and forgets it if kept (one place); no lasting notice says search is off (it never was on).
			return false;
		}
		self::mark_blocked( $licence );
		// As a disconnect does: what a module knows about the connection's license follows it.
		do_action( 'gorilla_search_connection_cleared' );
		self::end_locally( self::FLAG_LOOK === $flag ? self::FLAG_LOOK : self::FLAG_NONE );
		if ( ! $connect ) {
			// A connection ended by the status check or the index's calls: the failed connects' reasons go with it, as
			// on a disconnect. A connect's own block keeps its line.
			ControlPlane::forget_failure();
		}
		return true;
	}

	/**
	 * What a connection leaves behind here, once it is cleared: the index's state and queued work, the daily check (its
	 * flag as given), a module's checks set again for what is stored now, what searches learned, the found-nothing
	 * and weekly counts, and the page caches (they hold the old keys). One list for Disconnect and block(). Sends
	 * nothing.
	 *
	 * @param string $flag The daily check's flag afterwards (FLAG_NONE, or FLAG_LOOK from inside the check).
	 */
	public static function end_locally( $flag = self::FLAG_NONE ) {
		Indexer::reset();
		self::unschedule( $flag );
		// A module's checks follow what is stored now.
		do_action( 'gorilla_search_schedule_checks' );
		// Status starts afresh: no plan limit, no fallback and no problem of this connection carried to a new one.
		Search::forget_connection_answers();
		Queue::forget_all();
		// The found-nothing count and its phrases belong to this connection's search.
		FoundNothing::forget();
		SearchCount::forget();
		// Cached pages hold the old keys.
		PageCache::purge();
	}

	/**
	 * What a blocked licence leaves here, for block() and a Disconnect answered blocked (one place):
	 * the licence is not kept for a later connect, the rows Gorilla Search Pro kept with it (their addresses carry it) go
	 * unless another licence is in use, and the lasting notice is set.
	 *
	 * @param string $licence The blocked licence, or '' when it could not be read.
	 */
	public static function mark_blocked( $licence ) {
		$licence = (string) $licence;
		self::forget_blocked_key( $licence );
		$serving = LicenceKeys::licence_without_connection();
		if ( '' === $serving || ( '' !== $licence && LicenceKeys::same_licence( $serving, $licence ) ) ) {
			// wp-config.php's licence blocked is no licence to serve updates with either.
			LicenceKeys::forget_update_cache();
		}
		update_option( self::BLOCKED, time(), false );
	}

	/**
	 * Whether block() may end what is stored now, by the kind of $read (one rule a mode):
	 * NO_CONNECTION, only while still nothing usable is stored; '' (no check), always; an identity, only while the
	 * stored connection is still that one.
	 *
	 * @param string $read block()'s $read.
	 * @return bool
	 */
	private static function may_block( $read ) {
		if ( self::NO_CONNECTION === $read ) {
			return null === Connection::fresh();
		}
		if ( '' === $read ) {
			return true;
		}
		return self::still( $read );
	}

	/**
	 * A blocked key is never offered again for an empty field: the kept licence goes when it is that key (one place).
	 *
	 * @param string $licence The blocked licence.
	 */
	public static function forget_blocked_key( $licence ) {
		if ( '' !== (string) $licence && LicenceKeys::same_licence( LicenceKeys::kept_licence(), (string) $licence ) ) {
			LicenceKeys::forget_kept_licence();
		}
	}

	/** The $read of block() for a connect that found no usable connection before its call. */
	const NO_CONNECTION = 'none';

	/**
	 * Whether a block has ended this site's connection: the licence blocked and no connection stored (the one rule for
	 * the index's starts).
	 *
	 * @return bool
	 */
	public static function ended_by_block() {
		return self::blocked() && ! Connection::exists();
	}

	/**
	 * Whether the service said the licence is blocked, and no connect has succeeded since.
	 *
	 * @return bool
	 */
	public static function blocked() {
		return false !== get_option( self::BLOCKED, false );
	}

	/**
	 * Keeps the store_unknown notice beside the notices kept from the last status answer: shown
	 * until a fresh start or a connect succeeds (both call forget()); an unchanged answer later replaces the notices.
	 * Kept as 1, or as the service's reason when it is not_built (ControlPlane::STORE_REASONS).
	 *
	 * @param string $reason The status answer's reason, or ''.
	 */
	private static function note_store_unknown( $reason = '' ) {
		$kept  = get_option( self::NOTICES, array() );
		$kept  = is_array( $kept ) ? $kept : array();
		$value = in_array( $reason, ControlPlane::STORE_REASONS, true ) ? $reason : 1;
		if ( ! isset( $kept['store_unknown'] ) || $value !== $kept['store_unknown'] ) {
			$kept['store_unknown'] = $value;
			update_option( self::NOTICES, $kept, false );
		}
	}

	/**
	 * The fresh start: the service no longer knows the stored store's token,
	 * so the licence connects this site again WITHOUT a token, which makes a new, empty store. At most once a day, with
	 * an hour's margin (FRESH_EVERY: the stamp is written before the connect and by every connect that made a new
	 * store, kept on every failure, and deleted only by a disconnect, unschedule()), and only with a licence that can
	 * be read; the request may take up to 120 s. The new store must carry its token; its keys are
	 * tested on its node (probe()) and stored only while the stored connection is still the one this check read; its
	 * first index is then queued. A new store with a token that is not stored is released; one without a token cannot
	 * be, and is left. A refused connect is handled as the same refusal on the status call (refusal()).
	 *
	 * @param array  $connection The stored connection the check read.
	 * @param string $read       Its identity().
	 * @return string stored, refused (handled as on the status call) or failed (nothing stored).
	 */
	private static function fresh_start( array $connection, $read ) {
		$licence = (string) $connection['licence_key'];
		$last    = (int) get_option( self::FRESH, 0 );
		if ( '' === $licence || ( $last > 0 && time() - $last < self::FRESH_EVERY ) ) {
			return 'failed';
		}
		update_option( self::FRESH, time(), false );
		// A connect (25 s), a key probe and the store may take longer than a short time limit allows.
		Client::extend_time( 120 );
		// No token (the service no longer knows it), but the call is for this store: a block that names it ends it. The
		// service names no store on a connect without a token, so in practice a fresh start's block ends nothing, by
		// design.
		$answer = ControlPlane::connect( $licence, '', (string) $connection['store_id'], ControlPlane::BY_AUTOMATIC );
		if ( ! $answer['ok'] && self::still( $read ) ) {
			// The service's own wait answer to this connect holds the next status call, the early one too; only
			// for the connection the check read, never for one stored meanwhile.
			self::wait_as_asked( $answer );
		}
		if ( empty( $answer['connection'] ) ) {
			if ( isset( $answer['deferred'] ) ) {
				self::note_automatic( $answer, $answer['deferred'], $read );
			}
			$refused = self::refusal( (string) $answer['error'], $read, true );
			if ( 'blocked' === $answer['error'] && self::ended_by_block() ) {
				// The fresh start's block ended the connection: the owner's older reason goes with it; the automatic
				// reconnect's blocked line stays.
				ControlPlane::forget_failure( ControlPlane::BY_OWNER );
			}
			return $refused ? 'refused' : 'failed';
		}
		$new = $answer['connection'];
		if ( ! Connection::is_token( $new['store_token'] ) ) {
			// A new store must come with its token: without one it is a bad answer. Nothing is
			// stored and the old connection stays; a store without a token cannot be disconnected.
			self::note_automatic( $answer, 'bad_answer', $read );
			return 'failed';
		}
		$problem = $answer['ok'] && isset( $answer['guard'] ) ? self::probe( $new, $answer['guard'] ) : 'no_answer';
		if ( '' !== $problem || ! self::still( $read ) ) {
			// A new store this site will not use (its keys failed the test, or the connection changed meanwhile): its
			// keys are released, as a connect does.
			if ( '' !== $problem ) {
				self::note_automatic( $answer, 'bad_answer' === $problem ? 'service_key' : 'service_unreachable', $read );
			}
			// A release the service did not confirm is kept and sent again (PendingRelease), as a store never used here.
			if ( ! PendingRelease::settles( ControlPlane::disconnect( $new ) ) ) {
				PendingRelease::keep( $new, true );
			}
			return 'failed';
		}
		return self::store_fresh( $new, $answer, $read );
	}

	/**
	 * Stores a fresh start's tested connection while the stored one is still the one the check read, with its first
	 * index queued; a store that is not stored is given back.
	 *
	 * @param array  $made   The tested connection.
	 * @param array  $answer The fresh start's connect answer.
	 * @param string $read   identity() of the connection the check read.
	 * @return string stored or failed.
	 */
	private static function store_fresh( array $made, array $answer, $read ) {
		if ( self::still( $read ) && self::replace( $made ) ) {
			// Nothing kept from the old store applies to the new one: its notices (store_unknown included) go; the
			// stamp stays (only a disconnect deletes it).
			self::forget();
			PageCache::purge();
			// The new store is marked in use at once, and the day's stamp stays set.
			self::new_store();
			return 'stored';
		}
		self::note_automatic( $answer, 'save_failed', $read );
		if ( ! PendingRelease::settles( ControlPlane::disconnect( $made ) ) ) {
			PendingRelease::keep( $made, true );
		}
		return 'failed';
	}

	/**
	 * The fresh start's failed connect as the automatic reconnect's reason, only while the stored connection is still
	 * the one the check read: the connect's own deferred code first (the node's addresses
	 * refused, the service's answer), else this step's.
	 *
	 * @param array  $answer The fresh start's connect answer.
	 * @param string $error  This step's code.
	 * @param string $read   identity() of the connection the check read.
	 */
	private static function note_automatic( array $answer, $error, $read ) {
		if ( ! self::still( $read ) ) {
			return;
		}
		ControlPlane::note_failure( $answer, isset( $answer['deferred'] ) ? $answer['deferred'] : $error, ControlPlane::BY_AUTOMATIC );
	}

	/**
	 * The hourly retry (gorilla_search_status_retry): tests the kept full answer again, stores it once it works,
	 * and 24 hours after it was first kept stops the store for a reconnect. No status call.
	 */
	public static function retry() {
		if ( self::exists_but_unusable() ) {
			// The connection cannot be read now (the site moved, its keys do not decrypt): everything kept stays, and
			// a kept candidate is tried again in an hour, not only at the next daily check.
			$kept = get_option( self::CANDIDATE, null );
			if ( is_array( $kept ) && isset( $kept['since'] ) && time() - (int) $kept['since'] < self::HANDOVER ) {
				// Within the handover's day only: after it, the daily check takes over (no hourly row for ever).
				self::schedule_retry();
			}
			return;
		}
		$candidate = get_option( self::CANDIDATE, null );
		$stored    = Connection::stored();
		if ( ! is_array( $candidate ) || ! isset( $candidate['base'], $candidate['data'], $candidate['since'] ) || null === $stored || 'hosted' !== $stored['source'] ) {
			self::forget_candidate();
			return;
		}
		$base = (string) $candidate['base'];
		// Also one sealed with the key as it was once made (before the update, under a `salt` filter): it lives a day at
		// most and is not written again, since its row is no row that always exists and so is never read fresh.
		list( $json ) = LicenceKeys::unseal( $candidate['data'], 'licence_candidate|' . $base );
		$new          = null === $json ? null : json_decode( $json, true );
		if ( ! is_array( $new ) || ! hash_equals( $base, self::identity( $stored ) ) ) {
			// Not readable, or the store was connected again meanwhile: the answer belongs to nothing stored.
			self::forget_candidate();
			return;
		}
		$problem = self::test( $new );
		if ( ! self::still( $base ) ) {
			// Connected again or disconnected while the node was asked.
			self::forget_candidate();
			return;
		}
		if ( '' === $problem ) {
			if ( ! self::replace( $new ) ) {
				// Not saved: the candidate and its retry stay.
				self::schedule_retry();
			}
			return;
		}
		if ( 'bad_answer' === $problem || time() - (int) $candidate['since'] >= self::HANDOVER ) {
			// The old keys are retired by now: the store needs a reconnect. A handover that only never worked is marked:
			// an unchanged answer later (the service kept the stored pair) lifts it; new keys that could do
			// more are never lifted.
			self::forget_candidate();
			self::stop( Connection::RECONNECT, $base, 'bad_answer' !== $problem );
			return;
		}
		self::schedule_retry();
	}

	/**
	 * Tests a hosted connection's keys on its node before it is stored: the write key lists the store's
	 * collections; the search key is not the write key, gets "not found" for <prefix>content_<rand>, a name of the
	 * store's content index that does not exist (every plan's key reaches content; the free plan's reaches no products
	 * name, which answers 401), and, when the connection names a plan other than free, also for
	 * <prefix>products_<rand> (a paid key limited to content would leave product searches refused; no plan named skips
	 * this step). It may not list collections, write, or search a name outside the store's prefix, or the products and
	 * content names of the store next to it and of <store_id>0_ (a search key goes to every shopper's
	 * browser). In those must-fail steps unauthorized or forbidden pass, a step that reached
	 * the name (an answer, or not found) is bad_answer, and anything else (400, 408, 409, a garbled answer, a 5xx, a
	 * 429, no answer) is no_answer, never a pass. The node is resolved once for the whole probe; the probe stops at
	 * its first decisive step.
	 *
	 * The prefix rule decides which neighbouring names must fail: for a store on the service (RULE_STORE) the store
	 * next to it and <store_id>0_; for an own server (RULE_OWN, Admin\Connect) <prefix without its final _>0_, a name
	 * that only starts like the owner's prefix. A key on "<prefix>.*" passes there: on their own server the owner
	 * decides who shares a prefix.
	 *
	 * @param array      $connection The connection (ControlPlane::connection_from()).
	 * @param array|null $guard      HostGuard's verdict for its server already made (ControlPlane::host_guard()).
	 * @param string     $rule       RULE_STORE or RULE_OWN.
	 * @return string '' when it works; bad_answer (a search key that can do more); no_answer (the node did not
	 *                answer, or limited the rate: a 429 is never a verdict on a key); refused (the node refused a
	 *                key).
	 */
	public static function probe( array $connection, $guard = null, $rule = self::RULE_STORE ) {
		// On an own server also: a scoped key made from the pasted key must reach the same unknown name (below); a key
		// Typesense will not scope (it may do more than search, or is itself a scoped key) is refused as too strong.
		$connection = array_merge( Connection::FIELDS, $connection );
		if ( hash_equals( (string) $connection['admin_key'], (string) $connection['search_key'] ) ) {
			return 'bad_answer';
		}
		// The node is resolved once (or the answer's own host check is reused), and where the requests are pinned to it
		// (HostGuard::pinned()) that verdict serves every step: a name that stops resolving midway is not read as a key
		// refused or reaching too far. Where they are not, each step checks again, and a refused check reads as no answer.
		if ( self::RULE_OWN !== $rule && '' === (string) $connection['store_id'] ) {
			// A service answer without a store number cannot be checked against its neighbours: no verdict, before any
			// request, never probed with fewer checks or made-up store names.
			// ControlPlane::connection_from() refuses such an answer first; "no answer" here never stops a store.
			return 'no_answer';
		}
		$guard = is_array( $guard ) ? $guard : HostGuard::check( Connection::base_url( $connection ) );
		if ( empty( $guard['ok'] ) ) {
			return 'no_answer';
		}
		if ( self::RULE_OWN !== $rule ) {
			// The service's write key lists the store's collections. On an own server the admin key has just made and
			// deleted a collection and an alias (Admin\Connect), and a key limited to a prefix may not list.
			$list = ( new Client( $connection ) )->with_guard( $guard )->list_collections();
			if ( ! $list['ok'] ) {
				return self::failed( (string) $list['error'] );
			}
		}
		// The content index's name: every store's search key reaches it (the free plan's reaches no products index).
		$rand   = wp_rand( 100000000, 999999999 );
		$name   = $connection['prefix'] . 'content_' . $rand;
		$search = ( new Client( $connection, 'search' ) )->with_guard( $guard );
		$query  = array(
			'q'        => '*',
			'query_by' => 'title',
		);
		$own    = $search->search( $name, $query );
		if ( 'not_found' !== $own['error'] ) {
			// An answer for a name that does not exist means the key reaches more than it should.
			return $own['ok'] ? 'bad_answer' : self::failed( (string) $own['error'] );
		}
		// A paid store's key must also reach its own products index (a key limited to content would leave product
		// searches refused after the connect); the free plan's key reaches no products index (the service's design).
		$plan = isset( $connection['limits']['plan'] ) && is_scalar( $connection['limits']['plan'] ) ? (string) $connection['limits']['plan'] : '';
		if ( self::RULE_STORE === $rule && '' !== $plan && ! Cap::free( $connection ) ) {
			$products = $search->search( $connection['prefix'] . 'products_' . $rand, $query );
			if ( 'not_found' !== $products['error'] ) {
				return $products['ok'] ? 'bad_answer' : self::failed( (string) $products['error'] );
			}
		}
		// The browser gets a scoped key made from this one, and Typesense refuses every scoped key whose parent may
		// do more than search (measured on Typesense 30.2): such a key would leave the suggestions
		// broken. A scoped key of it must reach the same name and find it missing. Only for a key the owner pasted:
		// the service makes its keys search-only (the contract).
		if ( self::RULE_OWN === $rule ) {
			$scoped = ( new Client( array_merge( $connection, array( 'search_key' => ScopedKey::make( (string) $connection['search_key'], array( 'filter_by' => 'id:!=[0]' ) ) ) ), 'search' ) )->with_guard( $guard )->search( $name, $query );
			if ( 'not_found' !== $scoped['error'] ) {
				return $scoped['ok'] || Client::refused( (string) $scoped['error'] ) ? 'bad_answer' : self::failed( (string) $scoped['error'] );
			}
		}
		$store_id = (string) $connection['store_id'];
		$writer   = ( new Client( array_merge( $connection, array( 'admin_key' => $connection['search_key'] ) ) ) )->with_guard( $guard );
		// Names the search key must not reach, each searched in turn.
		// Both kinds of index, so a key that reaches other stores' products or their content is caught on every plan.
		$outside = array( 'gs_probe_outside_' . $rand );
		foreach ( array( 'products', 'content' ) as $kind ) {
			if ( self::RULE_OWN === $rule ) {
				$outside[] = rtrim( (string) $connection['prefix'], '_' ) . '0_' . $kind . '_' . $rand;
			} else {
				$outside[] = self::neighbour( $store_id ) . '_' . $kind . '_' . $rand;
				$outside[] = $store_id . '0_' . $kind . '_' . $rand;
			}
		}
		$steps = array(
			function () use ( $search ) {
				return $search->list_collections();
			},
			function () use ( $writer, $name ) {
				return $writer->import( $name, array( array( 'id' => '1' ) ) );
			},
		);
		foreach ( $outside as $collection ) {
			$steps[] = function () use ( $search, $collection, $query ) {
				return $search->search( $collection, $query );
			};
		}
		foreach ( $steps as $step ) {
			$answer = $step();
			if ( Client::refused( $answer['error'] ) ) {
				continue;
			}
			// The name reached (an answer, or "not found") means the key reaches too far; anything else is no
			// verdict on the key.
			return $answer['ok'] || 'not_found' === $answer['error'] ? 'bad_answer' : 'no_answer';
		}
		return '';
	}

	/**
	 * Deletes the earlier version's plain-text licence when the stored connection holds a licence (any source): the
	 * one rule upkeep(), replace() and Admin\Connect follow.
	 *
	 * @param array|null $connection The stored connection.
	 */
	public static function forget_plain_licence( $connection ) {
		if ( is_array( $connection ) && '' !== (string) $connection['licence_key'] ) {
			LicenceKeys::forget_earlier_licence( (string) $connection['licence_key'] );
			// The licence kept after a disconnect goes too: the connection is the one source.
			LicenceKeys::forget_kept_licence( (string) $connection['licence_key'] );
		}
	}

	/**
	 * The answer's addresses checked and its keys tested, with one lookup of the node: probe()'s result, no_answer
	 * when an address fails HostGuard now.
	 *
	 * @param array $connection A full answer's connection.
	 * @return string
	 */
	private static function test( array $connection ) {
		$guard = ControlPlane::host_guard( $connection );
		return null === $guard ? 'no_answer' : self::probe( $connection, $guard );
	}

	/**
	 * Keeps a full connect answer of the stored store whose node gave no answer as a candidate (Admin\Connect): the
	 * daily check's own mechanism, encrypted, tried again hourly, stored once its keys test well, given up after 24
	 * hours with a reconnect stop. Only while the stored connection is still the one the connect read before
	 * its network calls.
	 *
	 * @param array  $connection The answer's connection.
	 * @param string $read       identity() of the connection the connect read.
	 */
	public static function keep_handover( array $connection, $read ) {
		$stored = Connection::fresh();
		if ( null !== $stored && hash_equals( (string) $read, self::identity( $stored ) ) ) {
			self::keep_candidate( $connection, $stored );
		}
	}

	/**
	 * A store number next to $store_id, for the probe: its digits with the last one changed (strings only, no
	 * arithmetic, so a long number never becomes a float). t1042 gives t1043, t9 gives t0.
	 *
	 * @param string $store_id The store's number (t<digits>).
	 * @return string
	 */
	private static function neighbour( $store_id ) {
		$digits = (string) substr( (string) $store_id, 1 );
		return 't' . substr( $digits, 0, -1 ) . strtr( substr( $digits, -1 ), '0123456789', '1234567890' );
	}

	/**
	 * A failed probe step: the node did not answer, or it refused.
	 *
	 * @param string $error The client's error code.
	 * @return string
	 */
	private static function failed( $error ) {
		// Only the node refusing the key (401, 403) is a verdict on it; anything else is no answer: a 404, a 409, a 400, a garbled answer, a node that did not answer.
		return Client::refused( $error ) ? 'refused' : 'no_answer';
	}

	/**
	 * Whether a new connection goes to the same place as the stored one (source, server, prefix and store): the
	 * index is then kept. A connection that was stopped never is: what changed meanwhile was not sent, and the
	 * self-repair cannot see all of it (term renames, values from filters, documents made private while suggestions
	 * still offer them), so a fresh index is built while WordPress answers.
	 *
	 * @param array|null $previous   The stored connection, or null.
	 * @param array      $connection The new one.
	 * @return bool
	 */
	public static function keeps_index( $previous, array $connection ) {
		// The stop as stored now: another request may have stopped the store while this one waited (the thirteenth).
		// Another items_cap keeps the index too: it serves searches while plan_changed() rebuilds it behind the alias.
		return is_array( $previous ) && Connection::same_place( $previous, $connection ) && '' === Connection::stop_reason( $previous, true );
	}

	/**
	 * After a new connection is stored (a status answer or a connect): a change to the free plan sets the products
	 * aside and, on the same server, deletes their collection (Indexer::drop_products(): nothing frozen stays readable
	 * by the browser's key, and a paid plan builds them from scratch), and a kept index under another items_cap is
	 * rebuilt behind the alias, so search goes on from the index it has until the new one is complete (the daily check
	 * would otherwise find every item past a new cap at once, or none of those a larger cap adds). A change across the
	 * free plan, either way, empties the page caches: cached pages carry a search box that searches products or not.
	 * With $network false only the local part runs (the deletion of the products collection is recorded as owed, the
	 * cut-off is not sent): a connect calls plan_sent() once its local writes are done.
	 *
	 * @param array|null $previous   The connection stored before, or null.
	 * @param array      $connection The new one.
	 * @param bool       $keeps      Whether the index was kept (keeps_index()).
	 * @param bool       $network    Whether the requests to the search server are sent now too.
	 */
	public static function plan_changed( $previous, array $connection, $keeps, $network = true ) {
		if ( ! is_array( $previous ) ) {
			return;
		}
		if ( ! Cap::free( $previous ) && Cap::free( $connection ) ) {
			// The free plan has no products collection: a build left running would say indexing forever, its queued work
			// would run without its source, and its problems, last refused and last limited product search would stay.
			Indexer::set_aside( 'products', 'plan' );
			Queue::forget_problems( 'products', array( 'no_connection', 'no_source' ) );
			delete_option( Search::LAST_PRODUCT_REFUSAL );
			delete_option( Search::PRODUCTS_LIMITED );
			if ( $keeps ) {
				// The same server: the products collection would stay, frozen, and the browser's key could still read it.
				// A failed deletion is owed and tried again by the daily check; the plan change goes on.
				if ( $network ) {
					Indexer::drop_products();
				} else {
					Indexer::owe_drop( 'products' );
				}
			}
		}
		if ( Cap::free( $previous ) && ! Cap::free( $connection ) ) {
			// A paid plan uses its products collection: nothing is owed.
			Indexer::forget_drop();
		}
		if ( Cap::free( $previous ) !== Cap::free( $connection ) ) {
			PageCache::purge();
		}
		if ( Cap::free( $previous ) && ! Cap::free( $connection ) && Plugin::has_feature( 'products' ) && class_exists( 'WooCommerce', false ) && ! in_array( 'product', (array) Settings::get( 'post_types' ), true ) ) {
			// A shop now on a paid plan: the free plan never offered its products. What is searched stays the owner's
			// choice; Overview offers Products once their index is built, as after a switch from the free edition.
			update_option( Upgrade::PRODUCTS_OFFER, 1, false );
		}
		if ( $keeps && Cap::of( $previous ) !== Cap::of( $connection ) ) {
			// Items past a lower cap leave the index that serves searches now (a deletion, so also while it is full).
			if ( $network ) {
				Queue::trim();
			}
			if ( ! Indexer::queue_rebuild( 'content' ) ) {
				// Nothing runs background work now (or the rebuild is already queued): the recovery starts it.
				Indexer::want_rebuild( 'content' );
			}
		}
	}

	/**
	 * The requests plan_changed( ..., false ) left for later, sent once a connect's local writes are done: on the same
	 * server, the owed deletion of the products collection (a change to the free plan) and the cut-off of the items
	 * past a new cap. Best effort, as in plan_changed(): a failed deletion stays owed for the daily check, and the next
	 * batch or daily check sends the cut-off.
	 *
	 * @param array|null $previous   The connection stored before, or null.
	 * @param array      $connection The new one.
	 * @param bool       $keeps      Whether the index was kept (keeps_index()).
	 */
	public static function plan_sent( $previous, array $connection, $keeps ) {
		if ( ! is_array( $previous ) || ! $keeps ) {
			return;
		}
		if ( ! Cap::free( $previous ) && Cap::free( $connection ) ) {
			Indexer::drop_owed();
		}
		if ( Cap::of( $previous ) !== Cap::of( $connection ) ) {
			Queue::trim();
		}
	}

	/**
	 * Schedules the daily check unless it is already there (one, whatever runs it).
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		// One queue query: the unique flag makes Action Scheduler add it only when none is pending or running.
		// The first run a day plus up to an hour away, so stores connected together do not call together.
		as_schedule_recurring_action( time() + DAY_IN_SECONDS + wp_rand( 0, HOUR_IN_SECONDS ), DAY_IN_SECONDS, self::HOOK, array(), self::GROUP, true );
		$flag = get_option( self::FLAG );
		// A repair still owed after a delete that kept the data stays owed until the upgrade step acts on it: a leftover
		// check run by the background first must not settle it.
		if ( self::FLAG_SCHEDULED !== $flag && self::FLAG_REPAIR !== $flag ) {
			update_option( self::FLAG, self::FLAG_SCHEDULED, true );
		}
	}

	/**
	 * Removes the daily check, its retry, and what it kept (an own server, a disconnect, nothing connected).
	 *
	 * @param string $flag The flag's value afterwards: FLAG_NONE, or FLAG_LOOK from inside the check itself.
	 */
	public static function unschedule( $flag = self::FLAG_NONE ) {
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		// Known: no check is scheduled, so an ordinary admin page reads nothing; LOOK when
		// this runs inside the check, which Action Scheduler makes again after its run.
		if ( get_option( self::FLAG ) !== $flag ) {
			update_option( self::FLAG, $flag, true );
		}
		self::clear_stop();
		self::forget();
		// The day's fresh-start stamp goes only here (a disconnect, or nothing hosted any more).
		if ( false !== get_option( self::FRESH, false ) ) {
			delete_option( self::FRESH );
		}
	}

	/**
	 * A connection was just made or removed: no candidate, no notice and no owed catch-up from the one before, and
	 * the next check may call at once (the only way past the hourly limit).
	 */
	public static function forget() {
		self::forget_candidate();
		// A replacement's key kept for the connection before belongs to none now.
		self::forget_adopt();
		if ( false !== get_option( self::NOTICES, false ) ) {
			delete_option( self::NOTICES );
		}
		delete_transient( self::WAIT );
		// A connection made or removed starts afresh: no early call held back by the one before.
		delete_transient( self::EARLY );
		delete_transient( self::SERVICE_WAIT );
		// Nor a catch-up still owed to the connection before (held while its keys could not be read): the flag is
		// autoloaded, so this costs no query.
		if ( self::FLAG_REPAIR === get_option( self::FLAG ) ) {
			update_option( self::FLAG, self::FLAG_LOOK, true );
		}
	}

	/**
	 * The daily check while the stored connection is hosted, none otherwise (after a connect, at activation, from
	 * maintain()); and the earlier version's plain-text licence goes whenever the stored connection holds a licence,
	 * whoever triggers it.
	 */
	public static function sync() {
		if ( self::exists_but_unusable() ) {
			return;
		}
		$connection = Connection::stored();
		self::forget_plain_licence( $connection );
		if ( null !== $connection && 'hosted' === $connection['source'] ) {
			self::schedule();
			if ( false !== get_option( self::CANDIDATE, false ) ) {
				// A kept answer whose retry went (a deactivation): queued again.
				self::schedule_retry();
			}
		} else {
			self::unschedule();
		}
		// A module's checks follow what is stored now (an own server's license keeps its daily activation check, any
		// other connection loses it): the one place a connect and the next administrator page after a reactivation set
		// them.
		do_action( 'gorilla_search_schedule_checks' );
	}

	/**
	 * On admin_init, for a user with the plugin page's capability only (Admin\Page::capability(): manage_woocommerce
	 * on a store, manage_options otherwise): with a hosted connection stored, schedules the daily check;
	 * with nothing hosted stored, removes a stray check and clears the licence leftovers (unschedule()), or settles
	 * the flag; on every path that reads the connection, the earlier plain-text licence is deleted when it holds one.
	 * No network call.
	 * Connecting and disconnecting stay manage_options (Admin\Connect).
	 */
	public static function maintain() {
		if ( wp_doing_ajax() ) {
			return;
		}
		$flag = get_option( self::FLAG );
		if ( ! current_user_can( Page::capability() ) ) {
			// Only a request of someone who may use the plugin's page goes further (a shop manager on a store):
			// a logged-out one (admin-post.php is "admin" too) or anyone else's reads, queries and writes nothing,
			// whatever the flag.
			return;
		}
		if ( self::FLAG_NONE === $flag ) {
			// Known: no check is needed (an own server, nothing connected). Nothing is read, the plugin's own page
			// included.
			return;
		}
		$looks = Page::SLUG === Request::query_choice( 'page', array( Page::SLUG ) );
		if ( self::FLAG_SCHEDULED === $flag && ! $looks ) {
			// The check is scheduled: an ordinary admin page reads neither the queue nor the connection. The
			// plugin's own page and the step after an update look.
			return;
		}
		if ( self::exists_but_unusable() ) {
			return;
		}
		// Here the check is scheduled, or with nothing hosted a stray one removed and the flag settled. The
		// earlier plain-text licence goes whenever the connection read here holds a licence: in sync(), or here on
		// the flag-settling path.
		$connection = Connection::stored();
		if ( ( null === $connection || 'hosted' !== $connection['source'] ) && self::FLAG_LOOK !== $flag ) {
			// Nothing hosted and no stray check to look for: nothing to ask the queue. With no flag yet,
			// it is settled now, so later requests read no connection.
			self::forget_plain_licence( $connection );
			if ( false === $flag ) {
				update_option( self::FLAG, self::FLAG_NONE, true );
			}
			return;
		}
		self::sync();
	}

	/**
	 * Once after an update (Upgrade, admin and cron): a hosted connection made by an earlier version gets its check
	 * now, so a site whose admin is not visited gets it too; otherwise the next admin_init looks at the queue once
	 * for a stray check (an earlier version kept no flag). No status call.
	 */
	public static function upkeep() {
		if ( self::exists_but_unusable() ) {
			return;
		}
		// An earlier build stored the stop autoloaded: Activation::add_rows(), run by the upgrade step first, sets it
		// off.
		$connection = Connection::stored();
		if ( null !== $connection && 'hosted' === $connection['source'] ) {
			// sync() deletes the earlier plain-text licence too.
			self::sync();
		} else {
			self::forget_plain_licence( $connection );
			update_option( self::FLAG, self::FLAG_LOOK, true );
		}
	}

	/**
	 * Stops the stored place: the index sends nothing more with its keys and search is WordPress's. By the service
	 * (licence_ended, no_search_plan, store_unknown) or for a reconnect (keys that must not be used, or new keys that
	 * never worked while the old ones are retired). The stop is its own option, written only here and by
	 * clear_stop() and resume(), so no writer of the connection can undo it. A
	 * reconnect stop outranks the service's: no service stop replaces it.
	 *
	 * @param string $why      One of Connection::STOP_REASONS.
	 * @param string $read     identity() of the connection the caller read (the daily check), or '': the stop is
	 *                         written only while that connection is still the one stored.
	 * @param bool   $handover A reconnect stop because a key handover never worked: the daily check's
	 *                         unchanged answer lifts it (resume()). Ignored for any other reason.
	 */
	public static function stop( $why, $read = '', $handover = false ) {
		$now = Connection::fresh();
		if ( null === $now || ! in_array( $why, Connection::STOP_REASONS, true ) ) {
			return;
		}
		if ( '' !== $read && ! hash_equals( $read, self::identity( $now ) ) ) {
			// Reconnected or changed while the caller waited: its stop is not this connection's.
			return;
		}
		// The stop as stored now: another request may have written one while this one waited (the tenth).
		$stored   = Connection::stop_of( $now, true );
		$current  = null === $stored ? '' : $stored['reason'];
		$handover = $handover && Connection::RECONNECT === $why;
		if ( null !== $stored && Connection::RECONNECT === $current ) {
			// A reconnect stop stays. It only gets stricter: an unmarked reconnect (keys that could do more) takes
			// away a handover's mark, so no later unchanged answer lifts it; a mark is never added; a service stop
			// changes nothing.
			if ( Connection::RECONNECT === $why && ! $handover && $stored['handover'] ) {
				update_option(
					Connection::STOP,
					array(
						'reason' => Connection::RECONNECT,
						'place'  => $stored['place'],
					),
					false
				);
			}
			return;
		}
		if ( $why === $current ) {
			return;
		}
		// The kept notices go only with a stop actually written.
		if ( false !== get_option( self::NOTICES, false ) ) {
			delete_option( self::NOTICES );
		}
		// An ordinary option, not autoloaded, written through the options API only.
		// When it was written: a stop recorded again after a renewal is a new state (a hidden plan notice returns).
		$row = array(
			'reason' => $why,
			'place'  => Connection::place( $now ),
			'at'     => time(),
		);
		if ( $handover ) {
			$row['handover'] = true;
		}
		update_option( Connection::STOP, $row, false );
		// Search stops with it: cached pages would keep suggesting with dead keys.
		PageCache::purge();
	}

	/**
	 * Why the stored connection (or $connection) is stopped: the kept stop's reason when it applies to that place,
	 * else ''.
	 *
	 * @param array|null $connection A connection, or null for the stored one.
	 * @return string
	 */
	public static function stop_reason( $connection = null ) {
		$connection = null === $connection ? Connection::stored() : $connection;
		return is_array( $connection ) ? Connection::stop_reason( $connection ) : '';
	}

	/**
	 * Whether a connection is stored but cannot be read now (the site moved, its keys no longer decrypt): every
	 * licence entry then keeps what it holds, since only a missing connection clears it.
	 *
	 * @return bool
	 */
	private static function exists_but_unusable() {
		return null === Connection::stored() && Connection::exists();
	}

	/**
	 * Ends a stop (a successful connect, a disconnect, a full answer stored).
	 */
	public static function clear_stop() {
		// The option as stored now (read fresh) is what is cleared, with one write when there is a stop. The row
		// stays, empty (none), so a stale notoptions list can never hide a later stop.
		if ( '' !== Connection::stop_raw( true ) ) {
			update_option( Connection::STOP, '', false );
		}
	}

	/**
	 * Whether the plan's expiring or ended notice may apply, from the notices row and the stop row only: the notice's
	 * screen reads the connection (and decrypts it) through notices() only then.
	 *
	 * @return bool
	 */
	public static function may_have_plan_notice() {
		$kept = (array) get_option( self::NOTICES, array() );
		$stop = Connection::stop_row( Connection::stop_raw() );
		return isset( $kept['licence_expired'] ) || ( null !== $stop && 'licence_ended' === $stop['reason'] );
	}

	/**
	 * What the plugin's page says about the licence (Admin\Page words it): the stop, or the notices the last status
	 * answer carried.
	 *
	 * @return array<int,array{code:string,until:int,percent?:int,since?:int,reason?:string}> code: one of Connection::STOP_REASONS,
	 *                                                 licence_expired, site_removed, licence_unknown,
	 *                                                 licence_elsewhere, connected_again, index_near_full or index_full;
	 *                                                 until: the date search stops (licence_expired), the date this
	 *                                                 site was connected again (connected_again), or 0; percent: how
	 *                                                 full the index is (index_near_full, index_full; -1 when the
	 *                                                 answer gave none); since: when
	 *                                                 the index became full (index_full), or 0; reason:
	 *                                                 store_unknown's reason when the service gave not_built.
	 */
	public static function notices() {
		$connection = Connection::stored();
		if ( null === $connection || 'hosted' !== $connection['source'] ) {
			return array();
		}
		$reason = self::stop_reason( $connection );
		if ( '' !== $reason ) {
			return array(
				array(
					'code'  => $reason,
					'until' => 0,
				),
			);
		}
		$kept = get_option( self::NOTICES, array() );
		$kept = is_array( $kept ) ? $kept : array();
		$out  = array();
		foreach ( self::ENDING as $code ) {
			if ( isset( $kept[ $code ] ) ) {
				$out[] = array(
					'code'  => $code,
					'until' => max( 0, (int) $kept[ $code ] ),
				);
			}
		}
		if ( ! empty( $kept['store_unknown'] ) ) {
			$unknown = array(
				'code'  => 'store_unknown',
				'until' => 0,
			);
			if ( is_string( $kept['store_unknown'] ) && in_array( $kept['store_unknown'], ControlPlane::STORE_REASONS, true ) ) {
				// Why the service no longer knows the store, when it said (not_built).
				$unknown['reason'] = $kept['store_unknown'];
			}
			$out[] = $unknown;
		}
		if ( ! empty( $kept['connected_again'] ) ) {
			$out[] = array(
				'code'  => 'connected_again',
				'until' => max( 0, (int) $kept['connected_again'] ),
			);
		}
		// Full outranks nearly full (the service sends one of them); full only as index_full() honors it,
		// with the time it began.
		foreach ( array( 'index_full', 'index_near_full' ) as $code ) {
			if ( isset( $kept[ $code ] ) && ( 'index_near_full' === $code || self::index_full() ) ) {
				$notice = array(
					'code'    => $code,
					'until'   => 0,
					'percent' => max( -1, (int) $kept[ $code ] ),
				);
				if ( 'index_full' === $code ) {
					$notice['since'] = isset( $kept['full_since'] ) ? max( 0, (int) $kept['full_since'] ) : 0;
				}
				$out[] = $notice;
				break;
			}
		}
		return $out;
	}

	/**
	 * What identifies a stored connection for the compare and swap: where it is, the store, which write key and
	 * when it was made (a fingerprint, never the key itself).
	 *
	 * @param array $connection A connection.
	 * @return string
	 */
	public static function identity( array $connection ) {
		$parts = array( $connection['source'], $connection['protocol'], $connection['host'], $connection['port'], $connection['prefix'], $connection['store_id'], $connection['connected_at'], ControlPlane::key_hint( (string) $connection['admin_key'] ) );
		return md5( implode( '|', array_map( 'strval', $parts ) ) );
	}

	/**
	 * Whether the stored connection, read again past this request's caches, is still the one read before. Asked
	 * again after each wait on the network: another request may change it meanwhile.
	 *
	 * @phpstan-impure
	 * @param string $read identity() of the connection read before.
	 * @return bool
	 */
	public static function still( $read ) {
		$now = Connection::fresh();
		return null !== $now && hash_equals( $read, self::identity( $now ) );
	}

	/**
	 * Keeps a full answer whose keys did not work yet, encrypted and bound to the stored connection, with the time
	 * the first one came; the retry runs within the hour.
	 *
	 * @param array $connection The answer's connection.
	 * @param array $stored     The stored connection.
	 */
	private static function keep_candidate( array $connection, array $stored ) {
		$base   = self::identity( $stored );
		$old    = get_option( self::CANDIDATE, null );
		$since  = is_array( $old ) && isset( $old['base'], $old['since'] ) && $base === $old['base'] ? (int) $old['since'] : time();
		$sealed = Crypto::encrypt( (string) wp_json_encode( $connection ), 'licence_candidate|' . $base );
		if ( null === $sealed ) {
			// No key yet (before pluggable functions load): nothing is kept, as Connection::save() does.
			return;
		}
		update_option(
			self::CANDIDATE,
			array(
				'since' => $since,
				'base'  => $base,
				'data'  => $sealed,
			),
			false
		);
		self::schedule_retry();
	}

	/**
	 * Queues the retry an hour from now, unless one is queued.
	 */
	private static function schedule_retry() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		// Only a pending retry counts: the one running now (in progress) must be able to queue the next, so
		// this is not Action Scheduler's unique check either.
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::RETRY_HOOK,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $pending ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::RETRY_HOOK, array(), self::GROUP, false );
		}
	}

	/**
	 * Drops a kept full answer and its retry.
	 */
	public static function forget_candidate() {
		if ( false !== get_option( self::CANDIDATE, false ) ) {
			delete_option( self::CANDIDATE );
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RETRY_HOOK, null, self::GROUP ) ) {
			as_unschedule_all_actions( self::RETRY_HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Keeps the notices this version knows from a status answer (an answer without them clears them).
	 *
	 * @param array $body The answer.
	 */
	private static function keep_notices( array $body ) {
		$was  = self::index_full();
		$old  = get_option( self::NOTICES, array() );
		$old  = is_array( $old ) ? $old : array();
		$keep = array();
		foreach ( isset( $body['notices'] ) && is_array( $body['notices'] ) ? $body['notices'] : array() as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice['code'] ) ) {
				continue;
			}
			if ( in_array( $notice['code'], self::ENDING, true ) ) {
				// The date the store will be disconnected (RFC 3339); one that is not is 0, and the words say "soon".
				$keep[ $notice['code'] ] = isset( $notice['disconnect_after'] ) ? self::time( $notice['disconnect_after'] ) : 0;
			} elseif ( 'connected_again' === $notice['code'] ) {
				// The time this site was connected again; a time that is not RFC 3339 is 0 and the
				// notice is not shown.
				$keep['connected_again'] = isset( $notice['at'] ) ? self::time( $notice['at'] ) : 0;
			} elseif ( in_array( $notice['code'], array( 'index_near_full', 'index_full' ), true ) ) {
				// How full the index is, a whole number that can pass 100; anything else is kept as -1
				// (none: the notice still counts, and its words name no percent).
				$keep[ $notice['code'] ] = isset( $notice['percent'] ) && is_int( $notice['percent'] ) ? max( 0, min( 1000, $notice['percent'] ) ) : -1;
			}
		}
		if ( isset( $keep['index_full'] ) ) {
			// When it became full: kept while the notice stays.
			$keep['full_since'] = isset( $old['index_full'], $old['full_since'] ) ? (int) $old['full_since'] : time();
		}
		if ( ! $keep ) {
			if ( false !== get_option( self::NOTICES, false ) ) {
				delete_option( self::NOTICES );
			}
		} elseif ( $old !== $keep ) {
			update_option( self::NOTICES, $keep, false );
		}
		if ( $was && ! self::index_full() ) {
			self::catch_up();
		}
	}

	/**
	 * The index has room again: the daily check runs now rather than within a day, so the new and changed items
	 * that waited while it was full are sent (its daily run first, then the one-off run, as a copied site's connect).
	 */
	private static function catch_up() {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		Repair::schedule();
		as_enqueue_async_action( Repair::HOOK, array(), Queue::GROUP, false, Repair::PRIORITY );
	}

	/**
	 * Whether the last status answer carried index_full: the service has narrowed the write key to
	 * deletions, so no new or changed item is sent, no rebuild starts, and a refused import is expected (no retry, no
	 * problem entry, no early status). Honored only where it can be true: a hosted connection on a plan with an items
	 * cap, and a percent of at least 100 or none; a notice that says full at 40 percent, or on a plan without a cap,
	 * never stops indexing.
	 *
	 * @return bool
	 */
	public static function index_full() {
		$kept = get_option( self::NOTICES, array() );
		if ( ! is_array( $kept ) || ! isset( $kept['index_full'] ) || 'hosted' !== Connection::source() ) {
			return false;
		}
		$percent = (int) $kept['index_full'];
		return ( $percent < 0 || $percent >= 100 ) && Cap::items() > 0;
	}

	/**
	 * A Unix time from an RFC 3339 time, or 0.
	 *
	 * @param mixed $value The answer's value.
	 * @return int
	 */
	private static function time( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/iD', $value ) ) {
			return 0;
		}
		$time = strtotime( $value );
		return false === $time ? 0 : max( 0, (int) $time );
	}

	/**
	 * A stopped store the service answers unchanged for again: active, the browser's key made again, with a new
	 * index (changes made while it was stopped were not sent). Only a service stop, or a handover's reconnect stop,
	 * that applies to the place stored now is ended, and only while the connection is still the one the
	 * check read; the connection itself is not written.
	 *
	 * @param string $read identity() of the connection the check read.
	 */
	private static function resume( $read ) {
		$now = Connection::fresh();
		if ( null === $now || ! hash_equals( $read, self::identity( $now ) ) ) {
			return;
		}
		// The stop as stored now: a reconnect stop another request wrote meanwhile is never resumed (the tenth), unless
		// it is a handover's.
		$stop  = Connection::stop_of( $now, true );
		$lifts = null !== $stop && ( in_array( $stop['reason'], Connection::SERVICE_STOPS, true ) || ( Connection::RECONNECT === $stop['reason'] && $stop['handover'] ) );
		if ( ! $lifts ) {
			// No stop, or a reconnect stop for keys that must not be used.
			return;
		}
		self::clear_stop();
		ScopedKey::refresh();
		// Cached pages made while stopped hold no search box.
		PageCache::purge();
		Indexer::reset();
		Indexer::queue_start();
	}

	/**
	 * Stores a full connection the status check handed over and tested: the browser's key made again, the index kept
	 * for the same store, a new index for another (or after a stop). The control plane retires the old keys itself.
	 *
	 * @param array $connection The tested connection.
	 * @return bool Whether it was saved.
	 */
	private static function replace( array $connection ) {
		$previous                   = Connection::stored();
		$connection                 = array_merge( Connection::FIELDS, $connection );
		$connection['connected_at'] = time();
		if ( ! Connection::save( $connection ) ) {
			return false;
		}
		// Saved: the candidate (if this was one) and its retry go only now, and a failed connect's
		// reason with them: a working connection is stored.
		self::forget_candidate();
		ControlPlane::forget_failure();
		$keeps = self::keeps_index( $previous, $connection );
		// The stop ends first, so the browser's key is made (get() is null while a stop applies) and the index
		// starts for an active store.
		self::clear_stop();
		// In another place the found-nothing count goes. The last refused search and the
		// breaker stay: neither depends on the keys, and a node that is down stays down.
		Search::forget_found_nothing_elsewhere( $previous, $connection );
		ScopedKey::refresh();
		$saved = Connection::stored();
		if ( null !== $saved && $keeps ) {
			Indexer::adopt( $saved );
		} else {
			Indexer::reset();
			Indexer::queue_start();
		}
		self::plan_changed( $previous, $connection, null !== $saved && $keeps );
		self::forget_plain_licence( $connection );
		if ( null !== $previous && ! LicenceKeys::same_licence( (string) $previous['licence_key'], (string) $connection['licence_key'] ) ) {
			// Another licence now (a replacement's key adopted): the rows Gorilla Search Pro kept carry the old one in
			// their download addresses.
			LicenceKeys::forget_update_cache();
		}
		return true;
	}

	/**
	 * Keeps the key a replacement of an old free key sent when its result is not known here (Admin\Connect: no
	 * answer, or the service accepted it and its keys failed their test or were not saved), for the status check to
	 * send first (check()). Sealed (Crypto) with a context of the store and identity() of the stored connection, so it
	 * opens for no other store or connection; no user is part of it, since the check runs in the background. Kept
	 * ADOPT_FOR seconds, not autoloaded. Nothing is kept when no key can be made (before pluggable functions load).
	 * Written ahead too, before the replacement's request (a request that dies on the way still leaves it); only
	 * the outcome lifts the check's hourly wait (WAIT), so the check queued by the notice calls at once, not one
	 * running while the request waits.
	 *
	 * @param string $licence The key the replacement sent.
	 * @param array  $stored  The stored connection the replacement was asked for.
	 * @param bool   $now     Whether the status check may call at once (the outcome); false for the write ahead.
	 */
	public static function keep_adopt( $licence, array $stored, $now = true ) {
		$base   = self::identity( $stored );
		$store  = (string) $stored['store_id'];
		$sealed = Crypto::encrypt( (string) $licence, self::adopt_context( $store, $base ) );
		if ( null === $sealed ) {
			return;
		}
		update_option(
			self::ADOPT,
			array(
				'key'    => $sealed,
				'store'  => $store,
				'base'   => $base,
				'until'  => time() + self::ADOPT_FOR,
				'unsure' => 0,
			),
			false
		);
		if ( $now ) {
			// The check queued with the notice calls now, whenever the last one ran, and even inside a wait the service
			// asked for (WAIT holds that too): one status call per replace an administrator starts. SERVICE_WAIT stays.
			delete_transient( self::WAIT );
		}
	}

	/**
	 * Whether the status call's answer to the kept replacement's key is the service's refusal of it: any error that is
	 * not in ADOPT_UNSURE; a 4xx answer (but 429) with a code the refusal table lists (one it lists for another call
	 * included); or one with a code it does not list at ADOPT_REFUSING only. A gateway's 404 or a firewall's 403 with
	 * an error of its own is no verdict, and so is a blocked answer that does not name this store (blocked_key:
	 * ControlPlane trusts it no more than a page, so it is counted, never a refusal at the first answer).
	 *
	 * @param array $answer The status call's answer.
	 * @return bool
	 */
	private static function adopt_refused( array $answer ) {
		$error = (string) $answer['error'];
		if ( 'blocked_key' === $error ) {
			// Its code is the listed blocked, but without this store's id it may be a page in front of the service.
			return false;
		}
		if ( ! in_array( $error, self::ADOPT_UNSURE, true ) ) {
			return true;
		}
		$status = isset( $answer['status'] ) ? (int) $answer['status'] : 0;
		$code   = isset( $answer['code'] ) ? (string) $answer['code'] : '';
		if ( '' === $code || ! self::adopt_page( $status ) ) {
			return false;
		}
		return 'other' !== $code || in_array( $status, self::ADOPT_REFUSING, true );
	}

	/**
	 * Whether an answer's status is one that arrived from in front of or at the service and says no (4xx but 429).
	 *
	 * @param int $status The answer's HTTP status (0: no answer).
	 * @return bool
	 */
	private static function adopt_page( $status ) {
		return $status >= 400 && $status < 500 && 429 !== $status;
	}

	/**
	 * Counts an answer to the kept replacement's key that arrived and was no verdict (a 4xx page, not 429); the
	 * ADOPT_TRIES-th in a row forgets the key, so the checks go back to the stored key. No answer, a 5xx and a wait
	 * are not counted.
	 *
	 * @param array $answer The status call's answer.
	 */
	private static function adopt_unsure( array $answer ) {
		$kept = get_option( self::ADOPT, false );
		if ( ! is_array( $kept ) || ! empty( $answer['lost'] ) || ! self::adopt_page( isset( $answer['status'] ) ? (int) $answer['status'] : 0 ) ) {
			return;
		}
		$kept['unsure'] = ( isset( $kept['unsure'] ) ? (int) $kept['unsure'] : 0 ) + 1;
		if ( $kept['unsure'] >= self::ADOPT_TRIES ) {
			self::forget_adopt();
			return;
		}
		update_option( self::ADOPT, $kept, false );
	}

	/**
	 * The kept replacement's key for this connection, or '' when none applies: none kept, past its time, kept for
	 * another store or connection, not readable, or the key the connection holds already. A kept key that does not
	 * apply is forgotten.
	 *
	 * @param array $connection The stored connection.
	 * @return string
	 */
	private static function adopt_key( array $connection ) {
		$kept = get_option( self::ADOPT, false );
		if ( false === $kept ) {
			return '';
		}
		$licence = null;
		if ( is_array( $kept ) && isset( $kept['key'], $kept['store'], $kept['base'], $kept['until'] ) && is_string( $kept['store'] ) && is_string( $kept['base'] ) && (int) $kept['until'] > time()
			&& hash_equals( (string) $connection['store_id'], $kept['store'] ) && hash_equals( self::identity( $connection ), $kept['base'] ) ) {
			$licence = Crypto::decrypt( $kept['key'], self::adopt_context( $kept['store'], $kept['base'] ) );
		}
		if ( null === $licence || 1 !== preg_match( '/^[0-9a-f]{32}\z/i', $licence ) || LicenceKeys::same_licence( (string) $connection['licence_key'], $licence ) ) {
			self::forget_adopt();
			return '';
		}
		return $licence;
	}

	/**
	 * The context the kept replacement's key is sealed with.
	 *
	 * @param string $store The store id.
	 * @param string $base  identity() of the stored connection.
	 * @return string
	 */
	private static function adopt_context( $store, $base ) {
		return 'licence_adopt|' . $store . '|' . $base;
	}

	/**
	 * The stored connection takes the replacement's key the service answered for (an unchanged answer: its keys stay),
	 * only while it is still the connection the check read; the kept key goes once it is saved, and the rows Gorilla Search
	 * Pro kept with the old licence.
	 *
	 * @param string $licence The replacement's key.
	 * @param string $read    identity() of the connection the check read.
	 */
	private static function adopt( $licence, $read ) {
		$now = Connection::fresh();
		if ( null === $now || ! hash_equals( $read, self::identity( $now ) ) ) {
			return;
		}
		$now['licence_key'] = (string) $licence;
		if ( Connection::save( $now ) ) {
			self::forget_adopt();
			LicenceKeys::forget_update_cache();
		}
	}

	/**
	 * Forgets the kept replacement's key.
	 */
	public static function forget_adopt() {
		if ( false !== get_option( self::ADOPT, false ) ) {
			delete_option( self::ADOPT );
		}
	}

	/**
	 * The documents in the store's index, as the index state counts them (no request to the node).
	 *
	 * @return int
	 */
	private static function documents() {
		$total = 0;
		foreach ( Indexer::state() as $state ) {
			if ( isset( $state['indexed'] ) ) {
				$total += max( 0, (int) $state['indexed'] );
			}
		}
		return $total;
	}
}
