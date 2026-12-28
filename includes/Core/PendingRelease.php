<?php
/**
 * File: includes/Core/PendingRelease.php
 * Version: 0.1.8
 * Description: Disconnects the Gorilla Search service did not confirm (no answer, an error page, a gateway that lost
 *              the answer, a wait) are not forgotten: each store's token and licence key are kept, sealed with the
 *              store, its address, this site's address, its plan and its time (Crypto), until the service confirms the
 *              release or refuses it for good. A list of at most MAX, oldest first, each kept KEEP_FOR from its own
 *              time; one dropped unsent (past MAX, its time, another address, unreadable, a deactivation) is a Status
 *              problem. They are sent again by cron (HOOK) and, once due, on an admin page load (maintain()), every
 *              EVERY seconds at first, doubled by every round that leaves one unconfirmed up to LONGEST, never sooner
 *              than the service asked. A connect that sends a kept store's token sends its key as the previous one
 *              (ControlPlane::connect()). A copy of the site never reads or sends them. Never a key or token in clear
 *              in the row, a log or a page. Only the time of the next try (DUE) is autoloaded. While a connect sends a
 *              store's token it holds a short lock on that store (BUSY, connecting()); a round never gives back the store
 *              a live lock names, and reads the lock and the stored connection again just before each release it sends.
 *              A release the stored connection makes moot (moot()) is never sent; a lock lasting past BUSY_FOR is none.
 *              A store this site never used (a new store given back, keep()'s $unused, sealed with the row) is
 *              moot only when it is stored again, never by the same license on this address: the service gives back no
 *              activation while another store of the license on the site is in use, and such a store would otherwise
 *              hold its place until the service lapses it (8 days). Before a connect (before_connect()) the
 *              releases go newest first, within one TIMEOUT.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Index\Queue;

/**
 * The releases of disconnected stores, kept until the service confirms them.
 */
final class PendingRelease {

	/** The list, oldest first: each the sealed key and token, the store, its address, this site's, the plan and since; not autoloaded. */
	const OPTION = 'gorilla_search_release_pending';

	/** The time of the next try, alone and autoloaded: read on admin page loads, it holds nothing secret. */
	const DUE = 'gorilla_search_release_due';

	/** The wait before the try after next, in seconds (EVERY when absent); not autoloaded. */
	const WAIT = 'gorilla_search_release_wait';

	/**
	 * The store a connect is sending the token of now, and until when (connecting()); not autoloaded. Read fresh, so
	 * the row always exists (Activation::add_rows()) and is emptied, never deleted.
	 */
	const BUSY = 'gorilla_search_connect_busy';

	/** Seconds a connect's lock lives at most: the connect's own time allowance (Connect::handle_hosted()). */
	const BUSY_FOR = 90;

	/** The cron hook that sends them again. */
	const HOOK = 'gorilla_search_release_retry';

	/** Seconds between two tries at first. */
	const EVERY = 15 * MINUTE_IN_SECONDS;

	/** The longest wait between two tries, the service's own included. */
	const LONGEST = DAY_IN_SECONDS;

	/** How long each is kept at most: the service ends a silent store by itself well before. */
	const KEEP_FOR = 30 * DAY_IN_SECONDS;

	/** How many are kept at most; past it the oldest goes, with a problem for Status. */
	const MAX = 10;

	/** Seconds one try waits for the service. */
	const TIMEOUT = 5;

	/** Seconds a round may take while someone waits (an admin page, a deactivation); cron sends them all. */
	const ROUND = 2 * self::TIMEOUT;

	/** The problems list's source and error for a release dropped unsent. */
	const PROBLEM_SOURCE = 'release';
	const DROPPED        = 'release_dropped';

	/** Why a release of another store under the same license on this site address is dropped (a problem for Status). */
	const SAME_LICENCE = 'the same license was connected again on this site address';

	/** The answers that leave a release unconfirmed: no answer, an error page or a wait (busy), the address refused now. */
	const UNCONFIRMED = array( 'busy', 'unsafe_host' );

