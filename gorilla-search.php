<?php
/**
 * Plugin Name:       Gorilla Search
 * Plugin URI:        https://gorillaplugins.com/gorilla-search/
 * Description:       Fast, typo-tolerant search for your posts, pages and custom post types, with suggestions as people type. Powered by Typesense.
 * Version:           1.0.1
 * Author:            Gorilla DevOps
 * Author URI:        https://gorilladevops.com
 * Text Domain:       gorilla-search
 * Requires PHP:      7.4
 * Requires at least: 6.9
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * File: gorilla-search.php (file version 0.2.4)
 *
 * The main file of Gorilla Search, the free edition on WordPress.org. Its version and requirements above are the same
 * as Gorilla Search Pro's for the same release. The header has no Update URI (WordPress.org updates this plugin) and
 * no Domain Path (WordPress.org serves its translations). First, before anything is declared, includes/editions.php
 * says whether Gorilla Search Pro is loaded or active on this site; then this plugin stands aside and does nothing.
 * GORILLA_SEARCH_PRO is defined false only when nothing defined it first; without the Pro module the plugin stays
 * free whatever the constant says (gorilla_search_is_pro() in includes/bootstrap.php).
 *
 * @package gorilla-search
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

// Gorilla Search Pro runs on this site: this plugin stands aside (includes/editions.php).
if ( ( require __DIR__ . '/includes/editions.php' )( 'free', __FILE__ ) ) {
	return;
}

define( 'GORILLA_SEARCH_VERSION', '1.0.1' );
define( 'GORILLA_SEARCH_FILE', __FILE__ );
if ( ! defined( 'GORILLA_SEARCH_PRO' ) ) {
	define( 'GORILLA_SEARCH_PRO', false );
}

require_once __DIR__ . '/includes/bootstrap.php';
