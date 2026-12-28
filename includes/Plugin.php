<?php
/**
 * File: includes/Plugin.php
 * Version: 0.2.60
 * Description: Wires the plugin by context. Admin: the settings, the page, the welcome redirect and the connect form.
 *              The index everywhere a change can happen: the collector, the queue's actions, the rebuild and the
 *              repair, wired only when Action Scheduler is loaded (background(), start_background()); WP-CLI's
 *              command only under WP-CLI. The results and the search box are wired here too, each
 *              behind its own context check, so admin-only code never loads on the front end. Pro's parts (its
 *              WooCommerce part among them) hook themselves in at the action gorilla_search_boot, which boot() fires
 *              (the Pro module); the foundation names none of them here. A module adds the features it
 *              provides (add_feature(); Pro's: products), and the foundation asks for a feature, never for a class;
 *              products() is the one rule for whether products are indexed and searched (the free plan's has none). The
 *              search box: [gorilla_search] on every request, the theme's forms marked on the front end only while
 *              search is live (SearchBox::boot()). The queue is the site's own Action Scheduler (WooCommerce's copy, or
 *              the Action Scheduler plugin); with none loaded, nothing is collected, queued or scheduled, the admin
 *              screens and the front end work as they can without it, and the Plugins screen and the plugin's page
 *              (Admin\Page::notice_screen()) say so, with a button that installs and activates it (Admin\Helper) or an
 *              Activate button for someone who may install plugins.
 *              In the admin and in cron, Upgrade::note_library() notes the library's absence and catches up once it is
 *              back, before the upgrade step.
 *
 * @package gorilla-search
 */

namespace GorillaSearch;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\ConnectNotice;
use GorillaSearch\Admin\Helper;
use GorillaSearch\Admin\Indexing;
use GorillaSearch\Admin\Overview;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\PlanNotices;
use GorillaSearch\Admin\PrefixInUse;
use GorillaSearch\Admin\SettingsBackup;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Status;
use GorillaSearch\Core\Activation;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Edition;
use GorillaSearch\Core\HostGuard;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Index\Cli;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\PageCache;
use GorillaSearch\Core\PendingRelease;
use GorillaSearch\Core\ScopedKey;
use GorillaSearch\Core\Search\Fields;
use GorillaSearch\Core\Search\FoundNothing;
use GorillaSearch\Core\SearchBox;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\Upgrade;

/**
 * The plugin's entry point: boot() registers every hook, grouped by context.
 */
final class Plugin {

	/** The Action Scheduler plugin's file, as WordPress names it (the directory slug action-scheduler). */
	const ACTION_SCHEDULER_PLUGIN = 'action-scheduler/action-scheduler.php';


	/**
	 * The features a module added in this request (name => true), at the plugin's start (gorilla_search_boot).
	 *
	 * @var array<string,bool>
	 */
	private static $features = array();

	/**
	 * Whether the background work is wired in this request (start_background()).
	 *
	 * @var bool
	 */
	private static $background = false;

