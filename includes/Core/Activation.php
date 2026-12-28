<?php
/**
 * File: includes/Core/Activation.php
 * Version: 0.1.37
 * Description: Activation marks that the welcome screen is due; the next admin page load of someone who may use it
 *              goes there once (after activation, only on a page view, never after bulk activation, never in
 *              network admin, AJAX, cron or WP-CLI, so no form being saved is ever interrupted); a request that does
 *              not go there leaves the mark for one that does (the user who activated, or anyone after an activation
 *              by no user), and a bulk activation uses it up. Activation creates
 *              nothing else but the rows add_rows() keeps (the settings row among them, empty and not autoloaded):
 *              settings are defaults until saved.
 *              Deactivation cancels the queued index work (changes kept from an outage stay, and the activation that can
 *              catch up schedules their resend: Queue::resend_kept()) and the daily license check (group
 *              gorilla-search-licence: a deactivated plugin's hook has no callback); the next admin page after a
 *              reactivation schedules the check again (Licence::maintain()); with a hosted connection stored, the
 *              activation schedules it itself, and runs the daily repair once when a source has been built; while
 *              Action Scheduler is not running yet or the stored connection's keys do not decrypt, the catch-up stays
 *              owed (Licence::FLAG_REPAIR) for the upgrade step; a connection that will never read here (made on
 *              another address, or no host) owes nothing. Activation also adds the rows of the connection, the
 *              license stop, the index state and the other rows read fresh, empty, when missing (add_rows()).
 *              Deactivation deletes the heartbeat, the idle-seen time, the found-nothing rows, the weekly search count,
 *              the last refused search, the notes of what the search box cannot follow, the connect failure reasons, the admin bar's indexing flag and the note of a
 *              time without Action Scheduler (Upgrade::LIBRARY_LOST, which an activation that catches up deletes too);
 *              while the other edition is active and stays (as WordPress's list of plugins names it), it leaves the
 *              shared work and state alone.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

use GorillaSearch\Admin\Indexing;
use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Index\Tables;
use GorillaSearch\Core\Search\Breaker;
use GorillaSearch\Core\Search\FoundNothing;
use GorillaSearch\Core\Search\SearchCount;
use GorillaSearch\Core\Search\Search;

defined( 'ABSPATH' ) || exit;

/**
 * Activation and the one-time welcome redirect.
 */
final class Activation {

	const TRANSIENT = 'gorilla_search_welcome';

	/** The flag includes/editions.php sets when Pro replaces an older copy of Gorilla Search (written there by name; option or network option). */
	const REPLACED = 'gorilla_search_replaced';

	/** The Text Domains a copy of Gorilla Search declares: the free edition's and Pro's. */
	const TEXT_DOMAINS = array( 'gorilla-search', 'gorilla-search-pro' );

	/** What catch_up_state() answers: no connection, or one that will never read here, so nothing is owed. */
	const CATCH_UP_NONE = 'none';

	/** What catch_up_state() answers: owed, but Action Scheduler is not running or the connection's keys do not decrypt. */
	const CATCH_UP_WAIT = 'wait';

	/** What catch_up_state() answers: the catch-up can run in this request. */
	const CATCH_UP_READY = 'ready';

