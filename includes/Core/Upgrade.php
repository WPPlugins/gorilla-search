<?php
/**
 * File: includes/Core/Upgrade.php
 * Version: 0.1.49
 * Description: Runs once after the plugin's version changes (an update does not run the activation hook): clears
 *              the scheduled jobs the earlier version left with no code behind them and removes its debug log from
 *              the uploads folder (it could hold connection details), adds the rows that must always exist, makes the
 *              browser's key again, empties the page caches, keeps the daily checks scheduled (a hosted store with
 *              no region stored gets one soon, Licence::region_owed()) and deletes options no version reads any
 *              more, then records the version. A switch of edition at the same version runs it too.
 *              After a delete that kept the data, it also does what activation does (the daily check and the repair),
 *              once the stored connection can be read and Action Scheduler runs; until then the repair stays owed.
 *              A connected site whose content index was built before "Search inside the text of posts and pages"
 *              existed keeps that search on (new sites start with it off; so does a site where a plugin known to hide
 *              posts from search is active), and an administrator is told so once, when the plugin's own page is
 *              drawn (tell_text_kept()). A site live or built before the update is marked as such
 *              (Admin\Indexing::note_returning()): its first time live is not now. Runs on init in the admin
 *              and in cron. Before it there, note_library() notes that Action Scheduler is missing (LIBRARY_LOST,
 *              once) and, on the first request with it back by cron or by someone who may use the plugin's page,
 *              unschedules the plugin's actions with no callback in this edition and, at most once in LIBRARY_FLOOR
 *              and only for a stored connection with no repair chain under way, owes the catch-up to this step (the
 *              daily checks and one repair run now).
 *              Its first run on a fresh install (no version recorded) writes what a new install starts with
 *              (Settings::new_install(): grouped suggestions on); a site that updates keeps the defaults.
 *              The rows of a feature this version no longer has (OLDER_ROWS): its sign-in (granted access never
 *              outlives the feature's code), its copies of visitors' words (kept 7 days at most, as the privacy text
 *              says) and its problems lines go (remove_older_now()); its look, usage and fixes stay stored and unread,
 *              so its return finds them. The uninstall deletes them all on every site, whatever "Delete all data" says
 *              (remove_older_rows(), from Pro's first uninstall step and Core\Uninstall). The rows it keeps are switched to
 *              autoload off (keep_older_unloaded()): unread, they never load with every page. The keys of the settings
 *              row that no version reads any more go (drop_unread_settings()). Last, the action gorilla_search_upgraded
 *              tells an edition the step ran (Pro unlinks the parked feature's synonym set on an own server).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

use GorillaSearch\Admin\Indexing;
use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Index\Sources;
use GorillaSearch\Core\Index\Tables;
use GorillaSearch\Core\Search\SearchCount;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The one-time step after an update.
 */
final class Upgrade {

	const OPTION = 'gorilla_search_version';

	/** The edition the step last ran for ('free' or 'pro'): a switch at the same version runs it too. */
	const EDITION_OPTION = 'gorilla_search_edition';

	/**
	 * Set when a shop moves from the free edition to Pro without product among its post types: Overview offers
	 * Products in one line until it is chosen (Admin\Page::products_line()). State, not a setting.
	 */
	const PRODUCTS_OFFER = 'gorilla_search_products_offer';

	/**
	 * Set when the free edition on an own server became Pro: Overview shows its card with what is left of the upgrade
	 * (Pro's OwnUpgrade), until both are done or it is hidden.
	 */
	const UPGRADE_CARD = 'gorilla_search_upgrade_card';

	/**
	 * "Search inside the text of posts and pages" for this site (keep_text_search()): '1' once decided, whatever was
	 * decided; 'wait:<earlier version>|<content collection>' while a stored connection cannot be read, so a later
	 * admin or cron request decides once it reads. State, not a setting; autoloaded, so the check costs no query.
	 */
	const TEXT_DECIDED = 'gorilla_search_body_text_decided';

