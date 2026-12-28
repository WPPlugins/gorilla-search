<?php
/**
 * File: includes/editions.php
 * Version: 0.1.29
 * Edition Guard: 1
 * Description: How the two editions meet on one site. Each main file asks it first, before anything is declared:
 *              ( require __DIR__ . '/includes/editions.php' )( $edition, __FILE__ ) answers true when that copy must
 *              stop at once. It declares no class or constant and one function only, gorilla_search_admin_api(), behind
 *              function_exists() so the two copies on a site never collide: its closures need it whether or not this
 *              copy goes on to load includes/bootstrap.php, and the rest of the plugin uses it too. It returns one
 *              closure, which adds hooks only.
 *
 *              The Edition Guard header above is the generation of the rules this file follows, a whole number. A copy
 *              whose generation is at least $trusted (below) is current: it stands aside beside Pro without a word, and
 *              its uninstall keeps what Pro uses (it knows both editions' text domains). A copy of a later generation
 *              counts as current too, so a free copy updated before Pro stays active. Raise the generation when the
 *              way two copies meet changes; raise $trusted only when the copies below it stop being safe beside Pro.
 *              A copy whose file has no such header (the early builds) is generation 0, an older copy.
 *
 *              The free edition stands aside when Gorilla Search Pro is already loaded, or is active on this site or the
 *              network with its main file (gorilla-search-pro.php, in any folder, a valid entry whose Text Domain is
 *              either edition's, as Pro's was gorilla-search before it had its own) in place: WordPress loads the network's plugins first, so a network's free edition
 *              can come before a site's Pro, and a folder of another name can sort after gorilla-search/. It also stands
 *              aside for an active copy with no includes/editions.php at all, which would declare everything again; that
 *              copy runs alone. It then registers no hook at all: no screen, no notice, no work. WordPress keeps showing
 *              it active, and Pro never deactivates it.
 *
 *              While Pro is updated, its files are gone for a moment ("Replace current with uploaded" deletes its
 *              folder before copying the new one) or it is inactive for a moment (a single update deactivates it
 *              silently until the update screen activates it again; bulk and automatic updates run in maintenance
 *              mode). A visitor's request in that window must not start the free edition, whose upgrade step would
 *              switch the site's shared settings to the free edition and back. So Pro keeps a mark:
 *              gorilla_search_pro_seen, the time it last ran while active, in an admin request, cron or WP-CLI,
 *              written at most every five minutes (autoloaded, so reading it costs nothing), as a network option
 *              while Pro is network-active. Every update started in such a request finds the mark fresh. The free
 *              edition stands aside while the mark (the site's or the network's) is younger than fifteen minutes; an
 *              older or missing mark lets it start. An update that starts outside such a request on the site after
 *              fifteen quiet minutes (Pro active on one network site only, updated by the main site's automatic
 *              updates) can let the free edition run during the update, and Pro switches the site back after it.
 *              Deactivating Pro on purpose (the Plugins screen, the network's, WP-CLI) runs its deactivation hook,
 *              which deletes the mark at that level, so the free edition starts on the next request on every site; an
 *              update's silent deactivation runs no hook. A Pro stopped any other way (an update that failed and left
 *              it inactive, its folder deleted by hand) gives way to the free edition fifteen minutes after it last
 *              ran in such a request; until then neither edition searches. Maintenance mode needs no check of its
 *              own: WordPress answers every other request with its maintenance page before any plugin loads.
 *
 *              A Pro that stops on this site's PHP or WordPress version has
 *              already defined GORILLA_SEARCH_FILE and says so in its own notice (the free edition needs the same
 *              versions); a Pro paused by WordPress's recovery mode is paused for the recovering administrator only, and
 *              WordPress names it there. The free edition does not start in its place: it would take the site's shared
 *              settings over to the free edition (the switch of edition) for every visitor.
 *
 *
 * @package gorilla-search
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! function_exists( 'gorilla_search_admin_api' ) ) {
	/**
	 * Loads WordPress's own admin functions where this request has not loaded them yet (cron, WP-CLI, the front end):
	 * 'plugin' for get_plugins(), deactivate_plugins() and wp_clean_plugins_cache(), 'files' for WP_Filesystem(),
	 * 'install' for WordPress's plugin installer (its directory lookup and upgrader classes, with 'plugin' and 'files'). The
	 * only place the plugin names a file under WordPress's own folder. Declared here, not in includes/bootstrap.php:
	 * this file's hooks stay when the copy stops before the bootstrap (it stands aside for an older copy).
	 *
	 * A contract between versions: the first copy loaded on a site declares this function for both editions, which
	 * may be at different versions, so a newer copy's code can run with an older copy's function. Its three parts are
	 * frozen: never changed, never added to. A later version that needs another of WordPress's files declares a new
	 * function of its own name; it never asks this one for a new part. A part this function does not know loads
	 * nothing.
	 *
	 * @param string $part 'plugin', 'files' or 'install'.
	 */
	function gorilla_search_admin_api( $part ) {
		if ( 'install' === $part ) {
			// WordPress loads these files the same way, so require_once never loads one twice.
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			return;
		}
		if ( 'files' === $part ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			return;
		}
		if ( 'plugin' === $part && ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}
}