	/**
	 * The activation hook.
	 */
	public static function activate() {
		self::add_rows();
		SearchCount::start();
		// A Disconnect the service never confirmed, kept from before: sent again from now on (PendingRelease).
		PendingRelease::activated();
		set_transient( self::TRANSIENT, self::welcome_mark(), 60 );
		$state = self::catch_up_state();
		// The next admin page looks at the connection and the queue once, and records what it finds (the daily
		// license check scheduled, or none needed). A catch-up that cannot run now stays owed: the upgrade step runs it
		// on the first admin or cron request that can.
		update_option( Licence::FLAG, self::CATCH_UP_WAIT === $state ? Licence::FLAG_REPAIR : Licence::FLAG_LOOK, true );
		// A hosted store gets its daily check now (and a kept handover its retry), not only from an administrator's
		// page. An own server's license gets its daily activation check again the same way (deactivation removed the
		// license group): Licence::sync() handles both.
		if ( self::CATCH_UP_READY === $state ) {
			Tables::ensure();
			Licence::sync();
			// The daily repair comes back with it, and runs once now: while the plugin was off (deactivated, or deleted
			// with its data kept) no change reached the index. After a reinstall over kept data, the other sites of a
			// network catch up on their first request (Upgrade::maybe_run(), Licence::FLAG_REPAIR); after a plain
			// network reactivation they do not.
			// Only once a source finished a build: the first complete one schedules it otherwise.
			if ( Repair::built() ) {
				Repair::catch_up();
			}
			// Changes kept from an outage stay through a deactivation (its clean-up cancels their resend): it is
			// scheduled again, so Status never counts them as waiting for ever.
			Queue::resend_kept();
			// This catch-up covers a time without Action Scheduler too: its note goes, and what the other edition left
			// with no callback here with it (Upgrade::note_library()).
			if ( delete_option( Upgrade::LIBRARY_LOST ) ) {
				Upgrade::unschedule_unhooked();
			}
		}
	}

	/**
	 * Whether the catch-up after a time with the plugin off can run in this request: none is owed without a
	 * connection, nor for one that will never read here (made on another address, or without a host), so no request
	 * keeps reading and decrypting it; it waits while Action Scheduler is not running yet or the connection's keys do
	 * not decrypt (the site's salts changed); otherwise it is ready.
	 *
	 * @return string One of CATCH_UP_NONE, CATCH_UP_WAIT, CATCH_UP_READY.
	 */
	public static function catch_up_state() {
		$stored = get_option( Connection::OPTION, array() );
		if ( empty( $stored ) ) {
			return self::CATCH_UP_NONE;
		}
		if ( ! class_exists( 'ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return self::CATCH_UP_WAIT;
		}
		if ( null !== Connection::stored() ) {
			return self::CATCH_UP_READY;
		}
		return Connection::unreadable() ? self::CATCH_UP_WAIT : self::CATCH_UP_NONE;
	}

	/**
	 * The welcome mark's value: who activated ('u' and the user's ID; 'u0' when no user did, as WP-CLI does).
	 *
	 * @return string
	 */
	public static function welcome_mark() {
		return 'u' . get_current_user_id();
	}

	/**
	 * Adds each missing row of the options that must always exist while the plugin is active, with its empty value
	 * (none): the settings, the connection, the license stop, the index state, the problems
	 * list, the rebuild extras, the owed index deletions, the breaker and the kept license rows are not autoloaded (the
	 * rows read fresh, Core\Options::fresh(), and the cold ones); FailureRun's count is the one row autoloaded (read on every search,
	 * written only in a run of failures). With their rows present, a request never marks them missing, so a stale
	 * list of missing options written back by another request cannot hide a connect, a stop or an index state.
	 * Activation, the upgrade step and the daily self-repair call it (the last for rows a clean-up plugin deleted).
	 *
	 * Whether a row exists is asked of the table (one prepared read of the rows' names), not of get_option(): a row a
	 * stale mark hides would read as missing, and add_option() would write the empty value over it. A row that exists
	 * is never written; a missing one is added with INSERT IGNORE, so a row another request wrote in between keeps
	 * its value. A row this request still reads as missing afterwards is hidden by a stale mark: the cached list of
	 * missing options is dropped, so get_option() reads it again.
	 */
	public static function add_rows() {
		global $wpdb;
		$rows = array(
			// The settings: not autoloaded, so Settings::sanitize() can read the row as stored now; WordPress's
			// options.php keeps an existing row's autoload.
			Settings::OPTION        => array(),
			Connection::OPTION      => array(),
			Connection::STOP        => '',
			Indexer::OPTION         => array(),
			Queue::PROBLEMS         => array(),
			// Changes kept from an outage: read fresh, emptied, never deleted.
			Queue::DROPPED          => array(),
			Indexer::EXTRA          => array(),
			Indexer::DROP           => array(),
			Breaker::OPTION         => array(),
			FailureRun::OPTION      => '',
			LicenceKeys::KEPT       => '',
			// The license activation reason: emptied, never deleted.
			LicenceKeys::ACTIVATION => '',
			// A connect's lock against the pending releases' retry: read fresh, emptied, never deleted.
			PendingRelease::BUSY    => array(),
			// Whether an index is being built, for the admin bar item: '0' or '1', autoloaded, so every page reads it
			// with the autoloaded options and none asks the database for a missing row (Admin\Indexing::note_state()).
			Indexing::FLAG          => '0',
		);
		$names = array_keys( $rows );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- which rows exist, from the table itself: a row this request's cache marks missing may exist.
		$present = array_flip( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name IN (' . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ')', array_merge( array( $wpdb->options ), $names ) ) ) );
		$hidden  = new \stdClass();
		$stale   = false;
		foreach ( $rows as $name => $empty ) {
			if ( ! isset( $present[ $name ] ) ) {
				// INSERT IGNORE, not add_option(), whose upsert writes over the row: never overwrite a row another request
				// wrote in between (a connect saved during the upgrade step). No hook runs: the row is a record, not a save.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- never overwrite a row another request wrote in between; the row's own cache entry is deleted next.
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, maybe_serialize( $empty ), in_array( $name, array( FailureRun::OPTION, Indexing::FLAG ), true ) ? 'on' : 'off' ) );
				wp_cache_delete( $name, 'options' );
			}
			// The row exists now; when this request still reads it as missing, a stale mark hides it.
			$stale = $stale || get_option( $name, $hidden ) === $hidden;
		}
		if ( $stale ) {
			// WordPress's own cache entry of the names marked missing is dropped, never written back, so get_option()
			// reads these rows again.
			wp_cache_delete( 'notoptions', 'options' );
		}
		// Also for a row another request added meanwhile with autoload on; each row set once, never off and on again.
		$autoload_on                       = array_fill_keys( $names, false );
		$autoload_on[ FailureRun::OPTION ] = true;
		$autoload_on[ Indexing::FLAG ]     = true;
		wp_set_option_autoload_values( $autoload_on );
	}