	/**
	 * Set when an update kept the text of posts searched, until the plugin's page has told an administrator
	 * (tell_text_kept()). State, not a setting; not autoloaded.
	 */
	const TEXT_KEPT = 'gorilla_search_body_text_kept';

	/**
	 * Set (autoloaded, the time it was first seen) by an admin or cron request that found no Action Scheduler copy,
	 * until the first such request with a copy back catches up (note_library()). State, not a setting.
	 */
	const LIBRARY_LOST = 'gorilla_search_background_lost';

	/**
	 * When the library's return last owed a catch-up (note_library()): a Unix time, not autoloaded (read only when the
	 * library is back after an absence). State, not a setting.
	 */
	const LIBRARY_CAUGHT_UP = 'gorilla_search_background_caught_up';

	/**
	 * The least time between two catch-ups owed to the library's return: a library loaded on some requests only (a
	 * plugin paused for one user, a conditional loader) would otherwise restart the full repair over and over. Within
	 * it, the daily repair covers what a return skipped.
	 */
	const LIBRARY_FLOOR = 6 * HOUR_IN_SECONDS;

	/**
	 * The rows of a feature this version no longer has, by kind: options by what they hold (kept: its look, usage and
	 * fixes, unread until the feature returns or the uninstall; access: its sign-in), transients by name, the network's
	 * options (its sign-in's list of sites) and the source of its lines in the problems list. The upgrade step deletes
	 * access, network and problems (remove_older_now()), and the uninstall everything (remove_older_rows(); Pro's first
	 * uninstall step from its own copy of these names). Pro's names only: the free
	 * edition never had the feature, and its zip names none of them (OLD_VISITOR_COPIES apart).
	 */
	const OLDER_ROWS = array(
		'options'    => array(
		),
		'access'     => array(
		),
		'transients' => array(
		),
		'network'    => array(
		),
		'problems'   => array(
		),
	);

	/**
	 * A row of an earlier version that holds visitors' words: the phrases that found nothing, copied for a feature this
	 * version no longer has, which the privacy text promises to keep 7 days at most. Deleted by the upgrade step of
	 * either edition and by FoundNothing::forget() (a disconnect, deactivation), so it is named in both editions.
	 */
	const OLD_VISITOR_COPIES = 'gorilla_search_ai_fixes_waiting';

	/** Scheduled hooks of the earlier version. */
	const OLD_HOOKS = array( 'gorilla_search_debug_auto_disable', 'gorilla_search_batch_reindex' );

	/**
	 * The name stored for the edition that runs (EDITION_OPTION): pro or free. The edition's identity asks here
	 * (Edition), so the stored name and the identity never differ.
	 *
	 * @return string
	 */
	public static function edition() {
		return Plugin::pro() ? 'pro' : 'free';
	}

