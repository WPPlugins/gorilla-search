<?php
/**
 * File: includes/Core/Search/Breaker.php
 * Version: 0.1.6
 * Description: The search path's circuit breaker: after 3 failed searches within 60 seconds Typesense is
 *              not asked for 60 seconds and WordPress answers; then one request tries (half-open): a success closes
 *              it, a failure opens it again. The state lives in the object cache when one persists, else in an option
 *              row without autoload, and is written only when it changes, so a page that succeeds writes nothing.
 *              failure() says what a failure did (first, counted, opened or none), so search records a problem only
 *              for the first failure of a spell and for an opening; code() keeps the last failure's error code and
 *              opened_at() when it last opened, for Status. reset() clears it on a disconnect, and release() gives
 *              back a trial without a verdict, only in the request that took it.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

use GorillaSearch\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * The breaker.
 */
final class Breaker {

	/** Where the state is kept (option name, or object cache key in the group below). */
	const OPTION = 'gorilla_search_breaker';

	/** Object cache group. */
	const GROUP = 'gorilla_search';

	/** Failures that open it. */
	const FAILURES = 3;

	/** The window the failures count in, and how long it stays open (seconds). */
	const WINDOW = 60;

	/** How long the one trial request of the half-open state may take before another may try (seconds). */
	const TRIAL = 10;

	/**
	 * Records a failed search, and its error code (the last failure's is kept).
	 *
	 * @param int|null $now  Unix time (first, as every method takes it).
	 * @param string   $code The client's error code (unauthorized, rate_limited, timeout ...), or ''.
	 * @return string What it did: first (the first failure of a spell), counted, opened (this failure opened it, or
	 *                the half-open trial failed) or none (already open).
	 */
	public static function failure( $now = null, $code = '' ) {
		self::$trial = 0;
		$now         = self::now( $now );
		$state       = self::read( true );
		$code        = sanitize_key( (string) $code );
		if ( $state['open_until'] > 0 && $now < $state['open_until'] ) {
			// Already open (a request that started before it opened): only a new cause is written.
			if ( $code !== $state['code'] ) {
				$state['code'] = $code;
				self::write( $state );
			}
			return 'none';
		}
		$state['code'] = $code;
		if ( $state['open_until'] > 0 ) {
			// Half-open: the trial failed: open again.
			$state['open_until'] = $now + self::WINDOW;
			$state['trial_at']   = 0;
			$state['failures']   = array();
			self::write( $state );
			return 'opened';
		}
		$recent = array();
		foreach ( $state['failures'] as $at ) {
			if ( $now - (int) $at < self::WINDOW ) {
				$recent[] = (int) $at;
			}
		}
		$first    = array() === $recent;
		$recent[] = $now;
		if ( count( $recent ) >= self::FAILURES ) {
			$state['open_until'] = $now + self::WINDOW;
			$state['failures']   = array();
			self::write( $state );
			return 'opened';
		}
		$state['failures'] = $recent;
		self::write( $state );
		return $first ? 'first' : 'counted';
	}

	/**
	 * Records a search Typesense answered.
	 *
	 * @param int|null $now Unix time.
	 */
	public static function success( $now = null ) {
		unset( $now ); // A success closes it whenever it happens; the parameter keeps one signature for every method.
		self::$trial = 0;
		$state       = self::read();
		if ( 0 === $state['open_until'] && array() === $state['failures'] && '' === $state['code'] ) {
			return;
		}
		self::clear();
	}

	/**
	 * Gives back a half-open breaker's trial without a verdict (a request the page's time budget cut short: neither
	 * the node's fault nor proof that it is well), so the next search may try at once.
	 */
	public static function release() {
		if ( 0 === self::$trial ) {
			// This request took no trial: nothing to give back, and no read (another request's trial is its own).
			return;
		}
		$taken       = self::$trial;
		self::$trial = 0;
		$state       = self::read( true );
		if ( $taken === $state['trial_at'] ) {
			// Only the trial this request took: a later one another request took stays.
			$state['trial_at'] = 0;
			self::write( $state );
		}
	}

	/**
	 * The half-open trial's time this request took (allows()), or 0.
	 *
	 * @var int
	 */
	private static $trial = 0;

	/**
	 * Whether a search may go to Typesense now. In the half-open state the first caller gets the one trial.
	 *
	 * @param int|null $now Unix time.
	 * @return bool
	 */
	public static function allows( $now = null ) {
		$now   = self::now( $now );
		$state = self::read();
		if ( 0 === $state['open_until'] ) {
			return true;
		}
		if ( $now < $state['open_until'] ) {
			return false;
		}
		if ( $state['trial_at'] > 0 && $now - $state['trial_at'] < self::TRIAL ) {
			return false;
		}
		$state['trial_at'] = $now;
		self::write( $state );
		self::$trial = $now;
		return true;
	}

	/**
	 * The last failure's error code ('' when none was given, or after a success).
	 *
	 * @return string
	 */
	public static function code() {
		$state = self::read();
		return $state['code'];
	}

	/**
	 * When the breaker last opened (it stays open WINDOW seconds), or 0 when it is closed.
	 *
	 * @return int
	 */
	public static function opened_at() {
		$state = self::read();
		return $state['open_until'] > 0 ? $state['open_until'] - self::WINDOW : 0;
	}

	/**
	 * The state: closed, open or half_open. Reads only.
	 *
	 * @param int|null $now Unix time.
	 * @return string
	 */
	public static function state( $now = null ) {
		$now   = self::now( $now );
		$state = self::read();
		if ( 0 === $state['open_until'] ) {
			return 'closed';
		}
		return $now < $state['open_until'] ? 'open' : 'half_open';
	}

	/**
	 * The time to use.
	 *
	 * @param int|null $now Unix time or null.
	 * @return int
	 */
	private static function now( $now ) {
		return null === $now ? time() : (int) $now;
	}

	/**
	 * The stored state, with every field.
	 *
	 * @param bool $fresh Read past this request's cache.
	 * @return array{failures:int[],open_until:int,trial_at:int,code:string}
	 */
	private static function read( $fresh = false ) {
		if ( wp_using_ext_object_cache() ) {
			$stored = wp_cache_get( self::OPTION, self::GROUP, $fresh );
		} else {
			// Fresh: other requests may have failed since this one read it, and their failures must add up.
			$stored = $fresh ? Options::fresh( self::OPTION, array() ) : get_option( self::OPTION, array() );
		}
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'failures'   => isset( $stored['failures'] ) && is_array( $stored['failures'] ) ? array_map( 'intval', $stored['failures'] ) : array(),
			'open_until' => isset( $stored['open_until'] ) ? (int) $stored['open_until'] : 0,
			'trial_at'   => isset( $stored['trial_at'] ) ? (int) $stored['trial_at'] : 0,
			'code'       => isset( $stored['code'] ) && is_string( $stored['code'] ) ? sanitize_key( $stored['code'] ) : '',
		);
	}

	/**
	 * Stores a state.
	 *
	 * @param array $state State.
	 */
	private static function write( array $state ) {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( self::OPTION, $state, self::GROUP, 10 * self::WINDOW );
			return;
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Back to closed with no failures and no code (a disconnect: a new connection starts afresh).
	 */
	public static function reset() {
		self::clear();
	}

	/**
	 * Back to closed with no failures: the row is kept, empty (it always exists while the plugin is active,
	 * Activation::add_rows(), so a fresh read never meets a notoptions mark).
	 */
	private static function clear() {
		self::$trial = 0;
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::OPTION, self::GROUP );
			return;
		}
		update_option( self::OPTION, array(), false );
	}
}