return static function ( $edition, $file ) {
	$seen_key = 'gorilla_search_pro_seen';
	$own      = plugin_basename( $file );
	// The plugins folder as WordPress sees it, links unresolved: the other copy's files are read by the name WordPress
	// lists them under, active or not, and WordPress has no function that gives another plugin's path by that name.
	// It is this file's path less its own name in WordPress's list (plugin_basename()). A plugin folder reached
	// through a link is first mapped back to the folder WordPress lists, as plugin_basename() maps it (the links
	// WordPress registered while loading the plugins, longest first), so the folder is WordPress's own, not the
	// link's target. plugin_basename() strips the must-use folder as well as the plugins folder, so a copy counts as
	// one of the plugins folder only when its name there has a folder (gorilla-search/gorilla-search.php) and what
	// is left is not the must-use folder nor the root of a path (a network share's path starts with two slashes). A
	// must-use copy, or a copy loaded from anywhere else (plugin_basename() then gives its whole path, so nothing is
	// left before it), is not in the plugins folder: it finds that folder from the active plugins instead (below).
	$plugin_dir = '';
	$own_path   = wp_normalize_path( $file );
	$links      = isset( $GLOBALS['wp_plugin_paths'] ) && is_array( $GLOBALS['wp_plugin_paths'] ) ? $GLOBALS['wp_plugin_paths'] : array();
	arsort( $links );
	foreach ( $links as $listed => $real ) {
		$real = wp_normalize_path( (string) $real );
		if ( '' !== $real && 0 === strpos( $own_path, $real . '/' ) ) {
			$own_path = wp_normalize_path( (string) $listed ) . substr( $own_path, strlen( $real ) );
			break;
		}
	}
	$own_tail = '/' . $own;
	if ( false !== strpos( $own, '/' ) && strlen( $own_path ) > strlen( $own_tail ) && substr( $own_path, -strlen( $own_tail ) ) === $own_tail ) {
		$plugin_dir = substr( $own_path, 0, -strlen( $own_tail ) );
		if ( '' === trim( $plugin_dir, '/' ) || ( defined( 'WPMU_PLUGIN_DIR' ) && untrailingslashit( wp_normalize_path( (string) WPMU_PLUGIN_DIR ) ) === $plugin_dir ) ) {
			$plugin_dir = '';
		}
	}
	// This copy's own entry in the active lists, compared with theirs to tell itself from another copy: its name only
	// when it is a plugin of the plugins folder. A copy anywhere else is never in those lists, and its name there
	// (gorilla-search/gorilla-search.php for a must-use copy in a folder) may be another copy's entry, so it has none.
	$own_entry = '' !== $plugin_dir ? $own : '';

	// The plugins active on this site and on the network, as WordPress's lists name them.
	$active_list = static function () {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_map( 'strval', $active );
	};

	// A copy outside the plugins folder (must-use copies load before every other plugin) still has to see the copies
	// active there: an active Pro the free copy stands aside for, an older copy without the edition guard that Pro
	// waits for, an older copy whose deletion Pro stops. It finds the plugins folder in the full paths WordPress loads
	// the active plugins from (these functions exist from the start of loading): each is the plugins folder, a slash
	// and the plugin's name in the active list. The folder most of those paths share is the one; a path that matches
	// no name adds nothing. Names with a folder vote first: a loose name (shop.php) also matches a file of that name
	// inside a plugin's folder, so loose names vote only when no name with a folder matches. With no active plugin in
	// place the folder stays '': no other copy is active there then.
	if ( '' === $plugin_dir ) {
		$paths = function_exists( 'wp_get_active_and_valid_plugins' ) ? (array) wp_get_active_and_valid_plugins() : array();
		if ( is_multisite() && function_exists( 'wp_get_active_network_plugins' ) ) {
			$paths = array_merge( $paths, (array) wp_get_active_network_plugins() );
		}
		$names = $active_list();
		$votes = array();
		foreach ( array( true, false ) as $in_folder ) {
			foreach ( $paths as $path ) {
				$path = wp_normalize_path( (string) $path );
				foreach ( $names as $name ) {
					$tail = '/' . $name;
					if ( ( false !== strpos( $name, '/' ) ) === $in_folder && '/' !== $tail && strlen( $path ) > strlen( $tail ) && substr( $path, -strlen( $tail ) ) === $tail ) {
						$dir           = substr( $path, 0, -strlen( $tail ) );
						$votes[ $dir ] = ( isset( $votes[ $dir ] ) ? $votes[ $dir ] : 0 ) + 1;
					}
				}
			}
			if ( array() !== $votes ) {
				break;
			}
		}
		if ( array() !== $votes ) {
			$plugin_dir = (string) array_search( max( $votes ), $votes, true );
		}
	}

	// Whether an installed plugin is a copy of Gorilla Search (any edition, any version): its Text Domain is either
	// edition's. When a copy is to be deactivated or its deletion stopped ($strict, rare events), WordPress's list of
	// plugins decides, read at most once per request; to decide only whether to stand aside, that one file's header
	// is read as the list would read it, never the whole plugins folder. Pro writes its mark in an admin request
	// (admin-ajax.php included, which visitors reach too), cron or WP-CLI ($deciding).
	$deciding = is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	$is_ours  = static function ( $plugin, $strict = false ) use ( $plugin_dir ) {
		static $plugins = null;
		if ( ! $strict ) {
			$file = $plugin_dir . '/' . $plugin;
			$data = is_file( $file ) ? get_file_data( $file, array( 'domain' => 'Text Domain' ) ) : array( 'domain' => '' );
			return in_array( $data['domain'], array( 'gorilla-search', 'gorilla-search-pro' ), true );
		}
		if ( null === $plugins ) {
			gorilla_search_admin_api( 'plugin' );
			$plugins = get_plugins();
		}
		return isset( $plugins[ $plugin ]['TextDomain'] ) && in_array( $plugins[ $plugin ]['TextDomain'], array( 'gorilla-search', 'gorilla-search-pro' ), true );
	};

	// Whether an active entry is a copy of ours with no includes/editions.php at all (a copy from
	// before the two editions existed): beside another copy it would declare everything again, so the other copy stands aside and it runs
	// alone until it is deactivated. Whether it is ours is asked only for an entry named as a main file of ours whose
	// file is there and whose folder has no edition guard.
	$unguarded = static function ( $entry ) use ( $own_entry, $plugin_dir, $is_ours ) {
		$folder = dirname( $entry );
		if ( $own_entry === $entry || '' === $plugin_dir || '.' === $folder || ! in_array( basename( $entry ), array( 'gorilla-search.php', 'gorilla-search-pro.php' ), true ) ) {
			return false;
		}
		// WordPress loads no entry whose file is gone.
		return is_file( $plugin_dir . '/' . $entry ) && ! is_file( $plugin_dir . '/' . $folder . '/includes/editions.php' ) && $is_ours( $entry );
	};

	// Whether a copy is already loaded.
	$loaded = defined( 'GORILLA_SEARCH_FILE' );

	if ( 'free' === $edition ) {
		if ( $loaded ) {
			// Pro or another copy of the free edition is loaded: nothing is declared twice, no hook is added, and nothing
			// is said.
			return true;
		}
		$entries = '' !== $plugin_dir ? $active_list() : array();
		// Pro active in its own folder, trusted by its name, loads later in this request.
		$main = $plugin_dir . '/gorilla-search-pro/gorilla-search-pro.php';
		if ( in_array( 'gorilla-search-pro/gorilla-search-pro.php', $entries, true ) && is_readable( $main ) ) {
			return true;
		}
		// Pro ran here a moment ago: an update of Pro may be under way, so nothing starts in its place. A Pro active on
		// the network keeps its mark there.
		foreach ( array( false, true ) as $network ) {
			if ( $network && ! is_multisite() ) {
				continue;
			}
			$seen = (int) ( $network ? get_site_option( $seen_key, 0 ) : get_option( $seen_key, 0 ) );
			if ( $seen > time() - 15 * MINUTE_IN_SECONDS && $seen <= time() + MINUTE_IN_SECONDS ) {
				return true;
			}
		}
		foreach ( $entries as $entry ) {
			// Pro active in another folder: a valid entry, its file in place, a copy of ours (Pro's text domain was
			// gorilla-search before it had its own).
			if ( 'gorilla-search-pro.php' === basename( $entry ) && '.' !== dirname( $entry ) && 0 === validate_file( $entry ) && is_file( $plugin_dir . '/' . $entry ) && $is_ours( $entry ) ) {
				return true;
			}
			if ( $unguarded( $entry ) ) {
				// A copy with no guard runs alone.
				return true;
			}
		}
		return false;
	}

};