	/**
	 * Runs the step when the stored version or edition differs from this one. Every version before the split ran as
	 * Pro does (products included), so a site with no edition stored counts as Pro.
	 */
	public static function maybe_run() {
		// The flag is autoloaded, so this costs no query. After a delete that kept the data, on every site of a
		// network (activation runs on one): what activation does, by cron or for someone who may use the plugin's page,
		// never in AJAX (as Licence::maintain()): the search count's start, the daily check,
		// the repair once a source finished a build, then a look.
		$repair = Licence::FLAG_REPAIR === get_option( Licence::FLAG );
		// A request that may not do it leaves the flag saying repair, also past the upgrade step below, which would
		// otherwise settle it (Licence::upkeep()) and lose the repair. So does a request where the stored connection
		// cannot be read or Action Scheduler is not running yet (Activation::catch_up_state()).
		$may   = ! wp_doing_ajax() && ( wp_doing_cron() || current_user_can( Page::capability() ) );
		$state = $repair && $may ? Activation::catch_up_state() : Activation::CATCH_UP_NONE;
		$hold  = $repair && ( ! $may || Activation::CATCH_UP_WAIT === $state );
		if ( $repair && ! $hold ) {
			update_option( Licence::FLAG, Licence::FLAG_LOOK, true );
			SearchCount::start();
			if ( Activation::CATCH_UP_READY === $state ) {
				Tables::ensure();
				Licence::sync();
				if ( Repair::built() ) {
					Repair::catch_up();
				}
				// As activation does: changes kept from an outage get their resend again.
				Queue::resend_kept();
			}
		}
		$edition  = self::edition();
		$previous = (string) get_option( self::EDITION_OPTION, 'pro' );
		if ( get_option( self::OPTION ) === GORILLA_SEARCH_VERSION && $previous === $edition ) {
			if ( self::text_waits() ) {
				// The text switch waits for the connection's keys to read again.
				self::keep_text_search();
			}
			return;
		}
		// A switch of edition, not a first run (a fresh install has no version stored and no previous edition).
		if ( $previous !== $edition && false !== get_option( self::OPTION, false ) ) {
			self::switch_edition( $previous );
		}
		if ( false !== get_option( self::OPTION, false ) ) {
			// A site live or built before this version is not live for the first time now.
			Indexing::note_returning();
		} else {
			// No version ever recorded: a new install, which starts with the grouped suggestions on.
			Settings::new_install();
		}
		// Front-end requests meanwhile keep the earlier version's behavior: until the step decides on the first admin
		// or cron request after the update, an updated site with a content index keeps searching the text
		// (Upgrade::text_kept_meanwhile()), which needs no settings write or cache purge on a visitor's request.
		self::keep_text_search();
		foreach ( self::OLD_HOOKS as $hook ) {
			wp_unschedule_hook( $hook ); // Every instance, whatever its arguments.
		}
		// The connection, the stop and the index state keep their rows (empty means none), so a stale notoptions list
		// cannot hide them.
		Activation::add_rows();
		self::remove_old_debug_log();
		// The browser's key embeds this version's rules; a key made by an earlier one is made again.
		ScopedKey::refresh();
		// Cached pages hold the earlier version's script config.
		PageCache::purge();
		// A store connected by license with an earlier version gets its daily status check; its plain-text license goes;
		// otherwise the next admin page looks once for a stray check. Action Scheduler's tables first: without them
		// nothing can be scheduled, and an older copy of it ends the request with an error.
		if ( null !== Connection::stored() ) {
			Tables::ensure();
		}
		Licence::upkeep();
		// An own server's license gets its daily activation check, so one connected before activations were recorded
		// is activated within a day (the module that takes updates from the store schedules it).
		if ( Plugin::pro() ) {
			do_action( 'gorilla_search_schedule_checks' );
		} elseif ( 'pro' === $previous && false !== get_option( self::OPTION, false ) ) {
			// Only on the way from Pro (or a version before the split, which ran as Pro): a free update has nothing of
			// Pro's to clean.
			self::leave_pro();
		}
		// The kick's lock is Action Scheduler's own; the earlier option is not used any more.
		delete_option( 'gorilla_search_kick_lock' );
		// The credit tip's "Hide" state and the plans view's cached list, both removed with their screens.
		delete_option( 'gorilla_search_credit_line_hidden' );
		delete_transient( 'gorilla_search_plans' );
		// An earlier version's record of when a build began, no longer read.
		delete_option( 'gorilla_search_build_began' );
		// What a feature this version no longer has may not keep: its sign-in, visitors' words and problems lines (its
		// look, usage and fixes stay, unread, until the uninstall).
		self::remove_older_now();
		self::keep_older_unloaded();
		self::drop_unread_settings();
		// When the weekly search count began, so Overview says it counts since then for its first week.
		Search\SearchCount::start();
		update_option( self::EDITION_OPTION, $edition, true );
		update_option( self::OPTION, GORILLA_SEARCH_VERSION, true );
		if ( $hold ) {
			update_option( Licence::FLAG, Licence::FLAG_REPAIR, true );
		}
		/**
		 * Fires once the step after an update, or a switch of edition, has run and recorded the version (admin and
		 * cron requests only). Pro schedules the unlinking of the parked feature's synonym set on an own server.
		 */
		do_action( 'gorilla_search_upgraded' );
	}

