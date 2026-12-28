<?php
/**
 * File: includes/Admin/Helper.php
 * Version: 0.1.6
 * Description: The background helper (the Action Scheduler plugin from WordPress.org), installed and activated for the
 *              user, only on a click: the setup screen's "Connect and install" (Connect::store(), once the connection is
 *              stored) and the button "Install and activate Action Scheduler" in the notice about it (handle_finish(),
 *              its own admin-post handler, POST only). Never on activation and never without a click. WordPress's own installer does it
 *              (Plugin_Upgrader with its silent skin, the files API with the credentials the site already has), for the
 *              one fixed plugin slug, from WordPress.org's package of that slug only (package_url()), checked again
 *              after unpacking (plugin_info()), to a user who may install and activate plugins. One rule says whether it
 *              is installed (installed(): WordPress's list of plugins); a real folder of that name without a valid plugin
 *              (an install cut off halfway) is overwritten, a symbolic link of that name never. Only an archive whose
 *              folder is the slug is unpacked, the download follows no redirect, and one install runs at a time (a lock).
 *              The failed mark is written before the install starts and cleared when it succeeds, so a request cut off
 *              midway counts as failed; while it lasts (an hour) the notice offers WordPress's own install screen, which
 *              asks for FTP credentials itself. After the notice's button installs it on a connected site, the index's
 *              owed start (Indexer::recover()) and the daily status check are queued at once.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Licence;
use GorillaSearch\Plugin;

/**
 * The background helper's install.
 */
final class Helper {

	/** The plugin's directory slug on WordPress.org: the only plugin this class ever installs. */
	const SLUG = 'action-scheduler';

	/** The admin-post action and nonce action of "Install and activate Action Scheduler". */
	const FINISH_ACTION = 'gorilla_search_finish_update';

	/** The connect form's field that asks for the install with the connect (the button said so). */
	const FIELD = 'gorilla_search_install_helper';

	/** Transient name prefix, then the user's id: the install failed for this user (or runs now), so the notice offers WordPress's own. */
	const FAILED = 'gorilla_search_helper_failed_';

	/** The lock that lets one install run at a time (WP_Upgrader::create_lock()), and how long a stale one lasts. */
	const LOCK = 'gorilla_search_helper';

	/** A held lock older than this (seconds, over the install's own time allowance) is taken over. */
	const LOCK_TIMEOUT = 420;

	/**
	 * Seconds a form that installs the helper stays sent before the page lets it be sent again (data-gd-once's value,
	 * js/admin.js): the connect's 90 and the install's 360, with a margin. Other forms are released after 90.
	 */
	const FORM_WAIT = 480;

	/** Where a download may come from: WordPress.org's plugin downloads, over HTTPS. */
	const DOWNLOAD_HOST = 'downloads.wordpress.org';

	/**
	 * Whether the setup screen offers the install with the connect: no copy of Action Scheduler is loaded, the plugin
	 * is not in the plugins folder, and this user may install and activate plugins.
	 *
	 * @return bool
	 */
	public static function offered() {
		return ! Plugin::background() && ! self::installed() && self::may_install();
	}

	/**
	 * Whether this user may install and activate plugins (on a network, its super administrator).
	 *
	 * @return bool
	 */
	public static function may_install() {
		return current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' );
	}

	/**
	 * Whether the Action Scheduler plugin is installed: WordPress's list of installed plugins holds its main file. The
	 * one rule for the setup screen, the notice and the installer.
	 *
	 * @return bool
	 */
	public static function installed() {
		return isset( self::plugins()[ Plugin::ACTION_SCHEDULER_PLUGIN ] );
	}

	/**
	 * WordPress's list of installed plugins (basename => headers).
	 *
	 * @return array<string,array>
	 */
	private static function plugins() {
		gorilla_search_admin_api( 'plugin' );
		return (array) get_plugins();
	}

	/**
	 * Whether the install failed for this user within the last hour (or is running now): the notice then offers
	 * WordPress's own install screen, which asks for FTP credentials itself.
	 *
	 * @return bool
	 */
	public static function failed() {
		return false !== get_transient( self::FAILED . get_current_user_id() );
	}