	/**
	 * Keeps the release of a hosted connection whose Disconnect the service did not confirm, and schedules its retry
	 * (never sooner than a try already due later). A store already kept is replaced by this one; entries no longer
	 * readable here go, and past MAX the oldest goes, each with a problem (its store and address only).
	 *
	 * A store this site never used ($unused: a new store whose keys failed their test or that was not saved) is sealed
	 * with that mark: the same license connected again on this address does not make its release moot (moot()).
	 *
	 * @param array $connection The hosted connection just disconnected.
	 * @param bool  $unused     Whether it is a new store this site never used (never stored here).
	 * @return bool Whether it is kept (false: no token, no key, or nothing could be sealed).
	 */
	public static function keep( array $connection, $unused = false ) {
		$token   = isset( $connection['store_token'] ) ? (string) $connection['store_token'] : '';
		$licence = isset( $connection['licence_key'] ) ? trim( (string) $connection['licence_key'] ) : '';
		$store   = isset( $connection['store_id'] ) ? (string) $connection['store_id'] : '';
		if ( ! Connection::is_token( $token ) || '' === $licence || '' === $store ) {
			return false;
		}
		$site   = isset( $connection['site_url'] ) && is_string( $connection['site_url'] ) && '' !== $connection['site_url'] ? $connection['site_url'] : Connection::home();
		$home   = self::bare( Connection::home() );
		$plan   = isset( $connection['limits']['plan'] ) && is_scalar( $connection['limits']['plan'] ) ? mb_substr( (string) $connection['limits']['plan'], 0, 40 ) : '';
		$since  = time();
		$unused = true === $unused;
		$sealed = Crypto::encrypt(
			(string) wp_json_encode(
				array(
					'licence_key' => $licence,
					'store_token' => $token,
				)
			),
			self::context( $store, $site, $home, $plan, $since, $unused )
		);
		if ( null === $sealed ) {
			return false;
		}
		$rows = array();
		foreach ( self::rows() as $row ) {
			if ( hash_equals( $row['store_id'], $store ) ) {
				// The same store again: this release replaces it.
				continue;
			}
			if ( null === self::open( $row ) ) {
				self::dropped( $row, self::why( $row ) );
				continue;
			}
			$rows[] = $row;
		}
		$row = array(
			'sealed'   => $sealed,
			'store_id' => $store,
			'site_url' => $site,
			'home'     => $home,
			'plan'     => $plan,
			'since'    => $since,
		);
		if ( $unused ) {
			// Beside the sealed part, and sealed with it: a mark written on another row stops that row from opening.
			$row['unused'] = true;
		}
		$rows[] = $row;
		$over   = count( $rows ) - self::MAX;
		for ( $i = 0; $i < $over; $i++ ) {
			// The service may still count that site under its key: Status says so.
			self::dropped( array_shift( $rows ), sprintf( 'more than %d were waiting', self::MAX ) );
		}
		self::save( $rows );
		$at = max( (int) get_option( self::DUE, 0 ), time() + self::EVERY );
		update_option( self::DUE, $at, true );
		self::schedule( $at );
		return true;
	}

