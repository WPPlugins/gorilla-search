<?php
/**
 * File: includes/Admin/Overview.php
 * Version: 0.1.22
 * Description: What the Overview tab shows beside its state card, and the free plan's limit passed:
 *                - in_search(): the "In search" cell's figure and its line ("1,248 products, 37 posts and pages"), from
 *                  Status::numbers() (no request to the search server);
 *                - days(): the searches of the last 7 days, one figure per day in the site's zone, from the counts the
 *                  plugin already keeps by hour (Core\Search\HourCount: numbers only, no words), with those that found
 *                  nothing, for the chart (views/bars.php); week() and week_nothing() their sums; nothing_this_week()
 *                  the found-nothing summary counted on those same days, for Overview's figure (they counted the last 7 times 24 hours, a few more than the chart's oldest day), and
 *                  found_nothing() that count with its phrases from the chart's first day, less the words of the filter
 *                  gorilla_search_ignored_words (Pro's Ignore list); hours() the same week's
 *                  searches by hour of the day in the site's zone ("When shoppers search"), and busiest() its two
 *                  busiest hours in a row, each hour labeled by its local start (hour_label(): "7:30 pm" on a
 *                  half-hour zone, where the counts' hours start at half past); week_figures() what the week's two
 *                  figures are drawn from (views/week-cells.php);
 *                - free_cap() and cap_words(): the free plan's cap as the service states it and "312 of 1,000 posts
 *                  and pages", for the free edition's "In search" line;
 *                - past_free(): on the free plan, more published items than its cap keeps, counted live once a view
 *                  (Content::count(), the cap's own conditions), never on a stopped store;
 *                  limit_card() is then the red card on Overview (the numbers, the oldest kept item's date, "Upgrade to
 *                  search all N" to the plans and the link to the list), and above_tabs() the red line on the
 *                  plugin's other tabs, as long as it is true (no Hide); near the cap, PlanNotices' line stays as it is;
 *                - left_out(): the page of the list of the items past the cap, oldest first, read with the
 *                  cap's own ordered query (Cap::ordered()), so it is what the index leaves out; read-only (a page
 *                  number in the address, never a change); not_in_search() draws that list, "Not in search: over the
 *                  free plan's limit" (views/not-in-search.php), on Overview under the red card once its link asks
 *                  for it; left_open() whether the address asks for a page of it, for the list that is closed until
 *                  then (left_url() leads to it);
 *                - next_steps(): what to do next, a part of Overview's state card in both editions, once search is live,
 *                  until Hide (handle_hide_next_steps(), hooked by Plugin::boot()) or 7 days after it first showed;
 *                  two steps in the free edition, which has no setup help offer, three in Pro;
 *                  while_you_wait() one line there while the first index is built, closed by the same two;
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Request;
use GorillaSearch\Core\Search\FoundNothing;
use GorillaSearch\Core\Search\HourCount;
use GorillaSearch\Core\Search\SearchCount;
use GorillaSearch\Core\Settings;
use GorillaSearch\Plugin;

/**
 * Overview's figures and the free plan's limit passed.
 */
final class Overview {

	/** The id of the list of the items left out (the red card's link goes there). */
	const LEFT_ID = 'gorilla-search-left-out';

	/** The address's page number of that list. */
	const LEFT_PAGE = 'gs_left';

	/** Items per page of that list. */
	const PER_PAGE = 20;

	/** The found-nothing phrases under the bars. */
	const PHRASES = 3;

	/** The admin-post action and nonce action of Hide on the next steps (both editions). */
	const HIDE_NEXT_STEPS = 'gorilla_search_hide_next_steps';

	/** Set once the next steps are hidden: an option of this site, not autoloaded (removed by uninstall's prefix). */
	const NEXT_STEPS_HIDDEN = 'gorilla_search_next_steps_hidden';

	/** The time the next steps first showed on the site: an option of this site, not autoloaded (uninstall's prefix). */
	const NEXT_STEPS_SHOWN = 'gorilla_search_next_steps_shown';

	/** The days after they first showed when the next steps close by themselves. */
	const NEXT_STEPS_DAYS = 7;

	/** The oldest kept item's time, kept a few minutes with the cap and the count it was read for. */
	const OLDEST = 'gorilla_search_cap_oldest';

	/** How long that time is kept (seconds). */
	const OLDEST_FOR = 600;

	/**
	 * This request's live count of everything published on the free plan (past_free()), -1 when it failed.
	 *
	 * @var int|null
	 */
	private static $live = null;