	/**
	 * The deactivation hook: Gorilla Search's queued work is cancelled, so Action Scheduler (WooCommerce's, which
	 * stays) does not keep failing it. The index and the connection stay for a reactivation.
	 */
	public static function deactivate() {
		// The sentence that Pro replaced the free edition is not carried past Pro's deactivation.
		delete_option( self::REPLACED );
		delete_site_option( self::REPLACED );
		if ( self::other_edition_stays() ) {
			// The other edition runs next with the same queue, rows and counts: nothing shared is cancelled or cleared.
			// Unless it is deactivated in this same request (WordPress writes the active list after its loop, and the
			// other edition, standing aside, has no deactivation hook): checked again at the request's end.
			add_action( 'shutdown', array( __CLASS__, 'clean_up_if_alone' ) );
			return;
		}
		self::clean_up();
	}

	/**
	 * At the end of a request in which this edition was deactivated beside the other: when the other edition is no
	 * longer active either (both deactivated together), the clean-up runs after all. The active lists are read again
	 * past the cache.
	 */
	public static function clean_up_if_alone() {
		if ( ! self::other_edition_stays( self::active_now() ) ) {
			self::clean_up();
		}
	}

	/**
	 * The active plugins of this site and the network as stored now: their cache entries are dropped first (the
	 * options' autoloaded set holds the site's list, the network options' group the network's), so get_option() and
	 * get_site_option() read the database again.
	 *
	 * @return string[]
	 */
	private static function active_now() {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'active_plugins', 'options' );
		$active = array_values( (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':active_sitewide_plugins', 'site-options' );
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return $active;
	}