	/**
	 * Registers the hooks for the current request.
	 */
	public static function boot() {
		add_action( 'admin_init', array( Settings::class, 'register' ) );
		// The browser's key embeds settings (out-of-stock products shown or not): made again when they change.
		add_action( 'update_option_' . Settings::OPTION, array( ScopedKey::class, 'on_settings_saved' ) );
		add_action( 'add_option_' . Settings::OPTION, array( ScopedKey::class, 'on_settings_saved' ) );
		// Pause and the switch reach cached pages.
		add_action( 'update_option_' . Settings::OPTION, array( PageCache::class, 'on_settings_saved' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( PageCache::class, 'on_settings_added' ) );
		add_action( 'add_option_' . Settings::OPTION, array( Settings::class, 'not_autoloaded' ) );
		// WooCommerce's "hide out of stock" also decides what the key shows.
		add_action( 'update_option_woocommerce_hide_out_of_stock_items', array( ScopedKey::class, 'on_settings_saved' ) );
		add_action( 'add_option_woocommerce_hide_out_of_stock_items', array( ScopedKey::class, 'on_settings_saved' ) );
		// A change of what is searched rebuilds the content index, or records that it is owed while nothing runs the
		// background work (the recovery starts it once something does). The index's own wiring adds the same
		// callbacks, which WordPress keeps once.
		add_action( 'update_option_' . Settings::OPTION, array( Indexer::class, 'on_settings_saved' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( Indexer::class, 'on_settings_added' ), 10, 2 );
		// The indexing screen's redesign (Admin\Indexing): the flag the admin bar item reads, kept in step with every
		// write of the index state, and the time search first went live. Kept in every
		// context, whether the redesign shows or not, so it is right once it does.
		add_action( 'update_option_' . Indexer::OPTION, array( Indexing::class, 'note_state' ), 10, 2 );
		add_action( 'add_option_' . Indexer::OPTION, array( Indexing::class, 'note_state' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( Indexing::class, 'note_live' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( Indexing::class, 'note_live_added' ), 10, 2 );
		// Its admin bar item while an index is built, on every screen and the site itself (nothing while it is off).
		add_action( 'admin_bar_menu', array( Indexing::class, 'admin_bar' ), 100 );

		// The index and every background task run on Action Scheduler, a separate plugin (WooCommerce carries a copy):
		// wired once a copy is loaded, never before (start_background()). The library fires action_scheduler_init
		// whenever and however it starts (a theme's copy, or one a plugin loads late).
		add_action( 'plugins_loaded', array( __CLASS__, 'start_background' ), 2 );
		add_action( 'after_setup_theme', array( __CLASS__, 'start_background' ), 0 );
		add_action( 'action_scheduler_init', array( __CLASS__, 'start_background' ), 0 );
		if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
			// This file loaded after the plugins (an activation loads it then).
			self::start_background();
		}
		// A module's hooks (the Pro module's, when it is loaded), added before the rest of the
		// start, so its init callbacks run before the upgrade step's.
		do_action( 'gorilla_search_boot' );
		// WooCommerce deleted (the Plugins screen or WP-CLI): the products' could-not-start line goes.
		add_action( 'deleted_plugin', array( Indexer::class, 'deleted_plugin' ), 10, 2 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'cli_init', array( Cli::class, 'register' ) );
		}

		// The search box: [gorilla_search] on every request; the theme's forms taken over on the front end while
		// search is live (decided at init, so with the switch off no form filter is added).
		add_action( 'init', array( SearchBox::class, 'boot' ) );
		// A key kept for a free key's replacement goes when its user logs out (wp-login.php is not an admin page).
		add_action( 'wp_logout', array( Connect::class, 'forget_on_logout' ) );
		// A Disconnect the service did not confirm, sent again by cron in any context (PendingRelease::HOOK).
		add_action( PendingRelease::HOOK, array( PendingRelease::class, 'retry' ) );
		if ( ! is_admin() ) {
			// The results page: the theme's own search page with Typesense's answer.
			Search::boot();
		}
		if ( is_admin() ) {
			add_action( 'admin_menu', array( Page::class, 'add_menu' ) );
			// Before the welcome redirect, which ends the request.
			add_action( 'admin_init', array( Page::class, 'privacy_policy' ) );
			add_action( 'admin_init', array( Activation::class, 'maybe_redirect' ) );
			add_action( 'admin_init', array( Licence::class, 'maintain' ) );
			// A Disconnect the service did not confirm is sent again once due (PendingRelease).
			add_action( 'admin_init', array( PendingRelease::class, 'maintain' ) );
			add_action( 'admin_enqueue_scripts', array( Page::class, 'enqueue' ) );
			add_action( 'admin_notices', array( Page::class, 'background_notice' ) );
			add_action( 'admin_notices', array( __CLASS__, 'action_scheduler_notice' ) );
			add_action( 'admin_post_gorilla_search_connect', array( Connect::class, 'handle_hosted' ) );
			add_action( 'admin_post_gorilla_search_connect_own', array( Connect::class, 'handle_own' ) );
			// Administrators only, then the nonce (Connect::handle_prefix_choice(): another site's index on the prefix).
			add_action( 'admin_post_' . PrefixInUse::ACTION, array( Connect::class, 'handle_prefix_choice' ) );
			// Administrators only, then the nonce (Connect::handle_replace_free_key(): an old free key replaced).
			add_action( 'admin_post_' . Connect::REPLACE_ACTION, array( Connect::class, 'handle_replace_free_key' ) );
			// The install_plugins capability and the nonce (Admin\Helper::handle_finish()).
			add_action( 'admin_post_' . Helper::FINISH_ACTION, array( Helper::class, 'handle_finish' ) );
			add_action( 'admin_post_gorilla_search_disconnect', array( Connect::class, 'handle_disconnect' ) );
			add_action( 'admin_post_gorilla_search_forget_licence', array( Connect::class, 'handle_forget_licence' ) );
			add_action( 'admin_post_' . Setup::DISMISS_ACTION, array( Connect::class, 'handle_dismiss_switch' ) );
			// Read-only, logged-in users only (no wp_ajax_nopriv_ handler): the page's capability and the nonce.
			add_action( 'wp_ajax_' . Page::PROGRESS, array( Page::class, 'handle_progress' ) );
			// The page's capability and its nonce (Admin\Status::handle_rebuild()).
			add_action( 'admin_post_' . Status::REBUILD, array( Status::class, 'handle_rebuild' ) );
			// The Tools tab's Settings backup: manage_options, a POST, then the nonce (Admin\SettingsBackup); the export
			// sends the file and changes nothing, the import saves only after its preview.
			add_action( 'admin_post_' . SettingsBackup::EXPORT, array( SettingsBackup::class, 'handle_export' ) );
			add_action( 'admin_post_' . SettingsBackup::IMPORT, array( SettingsBackup::class, 'handle_import' ) );
			add_filter( 'option_page_capability_' . Settings::OPTION, array( Page::class, 'capability' ) );
			// The page's one-time message code (gs_notice): WordPress takes it out of the address after the page loads.
			add_filter( 'removable_query_args', array( Page::class, 'removable_query_args' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( GORILLA_SEARCH_FILE ), array( Page::class, 'action_links' ) );
			add_action( 'admin_notices', array( Page::class, 'dashboard_plan_notice' ) );
			// The capability and the nonce (Page::handle_dismiss_plan_notice()).
			add_action( 'admin_post_' . Page::HIDE_PLAN_NOTICE, array( Page::class, 'handle_dismiss_plan_notice' ) );
			// The capability and the nonce (PlanNotices::handle_dismiss()): Hide on the near-the-cap line, both editions.
			add_action( 'admin_post_' . PlanNotices::HIDE_NEAR, array( PlanNotices::class, 'handle_dismiss' ) );
			// Hide on Overview's next steps, both editions: the capability and the nonce
			// (Overview::handle_hide_next_steps()).
			add_action( 'admin_post_' . Overview::HIDE_NEXT_STEPS, array( Overview::class, 'handle_hide_next_steps' ) );
			if ( ! self::pro() ) {
				// The capability and the nonce (Page::handle_dismiss_upgrade()); Pro shows no upgrade line.
				add_action( 'admin_post_' . Page::HIDE_UPGRADE_LINE, array( Page::class, 'handle_dismiss_upgrade' ) );
				// The free edition's "not connected yet" notice on the Plugins screen, and its Hide: the capability and the
				// nonce (ConnectNotice::handle_hide()).
				add_action( 'admin_notices', array( ConnectNotice::class, 'show' ) );
				add_action( 'admin_post_' . ConnectNotice::HIDE, array( ConnectNotice::class, 'handle_hide' ) );
			}
		}
		if ( is_admin() || wp_doing_cron() ) {
			// The library's absence noted, or its return caught up: before the upgrade step, which runs the catch-up.
			add_action( 'init', array( Upgrade::class, 'note_library' ), 5 );
			// The upgrade step runs in the admin and in cron.
			add_action( 'init', array( Upgrade::class, 'maybe_run' ) );
		}
	}


	/**
	 * Whether the background work is wired, so work queued now runs: the one test every path that queues or schedules
	 * asks. A copy of Action Scheduler that loaded after the last wiring point is wired here, at once, so the answer
	 * never says yes while no callback would run the work. Without it nothing is collected, queued or scheduled, and
	 * whatever would start work says the plugin is needed.
	 *
	 * @return bool
	 */
	public static function background() {
		if ( ! self::$background ) {
			self::start_background();
		}
		return self::$background;
	}

	/**
	 * Whether Action Scheduler is loaded (WooCommerce's copy, the Action Scheduler plugin's, or a theme's).
	 *
	 * @return bool
	 */
	private static function library() {
		return function_exists( 'as_enqueue_async_action' ) && class_exists( 'ActionScheduler', false );
	}

	/**
	 * Wires the background work once, when Action Scheduler is loaded: the index's collector and queue, the rebuild,
	 * the repair, and every action the library runs (a products collection's fields read, the search server's address
	 * check, the daily status check and its retry, the found-nothing trim). WooCommerce's copy and the Action Scheduler
	 * plugin load the library's functions at plugins_loaded priority 1, so this runs at priority 2; a copy a theme
	 * carries loads after the plugins, so it is asked again at after_setup_theme, and at action_scheduler_init, which
	 * the library fires however late it starts; background() asks too. The names of the library's actions are as
	 * written, so no request loads a class just to wire them.
	 */
	public static function start_background() {
		if ( self::$background || ! self::library() ) {
			return;
		}
		self::$background = true;
		// The index: changes are collected in every context (admin, front end, REST, cron, WP-CLI).
		Queue::boot();
		Indexer::boot();
		Repair::boot();
		// The note that the text of posts is still in the index goes once an index built since is complete.
		add_action( 'update_option_' . Indexer::OPTION, array( Core\Index\Content::class, 'text_built' ), 10, 2 );
		// The content collections this site made, so the daily check deletes only its own.
		add_action( 'update_option_' . Indexer::OPTION, array( Repair::class, 'note_made' ), 10, 2 );
		// A products collection's fields read in the background.
		add_action( Fields::READ_HOOK, array( Fields::class, 'read_queued' ) );
		// The search server's address check, made again in the background (HostGuard::REFRESH), so no search waits for
		// a DNS lookup.
		add_action( 'gorilla_search_host_verdict', array( HostGuard::class, 'refresh' ) );
		// The daily status check of a store connected by licence, and its retry (Licence::HOOK, Licence::RETRY_HOOK).
		add_action( 'gorilla_search_status', array( Licence::class, 'check' ) );
		add_action( 'gorilla_search_status_retry', array( Licence::class, 'retry' ) );
		// The found-nothing phrases leave at their 7 days (FoundNothing::TRIM_HOOK).
		add_action( 'gorilla_search_found_nothing_trim', array( FoundNothing::class, 'trim' ), 10, 0 );
	}

	/**
	 * Whether this copy is Gorilla Search Pro (the main file says so and Pro's module is loaded; see
	 * gorilla_search_is_pro() in includes/bootstrap.php). The one test of the edition for the classes.
	 *
	 * @return bool
	 */
	public static function pro() {
		return gorilla_search_is_pro();
	}

	/**
	 * Adds a feature a module provides, for the rest of the request. Pro's module adds products when it starts; the
	 * module also fills the hooks the feature's shared code fires. Only a loaded module adds one: $module is one of
	 * the classes its module file listed (gorilla_search_pro_classes()), loaded from that file. Without a module (the
	 * free edition) no feature is ever added, whoever asks.
	 *
	 * @param string $name   The feature's name.
	 * @param string $module The adding module's class.
	 */
	public static function add_feature( $name, $module ) {
		$classes = gorilla_search_pro_classes();
		if ( '' === $name || ! isset( $classes[ $module ] ) || ! class_exists( $module, false ) ) {
			return;
		}
		$file = ( new \ReflectionClass( $module ) )->getFileName();
		if ( false === $file || wp_normalize_path( $file ) !== wp_normalize_path( GORILLA_SEARCH_PATH . 'includes/' . $classes[ $module ] ) ) {
			return;
		}
		self::$features[ $name ] = true;
	}

	/**
	 * Whether a module added a feature in this request.
	 *
	 * @param string $name The feature's name.
	 * @return bool
	 */
	public static function has_feature( $name ) {
		return isset( self::$features[ $name ] );
	}

	/**
	 * Whether products are indexed and searched: a module provides them, WooCommerce is active, and the connection is
	 * not on the free plan (the service makes no products collection for it). The one rule for the
	 * browser's key, the search box, which searches are answered, the default choice and the products source; the
	 * shared code asks this before it fires a product hook. Without it (the free edition, or the free plan) product
	 * searches stay WordPress's.
	 *
	 * @return bool
	 */
	public static function products() {
		return self::has_feature( 'products' ) && class_exists( 'WooCommerce', false ) && ! Cap::free_plan();
	}

	/**
	 * The admin notice that Action Scheduler is needed, on the screens of Admin\Page::notice_screen() (the Plugins screen
	 * and the plugin's page) while
	 * a connection is stored and no copy is loaded (the plugin queues nothing without one). Not before: nothing needs
	 * it until then, and the setup screen's Connect and install brings it. Shown to whoever manages the plugin or may install
	 * plugins. Its button installs and activates it in one step (Admin\Helper::handle_finish(), its nonce), for
	 * someone who may install and activate plugins; after that failed for this user, WordPress's own installer step
	 * instead, which asks for FTP credentials itself. An installed copy gets WordPress's activation step. Each with
	 * WordPress's nonce, and only for someone WordPress lets take that step.
	 */
	public static function action_scheduler_notice() {
		if ( self::background() || is_user_admin() || ! Page::notice_screen() || null === Connection::stored() ) {
			return;
		}
		if ( ! current_user_can( Page::capability() ) && ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		$gorilla_search_install_url  = '';
		$gorilla_search_activate_url = '';
		$gorilla_search_finish       = false;
		$gorilla_search_failed       = false;
		// One rule with the installer: WordPress's list of installed plugins (a folder without a valid plugin is not one).
		if ( Helper::installed() ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				$gorilla_search_activate_url = wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( self::ACTION_SCHEDULER_PLUGIN ) ), 'activate-plugin_' . self::ACTION_SCHEDULER_PLUGIN );
			}
		} elseif ( Helper::may_install() && ! Helper::failed() ) {
			$gorilla_search_finish = true;
			// The form is sent once (data-gd-once): the page's script, in the footer, on this screen too.
			wp_enqueue_script( 'gorilla-search-admin', GORILLA_SEARCH_URL . 'js/admin.js', array(), GORILLA_SEARCH_VERSION, true );
		} elseif ( current_user_can( 'install_plugins' ) ) {
			// Plugins are installed for the whole network, from the network admin.
			$path                       = 'update.php?action=install-plugin&plugin=action-scheduler';
			$gorilla_search_install_url = wp_nonce_url( is_multisite() ? network_admin_url( $path ) : admin_url( $path ), 'install-plugin_action-scheduler' );
			// The one-click install failed for this user (while its mark lasts): the notice says so above the link.
			$gorilla_search_failed = Helper::failed();
		}
		include __DIR__ . '/Admin/views/notice-action-scheduler.php';
	}
}
