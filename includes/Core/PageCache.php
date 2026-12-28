<?php
/**
 * File: includes/Core/PageCache.php
 * Version: 0.1.13
 * Description: Empties the site's page caches when what a cached page holds stops being right:
 *              a page with a search box carries the browser's keys and the switch's state, so Pause, switching search
 *              off, a new key and a change in the products collection's fields would otherwise reach shoppers only
 *              when the cache expires. Fires gorilla_search_page_cache_purge (for any other cache) and calls the
 *              purge functions and actions the common page-cache plugins define, when they exist (their names are
 *              in Core\Identifiers). A CDN that caches outside WordPress is not reached (a known limitation, in the guide).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The page caches' purge.
 */
final class PageCache {

	/**
	 * Empties the page caches.
	 */
	public static function purge() {
		/**
		 * Gorilla Search asks page caches to empty themselves: what cached pages hold (the search box's keys, whether
		 * suggestions are on) is no longer right.
		 */
		do_action( 'gorilla_search_page_cache_purge' );
		foreach ( Identifiers::PAGE_CACHE_FUNCTIONS as $function ) {
			// The page cache only (never another cache of the same plugin), this site's only.
			self::call( $function );
		}
		do_action( Identifiers::PAGE_CACHE_ACTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a page cache's own purge action.
		self::call( Identifiers::PAGE_CACHE_SITE_FUNCTION, array( get_current_blog_id() ) );
	}

	/**
	 * Calls a page cache's purge function when the site has it.
	 *
	 * @param string $name      The function's name (Core\Identifiers).
	 * @param array  $arguments Its arguments.
	 */
	private static function call( $name, array $arguments = array() ) {
		if ( function_exists( $name ) ) {
			call_user_func_array( $name, $arguments );
		}
	}

	/**
	 * The settings option created (add_option_gorilla_search: a fresh install's first go-live).
	 */
	public static function on_settings_added() {
		self::purge();
	}

	/** The settings a cached page holds: the switch, Pause, and what shapes the page's config and keys (the credit link too). */
	const SETTINGS = array(
		'live',
		'paused',
		'search_box',
		'post_types',
		'body_text',
		'suggest_excerpt',
		'suggest_price',
		'suggest_image',
		'suggest_time',
		'suggest_grouped',
		'not_found_box',
		'placeholder',
		'credit_link',
	);

	/**
	 * The settings hook (update_option_gorilla_search): a change in a setting a cached page holds reaches it; an
	 * unrelated setting empties nothing.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $new_value New settings.
	 */
	public static function on_settings_saved( $old_value, $new_value ) {
		$defaults = Settings::defaults();
		$old      = is_array( $old_value ) ? $old_value : array();
		$new      = is_array( $new_value ) ? $new_value : array();
		foreach ( self::SETTINGS as $name ) {
			// A setting never saved reads as its default (search_box is on before anyone chooses).
			$was = isset( $old[ $name ] ) ? $old[ $name ] : $defaults[ $name ];
			$now = isset( $new[ $name ] ) ? $new[ $name ] : $defaults[ $name ];
			if ( is_bool( $defaults[ $name ] ) ) {
				$was = ! empty( $was );
				$now = ! empty( $now );
			}
			if ( $was !== $now ) {
				self::purge();
				return;
			}
		}
	}
}