	/**
	 * Installs the Action Scheduler plugin when it is not installed, then activates it on this site. Nothing when a copy
	 * is loaded already. The caller has checked its own nonce; the capability is checked here. The failed mark is
	 * written first and cleared on success, so a request cut off midway counts as failed; a failure never stops what
	 * the caller does next.
	 *
	 * @return bool Whether the plugin is installed and active now.
	 */
	public static function install() {
		if ( Plugin::background() ) {
			return true;
		}
		if ( ! self::may_install() ) {
			return false;
		}
		gorilla_search_admin_api( 'install' );
		// One install at a time: another request installing now is not a failure of this one.
		if ( ! \WP_Upgrader::create_lock( self::LOCK, self::LOCK_TIMEOUT ) ) {
			return false;
		}
		try {
			set_transient( self::FAILED . get_current_user_id(), 1, HOUR_IN_SECONDS );
			// The download alone may take WordPress's 300 seconds; the unpack and the activation come after it.
			Client::extend_time( 360 );
			$done = ( self::installed() || self::download() ) && self::activate();
			if ( $done ) {
				delete_transient( self::FAILED . get_current_user_id() );
			}
		} finally {
			\WP_Upgrader::release_lock( self::LOCK );
		}
		return $done;
	}

	/**
	 * Whether an address is WordPress.org's package of this plugin: https on downloads.wordpress.org, no user, password,
	 * port, query or fragment, and the path /plugin/action-scheduler.zip or /plugin/action-scheduler.<version>.zip.
	 *
	 * @param string $link The download address plugins_api() gave.
	 * @return bool
	 */
	public static function package_url( $link ) {
		$link  = (string) $link;
		$parts = wp_parse_url( $link );
		if ( ! is_array( $parts ) || false !== strpos( $link, '\\' ) ) {
			return false;
		}
		if ( 'https' !== wp_parse_url( $link, PHP_URL_SCHEME ) || self::DOWNLOAD_HOST !== wp_parse_url( $link, PHP_URL_HOST ) ) {
			return false;
		}
		foreach ( array( 'user', 'pass', 'port', 'query', 'fragment' ) as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				return false;
			}
		}
		return isset( $parts['path'] ) && 1 === preg_match( '#^/plugin/' . self::SLUG . '(\.[0-9][0-9A-Za-z.-]*)?\.zip$#D', $parts['path'] );
	}

	/**
	 * Downloads and unpacks the plugin with WordPress's installer and its silent skin, as WordPress's own plugin install
	 * does: no screen, no prompt; a host that needs FTP credentials not in wp-config.php fails here. A folder of the
	 * plugin's name that holds no valid plugin is overwritten; one that holds another plugin is left alone. What was
	 * unpacked is removed again when it is not the plugin's main file.
	 *
	 * @return bool
	 */
	private static function download() {
		// The folders that hold a plugin now: none of them is ever removed below.
		$before = array();
		foreach ( array_keys( self::plugins() ) as $file ) {
			$before[ strtok( (string) $file, '/' ) ] = true;
		}
		if ( isset( $before[ self::SLUG ] ) ) {
			// Another plugin lives in the plugin's folder: never overwritten.
			return false;
		}
		gorilla_search_admin_api( 'install' );
		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => self::SLUG,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) || ! is_object( $api ) || empty( $api->download_link ) || ! self::package_url( $api->download_link ) ) {
			return false;
		}
		$link = (string) $api->download_link;
		// Installed meanwhile (another administrator, WordPress's own screen): only activated.
		wp_clean_plugins_cache();
		if ( self::installed() ) {
			return true;
		}
		$refused = false;
		// The plugins folder as WordPress's installer names it: a symbolic link of the plugin's name stops the install
		// before any download; a real folder of that name, which holds no valid plugin, is overwritten.
		$options = static function ( $options ) use ( &$refused ) {
			$base   = isset( $options['destination'] ) ? (string) $options['destination'] : '';
			$folder = trailingslashit( $base ) . self::SLUG;
			if ( '' === $base || is_link( $folder ) ) {
				$refused            = true;
				$options['package'] = '';
				return $options;
			}
			$options['clear_destination'] = is_dir( $folder );
			return $options;
		};
		// Only an archive whose folder is the plugin's slug is unpacked; anything else is refused before any folder is
		// cleared.
		$source = static function ( $source ) {
			if ( is_wp_error( $source ) || self::SLUG === basename( untrailingslashit( (string) $source ) ) ) {
				return $source;
			}
			return new \WP_Error( 'gorilla_search_not_the_package' );
		};
		// The checked address only, and no redirect away from it.
		$no_redirect = static function ( $args, $url ) use ( $link ) {
			if ( $link === $url ) {
				$args['redirection'] = 0;
			}
			return $args;
		};
		add_filter( 'upgrader_package_options', $options );
		add_filter( 'upgrader_source_selection', $source, 20 );
		add_filter( 'http_request_args', $no_redirect, 10, 2 );
		try {
			$skin     = new \WP_Ajax_Upgrader_Skin();
			$upgrader = new \Plugin_Upgrader( $skin );
			$result   = $upgrader->install( $link );
		} finally {
			remove_filter( 'upgrader_package_options', $options );
			remove_filter( 'upgrader_source_selection', $source, 20 );
			remove_filter( 'http_request_args', $no_redirect, 10 );
		}
		wp_clean_plugins_cache();
		if ( $refused ) {
			return false;
		}
		if ( Plugin::ACTION_SCHEDULER_PLUGIN !== $upgrader->plugin_info() ) {
			self::remove_unpacked( $upgrader, $before );
			return false;
		}
		if ( true !== $result || is_wp_error( $skin->result ) || $skin->get_errors()->has_errors() ) {
			return false;
		}
		return self::installed();
	}

	/**
	 * Removes the folder the installer unpacked when it is not the plugin it was asked for: one folder directly in the
	 * plugins folder that held no plugin before, by its path on the files API's own file system.
	 *
	 * @param \Plugin_Upgrader   $upgrader The installer that ran.
	 * @param array<string,bool> $before   The folders that held a plugin before the install.
	 */
	private static function remove_unpacked( $upgrader, array $before ) {
		global $wp_filesystem;
		$result = is_array( $upgrader->result ) ? $upgrader->result : array();
		$name   = isset( $result['destination_name'] ) ? (string) $result['destination_name'] : '';
		$path   = isset( $result['remote_destination'] ) ? (string) $result['remote_destination'] : '';
		if ( '' === $name || '' === $path || 1 !== preg_match( '#^[A-Za-z0-9._-]+$#D', $name ) || '.' === $name[0] || isset( $before[ $name ] ) || ! is_object( $wp_filesystem ) ) {
			return;
		}
		if ( untrailingslashit( wp_normalize_path( $path ) ) !== untrailingslashit( wp_normalize_path( (string) $wp_filesystem->wp_plugins_dir() ) ) . '/' . $name ) {
			return;
		}
		$wp_filesystem->delete( $path, true );
		wp_clean_plugins_cache();
	}

	/**
	 * Activates the installed plugin on this site; true when it is active already.
	 *
	 * @return bool
	 */
	private static function activate() {
		if ( is_plugin_active( Plugin::ACTION_SCHEDULER_PLUGIN ) ) {
			return true;
		}
		return null === activate_plugin( Plugin::ACTION_SCHEDULER_PLUGIN );
	}

	/**
	 * The button "Install and activate Action Scheduler" (admin_post_gorilla_search_finish_update): installs and
	 * activates the helper in one step and returns to the plugin's page (the Plugins screen for a user who may not open that page). POST only (405 else),
	 * then the capability, then the nonce.
	 */
	public static function handle_finish() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			wp_die( esc_html__( 'This form is sent with POST only.', 'gorilla-search' ), '', array( 'response' => 405 ) );
		}
		if ( ! self::may_install() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::FINISH_ACTION );
		$had = Plugin::background();
		if ( self::install() && ! $had && Plugin::background() && null !== Connection::get() ) {
			// Installed now, after a connect that could not queue its background work (its own install failed): what
			// is owed is queued at once, not at the next admin page's recovery: the first index (or the rest of one,
			// Indexer::recover()) and the daily status check.
			Indexer::recover();
			Licence::sync();
		}
		wp_safe_redirect( current_user_can( Page::capability() ) ? Page::url() : admin_url( 'plugins.php' ) );
		exit;
	}
}
