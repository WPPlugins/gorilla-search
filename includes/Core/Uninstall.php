<?php
/**
 * File: includes/Core/Uninstall.php
 * Version: 0.1.40
 * Description: With "Delete all data" on, removes what the plugin stored: a hosted connection is released first, and
 *              an own server's connection through the hook gorilla_search_uninstall_release (a module gives its
 *              license activation back; the hook is given the license's fingerprint, never the license) and its search key (within one time budget, best effort), then the option
 *              gorilla_search and every option and transient whose name starts with gorilla_search_ (the earlier
 *              version's included) on every site of a network, and the network options any version ever wrote
 *              (NETWORK_OPTIONS, by name); the earlier version's scheduled jobs and its table
 *              {prefix}gorilla_search_index; this version's pending Action Scheduler actions (its groups) and lock
 *              rows; every user's plan-notice mark; on each site that deletes its data, every user's mark that the
 *              first-live notice is hidden there (a user option of that site). Nothing else: a site's names are
 *              matched with an escaped LIKE through $wpdb->prepare() (some carry a hash or a user ID, so no list can
 *              name them), then deleted through the options API so caches stay right. The search index on the
 *              Typesense server is not touched.
 *              A release still pending from a Disconnect the service did not confirm (PendingRelease) is sent once
 *              too, within the same budget, whatever the switch says; then it is dropped and its retry unscheduled.
 *              With it off, the default, the data stays and only what may not run without the plugin's code goes (the
 *              scheduled actions, the earlier version's cron hooks, our lock rows), with what a deactivation clears,
 *              so a reinstall carries on where it left off, except the words searched: Pro's Statistics row, its stamp and its Ignore list
 *              go whatever the switch says, so no visitor's words outlive the plugin; the week's counts and the
 *              automated searches' daily count (Search\Automated) go with them. On a network each site decides by
 *              its own setting. The rows of features this version no longer has go on every site whatever the switch
 *              says (Upgrade::remove_older_rows()).
 *              The rows of Pro's reports (the queue, the answer and the setup step's mark) and their cron event go on
 *              every site whatever the switch says (unschedule()), in both editions and by their written-out names:
 *              a site that used Pro and then deletes the free edition last must not keep them. This runs only past
 *              uninstall.php's guard, so never while the other edition is still installed.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Uninstall cleanup.
 */
final class Uninstall {

	/** Seconds all the releases of hosted stores may take together (a large network must not time out). */
	const RELEASE_BUDGET = 15;

	/** Seconds one release may take. */
	const RELEASE_TIMEOUT = 5;

	/**
	 * Every network option a version of the plugin wrote or may have written, by name, since the first version: the
	 * settings row's name, the earlier version's license, its status and its settings rows, the sentence that Pro
	 * replaced the free edition and Pro's mark (includes/editions.php). A network option the code adds goes here too
	 * (a unit test compares this list with the code); network transients are none.
	 */
	const NETWORK_OPTIONS = array(
		'gorilla_search',
		LicenceKeys::EARLIER_OPTION,
		LicenceKeys::EARLIER_STATUS,
		'gorilla_search_settings',
		'gorilla_search_typesense_settings',
		'gorilla_search_search_settings',
		'gorilla_search_woocommerce_settings',
		'gorilla_search_preset_migrated',
		'gorilla_search_replaced',
		'gorilla_search_pro_seen',
	);

	/**
	 * When the releases must end (microtime).
	 *
	 * @var float
	 */
	private static $release_until = 0.0;