	/**
	 * What deactivation clears when no other edition carries on.
	 */
	private static function clean_up() {
		// A Disconnect the service never confirmed is sent once more now, and its cron event goes with the plugin.
		PendingRelease::deactivated();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'gorilla-search' );
			as_unschedule_all_actions( '', array(), Licence::GROUP );
			// Pro's Statistics tab's daily job (its group by name: the free edition has no such class); its days stay
			// (kept 12 months), and the Statistics tab schedules the job again.
			as_unschedule_all_actions( '', array(), 'gorilla-search-statistics' );
		}
		// The flag says no check is scheduled now, so the next admin page looks and schedules it again when hosted.
		delete_option( Licence::FLAG );
		// A reactivation catches up itself: no note of a time without Action Scheduler is carried past it.
		delete_option( Upgrade::LIBRARY_LOST );
		// Background health starts afresh after a reactivation: no old heartbeat, and the idle grace hour again.
		delete_option( Queue::HEARTBEAT );
		delete_transient( Page::BACKGROUND_FINE );
		delete_option( Queue::IDLE_SEEN );
		// No index is built while the plugin is off: the admin bar's flag goes (add_rows() adds it back, '0').
		delete_option( Indexing::FLAG );
		// Nothing trims the found-nothing phrases while the plugin is off: the rows, counters and action go.
		FoundNothing::forget();
		// The weekly count, its counters and its since date: activation notes the date again.
		SearchCount::clear();
		// The last refused search is not carried past a deactivation (an autoloaded row).
		delete_option( Search::LAST_REFUSAL );
		delete_option( Search::LAST_PRODUCT_REFUSAL );
		delete_option( Search::CONTENT_EXCLUDED );
		delete_option( Search::PRODUCTS_LIMITED );
		// The failed connects' reasons, for support, and the status check's waits (the plain retry wait and the service's
		// own) are not carried past a deactivation.
		ControlPlane::forget_failure();
		delete_transient( Licence::WAIT );
		delete_transient( Licence::SERVICE_WAIT );
		// The run of failures and the early call's hour start afresh after a reactivation;
		// the row stays, emptied (add_rows()).
		Connection::new_run();
	}

	/**
	 * Whether the other edition is active on this site (or the network) and installed, in any folder, so it stays when
	 * this one is deactivated (Pro deactivated while the free edition is still active). An active plugin named as the
	 * other edition's main file counts when WordPress's list of plugins gives it either edition's Text Domain, as
	 * uninstall.php finds the other edition.
	 *
	 * @param string[]|null $active The active plugins to look in; null reads this site's and the network's lists.
	 * @return bool
	 */
	private static function other_edition_stays( $active = null ) {
		$main = Edition::other_main();
		$own  = plugin_basename( GORILLA_SEARCH_FILE );
		if ( null === $active ) {
			$active = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
		}
		$named = array();
		foreach ( $active as $plugin ) {
			$plugin = (string) $plugin;
			if ( $own !== $plugin && '.' !== dirname( $plugin ) && basename( $plugin ) === $main ) {
				$named[] = $plugin;
			}
		}
		if ( array() === $named ) {
			return false;
		}
		gorilla_search_admin_api( 'plugin' );
		$installed = get_plugins();
		foreach ( $named as $plugin ) {
			if ( isset( $installed[ $plugin ]['TextDomain'] ) && in_array( $installed[ $plugin ]['TextDomain'], self::TEXT_DOMAINS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where to send the user after activation, or null. The mark is used up only by the redirect itself, or by a bulk
	 * activation, which never redirects; any other request (a POST, the network admin, a user who may not use the
	 * page, another user than the one who activated) leaves it for the next admin page of someone who may.
	 *
	 * @return string|null
	 */
	public static function welcome_redirect_url() {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! get_transient( self::TRANSIENT ) ) {
			return null;
		}
		if ( Request::has_query( 'activate-multi' ) ) {
			delete_transient( self::TRANSIENT );
			return null;
		}
		// The user who activated, when one did (a mark of 1 is an earlier version's: anyone).
		$mark = (string) get_transient( self::TRANSIENT );
		$for  = 0 === strpos( $mark, 'u' ) ? (int) substr( $mark, 1 ) : 0;
		if ( ! Request::is_get() || is_network_admin() || ! current_user_can( Page::capability() ) || ( 0 !== $for && get_current_user_id() !== $for ) ) {
			return null;
		}
		delete_transient( self::TRANSIENT );
		return Page::url();
	}

	/**
	 * Redirects to the welcome screen when due (admin_init).
	 */
	public static function maybe_redirect() {
		$url = self::welcome_redirect_url();
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
}