	/**
	 * Deletes every row of a feature this version no longer has (OLDER_ROWS) on the current site: its options and
	 * transients, the network's options and its lines in the problems list. The uninstall runs it on every site
	 * whatever "Delete all data" says, first from Pro's first step before the edition guard
	 * (the rows are Pro's only, so they go also while the free edition stays installed), then
	 * from Core\Uninstall. The uninstall loads only the classes it needs, without the problems list's class: its
	 * lines went with the upgrade step that ran before (or with the data).
	 */
	public static function remove_older_rows() {
		foreach ( array_merge( self::OLDER_ROWS['options'], self::OLDER_ROWS['access'], array( self::OLD_VISITOR_COPIES ) ) as $name ) {
			delete_option( $name );
		}
		foreach ( self::OLDER_ROWS['transients'] as $name ) {
			delete_transient( $name );
		}
		self::remove_older_now();
	}

	/**
	 * Deletes what a feature this version no longer has may not keep (the upgrade step): its sign-in on this site and
	 * the network (access granted to an app never outlives the feature's code), its copies of visitors' words (the
	 * privacy text promises 7 days) and its problems lines (nothing shows them). Its look, usage and fixes stay.
	 */
	private static function remove_older_now() {
		foreach ( array_merge( self::OLDER_ROWS['access'], array( self::OLD_VISITOR_COPIES ) ) as $name ) {
			delete_option( $name );
		}
		foreach ( self::OLDER_ROWS['network'] as $name ) {
			delete_site_option( $name );
		}
		if ( ! class_exists( Queue::class ) ) {
			return;
		}
		foreach ( self::OLDER_ROWS['problems'] as $source ) {
			Queue::forget_source( $source );
		}
	}

