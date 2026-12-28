<?php
/**
 * File: includes/Core/Search/SearchCount.php
 * Version: 0.1.5
 * Description: Overview's "Searches this week": the results pages of the last
 *              7 times 24 hours that Gorilla Search answered, the first page of a plain search not narrowed by a
 *              filter, never by someone who runs the site, whatever they found. Search::pre_query() records it where
 *              it may record a found-nothing search. Numbers only (HourCount): no words, no visitor, nothing sent
 *              anywhere. Without a persistent object cache a busy hour is sampled (its first searches, then one a minute:
 *              HourCount): a floor, never more than the searches made, and never below the found-nothing count,
 *              which counts only searches this count took. Suggestions go from the browser straight to the search
 *              server and are not counted. A
 *              connection to another place, a disconnect and deactivation forget it; uninstall deletes the row (the
 *              gorilla_search_ prefix).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

defined( 'ABSPATH' ) || exit;

/**
 * The weekly search count.
 */
final class SearchCount {

	/** The row: array( hour number => searches ), autoload off. */
	const OPTION = 'gorilla_search_searches';

	/**
	 * When counting began on this site (the update that added the count, or a new install; Upgrade::maybe_run()): until a week has
	 * passed, Overview says the figure counts since then, beside a found-nothing count that may hold more days.
	 */
	const SINCE = 'gorilla_search_searches_since';

	/** The cache keys' prefix (counters sc_c<hour>, the lock sc_lock). */
	const PREFIX = 'sc_';

	/**
	 * Counts one search.
	 *
	 * @param int|null $now Unix time; now when null.
	 * @return bool Whether it was counted (HourCount::add()).
	 */
	public static function record( $now = null ) {
		return HourCount::add( self::OPTION, self::PREFIX, null === $now ? time() : (int) $now );
	}

	/**
	 * The searches of the last 7 times 24 hours.
	 *
	 * @param int|null $now Unix time; now when null.
	 * @return int
	 */
	public static function week( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		// The week is never shown below the searches that found nothing, each of which is also a search: hours an earlier
		// version stored were two samples apart.
		return max( HourCount::total( self::OPTION, self::PREFIX, $now ), HourCount::total( FoundNothing::OPTION, FoundNothing::PREFIX, $now ) );
	}

	/**
	 * Whether the week's figure is approximate: an hour of it was busy enough to be sampled (HourCount::sampled()).
	 *
	 * @return bool
	 */
	public static function sampled() {
		return HourCount::sampled( self::OPTION, time() );
	}

	/**
	 * When counting began, if that is less than a week ago; else 0.
	 *
	 * @param int|null $now Unix time; now when null.
	 * @return int
	 */
	public static function since( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$since = (int) get_option( self::SINCE, 0 );
		// Never after the first search counted: the date is noted by the first admin or cron request after the update,
		// and the shop's searches may come first.
		$first = HourCount::first( self::OPTION, $now );
		$since = $since > 0 && $first > 0 ? min( $since, $first ) : $since;
		return $since > $now - HourCount::WINDOW && $since <= $now ? $since : 0;
	}

	/**
	 * Notes when counting began, once (the upgrade step).
	 */
	public static function start() {
		add_option( self::SINCE, time(), '', false );
	}

	/**
	 * Deletes the count, its counters and its since date (deactivation: nothing is counted while the plugin is off, and
	 * activation notes the date again).
	 */
	public static function clear() {
		HourCount::forget( self::OPTION, self::PREFIX );
		delete_option( self::SINCE );
	}

	/**
	 * Deletes the count, and its counters in a persistent cache; counting begins again now, so Overview says since when
	 * for the next week.
	 */
	public static function forget() {
		HourCount::forget( self::OPTION, self::PREFIX );
		update_option( self::SINCE, time(), false );
	}
}