	/**
	 * The "In search" cell from Status::numbers(): the figure (the sum of what the last daily check counted in search,
	 * -1 when no source has a count yet), its parts ("1,248 products"), the parts of what is published when nothing is
	 * counted in search yet, whether a source's count could not be read, and whether some source waits for its count.
	 *
	 * @param array $numbers Status::numbers().
	 * @return array{figure:int,parts:string[],published:string[],unread:bool,waiting:bool}
	 */
	public static function in_search( array $numbers ) {
		$out = array(
			'figure'    => -1,
			'parts'     => array(),
			'published' => array(),
			'unread'    => false,
			'waiting'   => false,
		);
		foreach ( $numbers as $key => $row ) {
			$in   = isset( $row['in_search'] ) ? (int) $row['in_search'] : -1;
			$shop = isset( $row['shop'] ) ? (int) $row['shop'] : -1;
			if ( $in >= 0 ) {
				$out['figure']  = max( 0, $out['figure'] ) + $in;
				$out['parts'][] = self::count_words( (string) $key, $in );
			} elseif ( $shop >= 0 ) {
				$out['waiting']     = true;
				$out['published'][] = self::count_words( (string) $key, $shop );
			} else {
				$out['unread'] = true;
			}
		}
		return $out;
	}

	/**
	 * The free plan's cap on items as the service states it (Cap::items(): the free plan sends 1,000), for the free
	 * edition's "In search" line and its card about the paid plans; 0 on any other plan, or when the plan states none.
	 *
	 * @return int
	 */
	public static function free_cap() {
		return Cap::free_plan() ? max( 0, Cap::items() ) : 0;
	}

	/**
	 * What is in search out of the free plan's cap, in words: "312 of 1,000 posts and pages", "312 of 1,000 content
	 * items" (the free plan searches content only).
	 *
	 * @param int $count How many items are in search.
	 * @param int $cap   The free plan's cap (free_cap()).
	 * @return string
	 */
	public static function cap_words( $count, $cap ) {
		$count = number_format_i18n( max( 0, (int) $count ) );
		$cap   = max( 0, (int) $cap );
		$limit = number_format_i18n( $cap );
		if ( array() === array_diff( Content::post_types(), array( 'post', 'page' ) ) ) {
			/* translators: 1: how many posts and pages are in search, 2: the free plan's limit of items, such as 1,000. */
			return sprintf( _n( '%1$s of %2$s post or page', '%1$s of %2$s posts and pages', $cap, 'gorilla-search' ), $count, $limit );
		}
		/* translators: 1: how many content items are in search, 2: the free plan's limit of items, such as 1,000. */
		return sprintf( _n( '%1$s of %2$s content item', '%1$s of %2$s content items', $cap, 'gorilla-search' ), $count, $limit );
	}

	/**
	 * A source's count in words: "1,248 products", "37 posts and pages", "12 content items".
	 *
	 * @param string $source products or content.
	 * @param int    $count  The count.
	 * @return string
	 */
	public static function count_words( $source, $count ) {
		$count  = max( 0, (int) $count );
		$figure = number_format_i18n( $count );
		if ( 'products' === $source ) {
			/* translators: %s: a number of products. */
			return sprintf( _n( '%s product', '%s products', $count, 'gorilla-search' ), $figure );
		}
		if ( array() === array_diff( Content::post_types(), array( 'post', 'page' ) ) ) {
			/* translators: %s: a number of posts and pages. */
			return sprintf( _n( '%s post or page', '%s posts and pages', $count, 'gorilla-search' ), $figure );
		}
		/* translators: %s: a number of content items (posts, pages and other types). */
		return sprintf( _n( '%s content item', '%s content items', $count, 'gorilla-search' ), $figure );
	}