	/**
	 * Switches the rows a feature this version no longer has keeps (OLDER_ROWS['options']: its look, usage and fixes)
	 * to autoload off: kept for its return, unread, they never load with every page. A row that is not there is not
	 * made; one already off is not written (WordPress 6.4's wp_set_option_autoload_values(); the plugin needs 6.9).
	 */
	private static function keep_older_unloaded() {
		// An empty list (the free edition's) changes nothing.
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array_fill_keys( self::OLDER_ROWS['options'], false ) );
		}
	}

	/**
	 * In Pro, drops the keys of the settings row that no version reads any more: Pro's sanitizer keeps only the schema's
	 * keys, so one save through it takes them out and changes nothing else. A row without such keys is not written. The
	 * free edition's keeps every stored key, since one it does not know can be Pro's, so nothing is written there.
	 */
	private static function drop_unread_settings() {
		$settings = get_option( Settings::OPTION );
		if ( is_array( $settings ) && array() !== array_diff_key( $settings, Settings::schema() ) ) {
			Settings::update( array() );
		}
	}

	/**
	 * On init in the admin and in cron (Plugin::boot(), before maybe_run()), never in AJAX and never on the front end:
	 * notes that Action Scheduler is missing, once, and catches up once it is back. Without a copy nothing was
	 * collected, queued or scheduled: posts trashed, unpublished or made private meanwhile stay in the index, a copied
	 * site's one-off repair and the daily checks were skipped, and a switch to the free edition could not unschedule
	 * Pro's daily activation check. The note is taken by the first request with a copy back (the library initialized)
	 * made by cron or by someone who may use the plugin's page; any other request leaves it. Only the request whose
	 * delete removed the row goes on, so two requests never both catch up. It unschedules the plugin's actions that
	 * have no callback here (unschedule_unhooked()), then owes the catch-up to the upgrade step (Licence::FLAG_REPAIR,
	 * next on init: the daily checks again and one repair run now, once the connection reads), but only where a
	 * connection is stored, no repair chain is pending or running, and none was owed this way in LIBRARY_FLOOR; else
	 * the daily repair covers the rest. The note is autoloaded and read from the options WordPress already loaded, so
	 * a site that never lost the library reads, writes and queues nothing more.
	 */
	public static function note_library() {
		if ( wp_doing_ajax() ) {
			return;
		}
		$loaded = wp_load_alloptions();
		$lost   = isset( $loaded[ self::LIBRARY_LOST ] );
		if ( ! Plugin::background() ) {
			if ( ! $lost ) {
				add_option( self::LIBRARY_LOST, time(), '', true );
			}
			return;
		}
		if ( ! $lost || ! \ActionScheduler::is_initialized() ) {
			return;
		}
		if ( ! wp_doing_cron() && ! current_user_can( Page::capability() ) ) {
			return;
		}
		if ( ! delete_option( self::LIBRARY_LOST ) ) {
			return;
		}
		self::unschedule_unhooked();
		// The connection row's own test, as Activation::catch_up_state() starts: with none, nothing is owed and the
		// flag is left as it is.
		if ( time() - (int) get_option( self::LIBRARY_CAUGHT_UP, 0 ) < self::LIBRARY_FLOOR || empty( get_option( Connection::OPTION, array() ) )
			|| as_has_scheduled_action( Repair::RANGE_HOOK, null, Queue::GROUP ) ) {
			return;
		}
		update_option( self::LIBRARY_CAUGHT_UP, time(), false );
		update_option( Licence::FLAG, Licence::FLAG_REPAIR, true );
	}

	/**
	 * Unschedules the plugin's actions that have no callback in this edition (scheduled_hooks()): a wired hook asks
	 * nothing; at most one queue read and one cancel per action with no callback here. Needs Action Scheduler
	 * initialized.
	 */
	public static function unschedule_unhooked() {
		foreach ( self::scheduled_hooks() as $hook => $group ) {
			if ( false === has_action( $hook ) && as_has_scheduled_action( $hook, null, $group ) ) {
				as_unschedule_all_actions( $hook, array(), $group );
			}
		}
	}

	/**
	 * Every action the plugin schedules, in either edition, with its group. Each shared one is wired by
	 * Plugin::start_background(), Pro's daily activation check by its module; a method, not a constant, so naming
	 * the other classes loads none of them until the catch-up asks.
	 *
	 * @return array<string,string> Hook => Action Scheduler group.
	 */
	public static function scheduled_hooks() {
		return array(
			Queue::HOOK                       => Queue::GROUP,
			Queue::TERM_HOOK                  => Queue::GROUP,
			Queue::RESEND_HOOK                => Queue::GROUP,
			Indexer::START_HOOK               => Queue::GROUP,
			Indexer::REBUILD_HOOK             => Queue::GROUP,
			Repair::HOOK                      => Queue::GROUP,
			Repair::RANGE_HOOK                => Queue::GROUP,
			Search\Fields::READ_HOOK          => Queue::GROUP,
			HostGuard::REFRESH                => Queue::GROUP,
			Licence::HOOK                     => Licence::GROUP,
			Licence::RETRY_HOOK               => Licence::GROUP,
			'gorilla_search_activation_check' => Licence::GROUP,
			Search\FoundNothing::TRIM_HOOK    => Search\FoundNothing::TRIM_GROUP,
			'gorilla_search_statistics_prune' => 'gorilla-search-statistics',
			'gorilla_search_unlink_older_set' => Queue::GROUP,
		);
	}

	/**
	 * Decides "Search inside the text of posts and pages" once, at the first run of a version with the switch. Every
	 * earlier version indexed and searched that text, so a content index that exists then holds it: where this site
	 * is connected and searches posts, that search stays on, and an administrator is told once that the text can be
	 * read through the search key and where to switch it off. Not where a plugin known to hide posts from search is
	 * active (Search::content_hidden_by()): there the switch starts off, and the text the index still holds is
	 * noted as leaving (Content::text_leaves()) until the rebuild this version's documents bring is live. A new
	 * site, one never connected or one that searches no posts starts with it off, and a row that already holds
	 * the choice keeps it; a run at the version already recorded (a change of edition) keeps nothing either. Where
	 * the stored connection cannot be read (Connection::unreadable()), it waits and decides on a later admin or cron
	 * request, for the same index only. An administrator who saved Settings meanwhile with the switch off (as it reads
	 * while the decision waits) keeps that choice, and the text the earlier version's index still holds is noted as
	 * leaving with a rebuild of that index owed (text_leaves_waited_index()), as a switch turned off does. Once
	 * decided, later runs decide nothing, whatever an index built since holds.
	 */
	private static function keep_text_search() {
		$decided = get_option( self::TEXT_DECIDED, false );
		$waited  = self::text_waits();
		if ( false !== $decided && ! $waited ) {
			return;
		}
		$wait = $waited ? explode( '|', substr( (string) $decided, 5 ), 2 ) : array();
		$from = $waited ? $wait[0] : get_option( self::OPTION, false );
		if ( ! is_string( $from ) || '' === $from || GORILLA_SEARCH_VERSION === $from ) {
			// A new site (no version recorded), or a run at the version already recorded (a change of edition): there
			// is no earlier version's index to keep.
			self::text_decided();
			return;
		}
		$stored = Options::fresh( Settings::OPTION, array() );
		$state  = Indexer::state( true );
		$index  = isset( $state['content']['collection'] ) ? (string) $state['content']['collection'] : '';
		// While waiting, only the index the earlier version built counts: a new connection builds its own.
		$chosen = is_array( $stored ) && array_key_exists( 'body_text', $stored );
		if ( $chosen || '' === $index || ( $waited && ( isset( $wait[1] ) ? $wait[1] : '' ) !== $index ) || array() === self::content_types_chosen() ) {
			self::text_decided();
			if ( $waited && $chosen && empty( $stored['body_text'] ) && '' !== $index && isset( $wait[1] ) && $wait[1] === $index ) {
				self::text_leaves_waited_index();
			}
			return;
		}
		if ( null === Connection::stored() ) {
			if ( Connection::unreadable() ) {
				// The keys do not read now (the site's salts changed): decided on a later admin or cron request.
				update_option( self::TEXT_DECIDED, 'wait:' . $from . '|' . $index, true );
				return;
			}
			self::text_decided();
			return;
		}
		self::text_decided();
		if ( '' !== Search\Search::content_hidden_by( false ) ) {
			Content::text_leaves();
			return;
		}
		if ( Settings::keep_body_text() ) {
			update_option( self::TEXT_KEPT, 1, false );
		}
	}

	/**
	 * The switch was saved off while the decision waited (it read off then, so the save changed nothing the settings
	 * hook could see): the earlier version's index still holds the text. Noted as leaving, and that index owes a
	 * rebuild, queued at once where a connection reads and the background work runs, else started by the recovery
	 * once it can (Indexer::want_rebuild()), as a switch turned off does (ScopedKey::on_settings_saved()).
	 */
	private static function text_leaves_waited_index() {
		Content::text_leaves();
		Indexer::want_rebuild( 'content' );
		if ( null !== Connection::get() && Plugin::background() ) {
			Indexer::queue_rebuild( 'content' );
		}
	}

	/**
	 * The content types the settings choose (no products, variations or attachments), as stored: the step runs on
	 * init, before a theme or a later plugin registers its own types, so the registered list could still miss them.
	 *
	 * @return string[]
	 */
	private static function content_types_chosen() {
		return array_values( array_diff( array_map( 'strval', (array) Settings::get( 'post_types' ) ), array( 'product', 'product_variation', 'attachment' ) ) );
	}

	/**
	 * Whether the text of posts counts as searched though the row holds no choice: an update from an earlier
	 * version (which searched it) whose step has not run yet (it runs on the first admin or cron request), on a
	 * site with a content index, so visitors' searches keep the text until the step decides. Once decided, or on a
	 * new site, false; the decided mark is autoloaded, so after the first run this reads nothing from the database.
	 *
	 * @return bool
	 */
	public static function text_kept_meanwhile() {
		if ( false !== get_option( self::TEXT_DECIDED, false ) ) {
			return false;
		}
		$row = get_option( Settings::OPTION, array() );
		if ( is_array( $row ) && array_key_exists( 'body_text', $row ) ) {
			return false;
		}
		$from = get_option( self::OPTION, false );
		if ( ! is_string( $from ) || '' === $from || GORILLA_SEARCH_VERSION === $from ) {
			return false;
		}
		$state = Indexer::state();
		return isset( $state['content']['collection'] ) && '' !== (string) $state['content']['collection'] && array() !== self::content_types_chosen();
	}

	/**
	 * Whether the text switch waits for a stored connection to read (keep_text_search()).
	 *
	 * @return bool
	 */
	private static function text_waits() {
		$decided = get_option( self::TEXT_DECIDED, false );
		return is_string( $decided ) && 0 === strpos( $decided, 'wait:' );
	}

	/**
	 * Records that the text switch is decided: no later run decides again.
	 */
	private static function text_decided() {
		update_option( self::TEXT_DECIDED, '1', true );
	}

	/**
	 * Prints once, to an administrator, inside the plugin's own page (Admin\Page::render()), that the update kept the
	 * search inside the text of posts and pages on, what that makes readable, and where to switch it off: a warning
	 * with WordPress's dismiss button. The word is used up only here, where the page is drawn: no other request can
	 * take it. Nothing is printed where the switch is off by then.
	 */
	public static function tell_text_kept() {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( self::TEXT_KEPT, false ) ) {
			return;
		}
		delete_option( self::TEXT_KEPT );
		if ( ! Settings::get( 'body_text' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning is-dismissible" id="gorilla-search-text-kept"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'This version adds the setting "Search inside the text of posts and pages". Your site searched that text before, so the setting is on. While it is on, anyone can read the text of every published post and page through the search key in your pages, also where a membership plugin hides it on the page. If some of that text is for members or customers only, switch it off.', 'gorilla-search' ),
			esc_url( Page::url( 'settings' ) . '#gorilla-search-body-text' ),
			esc_html__( 'Open the setting', 'gorilla-search' )
		);
	}

	/**
	 * The edition changed. A settings row that never stored post_types searched the previous edition's
	 * defaults: they are written now as they were, so the switch keeps what is searched (products kept in the free
	 * edition, which searches only the content types among them). From free to Pro, the products' state may
	 * say done while products changed meanwhile: the repair's one-off run finds and sends them now.
	 *
	 * @param string $previous The edition the step last ran for ('free' or 'pro').
	 */
	private static function switch_edition( $previous ) {
		// From Pro on a shop that searched products only, the free edition would search nothing while saying search is
		// live: its own defaults join the kept choice.
		Settings::keep_previous_post_types( 'pro' === $previous && class_exists( 'WooCommerce', false ) ? array( 'product' ) : array( 'post', 'page' ) );
		// Saved or not (a connect saves what is searched), a choice of products only leaves the free edition its defaults
		// (Settings::get() joins them as read, nothing stored): the content index Pro built for no type is rebuilt for them.
		$stored  = Options::fresh( Settings::OPTION, array() );
		$kept    = is_array( $stored ) && isset( $stored['post_types'] ) ? (array) $stored['post_types'] : array();
		$no_type = array() === array_diff( $kept, array( 'product' ) );
		if ( 'pro' === $previous && ! Plugin::pro() && $no_type ) {
			$state = Indexer::state( true );
			if ( isset( $state['content'] ) && null !== Connection::get() ) {
				if ( Plugin::background() ) {
					Indexer::queue_rebuild( 'content' );
				} else {
					// Nothing runs background work now: the recovery starts the owed rebuild once something does.
					Indexer::want_rebuild( 'content' );
				}
			}
		}
		if ( 'free' === $previous && Plugin::products() && ! in_array( 'product', (array) Settings::get( 'post_types' ), true ) ) {
			// A shop now on Pro: the free edition never offered its products. What is searched is the owner's choice,
			// made on Settings; Overview offers it once the products index is built.
			update_option( self::PRODUCTS_OFFER, 1, false );
		}
		if ( 'free' === $previous && Plugin::products() && isset( Sources::all()['products'] ) && null !== Connection::stored()
			&& Plugin::background() && \ActionScheduler::is_initialized() ) {
			// The daily run first, then the one-off run now (schedule() looks for any repair action), as a copied site's
			// connect does.
			Repair::schedule();
			as_enqueue_async_action( Repair::HOOK, array(), Queue::GROUP, false, Repair::PRIORITY );
		}
	}

	/**
	 * What Pro or an earlier version left that the free edition never uses: the answers about new versions Pro kept,
	 * whose download addresses carry the license (LicenceKeys::forget_update_cache()); Pro's daily license check and
	 * its last state; the products' running build and queued work (set aside, the collection kept). The free
	 * edition sends nothing to the store about the license; the owner manages its sites in the account.
	 */
	private static function leave_pro() {
		LicenceKeys::forget_update_cache();
		// The products are Pro's: a build Pro left running would say indexing forever here, and its queued work would run
		// without its source. Set aside, the collection kept for Pro's return.
		Indexer::set_aside( 'products' );
		// Its problems too: the free edition never indexes products, so a could-not-index line about them would stay.
		Queue::forget_problems( 'products', array( 'no_connection', 'no_source' ) );
		// The last refused and the last limited product search are Pro's too (their lines on Overview name products).
		delete_option( Search\Search::LAST_PRODUCT_REFUSAL );
		delete_option( Search\Search::PRODUCTS_LIMITED );
		if ( Plugin::background() ) {
			as_unschedule_all_actions( 'gorilla_search_activation_check', array(), Licence::GROUP );
		}
		if ( '' !== get_option( LicenceKeys::ACTIVATION, '' ) ) {
			update_option( LicenceKeys::ACTIVATION, '', false );
		}
	}

	/**
	 * Deletes the earlier version's logs (debug.log and its rotated debug-*.log.old) first, then the .htaccess that
	 * hid them, then the folder when it is empty, through WordPress's file system. The logs go first so they are never
	 * left without the .htaccess. Where WordPress may not write files directly, the empty folder stays.
	 */
	private static function remove_old_debug_log() {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'gorilla-search';
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/debug*.log*' ) as $log ) {
			wp_delete_file( (string) $log );
		}
		if ( glob( $dir . '/*.log*' ) ) {
			return; // Something we did not write: keep the folder's protection.
		}
		foreach ( array( '.htaccess', 'index.php' ) as $file ) {
			if ( is_file( $dir . '/' . $file ) ) {
				wp_delete_file( $dir . '/' . $file );
			}
		}
		global $wp_filesystem;
		gorilla_search_admin_api( 'files' );
		// Only where WordPress writes files directly: an FTP or SSH file system would open a remote connection here, and
		// these are local paths.
		if ( 'direct' !== get_filesystem_method() || ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
			return;
		}
		if ( array() === (array) $wp_filesystem->dirlist( $dir ) ) {
			$wp_filesystem->rmdir( $dir );
		}
	}
}
