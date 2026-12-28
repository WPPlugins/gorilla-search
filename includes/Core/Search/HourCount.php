<?php
/**
 * File: includes/Core/Search/HourCount.php
 * Version: 0.1.6
 * Description: One count of searches over the last 7 times 24 hours (now minus 604,800 seconds), shared by the
 *              found-nothing count and the weekly search count: numbers only, never words.
 *              Kept in one row without autoload (hour number => searches, under 4 KB), pruned to the window at each
 *              write. With a persistent object cache every search is kept: one atomic increment of an hour key
 *              (wp_cache_add() then wp_cache_incr(), 8 days' expiry), and the request that wins a 60-second lock moves
 *              the counters into the row, each amount taken off its counter first so none is applied twice. Without
 *              one, the first EACH searches of an hour are counted one by one, and after them one a minute (due()):
 *              a quiet site's figures are exact, a busy hour is sampled, the row is written at most about 90 times an
 *              hour and the count never exceeds the searches made. The two counts are one record: add() says whether
 *              the search was counted, and the found-nothing count and its phrases take only those
 *              (FoundNothing::record()). Each count names its row and its cache keys' prefix.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

defined( 'ABSPATH' ) || exit;

/**
 * An hour-bucket count over the last 7 days.
 */
final class HourCount {

	/** The object cache group of the hour counters and the flush lock (persistent cache only). */
	const GROUP = 'gorilla_search';

	/** An hour counter's life in the cache (seconds): past the window, so none goes before it is counted. */
	const COUNTER_LIFE = 691200;

	/** The window (seconds): the last 7 times 24 hours. */
	const WINDOW = 604800;

	/**
	 * Seconds between two writes of the row: the flush lock's life with a persistent cache, and without one the
	 * shortest time between two searches counted past an hour's first EACH.
	 */
	const EVERY = 60;

	/** The searches of an hour counted one by one without a persistent cache; after them one every EVERY seconds. */
	const EACH = 30;

	/**
	 * The rows with that rule without a persistent cache: the weekly count's and the found-nothing count's, so a
	 * burst of searches (a bot's zero-result searches) writes each row at most EACH times an hour and once a minute.
	 */
	const SAMPLED = array( SearchCount::OPTION, FoundNothing::OPTION );

	/** The row's key for the time of a sampled count's last write (the hour buckets have integer keys). */
	const WRITTEN = 'at';

	/** A last write further ahead of now than this (seconds) is a broken value, not another server's clock. */
	const SKEW = 3600;

	/**
	 * Counts one search.
	 *
	 * @param string $option The row.
	 * @param string $prefix The cache keys' prefix (counters prefix + 'c' + hour, the lock prefix + 'lock').
	 * @param int    $now    Unix time.
	 * @return bool Whether it was counted (false: past the hour's first searches, with one counted in this minute).
	 */
	public static function add( $option, $prefix, $now ) {
		$hour = intdiv( $now, HOUR_IN_SECONDS );
		if ( wp_using_ext_object_cache() ) {
			// One atomic increment; the request that wins the lock moves the counters into the row.
			$key = $prefix . 'c' . $hour;
			if ( ! wp_cache_add( $key, 1, self::GROUP, self::COUNTER_LIFE ) ) {
				wp_cache_incr( $key, 1, self::GROUP );
			}
			if ( wp_cache_add( $prefix . 'lock', 1, self::GROUP, self::EVERY ) ) {
				self::flush( $option, $prefix, $now );
			}
			return true;
		}
		$counts = self::counts( $option, $now );
		if ( in_array( $option, self::SAMPLED, true ) ) {
			// No shared counter to add to: past the hour's first searches one a minute is kept, so a busy shop writes the
			// row once a minute, not once a search.
			$stored = get_option( $option, array() );
			$last   = is_array( $stored ) && isset( $stored[ self::WRITTEN ] ) && is_int( $stored[ self::WRITTEN ] ) ? $stored[ self::WRITTEN ] : 0;
			if ( ! self::due( $last, isset( $counts[ $hour ] ) ? $counts[ $hour ] : 0, $now ) ) {
				return false;
			}
			$counts[ self::WRITTEN ] = $now;
		}
		$counts[ $hour ] = ( isset( $counts[ $hour ] ) ? $counts[ $hour ] : 0 ) + 1;
		update_option( $option, $counts, false );
		return true;
	}

	/**
	 * Whether a row that has no shared counter takes a search now: one of the hour's first EACH, or the first in a
	 * minute. A last write ahead of now (another server's clock) is not due, unless it is more than an hour ahead (a
	 * broken value).
	 *
	 * @param int $last  The row's last write (Unix time).
	 * @param int $taken The searches the row took in this hour.
	 * @param int $now   Unix time.
	 * @return bool
	 */
	public static function due( $last, $taken, $now ) {
		if ( $taken < self::EACH ) {
			return true;
		}
		$ahead = $last - $now;
		return $ahead > 0 ? $ahead > self::SKEW : $now - $last >= self::EVERY;
	}

	/**
	 * The searches a row took by hour, for due(), where the row itself does not count by hour: checked for their shape,
	 * this hour and the ones beside it only (servers whose clocks differ around an hour's change keep both).
	 *
	 * @param mixed $stored What the row holds.
	 * @param int   $now    Unix time.
	 * @return array<int,int> Hour => searches; this hour always there.
	 */
	public static function taken( $stored, $now ) {
		$hour = intdiv( $now, HOUR_IN_SECONDS );
		$out  = array( $hour => 0 );
		foreach ( is_array( $stored ) ? $stored : array() as $h => $n ) {
			if ( is_int( $h ) && is_int( $n ) && $n > 0 && abs( $h - $hour ) <= 1 ) {
				$out[ $h ] = $n;
			}
		}
		return $out;
	}

