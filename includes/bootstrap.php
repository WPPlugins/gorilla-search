<?php
/**
 * File: includes/bootstrap.php
 * Version: 0.1.33
 * Description: The plugin's start, shared by both editions: the main file defines the edition and
 *              GORILLA_SEARCH_FILE, then requires this. Constants, the PHP and WordPress floor with an admin notice
 *              instead of a fatal error, the edition (gorilla_search_is_pro()), the class map loader (only the listed
 *              files can load; a class name never becomes a path; a module's own classes are merged here) and
 *              GorillaSearch\Plugin::boot(). Action Scheduler is not bundled: the site's own copy runs the queue
 *              (WooCommerce's, or the Action Scheduler plugin), and without one the plugin queues nothing. The
 *              translation guard (Core\Placeholders) is hooked first, before anything is translated, the floor's notice
 *              included: a translation whose placeholders do not fit gives the English text.
 *
 * @package gorilla-search
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'GORILLA_SEARCH_PATH', plugin_dir_path( GORILLA_SEARCH_FILE ) );
define( 'GORILLA_SEARCH_URL', plugin_dir_url( GORILLA_SEARCH_FILE ) );
define( 'GORILLA_SEARCH_MIN_PHP', '7.4' );
define( 'GORILLA_SEARCH_MIN_WP', '6.9' );

// Every translation of the plugin's domain is checked before a format call fills it (includes/Core/Placeholders.php).
require_once GORILLA_SEARCH_PATH . 'includes/Core/Placeholders.php';
GorillaSearch\Core\Placeholders::hook();

/**
 * The address of a page in the plugin's guide at docs.gorillaplugins.com (section `search`, as the guide's
 * repository lays out its pages and their addresses). Every help link is built here, called with plain strings, so each can be checked against the guide.
 *
 * @param string $page   Optional page slug, for example 'getting-started'. Empty for the guide's home page.
 * @param string $anchor Optional heading anchor on that page, without the '#'.
 * @return string
 */
function gorilla_search_docs_url( $page = '', $anchor = '' ) {
	$url = 'https://docs.gorillaplugins.com/search/' . ( '' === $page ? '' : $page . '/' );
	return '' === $anchor ? $url : $url . '#' . $anchor;
}

/**
 * Whether this PHP and WordPress meet the floor. Written for any PHP that can parse it, so an old host gets a
 * notice, not a fatal error.
 *
 * @return bool
 */
function gorilla_search_requirements_met() {
	global $wp_version;
	return version_compare( PHP_VERSION, GORILLA_SEARCH_MIN_PHP, '>=' )
		&& version_compare( isset( $wp_version ) ? $wp_version : '0', GORILLA_SEARCH_MIN_WP, '>=' );
}

if ( ! gorilla_search_requirements_met() ) {
	add_action(
		'admin_notices',
		function () {
			// On the Plugins screen only, in both editions: nothing on the Dashboard.
			global $pagenow;
			if ( ! current_user_can( 'activate_plugins' ) || 'plugins.php' !== $pagenow ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: PHP version, 2: WordPress version. */
						__( 'Gorilla Search needs PHP %1$s and WordPress %2$s or newer. It is installed but does nothing until the site is updated.', 'gorilla-search' ),
						GORILLA_SEARCH_MIN_PHP,
						GORILLA_SEARCH_MIN_WP
					)
				)
			);
		}
	);
	return;
}

/**
 * The classes a module adds to the class map (class => file under includes/), read once; empty when there is no
 * module, as in the free edition. A plain function, because it runs before the plugin boots.
 *
 * @return array<string,string> The module's classes and their files; empty without one.
 */
function gorilla_search_pro_classes() {
	static $classes = null;
	if ( null === $classes ) {
		$classes = array();
	}
	return $classes;
}

/**
 * Whether this copy runs as Gorilla Search Pro: the main file says so and Pro's module is here and complete
 * (gorilla_search_pro_classes()).
 *
 * @return bool
 */
function gorilla_search_is_pro() {
	return array() !== gorilla_search_pro_classes();
}

/**
 * The classes of the plugin and their files. Only these load; a class name never becomes a path.
 *
 * @return array<string,string> Class => file under includes/.
 */
