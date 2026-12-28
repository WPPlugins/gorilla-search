<?php
/**
 * File: uninstall.php
 * Version: 0.1.26
 * Description: Runs when the plugin is deleted from the Plugins screen (GorillaSearch\Core\Uninstall): always removes
 *              the scheduled actions; removes the options and transients, after telling the Gorilla Search service when
 *              connected by license, only where the site's "Delete all data" switch is on; with it off, what a
 *              deactivation clears goes too (Search\HourCount, FoundNothing, SearchCount loaded). The search index on
 *              the Typesense server stays. While another copy of Gorilla Search is loaded or installed (either edition,
 *              as WordPress's list of plugins names it), nothing shared is removed and nothing is sent. The guard comes
 *              first, in plain code that declares nothing, and on the clean-up path each class is required only when it
 *              is not declared yet. The rows of a feature this version no longer has go on every site whatever the
 *              switch says (Core\Upgrade::remove_older_rows(), from Core\Uninstall).
 *              The rows and cron event of Pro's reports go whatever the switch says, in both editions, by their
 *              written-out names (Core\Uninstall::unschedule()), so no class of Pro's sender is loaded here.
 *
 * @package gorilla-search
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
// Another copy of Gorilla Search loaded in this request (the other edition active, or deleted in the same request) shares
// every row, key and action, and its classes have the same names: nothing is required or removed.
if ( defined( 'GORILLA_SEARCH_FILE' ) && realpath( dirname( GORILLA_SEARCH_FILE ) ) !== realpath( __DIR__ ) ) {
	return;
}

// Any other copy still installed, in any folder, as WordPress lists its plugins: a main file of ours whose Text Domain
// is either edition's. The two editions share the settings, the connection and its keys, the index state and the
// scheduled actions, so they stay until the last copy is deleted. The list is read again, not from this request's
// cache: a copy deleted earlier in the same request (both editions deleted together) no longer counts. WordPress runs
// this file from uninstall_plugin(), whose own file defines get_plugins(). A list that does not hold this plugin, still
// installed while this file runs, was not read whole (a plugins folder that cannot be listed): nothing is removed on a
// guess.
wp_clean_plugins_cache( false );
$gorilla_search_plugins = get_plugins();
if ( ! isset( $gorilla_search_plugins[ WP_UNINSTALL_PLUGIN ] ) ) {
	return;
}
foreach ( $gorilla_search_plugins as $gorilla_search_plugin => $gorilla_search_header ) {
	$gorilla_search_plugin = (string) $gorilla_search_plugin;
	$gorilla_search_folder = dirname( $gorilla_search_plugin );
	if ( WP_UNINSTALL_PLUGIN === $gorilla_search_plugin || '.' === $gorilla_search_folder || basename( __DIR__ ) === $gorilla_search_folder ) {
		continue;
	}
	if ( in_array( basename( $gorilla_search_plugin ), array( 'gorilla-search.php', 'gorilla-search-pro.php' ), true )
		&& isset( $gorilla_search_header['TextDomain'] ) && in_array( $gorilla_search_header['TextDomain'], array( 'gorilla-search', 'gorilla-search-pro' ), true ) ) {
		return;
	}
}

// The clean-up: each class only when it is not declared yet (this copy loaded itself earlier in the request, as WP-CLI's
// uninstall --deactivate does). Pro's part, when its folder is here, gives an own server's license activation back
// (the Pro module's uninstall step); the free zip has none.
if ( ! class_exists( 'GorillaSearch\\Core\\Settings', false ) ) {
	require_once __DIR__ . '/includes/Core/Settings.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Upgrade', false ) ) {
	require_once __DIR__ . '/includes/Core/Upgrade.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Crypto', false ) ) {
	require_once __DIR__ . '/includes/Core/Crypto.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\HostGuard', false ) ) {
	require_once __DIR__ . '/includes/Core/HostGuard.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Options', false ) ) {
	require_once __DIR__ . '/includes/Core/Options.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Connection', false ) ) {
	require_once __DIR__ . '/includes/Core/Connection.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Client', false ) ) {
	require_once __DIR__ . '/includes/Core/Client.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\FailureRun', false ) ) {
	require_once __DIR__ . '/includes/Core/FailureRun.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\ControlPlane', false ) ) {
	require_once __DIR__ . '/includes/Core/ControlPlane.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Licence', false ) ) {
	require_once __DIR__ . '/includes/Core/Licence.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\LicenceKeys', false ) ) {
	require_once __DIR__ . '/includes/Core/LicenceKeys.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\PendingRelease', false ) ) {
	require_once __DIR__ . '/includes/Core/PendingRelease.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Search\\HourCount', false ) ) {
	require_once __DIR__ . '/includes/Core/Search/HourCount.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Search\\FoundNothing', false ) ) {
	require_once __DIR__ . '/includes/Core/Search/FoundNothing.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Search\\SearchCount', false ) ) {
	require_once __DIR__ . '/includes/Core/Search/SearchCount.php';
}
if ( ! class_exists( 'GorillaSearch\\Core\\Uninstall', false ) ) {
	require_once __DIR__ . '/includes/Core/Uninstall.php';
}

GorillaSearch\Core\Uninstall::run();