	/**
	 * The searches of the last 7 days, one entry per day in the site's zone, the oldest first, today last: the day's
	 * midnight (the site's zone, so a day of 23 or 25 hours is still one date) and its count. Today's bar holds the
	 * searches so far; the oldest holds only its hours inside the window (the last 7 times 24 hours, all the counts
	 * keep). With $nothing (administrators only: the found-nothing count is theirs), a day is the larger of its counted
	 * searches and its searches that found nothing, since each of those is a search too and the weekly count is
	 * sampled without a persistent object cache; without it, the counted searches alone, so the bars never show a
	 * found-nothing figure to anyone else. Each day also carries its searches that found nothing (0 without $nothing),
	 * never more than its count, for the chart's two colors.
	 *
	 * @param int|null $now     Unix time; now when null.
	 * @param bool     $nothing Whether the found-nothing count may raise a day.
	 * @return array<int,array{time:int,count:int,nothing:int}>
	 */
	public static function days( $now = null, $nothing = true ) {
		$now   = null === $now ? time() : (int) $now;
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$days  = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$day = 0 === $i ? $today : $today->modify( '-' . $i . ' day' );

			$days[ $day->format( 'Y-m-d' ) ] = array(
				'time'     => $day->getTimestamp(),
				'searches' => 0,
				'nothing'  => 0,
			);
		}
		$counts = array( 'searches' => HourCount::hours( SearchCount::OPTION, SearchCount::PREFIX, $now ) );
		if ( $nothing ) {
			$counts['nothing'] = HourCount::hours( FoundNothing::OPTION, FoundNothing::PREFIX, $now );
		}
		foreach ( $counts as $kind => $hours ) {
			foreach ( $hours as $hour => $count ) {
				$day = wp_date( 'Y-m-d', (int) $hour * HOUR_IN_SECONDS );
				if ( isset( $days[ $day ] ) ) {
					$days[ $day ][ $kind ] += (int) $count;
				}
			}
		}
		$out = array();
		foreach ( $days as $day ) {
			$out[] = array(
				'time'    => $day['time'],
				'count'   => max( $day['searches'], $day['nothing'] ),
				'nothing' => $day['nothing'],
			);
		}
		return $out;
	}

	/**
	 * The searches of the last 7 times 24 hours by hour of the day in the site's time zone (0 to 23, each counted
	 * once whatever the day), from the counts the plugin already keeps by hour (HourCount, numbers only): "When shoppers
	 * search" on the free Overview and on Pro's Statistics tab.
	 *
	 * @param int|null $now Unix time; now when null.
	 * @return array<int,int> Hour of the day => searches, all 24.
	 */
	public static function hours( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$out = array_fill( 0, 24, 0 );
		foreach ( HourCount::hours( SearchCount::OPTION, SearchCount::PREFIX, $now ) as $hour => $count ) {
			$out[ (int) wp_date( 'G', (int) $hour * HOUR_IN_SECONDS ) ] += max( 0, (int) $count );
		}
		return $out;
	}

	/**
	 * The first of the two hours in a row (11 pm then midnight included) with the most searches, or null with none.
	 *
	 * @param array<int,int> $hours What hours() returned.
	 * @return int|null
	 */
	public static function busiest( array $hours ) {
		$best = null;
		$most = 0;
		for ( $h = 0; $h < 24; $h++ ) {
			$two = ( isset( $hours[ $h ] ) ? (int) $hours[ $h ] : 0 ) + ( isset( $hours[ ( $h + 1 ) % 24 ] ) ? (int) $hours[ ( $h + 1 ) % 24 ] : 0 );
			if ( $two > $most ) {
				$most = $two;
				$best = $h;
			}
		}
		return $best;
	}

	/**
	 * An hour of hours() as the site's time format writes its local start, "7 pm" ("19:00" on a 24-hour site); on a
	 * half-hour or 45-minute zone, where each counted hour starts at that many minutes past (the counts are kept by
	 * UTC hour), "7:30 pm" ("19:30"): written on a fixed day in UTC, so a day the clocks change never shifts or
	 * repeats it.
	 *
	 * @param int $hour The hour (0 to 23; 24 is midnight again).
	 * @return string
	 */
	public static function hour_label( $hour ) {
		$minutes = self::zone_minutes();
		$format  = (string) get_option( 'time_format', 'g:i a' );
		$format  = false !== strpos( $format, 'H' ) || false !== strpos( $format, 'G' ) ? 'H:i' : ( $minutes > 0 ? 'g:i a' : 'g a' );
		// 2026-01-01 00:00 UTC, then the hour and the zone's minutes.
		return wp_date( $format, 1767225600 + ( ( (int) $hour % 24 + 24 ) % 24 ) * HOUR_IN_SECONDS + $minutes * MINUTE_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The minutes past the hour at which the site's zone starts each UTC hour now: 0 on a whole-hour zone, 30 in
	 * India or Newfoundland, 45 in Nepal.
	 *
	 * @return int
	 */
	private static function zone_minutes() {
		$offset = wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) );
		return (int) ( ( ( $offset % HOUR_IN_SECONDS ) + HOUR_IN_SECONDS ) % HOUR_IN_SECONDS / MINUTE_IN_SECONDS );
	}

	/**
	 * Two hours as the site's time format writes them, "7 pm to 9 pm" ("19:00 to 21:00" on a 24-hour site).
	 *
	 * @param int $hour The first hour (0 to 23).
	 * @return string
	 */
	public static function hours_words( $hour ) {
		/* translators: 1: an hour, such as "7 pm", 2: two hours later, such as "9 pm". */
		return sprintf( __( '%1$s to %2$s', 'gorilla-search' ), self::hour_label( (int) $hour ), self::hour_label( (int) $hour + 2 ) );
	}

	/**
	 * The searches of the week as Overview's figure shows them: the sum of days(), so the figure and the bars never
	 * disagree.
	 *
	 * @param array<int,array{time:int,count:int,nothing?:int}> $days What days() returned.
	 * @return int
	 */
	public static function week( array $days ) {
		return (int) array_sum( array_column( $days, 'count' ) );
	}

	/**
	 * The week's searches that found nothing, as the chart's legend shows them: the sum of days()'s, so the legend, the
	 * stacked bar and the days never disagree.
	 *
	 * @param array<int,array{time:int,count:int,nothing?:int}> $days What days() returned.
	 * @return int
	 */
	public static function week_nothing( array $days ) {
		return (int) array_sum( array_column( $days, 'nothing' ) );
	}

	/**
	 * The found-nothing summary (FoundNothing::summary(): its count and its phrases) with its count taken from the days
	 * the chart draws (week_nothing() of days()): the 7 calendar days in the site's zone, so Overview's "Found nothing"
	 * figure, the Statistics tab's "Searches that found nothing" card and the chart's legend show one number.
	 * FoundNothing's own count covers the last 7 times 24 hours, which reaches a few hours before the chart's oldest
	 * day. A count of 0 has no phrases and none is shown more often than the count: the list never says more than the
	 * figure. Null stays null (someone who is not shown the count).
	 *
	 * @param array{count:int,phrases:array<string,int>}|null   $summary FoundNothing::summary(), or null.
	 * @param array<int,array{time:int,count:int,nothing?:int}> $days    What days() returned.
	 * @return array{count:int,phrases:array<string,int>}|null
	 */
	public static function nothing_this_week( $summary, array $days ) {
		if ( ! is_array( $summary ) ) {
			return null;
		}
		$summary['count'] = self::week_nothing( $days );
		foreach ( $summary['phrases'] as $phrase => $times ) {
			$summary['phrases'][ $phrase ] = min( $times, $summary['count'] );
		}
		$summary['phrases'] = array_filter( $summary['phrases'] );
		return $summary;
	}

	/**
	 * The found-nothing count and phrases on the chart's days: nothing_this_week() of FoundNothing::summary() with
	 * the phrases' days starting on the chart's first day. One place for Overview and the Statistics tab (it reads only
	 * the counts FoundNothing and SearchCount keep).
	 *
	 * @param array<int,array{time:int,count:int,nothing?:int}>|null $days What days() returned; read now when null.
	 * @param int|null                                               $now  Unix time; now when null.
	 * @return array{count:int,phrases:array<string,int>}
	 */
	public static function found_nothing( $days = null, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$days    = null === $days ? self::days( $now, true ) : $days;
		$from    = $days ? (int) $days[0]['time'] : $now;
		$summary = (array) self::nothing_this_week( FoundNothing::summary( $now, $from ), $days );
		/**
		 * The words left out of the phrases that found nothing (Pro's Ignore list on the Statistics tab); the count
		 * stays as it is.
		 *
		 * @param string[] $words The words, none by default.
		 */
		$skip = (array) apply_filters( 'gorilla_search_ignored_words', array() );
		if ( array() !== $skip && isset( $summary['phrases'] ) ) {
			$skip = array_flip( array_map( 'strval', array_filter( $skip, 'is_scalar' ) ) );
			foreach ( array_keys( $summary['phrases'] ) as $phrase ) {
				if ( isset( $skip[ (string) $phrase ] ) ) {
					unset( $summary['phrases'][ $phrase ] );
				}
			}
		}
		return $summary;
	}

	/**
	 * What the week's two figures are drawn from (views/week-cells.php): the chart's days and their sum, the count and
	 * phrases that found nothing (null for someone who is not shown them), since when searches are counted while that
	 * is under a week, and whether they are counted now or search is paused. One place for Overview's cells.
	 *
	 * @param array $settings The settings.
	 * @param bool  $nothing  Whether the reader sees the searches that found nothing (administrators only).
	 * @return array{days:array<int,array{time:int,count:int,nothing:int}>,week:int,nothing:array{count:int,phrases:array<string,int>}|null,since:int,counting:bool,paused:bool}
	 */
	public static function week_figures( array $settings, $nothing ) {
		// The week's figure is the sum of the chart's bars (the same days, the same rule for each), so the two agree;
		// found nothing on the same 7 calendar days, its phrases from the chart's first day.
		$days = self::days( null, (bool) $nothing );
		return array(
			'days'     => $days,
			'week'     => self::week( $days ),
			'nothing'  => $nothing ? self::found_nothing( $days ) : null,
			'since'    => SearchCount::since(),
			'counting' => Status::counting( $settings ),
			'paused'   => ! empty( $settings['paused'] ),
		);
	}

	/**
	 * The free plan's limit passed: the count of everything published and the cap, while the stored connection is on
	 * the free plan and the site has more published items than the cap keeps; null otherwise (a paid plan with a cap
	 * keeps PlanNotices::past_line()).
	 *
	 * @return array{count:int,cap:int}|null
	 */
	public static function past_free() {
		// Not on a stopped store (or one that must reconnect): Overview and Tools show no card there either.
		if ( ! Cap::free_plan() || null === Connection::get() ) {
			return null;
		}
		$cap = Cap::items();
		if ( $cap < 1 ) {
			return null;
		}
		if ( null === self::$live ) {
			// Counted now, as the cap's query reads the posts: the shop count Status keeps waits for the next build or
			// daily check, so posts published or trashed since would make the card and the list wrong. One indexed
			// COUNT, on the free plan only.
			try {
				self::$live = max( 0, (int) ( new Content() )->count() );
			} catch ( \Throwable $e ) {
				self::$live = -1;
			}
		}
		if ( self::$live < 0 ) {
			// The database did not answer: the kept count, as Status shows it.
			$state = PlanNotices::cap_state();
			return PlanNotices::is_past( $state ) ? $state : null;
		}
		return self::$live > $cap ? array(
			'count' => self::$live,
			'cap'   => $cap,
		) : null;
	}

	/**
	 * Forgets this request's live count (each page view counts once; the tests render many).
	 */
	public static function forget() {
		self::$live = null;
	}

	/**
	 * The GMT publish time of the oldest item the cap keeps, when an item lies past it; 0 when nothing lies past it
	 * or the database did not answer. Two rows of the cap's own query (Cap::edge()).
	 *
	 * @param int $cap   The cap.
	 * @param int $count The count of everything published it is read for (the kept time's basis).
	 * @return int Unix time, or 0.
	 */
	public static function oldest_kept( $cap, $count = 0 ) {
		$basis = (int) $cap . '|' . (int) $count;
		$kept  = get_transient( self::OLDEST );
		if ( is_array( $kept ) && isset( $kept['basis'], $kept['time'] ) && $basis === $kept['basis'] ) {
			return (int) $kept['time'];
		}
		try {
			$rows = Cap::edge( (int) $cap, 1 );
		} catch ( \Throwable $e ) {
			return 0;
		}
		$time = count( $rows ) < 2 ? false : strtotime( (string) reset( $rows ) . ' UTC' );
		$time = false === $time || $time < 1 ? 0 : (int) $time;
		// A sorted read past the cap on every view would cost a large site: kept for a few minutes, for this cap and
		// this count only (a post published or trashed changes the count, so the time is read again).
		set_transient(
			self::OLDEST,
			array(
				'basis' => $basis,
				'time'  => $time,
			),
			self::OLDEST_FOR
		);
		return $time;
	}

	/**
	 * The red card's and the red line's words, one table: each entry one whole sentence for translators.
	 *
	 * @param string $key   The entry.
	 * @param int    $count How many items the site has published.
	 * @param int    $cap   The free plan's cap.
	 * @param string $date  A date in the site's format (lead_dated, left_dated).
	 * @return string
	 */
	public static function words( $key, $count = 0, $cap = 0, $date = '' ) {
		$count = max( 0, (int) $count );
		$cap   = max( 0, (int) $cap );
		$left  = max( 0, $count - $cap );
		switch ( (string) $key ) {
			case 'heading':
				/* translators: %s: how many items are left out of search. */
				return sprintf( _n( 'Over the free plan\'s limit: %s item is not in search', 'Over the free plan\'s limit: %s items are not in search', $left, 'gorilla-search' ), number_format_i18n( $left ) );
			case 'lead':
				/* translators: 1: how many items the site has published, 2: the free plan's limit of items. */
				return sprintf( __( 'Your site has %1$s published items; the free plan searches %2$s.', 'gorilla-search' ), number_format_i18n( $count ), number_format_i18n( $cap ) );
			case 'rest_dated':
				/* translators: 1: the free plan's limit of items, 2: how many of the oldest items are left out, 3: a date. */
				return sprintf( _n( 'The %1$s newest are in search. The %2$s oldest, published before %3$s, is left out: visitors can find it only on the results page, and only when nothing in search matches. Search keeps working for everything else.', 'The %1$s newest are in search. The %2$s oldest, published before %3$s, are left out: visitors can find them only on the results page, and only when nothing in search matches. Search keeps working for everything else.', $left, 'gorilla-search' ), number_format_i18n( $cap ), number_format_i18n( $left ), $date );
			case 'rest':
				/* translators: 1: the free plan's limit of items, 2: how many of the oldest items are left out. */
				return sprintf( _n( 'The %1$s newest are in search. The %2$s oldest is left out: visitors can find it only on the results page, and only when nothing in search matches. Search keeps working for everything else.', 'The %1$s newest are in search. The %2$s oldest are left out: visitors can find them only on the results page, and only when nothing in search matches. Search keeps working for everything else.', $left, 'gorilla-search' ), number_format_i18n( $cap ), number_format_i18n( $left ) );
			case 'upgrade':
				/* translators: %s: how many items the site has published. */
				return sprintf( __( 'Upgrade to search all %s', 'gorilla-search' ), number_format_i18n( $count ) );
			case 'see_left':
				return __( 'See which items are left out', 'gorilla-search' );
			case 'line_lead':
				/* translators: %s: how many items are left out of search. */
				return sprintf( _n( '%s item is not in search:', '%s items are not in search:', $left, 'gorilla-search' ), number_format_i18n( $left ) );
			case 'line':
				/* translators: %s: the free plan's limit of items. */
				return sprintf( __( 'your site is over the free plan\'s limit of %s.', 'gorilla-search' ), number_format_i18n( $cap ) );
			case 'line_link':
				return __( 'See it on Overview', 'gorilla-search' );
			case 'cell':
				/* translators: %s: how many items the site has published. */
				return sprintf( __( '%s published: over the free plan\'s limit', 'gorilla-search' ), number_format_i18n( $count ) );
			case 'list_heading':
				return __( 'Not in search: over the free plan\'s limit', 'gorilla-search' );
			case 'list_dated':
				/* translators: 1: how many of the oldest items are left out, 2: a date. */
				return sprintf( _n( 'The %1$s oldest published item. Everything published on or after %2$s is in search.', 'The %1$s oldest published items, from the oldest. Everything published on or after %2$s is in search.', $left, 'gorilla-search' ), number_format_i18n( $left ), $date );
			case 'list':
				/* translators: %s: how many of the oldest items are left out. */
				return sprintf( _n( 'The %s oldest published item.', 'The %s oldest published items, from the oldest.', $left, 'gorilla-search' ), number_format_i18n( $left ) );
		}
		return '';
	}

	/**
	 * A date in the site's format.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function date( $time ) {
		$format = (string) get_option( 'date_format' );
		return wp_date( '' !== $format ? $format : 'F j, Y', (int) $time );
	}

	/**
	 * The red card on Overview while the free plan's limit is passed, above the state card: the heading with the
	 * warning mark, the numbers and the date in one paragraph, "Upgrade to search all N" (the plans, a new tab) and
	 * the link to the list (Statistics in Pro, Overview in the free edition). Nothing otherwise.
	 */
	public static function limit_card() {
		$state = self::past_free();
		if ( null === $state ) {
			return;
		}
		$oldest = self::oldest_kept( $state['cap'], $state['count'] );
		$rest   = $oldest > 0 ? self::words( 'rest_dated', $state['count'], $state['cap'], self::date( $oldest ) ) : self::words( 'rest', $state['count'], $state['cap'] );
		echo '<div class="gd-section gd-card gd-banner gd-banner-stop gd-limit-card"><div class="gd-banner-head"><div class="gd-banner-text">';
		printf(
			'<h2><span class="gd-banner-icon dashicons dashicons-warning" aria-hidden="true"></span> <span>%s</span></h2>',
			esc_html( self::words( 'heading', $state['count'], $state['cap'] ) )
		);
		echo '</div></div>';
		printf( '<p><strong>%1$s</strong> %2$s</p>', esc_html( self::words( 'lead', $state['count'], $state['cap'] ) ), esc_html( $rest ) );
		echo '<p class="gd-banner-actions">';
		$action = Page::external_link( Links::PLANS, self::words( 'upgrade', $state['count'] ), array( 'class' => 'button button-primary' ) );
		echo wp_kses( $action, Page::allowed_html() );
		printf( '<a href="%1$s">%2$s</a>', esc_url( self::left_url( 1 ) ), esc_html( self::words( 'see_left' ) ) );
		echo '</p></div>';
	}

	/**
	 * Above the tabs: on the plugin's tabs but Overview, the red line while the free plan's limit is passed, with
	 * Overview's "Upgrade to search all N" as a text link, then pointing to Overview (no Hide while it is true). Never on the setup screens or other admin pages.
	 *
	 * @param string $view The view shown.
	 */
	public static function above_tabs( $view ) {
		if ( ! in_array( $view, Page::TABS, true ) ) {
			return;
		}
		// The first to ask on this view: count afresh.
		self::forget();
		if ( 'overview' === $view ) {
			return;
		}
		$state = self::past_free();
		if ( null === $state ) {
			return;
		}
		// Overview's upgrade (its words and the plans, a new tab) as a text link, then the link to Overview.
		$action = Page::external_link( Links::PLANS, self::words( 'upgrade', $state['count'] ) );
		printf(
			'<div class="notice notice-error gd-limit-line"><p><strong>%1$s</strong> %2$s %3$s <span aria-hidden="true">&middot;</span> <a href="%4$s">%5$s</a></p></div>',
			esc_html( self::words( 'line_lead', $state['count'], $state['cap'] ) ),
			esc_html( self::words( 'line', $state['count'], $state['cap'] ) ),
			wp_kses( $action, Page::allowed_html() ),
			esc_url( Page::url( 'overview' ) ),
			esc_html( self::words( 'line_link' ) )
		);
	}

	/**
	 * Whether the next steps are closed on this site: hidden for good by Hide, or 7 days after they first showed (a kept
	 * time in the future, from a wrong clock or another site's database, closes nothing).
	 *
	 * @return bool
	 */
	private static function next_steps_closed() {
		if ( 'hidden' === get_option( self::NEXT_STEPS_HIDDEN, '' ) ) {
			return true;
		}
		$first = (int) get_option( self::NEXT_STEPS_SHOWN, 0 );
		return $first > 0 && $first <= time() && time() - $first >= self::NEXT_STEPS_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * What to do next, a section of its own under Overview's state card once search is live: connected, not paused, not
	 * stopped and not on WordPress search for now (Status::counting()). Steps, each with a line on what it is for and
	 * one button, opening in a new tab: "Try it on your site" (the site's home; no external-link mark, as the site is
	 * not outside) and "Quick start guide" (the guide's quick start at its match-your-site section), in both editions.
	 * The free edition has no setup help offer.
	 * Hide (said "Hide Next steps" to a screen reader) closes it for good on the site, at once with the script
	 * (js/admin.js), otherwise as a plain link with its nonce; it also closes by itself 7 days after it first showed, a
	 * time kept the first time it prints.
	 */
	public static function next_steps() {
		if ( ! Page::is_connected() || ! Status::counting( Settings::get() ) || self::next_steps_closed() ) {
			return;
		}
		$first = (int) get_option( self::NEXT_STEPS_SHOWN, 0 );
		if ( $first <= 0 || $first > time() ) {
			// The first time it shows (or a kept time in the future, which would hold it open): kept once, not autoloaded
			// (read only on Overview).
			update_option( self::NEXT_STEPS_SHOWN, (string) time(), false );
		}
		$shop = Page::sells_products(); // The free edition on a shop searches its content only.
		$open = array( 'class' => 'button' );
		?>
		<div class="gd-section gd-next" role="group" aria-labelledby="gorilla-search-next-title" data-gd-next>
			<div class="gd-next-head">
				<h2 id="gorilla-search-next-title"><?php esc_html_e( 'Next steps', 'gorilla-search' ); ?></h2>
				<a class="gd-next-hide" href="<?php echo esc_url( self::next_steps_hide_url() ); ?>" aria-label="<?php esc_attr_e( 'Hide Next steps', 'gorilla-search' ); ?>" data-gd-hide-next><?php esc_html_e( 'Hide', 'gorilla-search' ); ?></a>
			</div>
			<?php
			$steps_line = __( 'Two things to do now that search is live.', 'gorilla-search' );
			$setup_help = false;
			?>
			<p><?php echo esc_html( $steps_line ); ?></p>
			<ul class="gd-next-steps" role="list">
				<li>
					<div>
						<h3><?php esc_html_e( 'Try it', 'gorilla-search' ); ?></h3>
						<p><?php echo esc_html( $shop ? __( 'Search your shop, also with a typing mistake.', 'gorilla-search' ) : __( 'Search your site, also with a typing mistake.', 'gorilla-search' ) ); ?></p>
					</div>
					<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Try it on your site', 'gorilla-search' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'gorilla-search' ); ?></span></a>
				</li>
				<li>
					<div>
						<h3><?php echo esc_html( $shop ? __( 'Make it match your shop', 'gorilla-search' ) : __( 'Make it match your site', 'gorilla-search' ) ); ?></h3>
						<p><?php esc_html_e( 'Place the search box and set its colors, in 5 minutes.', 'gorilla-search' ); ?></p>
					</div>
					<?php Page::print_link( gorilla_search_docs_url( 'quick-start', 'match-your-site' ), __( 'Quick start guide', 'gorilla-search' ), $open ); ?>
				</li>
			</ul>
		</div>
		<?php
	}

	/**
	 * One line in Overview's state card while the first index is built: the guide's quick start to read meanwhile, in a
	 * new tab. Not when the next steps are closed (Hide, or their 7 days over): a site
	 * that builds a first index again, on another server or plan, has read it. It starts no 7 days of its own. The
	 * poll hides it when the build ends (js/admin.js).
	 */
	public static function while_you_wait() {
		if ( self::next_steps_closed() ) {
			return;
		}
		// The sentence's bold opening too, which the links' own list of tags lacks.
		$allowed = Page::allowed_html() + array( 'strong' => array() );
		printf(
			'<div class="gd-banner-next" data-gd-progress-wait><p>%s</p></div>',
			/* translators: %s: the link "read the quick start (5 minutes)". */
			wp_kses( sprintf( __( '<strong>While you wait:</strong> %s', 'gorilla-search' ), Page::new_tab_link( Page::tagged( gorilla_search_docs_url( 'quick-start' ), 'overview', 'quick-start' ), __( 'read the quick start (5 minutes)', 'gorilla-search' ) ) ), $allowed )
		);
	}

	/**
	 * Hide's address on the next steps, with its nonce.
	 *
	 * @return string
	 */
	public static function next_steps_hide_url() {
		return wp_nonce_url( add_query_arg( array( 'action' => self::HIDE_NEXT_STEPS ), admin_url( 'admin-post.php' ) ), self::HIDE_NEXT_STEPS );
	}

	/**
	 * Hides the next steps for good on this site (admin_post_gorilla_search_hide_next_steps, both editions): the
	 * page's capability, then the nonce, then back to Overview.
	 */
	public static function handle_hide_next_steps() {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE_NEXT_STEPS );
		// Not autoloaded: only Overview reads it.
		update_option( self::NEXT_STEPS_HIDDEN, 'hidden', false );
		wp_safe_redirect( Page::url( 'overview' ) );
		exit;
	}


	/**
	 * One page of the items the free plan's cap leaves out, oldest first, for the list on Statistics: the page number,
	 * the pages, how many are left out, the rows (ID, title, type, publish time, edit address) and whether the
	 * database answered. Read with the cap's ordered query (newest first, past the cap), the page taken from its end.
	 *
	 * @param array{count:int,cap:int} $state past_free().
	 * @param int                      $page  The page asked for (1 is the oldest items).
	 * @return array{page:int,pages:int,left:int,rows:array<int,array{id:int,title:string,type:string,time:int,edit:string}>,read:bool}
	 */
	public static function left_out( array $state, $page = 1 ) {
		$cap   = (int) $state['cap'];
		$left  = max( 0, (int) $state['count'] - $cap );
		$pages = max( 1, (int) ceil( $left / self::PER_PAGE ) );
		$page  = max( 1, min( $pages, (int) $page ) );
		$out   = array(
			'page'  => $page,
			'pages' => $pages,
			'left'  => $left,
			'rows'  => array(),
			'read'  => true,
		);
		if ( $left < 1 ) {
			return $out;
		}
		// In the cap's order (newest first) the left-out items run from offset $cap to $cap + $left - 1; the oldest
		// are at the end, so page 1 is the last PER_PAGE of them.
		$end   = $cap + $left - ( $page - 1 ) * self::PER_PAGE;
		$start = max( $cap, $end - self::PER_PAGE );
		try {
			$found = Cap::ordered( $end - $start, $start );
		} catch ( \Throwable $e ) {
			$out['read'] = false;
			return $out;
		}
		if ( $found ) {
			// One query for the page's posts, not one each (as Content::documents()).
			_prime_post_caches( array_map( 'intval', array_keys( $found ) ), false, false );
		}
		foreach ( array_reverse( $found, true ) as $id => $gmt ) {
			$id   = (int) $id;
			$type = (string) get_post_type( $id );
			$obj  = '' !== $type ? get_post_type_object( $type ) : null;
			$time = strtotime( (string) $gmt . ' UTC' );
			$edit = get_edit_post_link( $id, 'raw' );
			$name = (string) get_the_title( $id );

			$out['rows'][] = array(
				'id'    => $id,
				'title' => '' !== trim( $name ) ? $name : __( '(no title)', 'gorilla-search' ),
				'type'  => $obj && isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : $type,
				'time'  => false === $time ? 0 : (int) $time,
				'edit'  => is_string( $edit ) ? $edit : '',
			);
		}
		return $out;
	}

	/**
	 * The list's page number from the address (read-only; out of range becomes the nearest page).
	 *
	 * @return int
	 */
	public static function left_page() {
		$page = Request::query_number( self::LEFT_PAGE, 1, 100000 );
		return null === $page ? 1 : (int) $page;
	}

	/**
	 * Whether the address asks for a page of the list (a page link, or Overview's "See which items are left out"): the
	 * list that is closed until then is drawn open.
	 *
	 * @return bool
	 */
	public static function left_open() {
		return null !== Request::query_number( self::LEFT_PAGE, 1, 100000 );
	}

	/**
	 * The address of a page of the list: on Pro's Statistics tab, on Overview in the free edition (no Statistics tab).
	 *
	 * @param int $page The page.
	 * @return string
	 */
	public static function left_url( $page ) {
		return add_query_arg( self::LEFT_PAGE, max( 1, (int) $page ), Page::url( Page::statistics_tab() ? 'statistics' : 'overview' ) ) . '#' . self::LEFT_ID;
	}

	/**
	 * "Not in search: over the free plan's limit" (views/not-in-search.php): at the top of Pro's Statistics tab (on the
	 * free plan's key), and in the free edition on Overview under the red card once its link asks for it. Nothing
	 * unless the free plan's limit is passed on a store that is not stopped (past_free()).
	 */
	public static function not_in_search() {
		require __DIR__ . '/views/not-in-search.php';
	}

	/**
	 * WordPress's own list of each chosen content type, oldest first, with its words ("All posts, oldest first"):
	 * the types whose list screen exists.
	 *
	 * @return array<int,array{0:string,1:string}> Address, words.
	 */
	public static function oldest_first_links() {
		$out = array();
		foreach ( Content::post_types() as $type ) {
			$obj = get_post_type_object( $type );
			if ( ! $obj || empty( $obj->show_ui ) ) {
				continue;
			}
			$name  = isset( $obj->labels->name ) ? (string) $obj->labels->name : (string) $type;
			$out[] = array(
				add_query_arg(
					array(
						'post_type' => $type,
						'orderby'   => 'date',
						'order'     => 'asc',
					),
					admin_url( 'edit.php' )
				),
				/* translators: %s: a content type's plural name, such as Posts. */
				sprintf( __( 'All %s, oldest first', 'gorilla-search' ), $name ),
			);
		}
		return $out;
	}

	/**
	 * The plan's limit for the "How search is doing" card, when the service gave one: "Up to 20 searches a second".
	 * The plan's name is said once, in the state card's "Runs on" line; '' for an own server or no figure.
	 *
	 * @return string
	 */
	public static function plan_limit_words() {
		if ( 'hosted' !== Status::runs_on() ) {
			return '';
		}
		$stored = get_option( Connection::OPTION, array() );
		$rate   = is_array( $stored ) && isset( $stored['limits']['searches_per_second'] ) && is_int( $stored['limits']['searches_per_second'] ) ? $stored['limits']['searches_per_second'] : 0;
		/* translators: %s: how many searches a second the plan answers. */
		return $rate > 0 ? sprintf( _n( 'Up to %s search a second', 'Up to %s searches a second', $rate, 'gorilla-search' ), number_format_i18n( $rate ) ) : '';
	}
}