	/**
	 * Cleans every site.
	 */
	public static function run() {
		self::$release_until = microtime( true ) + self::RELEASE_BUDGET;
		$kept                = false;
		$chose               = false;
		if ( is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				Upgrade::remove_older_rows();
				$chose = self::delete_data() || $chose;
				$kept  = ! self::clean_site() || $kept;
				restore_current_blog();
			}
			// The network's own rows go when no site kept its data; the earlier version's licence, read network-wide,
			// only when some site also chose "Delete all data".
			if ( ! $kept ) {
				self::clean_network( $chose ? array() : array( 'gorilla_search_edd_license_key' ) );
			}
		} else {
			Upgrade::remove_older_rows();
			$kept = ! self::clean_site();
		}
		if ( ! $kept ) {
			// Written out (Admin\Page::PLAN_NOTICE_HIDDEN): uninstall.php loads only the classes it needs.
			delete_metadata( 'user', 0, 'gorilla_search_plan_notice_hidden', '', true );
		}
		// The one-time sentence that Pro replaced the free edition is never kept for a reinstall, whatever the switch
		// says: the network's flag here (the option on a single site), each site's in clear_like_deactivation().
		// Written out (Activation::REPLACED): uninstall.php loads only the classes it needs. Pro's mark for the free
		// edition (includes/editions.php) goes at the network's level here too, each site's in clear_like_deactivation().
		delete_site_option( 'gorilla_search_replaced' );
		delete_site_option( 'gorilla_search_pro_seen' );
	}

	/**
	 * Whether the current site chose "Delete all data": only a stored true-ish delete_data; no row, no key or
	 * any empty value keeps the data.
	 *
	 * @return bool
	 */
	private static function delete_data() {
		$stored = get_option( Settings::OPTION, array() );
		return is_array( $stored ) && ! empty( $stored['delete_data'] );
	}

	/**
	 * With the data kept: what a deactivation clears (Activation::clean_up()), which a network deactivation does on one
	 * site only, so every kept site starts afresh after a reinstall. The rows kept only for days go with it, so their
	 * promise of 7 days holds with the plugin gone.
	 * The earlier version's rows stay: its licence still serves updates where the connection holds none, and its
	 * settings drive the warning that its key was in pages (both go at the next connect).
	 */
	private static function clear_like_deactivation() {
		// The daily check's flag says repair: the site's first admin or cron request after a reinstall schedules the check
		// again and catches up the repair (Upgrade::maybe_run(); a network activation reaches the other sites only this
		// way).
		update_option( Licence::FLAG, Licence::FLAG_REPAIR, true );
		// Written out (Queue::HEARTBEAT, Queue::IDLE_SEEN, Admin\Page::BACKGROUND_FINE, Search\Search::LAST_REFUSAL,
		// LAST_PRODUCT_REFUSAL, CONTENT_EXCLUDED, PRODUCTS_LIMITED, Activation::REPLACED): uninstall.php loads only the
		// classes it needs.
		delete_option( 'gorilla_search_heartbeat' );
		delete_option( 'gorilla_search_idle_seen' );
		delete_transient( 'gorilla_search_background_fine' );
		delete_option( 'gorilla_search_last_refusal' );
		delete_option( 'gorilla_search_last_product_refusal' );
		delete_option( 'gorilla_search_content_excluded' );
		delete_option( 'gorilla_search_products_limited' );
		delete_option( 'gorilla_search_replaced' );
		delete_option( 'gorilla_search_pro_seen' );
		// Written out (Admin\Indexing::FLAG): no index is built without the plugin; activation adds it back, '0'.
		delete_option( 'gorilla_search_indexing' );
		// Written out (Pro's Core\Search\Statistics::OPTION and STAMP; the free edition has no such class): the words
		// searched never outlive the plugin, even with the data kept.
		delete_option( 'gorilla_search_statistics' );
		delete_option( 'gorilla_search_statistics_at' );
		// Pro's Statistics::IGNORED: the searches an administrator chose to ignore.
		delete_option( 'gorilla_search_statistics_ignored' );
		// Written out (Search\Automated::OPTION, both editions): the automated searches' daily count goes as the other
		// counts do.
		delete_option( 'gorilla_search_automated' );
		Search\FoundNothing::forget();
		Search\SearchCount::clear();
		ControlPlane::forget_failure();
		delete_transient( Licence::WAIT );
		delete_transient( Licence::SERVICE_WAIT );
		Connection::new_run();
	}

	/**
	 * Whether the current site holds data worth keeping: saved settings, a connection, a kept licence or the earlier
	 * version's settings or licence. A site where the plugin only added its empty rows (a network activation reaches
	 * every site) has nothing to keep, so it never holds back the network's clean-up.
	 *
	 * @return bool
	 */
	private static function holds_data() {
		$settings = get_option( Settings::OPTION, array() );
		if ( is_array( $settings ) && array() !== $settings ) {
			return true;
		}
		// Written out (Connection::OPTION, LicenceKeys::KEPT, Admin\Connect::EARLIER_OPTION, LicenceKeys::EARLIER_OPTION):
		// empty means none (Activation::add_rows()).
		foreach ( array( 'gorilla_search_connection', 'gorilla_search_kept_licence', 'gorilla_search_typesense_settings', 'gorilla_search_edd_license_key' ) as $name ) {
			$value = get_option( $name, '' );
			if ( ! empty( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What runs on every site whatever the switch says: the scheduled actions, the earlier version's cron hooks and
	 * our lock rows, since nothing may run once the plugin's code is gone.
	 */
	private static function unschedule() {
		foreach ( Upgrade::OLD_HOOKS as $hook ) {
			wp_unschedule_hook( $hook ); // Every instance, whatever its arguments.
		}
		// A pending release's retry (WP-Cron): a reinstall sends it again from an admin page load.
		wp_unschedule_hook( PendingRelease::HOOK );
		// Pro's report rows (the queue, the answer, the setup step's mark) and their cron event go with the plugin,
		// whatever the switch says, in both editions: a site that used Pro may delete the free edition last.
		delete_option( 'gorilla_search_error_reports' );
		delete_option( 'gorilla_search_error_reports_consent' );
		delete_option( 'gorilla_search_error_reports_step' );
		wp_unschedule_hook( 'gorilla_search_error_reports_send' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Action Scheduler is there when WooCommerce (or another plugin) loaded it; its tables are shared.
			as_unschedule_all_actions( '', array(), 'gorilla-search' );
			// The daily licence check and its retry have their own group, and so does the found-nothing trim.
			as_unschedule_all_actions( '', array(), Licence::GROUP );
			// Written out (FoundNothing::TRIM_GROUP): uninstall.php loads only the classes it needs.
			as_unschedule_all_actions( '', array(), 'gorilla-search-found-nothing' );
			// Written out (Statistics::GROUP), as above.
			as_unschedule_all_actions( '', array(), 'gorilla-search-statistics' );
		}
		// Action Scheduler's lock rows of our own lock types (Queue::KICK_LOCK and the fallback's), written out:
		// uninstall.php loads only the classes it needs. Other plugins' lock rows stay.
		delete_option( 'action_scheduler_lock_gorilla-search-kick' );
		delete_option( 'action_scheduler_lock_gorilla-search-fallback' );
		// The stamp of a new collection (Indexer::STAMP_LOCK, STAMP_ROWS rows per source): ours and, from the index's
		// state, a developer's own sources.
		$state = get_option( 'gorilla_search_index', array() );
		foreach ( array_unique( array_merge( array( 'content', 'products' ), array_map( 'strval', array_keys( is_array( $state ) ? $state : array() ) ) ) ) as $source ) {
			for ( $row = 0; $row < 4; $row++ ) {
				delete_option( 'action_scheduler_lock_gorilla-search-stamp-' . $source . '-' . $row );
			}
		}
	}

	/**
	 * The network's options (NETWORK_OPTIONS), deleted by name through WordPress's network options, but those named in
	 * $except.
	 *
	 * @param string[] $except Names to keep.
	 */
	private static function clean_network( array $except = array() ) {
		foreach ( array_diff( self::NETWORK_OPTIONS, $except ) as $name ) {
			delete_site_option( $name );
		}
	}

	/**
	 * Releases the connection: a hosted store's keys through the control plane; for an own server, what a module holds
	 * for it first (gorilla_search_uninstall_release: what a module activated with the license), then the search key this
	 * plugin made; then every Disconnect the service never confirmed (PendingRelease). Best effort: an answer, or
	 * none, changes nothing here.
	 */
	private static function release_connection() {
		if ( ! class_exists( Connection::class ) || ! class_exists( ControlPlane::class ) ) {
			return;
		}
		self::release_stored();
		self::release_pending();
	}

	/**
	 * The Disconnects the service never confirmed (PendingRelease), oldest first: each store given back once more, best
	 * effort, with what is left of the budget.
	 */
	private static function release_pending() {
		if ( ! class_exists( ControlPlane::class ) || ! class_exists( PendingRelease::class ) ) {
			return;
		}
		foreach ( PendingRelease::all() as $pending ) {
			$timeout = (int) min( self::RELEASE_TIMEOUT, floor( self::$release_until - microtime( true ) ) );
			if ( $timeout < 1 ) {
				return;
			}
			ControlPlane::disconnect( $pending, $timeout );
		}
	}

	/**
	 * Releases the stored connection (release_connection()).
	 */
	private static function release_stored() {
		$connection = Connection::stored();
		if ( null === $connection ) {
			return;
		}
		// What is left of the budget, whole seconds, 5 at most: when it is spent, the store is left to the
		// service's own clean-up and its options are deleted all the same.
		$timeout = (int) min( self::RELEASE_TIMEOUT, floor( self::$release_until - microtime( true ) ) );
		if ( $timeout < 1 ) {
			return;
		}
		if ( 'hosted' === $connection['source'] ) {
			ControlPlane::disconnect( null, $timeout );
		} else {
			// What a module holds for the connection goes back first (a license's site slot matters more to the
			// customer than the key, and the server may be why the plugin is deleted); true when it sent a request,
			// which used some of the budget. The hook is given the source and the license's fingerprint only, never the
			// license or a key: the module reads the stored connection itself.
			$view = array(
				'source'      => (string) $connection['source'],
				'fingerprint' => LicenceKeys::fingerprint( (string) $connection['licence_key'] ),
			);
			if ( true === apply_filters( 'gorilla_search_uninstall_release', false, $view, $timeout ) ) {
				$timeout = (int) min( self::RELEASE_TIMEOUT, floor( self::$release_until - microtime( true ) ) );
			}
			if ( $timeout >= 1 && 'own' === $connection['source'] && ! empty( $connection['search_key_id'] ) && class_exists( Client::class ) ) {
				// Then the search-only key the plugin made on the own server, as on Disconnect, so no copied browser
				// key keeps reading the index. Its answer, or none, changes nothing here.
				( new Client( $connection ) )->delete_key( (int) $connection['search_key_id'], $timeout );
			}
		}
	}

	/**
	 * Cleans the current site: its schedules always, its data only when it chose "Delete all data".
	 *
	 * @return bool Whether the site's data was removed.
	 */
	private static function clean_site() {
		global $wpdb;
		if ( ! self::delete_data() && self::holds_data() ) {
			// The kept data holds no sealed key past the plugin: the releases still pending are sent once, then dropped.
			self::release_pending();
			if ( class_exists( PendingRelease::class ) ) {
				PendingRelease::abandon( false );
			}
			self::unschedule();
			self::clear_like_deactivation();
			return false;
		}
		self::release_connection();
		self::unschedule();
		// Written out (Admin\Indexing::LIVE_NOTICE_HIDDEN, a user option of this site): every user's mark on this site.
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'gorilla_search_live_notice_hidden', '', true );
		// Written out (Admin\ConnectNotice::HIDDEN, a user option of this site): the free edition's "not connected yet"
		// Hide.
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'gorilla_search_connect_notice_hidden', '', true );
		$table = $wpdb->prefix . 'gorilla_search_index';
		// WordPress has no function that drops a table: the earlier version's own table goes with a prepared statement.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- the earlier version's own table, removed on uninstall; WordPress has no function that drops a table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		$prefix = $wpdb->esc_like( 'gorilla_search_' ) . '%';
		// Found by their start, not by a list: HostGuard's verdicts and the rows Gorilla Search Pro keeps about its new
		// versions carry a hash (of a host, a license or an address), a user's notice and form carry the user's ID, and
		// the earlier versions wrote rows of their own; WordPress has no function that lists options by name.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off uninstall; no API lists options by prefix, and some names carry a hash or a user ID.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				Settings::OPTION,
				$prefix,
				$wpdb->esc_like( '_transient_gorilla_search_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_gorilla_search_' ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
				continue;
			}
			if ( 0 === strpos( $name, '_transient_' ) ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			} else {
				delete_option( $name );
			}
		}
		return true;
	}
}