function gorilla_search_class_map() {
	$map = array(
		'GorillaSearch\\Plugin'                        => 'Plugin.php',
		'GorillaSearch\\Core\\Request'                 => 'Core/Request.php',
		'GorillaSearch\\Core\\Placeholders'            => 'Core/Placeholders.php',
		'GorillaSearch\\Core\\Settings'                => 'Core/Settings.php',
		'GorillaSearch\\Core\\Activation'              => 'Core/Activation.php',
		'GorillaSearch\\Core\\Uninstall'               => 'Core/Uninstall.php',
		'GorillaSearch\\Core\\Upgrade'                 => 'Core/Upgrade.php',
		'GorillaSearch\\Core\\Options'                 => 'Core/Options.php',
		'GorillaSearch\\Core\\Identifiers'             => 'Core/Identifiers.php',
		'GorillaSearch\\Core\\Crypto'                  => 'Core/Crypto.php',
		'GorillaSearch\\Core\\FailureRun'              => 'Core/FailureRun.php',
		'GorillaSearch\\Core\\HostGuard'               => 'Core/HostGuard.php',
		'GorillaSearch\\Core\\Connection'              => 'Core/Connection.php',
		'GorillaSearch\\Core\\Client'                  => 'Core/Client.php',
		'GorillaSearch\\Core\\ScopedKey'               => 'Core/ScopedKey.php',
		'GorillaSearch\\Core\\ControlPlane'            => 'Core/ControlPlane.php',
		'GorillaSearch\\Core\\PendingRelease'          => 'Core/PendingRelease.php',
		'GorillaSearch\\Core\\SearchBox'               => 'Core/SearchBox.php',
		'GorillaSearch\\Core\\NotFound'                => 'Core/NotFound.php',
		'GorillaSearch\\Core\\PageCache'               => 'Core/PageCache.php',
		'GorillaSearch\\Core\\Licence'                 => 'Core/Licence.php',
		'GorillaSearch\\Core\\SiteMark'                => 'Core/SiteMark.php',
		'GorillaSearch\\Core\\LicenceKeys'             => 'Core/LicenceKeys.php',
		'GorillaSearch\\Core\\Links'                   => 'Core/Links.php',
		'GorillaSearch\\Core\\Edition'                 => 'Core/Edition.php',
		'GorillaSearch\\Core\\Index\\Source'           => 'Core/Index/Source.php',
		'GorillaSearch\\Core\\Index\\Countable_Source' => 'Core/Index/Countable_Source.php',
		'GorillaSearch\\Core\\Index\\Sources'          => 'Core/Index/Sources.php',
		'GorillaSearch\\Core\\Index\\Hash'             => 'Core/Index/Hash.php',
		'GorillaSearch\\Core\\Index\\Content'          => 'Core/Index/Content.php',
		'GorillaSearch\\Core\\Index\\Cap'              => 'Core/Index/Cap.php',
		'GorillaSearch\\Core\\Index\\Capped'           => 'Core/Index/Capped.php',
		'GorillaSearch\\Core\\Index\\Queue'            => 'Core/Index/Queue.php',
		'GorillaSearch\\Core\\Index\\Indexer'          => 'Core/Index/Indexer.php',
		'GorillaSearch\\Core\\Index\\Repair'           => 'Core/Index/Repair.php',
		'GorillaSearch\\Core\\Index\\Tables'           => 'Core/Index/Tables.php',
		'GorillaSearch\\Core\\Index\\Cli'              => 'Core/Index/Cli.php',
		'GorillaSearch\\Core\\Search\\Breaker'         => 'Core/Search/Breaker.php',
		'GorillaSearch\\Core\\Search\\Answer'          => 'Core/Search/Answer.php',
		'GorillaSearch\\Core\\Search\\Search'          => 'Core/Search/Search.php',
		'GorillaSearch\\Core\\Search\\Fields'          => 'Core/Search/Fields.php',
		'GorillaSearch\\Core\\Search\\FoundNothing'    => 'Core/Search/FoundNothing.php',
		'GorillaSearch\\Core\\Search\\HourCount'       => 'Core/Search/HourCount.php',
		'GorillaSearch\\Core\\Search\\SearchCount'     => 'Core/Search/SearchCount.php',
		'GorillaSearch\\Core\\Search\\Automated'       => 'Core/Search/Automated.php',
		'GorillaSearch\\Admin\\Page'                   => 'Admin/Page.php',
		'GorillaSearch\\Admin\\Connect'                => 'Admin/Connect.php',
		'GorillaSearch\\Admin\\PrefixInUse'            => 'Admin/PrefixInUse.php',
		'GorillaSearch\\Admin\\Helper'                 => 'Admin/Helper.php',
		'GorillaSearch\\Admin\\SettingsBackup'         => 'Admin/SettingsBackup.php',
		'GorillaSearch\\Admin\\Setup'                  => 'Admin/Setup.php',
		'GorillaSearch\\Admin\\Status'                 => 'Admin/Status.php',
		'GorillaSearch\\Admin\\Texts'                  => 'Admin/Texts.php',
		'GorillaSearch\\Admin\\PlanNotices'            => 'Admin/PlanNotices.php',
		'GorillaSearch\\Admin\\Indexing'               => 'Admin/Indexing.php',
		'GorillaSearch\\Admin\\Overview'               => 'Admin/Overview.php',
		'GorillaSearch\\Admin\\ConnectNotice'          => 'Admin/ConnectNotice.php',
	);
	// A module's classes, when one is loaded; the foundation's own keep their files.
	return $map + gorilla_search_pro_classes();
}

spl_autoload_register(
	function ( $class_name ) {
		$map = gorilla_search_class_map();
		if ( isset( $map[ $class_name ] ) ) {
			require_once GORILLA_SEARCH_PATH . 'includes/' . $map[ $class_name ]; // refused-php: allow (class map).
		}
	}
);

register_activation_hook( GORILLA_SEARCH_FILE, array( 'GorillaSearch\\Core\\Activation', 'activate' ) );
register_deactivation_hook( GORILLA_SEARCH_FILE, array( 'GorillaSearch\\Core\\Activation', 'deactivate' ) );

// A module, when there is one, hooks itself in and gives its classes before the plugin boots.
gorilla_search_pro_classes();
GorillaSearch\Plugin::boot();