	/**
	 * Every kept release still readable here, oldest first, each as a hosted connection (source, licence_key,
	 * store_token, store_id, site_url, limits): none past KEEP_FOR, made on another address (a copy of the site),
	 * changed since it was sealed, or no longer readable.
	 *
	 * @return array<int,array{source:string,licence_key:string,store_token:string,store_id:string,site_url:string,limits:array}>
	 */
	public static function all() {
		$out = array();
		foreach ( self::rows() as $row ) {
			$entry = self::open( $row );
			if ( null !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * The newest kept release (all()'s last), or null: the store this site was on last.
	 *
	 * @return array{source:string,licence_key:string,store_token:string,store_id:string,site_url:string,limits:array}|null
	 */
	public static function get() {
		$all = self::all();
		return array() === $all ? null : $all[ count( $all ) - 1 ];
	}

	/**
	 * The kept release whose store token this is, or null.
	 *
	 * @param string $token A store token.
	 * @return array{source:string,licence_key:string,store_token:string,store_id:string,site_url:string,limits:array}|null
	 */
	public static function with_token( $token ) {
		if ( ! Connection::is_token( $token ) ) {
			return null;
		}
		foreach ( self::all() as $entry ) {
			if ( hash_equals( $entry['store_token'], (string) $token ) ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Forgets every kept release, their wait and their retry.
	 */
	public static function forget() {
		foreach ( array( self::OPTION, self::DUE, self::WAIT ) as $name ) {
			if ( false !== get_option( $name, false ) ) {
				delete_option( $name );
			}
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Before a connect sends a store's token (a kept store's, so the service keeps it): no round gives that store back
	 * until the connect is done (done()) or BUSY_FOR has passed (a request that died).
	 *
	 * @param string $store The store id the connect sends.
	 */
	public static function connecting( $store ) {
		if ( '' === (string) $store ) {
			return;
		}
		update_option(
			self::BUSY,
			array(
				'store_id' => (string) $store,
				'until'    => time() + self::BUSY_FOR,
			),
			false
		);
	}

	/**
	 * The connect is done (saved or refused): its lock goes, only while it still names this store.
	 *
	 * @param string $store The store id connecting() was given.
	 */
	public static function connect_done( $store ) {
		$lock = Options::fresh( self::BUSY, false );
		if ( is_array( $lock ) && isset( $lock['store_id'] ) && is_string( $lock['store_id'] ) && hash_equals( $lock['store_id'], (string) $store ) ) {
			update_option( self::BUSY, array(), false );
		}
	}

	/**
	 * Whether a connection just saved makes a release moot: a hosted one on the same store (in use again), or with
	 * the same licence on the same site address (the licence is this site's again there, and a release with it could
	 * give that back). A store this site never used (the release's 'unused', open()) is moot only by the first: the
	 * service gives back no activation while another store of the licence on the site is in use (the new one counts
	 * from its connect), and nothing else would give that store back before the service lapses it.
	 *
	 * @param array $release    A release (a hosted connection: store_id, licence_key, site_url).
	 * @param array $connection The connection saved.
	 * @return bool
	 */
	public static function moot( array $release, array $connection ) {
		if ( ! isset( $connection['source'], $connection['store_id'], $release['store_id'] ) || 'hosted' !== $connection['source'] ) {
			return false;
		}
		if ( hash_equals( (string) $release['store_id'], (string) $connection['store_id'] ) ) {
			return true;
		}
		if ( ! empty( $release['unused'] ) ) {
			return false;
		}
		$licence = isset( $connection['licence_key'] ) ? (string) $connection['licence_key'] : '';
		$kept    = isset( $release['licence_key'] ) ? (string) $release['licence_key'] : '';
		return '' !== $licence && '' !== $kept && LicenceKeys::same_licence( $kept, $licence ) && self::bare( self::site( $release ) ) === self::bare( self::site( $connection ) );
	}

	/**
	 * Records a give-back not confirmed and not kept because the connection saved makes it moot with another store (the
	 * same license on this site address): a problem for Status, as every drop (the service may still count that store).
	 *
	 * @param array $release    The release (a hosted connection: store_id, site_url).
	 * @param array $connection The connection saved.
	 */
	public static function dropped_moot( array $release, array $connection ) {
		if ( ! isset( $release['store_id'], $connection['store_id'] ) || hash_equals( (string) $release['store_id'], (string) $connection['store_id'] ) ) {
			return;
		}
		self::dropped(
			array(
				'store_id' => (string) $release['store_id'],
				'site_url' => self::site( $release ),
			),
			self::SAME_LICENCE
		);
	}

	/**
	 * Whether a Disconnect's answer settles the release: the service confirmed it (ControlPlane::disconnect() is ok
	 * only on the contract's answer), or refused it for good (any of its 4xx answers but a wait: the store or the
	 * licence unknown or ended there, a block; no service set). Only no answer, an error page, a wait or the address
	 * refused now leave it to be sent again.
	 *
	 * @param array $answer ControlPlane::disconnect()'s answer.
	 * @return bool
	 */
	public static function settles( array $answer ) {
		return ! empty( $answer['ok'] ) || ! in_array( isset( $answer['error'] ) ? (string) $answer['error'] : '', self::UNCONFIRMED, true );
	}

	/**
	 * Sends every kept release now (the cron hook, scheduled for the time of the next try): those the answer settles
	 * are forgotten, the rest tried again later. Entries no longer readable here (past their time, a copy of the
	 * site) go without being sent, each a problem, and so does one whose store is the stored connection's again (a
	 * connect on it since it was kept), without one: that store is in use, and is never given back.
	 */
	public static function retry() {
		self::round( self::MAX * self::TIMEOUT );
	}


	/**
	 * On an admin page load (admin_init) of someone who may use the plugin's page: sends the kept releases once they
	 * are due, for at most ROUND seconds. Never in AJAX or on admin-post.php, where a form (a connect) is handled
	 * after admin_init and must not wait for the service or find its store already given back.
	 */
	public static function maintain() {
		global $pagenow;
		if ( wp_doing_ajax() || 'admin-post.php' === $pagenow || ! current_user_can( Page::capability() ) || ! self::due() ) {
			return;
		}
		self::round( self::ROUND );
	}

	/**
	 * At the plugin's deactivation: the kept releases are sent once more now, since nothing runs while the plugin is
	 * off; those still unconfirmed are dropped, each a problem for Status (no sealed key is left behind), and their
	 * cron event goes (it would fire with no handler).
	 */
	public static function deactivated() {
		if ( false !== get_option( self::OPTION, false ) ) {
			self::round( self::ROUND );
			self::abandon( true );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Drops every kept release after the final round (a deactivation, an uninstall that keeps the data).
	 *
	 * @param bool $record Whether each is a problem for Status (not on uninstall, which loads no index code).
	 */
	public static function abandon( $record ) {
		if ( $record ) {
			foreach ( self::rows() as $row ) {
				self::dropped( $row, 'not confirmed before the plugin was deactivated' );
			}
		}
		self::forget();
	}

	/**
	 * At the plugin's activation: releases still kept (from an earlier version) are scheduled again and due at once,
	 * so the next admin page load or cron run sends them.
	 */
	public static function activated() {
		if ( false === get_option( self::OPTION, false ) ) {
			return;
		}
		update_option( self::DUE, time(), true );
		self::schedule( time() );
	}

	/**
	 * After a connection is saved: a hosted connection on a kept store makes that release moot (the store is in use
	 * again, under its new key or the same one), and so does one with the same licence on this site address (the
	 * licence is this site's again there, and a release with it could give that back); both are forgotten unsent, the
	 * second a problem for Status as every other drop (its store may still be counted). The others are sent once due.
	 *
	 * @param array $connection The connection just saved.
	 */
	public static function after_connect( array $connection ) {
		if ( false === get_option( self::OPTION, false ) ) {
			return;
		}
		if ( isset( $connection['source'], $connection['store_id'] ) && 'hosted' === $connection['source'] ) {
			$store   = (string) $connection['store_id'];
			$licence = isset( $connection['licence_key'] ) ? (string) $connection['licence_key'] : '';
			$rows    = array();
			foreach ( self::rows() as $row ) {
				if ( hash_equals( $row['store_id'], $store ) ) {
					// The store in use again: nothing to give back.
					continue;
				}
				$entry = '' === $licence ? null : self::open( $row );
				if ( null !== $entry && self::moot( $entry, $connection ) ) {
					// Another store under the same licence on this address: never sent, and Status says so.
					self::dropped( $row, self::SAME_LICENCE );
					continue;
				}
				$rows[] = $row;
			}
			self::save( $rows );
		}
		if ( self::due() ) {
			self::round( self::ROUND );
		}
	}

	/**
	 * Whether the next try is due.
	 *
	 * @return bool
	 */
	private static function due() {
		$due = get_option( self::DUE, false );
		return false !== $due && (int) $due <= time();
	}

	/**
	 * Sends the kept releases, oldest first, for at most $seconds (one try waits TIMEOUT at most): the settled ones
	 * are forgotten, the others (and any not reached) tried again later. The next try is written before any is sent,
	 * so two page loads at once send them once; a round that leaves one unconfirmed doubles the wait (at most
	 * LONGEST), and the next try is never sooner than the service asked (its Retry-After, bounded); a round the
	 * service answers resets it. A store a connect is sending the token of now (a live BUSY lock) is not sent and
	 * stays for the next try; just before each one is sent the lock and the stored connection are read again, so a
	 * connect that began meanwhile keeps its store, and one that stored it meanwhile makes it moot (forgotten unsent).
	 * A release the stored connection makes moot (moot()) is never sent, in the first pass or just before sending: its
	 * own store is forgotten silently, another store under the same license on this address with a problem (sending it
	 * could give back the live connection's activation). With $newest, the newest is sent first.
	 *
	 * @param int  $seconds How long the round may take.
	 * @param bool $newest  Newest first (before a connect); otherwise oldest first.
	 */
	private static function round( $seconds, $newest = false ) {
		$stored = Connection::fresh();
		$busy   = self::busy();
		$send   = array();
		$rows   = array();
		foreach ( self::rows() as $row ) {
			$entry = self::open( $row );
			if ( null === $entry ) {
				self::dropped( $row, self::why( $row ) );
				continue;
			}
			if ( self::moot_now( $entry, $stored ) ) {
				continue;
			}
			$rows[] = $row;
			if ( '' !== $busy && hash_equals( $busy, $entry['store_id'] ) ) {
				// A connect is sending this store's token now: kept, and tried again later.
				continue;
			}
			$send[] = $entry;
		}
		if ( array() === $rows ) {
			self::forget();
			return;
		}
		self::save( $rows );
		if ( $newest ) {
			$send = array_reverse( $send );
		}
		$wait = self::wait();
		update_option( self::DUE, time() + $wait, true );
		$until   = microtime( true ) + $seconds;
		$settled = array();
		$failed  = false;
		$asked   = 0;
		foreach ( $send as $entry ) {
			$timeout = (int) min( self::TIMEOUT, floor( $until - microtime( true ) ) );
			if ( $timeout < 1 ) {
				break;
			}
			// Read again just before sending (an earlier release may have waited): a connect that began on this store
			// keeps it, and one that stored it (or the same license on this address) makes this release moot.
			if ( self::moot_now( $entry, Connection::fresh() ) ) {
				$settled[] = $entry['store_id'];
				continue;
			}
			$busy = self::busy();
			if ( '' !== $busy && hash_equals( $busy, $entry['store_id'] ) ) {
				continue;
			}
			$answer = ControlPlane::disconnect( $entry, $timeout );
			if ( self::settles( $answer ) ) {
				$settled[] = $entry['store_id'];
				continue;
			}
			$failed = true;
			$asked  = max( $asked, isset( $answer['retry_after'] ) ? (int) $answer['retry_after'] : 0 );
		}
		// Read again: a release kept meanwhile (a connect's give-back in this request) stays.
		$left = array();
		foreach ( self::rows() as $row ) {
			if ( ! in_array( $row['store_id'], $settled, true ) ) {
				$left[] = $row;
			}
		}
		if ( array() === $left ) {
			self::forget();
			return;
		}
		self::save( $left );
		if ( $failed ) {
			update_option( self::DUE, time() + max( $wait, min( self::LONGEST, $asked ) ), true );
			update_option( self::WAIT, min( self::LONGEST, 2 * $wait ), false );
		} elseif ( array() !== $settled ) {
			// The service answers again: the ones not reached are tried at the first pace.
			update_option( self::DUE, time() + self::EVERY, true );
			delete_option( self::WAIT );
		}
		self::schedule( (int) get_option( self::DUE, time() + self::EVERY ) );
	}

	/**
	 * The store a connect holds a live lock on now (connecting()), or ''.
	 *
	 * @return string
	 */
	private static function busy() {
		$lock = Options::fresh( self::BUSY, false );
		if ( ! is_array( $lock ) || ! isset( $lock['store_id'], $lock['until'] ) || ! is_string( $lock['store_id'] ) ) {
			return '';
		}
		// Past its time, or later than any connect sets it (a corrupted row): no lock.
		$until = (int) $lock['until'];
		if ( $until <= time() || $until > time() + self::BUSY_FOR ) {
			return '';
		}
		return $lock['store_id'];
	}

	/**
	 * Whether a connection stored makes this release moot (moot()): then it is never sent. Its own store (in use again)
	 * goes silently; another store under the same license on this address goes with a problem for Status.
	 *
	 * @param array      $entry  A release (open()'s answer).
	 * @param array|null $stored The connection stored, or null.
	 * @return bool
	 */
	private static function moot_now( array $entry, $stored ) {
		if ( ! is_array( $stored ) || ! self::moot( $entry, $stored ) ) {
			return false;
		}
		if ( ! hash_equals( $entry['store_id'], (string) $stored['store_id'] ) ) {
			self::dropped( $entry, self::SAME_LICENCE );
		}
		return true;
	}

	/**
	 * The address the service knows a connection's store by: its site_url, else this site's.
	 *
	 * @param array $connection A connection or release.
	 * @return string
	 */
	private static function site( array $connection ) {
		return isset( $connection['site_url'] ) && is_string( $connection['site_url'] ) && '' !== $connection['site_url'] ? $connection['site_url'] : Connection::home();
	}

	/**
	 * The wait before the next try: WAIT, between EVERY and LONGEST.
	 *
	 * @return int
	 */
	private static function wait() {
		return (int) max( self::EVERY, min( self::LONGEST, (int) get_option( self::WAIT, self::EVERY ) ) );
	}

	/**
	 * Records a release dropped unsent: the service may still count that site under its key, so Status says so, with
	 * the store and address for support (never the key or the token).
	 *
	 * @param array{store_id:string,site_url:string} $row A rows() row.
	 * @param string                                 $why Why, in plain words.
	 */
	private static function dropped( array $row, $why ) {
		Queue::problem_again( self::PROBLEM_SOURCE, self::DROPPED, sprintf( 'Release of store %1$s (%2$s) dropped unconfirmed: %3$s.', $row['store_id'], $row['site_url'], $why ) );
	}

	/**
	 * Why a row does not open here, in plain words for a problem.
	 *
	 * @param array{home:string,since:int} $row A rows() row.
	 * @return string
	 */
	private static function why( array $row ) {
		$age = time() - $row['since'];
		if ( $age < 0 || $age > self::KEEP_FOR ) {
			return 'kept past its time';
		}
		if ( self::bare( Connection::home() ) !== $row['home'] ) {
			return 'made on another site address';
		}
		return 'no longer readable here';
	}

	/**
	 * The list as stored, oldest first, each row of the right shape (a single row counts as a list of one).
	 *
	 * @return array<int,array{sealed:string,store_id:string,site_url:string,home:string,plan:string,since:int,unused:bool}>
	 */
	private static function rows() {
		$list = get_option( self::OPTION, false );
		if ( ! is_array( $list ) ) {
			return array();
		}
		if ( isset( $list['sealed'] ) ) {
			$list = array( $list );
		}
		$out = array();
		foreach ( $list as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['sealed'], $row['store_id'], $row['site_url'], $row['home'], $row['since'] ) ) {
				continue;
			}
			if ( ! is_string( $row['sealed'] ) || ! is_string( $row['store_id'] ) || ! is_string( $row['site_url'] ) || ! is_string( $row['home'] ) ) {
				continue;
			}
			$out[] = array(
				'sealed'   => $row['sealed'],
				'store_id' => $row['store_id'],
				'site_url' => $row['site_url'],
				'home'     => $row['home'],
				'plan'     => isset( $row['plan'] ) && is_string( $row['plan'] ) ? $row['plan'] : '',
				'since'    => (int) $row['since'],
				'unused'   => isset( $row['unused'] ) && true === $row['unused'],
			);
		}
		return $out;
	}

	/**
	 * One row as a hosted connection, or null: past KEEP_FOR, made on another address, or not opening with its own
	 * fields (changed since it was sealed, sealed by an earlier version without its plan and time, or no longer
	 * readable). A store never used here carries 'unused' (moot()).
	 *
	 * @param array{sealed:string,store_id:string,site_url:string,home:string,plan:string,since:int,unused:bool} $row A rows() row.
	 * @return array{source:string,licence_key:string,store_token:string,store_id:string,site_url:string,limits:array,unused?:bool}|null
	 */
	private static function open( array $row ) {
		$age = time() - $row['since'];
		if ( $age < 0 || $age > self::KEEP_FOR || self::bare( Connection::home() ) !== $row['home'] ) {
			return null;
		}
		$plain = Crypto::decrypt( $row['sealed'], self::context( $row['store_id'], $row['site_url'], $row['home'], $row['plan'], $row['since'], $row['unused'] ) );
		$kept  = null === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $kept ) || ! isset( $kept['licence_key'], $kept['store_token'] ) || ! is_string( $kept['licence_key'] ) || ! Connection::is_token( $kept['store_token'] ) ) {
			return null;
		}
		$entry = array(
			'source'      => 'hosted',
			'licence_key' => $kept['licence_key'],
			'store_token' => $kept['store_token'],
			'store_id'    => $row['store_id'],
			'site_url'    => $row['site_url'],
			'limits'      => '' !== $row['plan'] ? array( 'plan' => $row['plan'] ) : array(),
		);
		if ( $row['unused'] ) {
			$entry['unused'] = true;
		}
		return $entry;
	}

	/**
	 * Saves the list (never autoloaded: the sealed keys and tokens stay out of the autoloaded set and an object
	 * cache's copy of it), or forgets it when empty.
	 *
	 * @param array $rows Rows, oldest first.
	 */
	private static function save( array $rows ) {
		if ( array() === $rows ) {
			self::forget();
			return;
		}
		update_option( self::OPTION, array_values( $rows ), false );
	}

	/**
	 * Schedules the next try at $at, once (WP-Cron; a site with cron off sends them on an admin page load instead).
	 *
	 * @param int $at The time of the next try.
	 */
	private static function schedule( $at ) {
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next && (int) $next === (int) $at ) {
			return;
		}
		if ( false !== $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		wp_schedule_single_event( (int) $at, self::HOOK );
	}

	/**
	 * The context a key and token are sealed with: the store, the address the service knows it by, this site's
	 * address, the plan and the time it was kept, so the row opens for nothing else and none of them can be changed
	 * in the row. A store never used here adds its mark, so a row sealed without it (1.0.0's included) opens as before
	 * and the mark cannot be written on it.
	 *
	 * @param string $store  The store id.
	 * @param string $site   The store's site_url.
	 * @param string $home   This site's address, bare().
	 * @param string $plan   The plan the store was on ('' for none named).
	 * @param int    $since  When it was kept.
	 * @param bool   $unused Whether the store was never used here.
	 * @return string
	 */
	private static function context( $store, $site, $home, $plan, $since, $unused = false ) {
		$fields = array( (string) $store, (string) $site, (string) $home, (string) $plan, (int) $since );
		if ( $unused ) {
			$fields[] = 'unused';
		}
		return 'release_pending|2|' . wp_json_encode( $fields );
	}

	/**
	 * An address without its scheme, trailing slash or letter case (as Connection compares a copy's).
	 *
	 * @param string $url The address.
	 * @return string
	 */
	private static function bare( $url ) {
		return strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', trim( (string) $url ) ) ) );
	}
}