	/**
	 * Whether an hour of the last 7 times 24 may have been sampled: no persistent cache, and an hour with EACH searches
	 * or more.
	 *
	 * @param string $option The row.
	 * @param int    $now    Unix time.
	 * @return bool
	 */
	public static function sampled( $option, $now ) {
		$counts = wp_using_ext_object_cache() ? array() : self::counts( $option, $now );
		return array() !== $counts && max( $counts ) >= self::EACH;
	}

	/**
	 * The searches of the last 7 times 24 hours, those still in the cache's counters included.
	 *
	 * @param string $option The row.
	 * @param string $prefix The cache keys' prefix.
	 * @param int    $now    Unix time.
	 * @return int
	 */
	public static function total( $option, $prefix, $now ) {
		$count = 0;
		$last  = intdiv( $now, HOUR_IN_SECONDS );
		foreach ( self::counts( $option, $now ) as $h => $n ) {
			$count += $h <= $last ? $n : 0;
		}
		if ( wp_using_ext_object_cache() ) {
			foreach ( self::counters( $prefix, $now ) as $n ) {
				$count += $n;
			}
		}
		return $count;
	}

	/**
	 * The searches of the last 7 times 24 hours by hour (Overview's bars, one per day), those still in the cache's
	 * counters included: the same figures total() adds up.
	 *
	 * @param string $option The row.
	 * @param string $prefix The cache keys' prefix.
	 * @param int    $now    Unix time.
	 * @return array<int,int> Hour number => searches.
	 */
	public static function hours( $option, $prefix, $now ) {
		$last = intdiv( $now, HOUR_IN_SECONDS );
		$out  = array();
		foreach ( self::counts( $option, $now ) as $h => $n ) {
			if ( $h <= $last ) {
				$out[ $h ] = $n;
			}
		}
		if ( wp_using_ext_object_cache() ) {
			foreach ( self::counters( $prefix, $now ) as $h => $n ) {
				$out[ $h ] = ( isset( $out[ $h ] ) ? $out[ $h ] : 0 ) + $n;
			}
		}
		return $out;
	}

	/**
	 * The start of the earliest hour the row holds inside the window, or 0 when it holds none.
	 *
	 * @param string $option The row.
	 * @param int    $now    Unix time.
	 * @return int
	 */
	public static function first( $option, $now ) {
		$hours = array_keys( self::counts( $option, $now ) );
		return $hours ? min( $hours ) * HOUR_IN_SECONDS : 0;
	}

	/**
	 * Deletes the row, and with a persistent cache its counters and lock.
	 *
	 * @param string $option The row.
	 * @param string $prefix The cache keys' prefix.
	 */
	public static function forget( $option, $prefix ) {
		delete_option( $option );
		if ( ! wp_using_ext_object_cache() ) {
			return;
		}
		$hour = intdiv( time(), HOUR_IN_SECONDS );
		$keys = array( $prefix . 'lock' );
		foreach ( range( $hour - intdiv( self::COUNTER_LIFE, HOUR_IN_SECONDS ), $hour + 1 ) as $h ) {
			$keys[] = $prefix . 'c' . $h;
		}
		if ( function_exists( 'wp_cache_delete_multiple' ) ) {
			wp_cache_delete_multiple( $keys, self::GROUP );
			return;
		}
		// WordPress always has it (core supplies it for a cache without one); kept for a bare stand-in.
		foreach ( $keys as $key ) {
			wp_cache_delete( $key, self::GROUP );
		}
	}

	/**
	 * Moves the hour counters into the row (persistent cache only, under the lock). Each amount read is taken off its
	 * counter before the row is written, so a search counted meanwhile waits for the next flush and none is applied
	 * twice.
	 *
	 * @param string $option The row.
	 * @param string $prefix The cache keys' prefix.
	 * @param int    $now    Unix time.
	 */
	private static function flush( $option, $prefix, $now ) {
		$counts = self::counts( $option, $now );
		foreach ( self::counters( $prefix, $now ) as $h => $n ) {
			wp_cache_decr( $prefix . 'c' . $h, $n, self::GROUP );
			$counts[ $h ] = ( isset( $counts[ $h ] ) ? $counts[ $h ] : 0 ) + $n;
		}
		update_option( $option, $counts, false );
	}

	/**
	 * The hour counters of the window that hold searches, read with one request to the cache.
	 *
	 * @param string $prefix The cache keys' prefix.
	 * @param int    $now    Unix time.
	 * @return array<int,int> Hour => searches.
	 */
	private static function counters( $prefix, $now ) {
		$keys = array();
		foreach ( range( intdiv( $now - self::WINDOW, HOUR_IN_SECONDS ), intdiv( $now, HOUR_IN_SECONDS ) ) as $h ) {
			$keys[ $prefix . 'c' . $h ] = $h;
		}
		$out = array();
		foreach ( (array) wp_cache_get_multiple( array_keys( $keys ), self::GROUP ) as $key => $n ) {
			if ( isset( $keys[ $key ] ) && is_numeric( $n ) && (int) $n > 0 ) {
				$out[ $keys[ $key ] ] = (int) $n;
			}
		}
		return $out;
	}

	/**
	 * The row's buckets inside the window, each checked for its shape (a damaged one is dropped).
	 *
	 * @param string $option The row.
	 * @param int    $now    Unix time.
	 * @return array<int,int> Hour => searches.
	 */
	private static function counts( $option, $now ) {
		$first  = intdiv( $now - self::WINDOW, HOUR_IN_SECONDS );
		$stored = get_option( $option, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $hour => $n ) {
			if ( is_int( $hour ) && is_int( $n ) && $n > 0 && $hour >= $first ) {
				$out[ $hour ] = $n;
			}
		}
		return $out;
	}
}
