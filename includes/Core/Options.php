<?php
/**
 * File: includes/Core/Options.php
 * Version: 0.1.3
 * Description: One fresh read of an option: its own cache entry deleted, then get_option(), so a value
 *              another request wrote while this one waited is seen, with or without a persistent object cache. The
 *              licence code's and the scoped key's compare-and-swap reads, the stop's fresh reads and the index state
 *              read fresh use it. No SQL of its own and no other cache entry touched. The stale notoptions race is
 *              closed at its root instead: the connection, the stop and the index state keep their rows
 *              while the plugin is active (empty means none), so a notoptions list never marks them.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Fresh option reads.
 */
final class Options {

	/**
	 * The option as stored now: its own cache entry is deleted, then get_option() reads it again. The notoptions
	 * entry is never touched: the rows read fresh always exist while the plugin is active (Activation::add_rows()),
	 * so it never marks them.
	 *
	 * @phpstan-impure
	 * @param string $name          The option's name.
	 * @param mixed  $default_value What a missing option reads as.
	 * @return mixed
	 */
	public static function fresh( $name, $default_value = false ) {
		wp_cache_delete( (string) $name, 'options' );
		return get_option( (string) $name, $default_value );
	}
}
