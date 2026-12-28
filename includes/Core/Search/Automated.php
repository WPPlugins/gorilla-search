<?php
/**
 * File: includes/Core/Search/Automated.php
 * Version: 0.1.7
 * Description: Searches made by a script, not a shopper, kept out of every figure (both editions).
 *              Search::page_answered() asks reason() before anything is counted or sampled: an automated search reaches
 *              neither Overview's week (SearchCount, FoundNothing) nor Pro's statistics; it is counted here instead,
 *              one number a day. The aim: bot searches out of the figures, and never a real shopper's search lost.
 *              The rule: a request that says it is a browser visit (browser_visit(): Sec-Fetch-Site present and
 *              visit_state() VISIT) is always a shopper's, whatever it holds; every current browser sends
 *              Sec-Fetch-Site, and robots that send none (searches in Chinese, Japanese or Portuguese on a Dutch site)
 *              must not pass.
 *              Any other request (no Sec-Fetch-Site, an unknown one, or a resource another site's page asked for) is
 *              automated with one of three signs, in this order:
 *              1. script: the phrase holds a letter of a script the site's language does not write (Cyrillic or Chinese
 *                 on a Dutch site), found or not. Latin, Common and Inherited letters are always allowed (brands, sizes,
 *                 the long-vowel mark, the tatweel, the okina, the micro sign, combining marks, on every PCRE); a
 *                 site language the map does not know switches this sign off.
 *              2. spam (spam()): a web address or domain, a phone number, a messaging handle, or a phrase longer than
 *                 LONG characters.
 *              3. nothing: it found nothing.
 *              With none of them (a plain search in the site's script that found results) the search is a shopper's.
 *              The Referer no longer decides (a script can send any): it is not read from the request.
 *              The visit (visit_state()): yes, no or unknown. Sec-Fetch-Site same-origin, same-site or none, or any
 *              value with Sec-Fetch-User ?1 (a click), is a visit. From another site with no click: a navigation to a
 *              page (Sec-Fetch-Mode navigate, Sec-Fetch-Dest document: a meta refresh, a script's redirect such as a
 *              link shim, a prerender) is a visit; a resource another site's page asked for (Sec-Fetch-Mode cors,
 *              no-cors, same-origin or websocket) is no visit, whatever the Referer says; anything else is unknown.
 *              Without Sec-Fetch-Site a Referer of this site's host (after idn_to_ascii() where PHP has it) is a visit
 *              for visit_state(), but not a browser visit for reason().
 *              The search path stays cheap: no remote call, no query; a browser visit runs no pattern at all, and the
 *              spam patterns run only on a phrase of at most LONG characters (Search::q() cuts it at 200 first).
 *              The filter gorilla_search_is_automated (bool, phrase, found, reason) lets a site change the verdict.
 *              Nothing about the search is stored (words, headers, browser, address). The count is one row without
 *              autoload (OPTION: day in the site's time zone => searches, and the last write), written at most once a
 *              minute, as HourCount does: with a persistent object cache each search is one atomic increment of the
 *              day's counter (8 days in the cache), moved into the row by the request that wins a 60-second lock and,
 *              under the same lock, when the figures are read (days()) and by Pro's daily job (flush()), so none is
 *              lost when the searches stop; without one it is sampled (a busy minute counts as one). Kept 12 months;
 *              uninstall deletes the row whatever "Delete all data" says (Core\Uninstall, by name, as the week's
 *              counts). week_total(): the last 7 days, for the free Overview's line.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

use GorillaSearch\Core\Request;

defined( 'ABSPATH' ) || exit;

/**
 * The automated-search rules and their daily count.
 */
final class Automated {

	/** The row, autoload off: array( 'at' => last write, 'd' => array( 'Y-m-d' => searches ) ). */
	const OPTION = 'gorilla_search_automated';

	/** Seconds between two writes of the row. */
	const EVERY = 60;

	/** The cache keys' prefix (persistent cache only): the day's counter prefix + 'c' + Y-m-d, the lock prefix + 'lock'. */
	const PREFIX = 'automated_';

	/** A day's counter's life in the cache (seconds): 8 days, past the week the figures read. */
	const COUNTER_LIFE = 691200;

	/** How long the days are kept, in months. */
	const KEEP_MONTHS = 12;

	/** A last write further ahead of now than this (seconds) is a broken value, not another server's clock. */
	const SKEW = 3600;

	/** The reason: a letter in a script the site's language does not write. */
	const SCRIPT = 'script';

	/** The reason: the phrase looks like spam (spam()). */
	const SPAM = 'spam';

	/** The reason: found nothing. */
	const NOTHING = 'nothing';

	/**
	 * A phrase longer than this many characters looks like spam. A shopper types a few words: a product name, a brand,
	 * a size, rarely past 40 characters; a pasted sentence, an advertisement or a list of keywords runs longer. 80
	 * leaves room for a long product name typed in full. Search::q() cuts the phrase at 200 characters before this.
	 */
	const LONG = 80;

	/**
	 * The patterns of spam, each run on a phrase of at most LONG characters (bounded work; /u, so an invalid UTF-8
	 * phrase matches none):
	 * - address: http:// or https://, www., or a domain: a label of 2 to 63 letters, digits and hyphens with at least
	 *   one letter (so 1.5kg or 2.5mm are no domain), a dot, then a two-letter country ending or a common generic one,
	 *   not followed by a letter or digit (Dr.Martens and St.Louis are no domain);
	 * - phone: 7 digits or more in a row, each pair apart by at most two spaces, dashes, plus signs or brackets
	 *   (+31 6 1234 5678, (555) 123-4567, 0612345678);
	 * - handle: @name (3 characters or more, not inside an email address), or a messaging link (t.me/, wa.me/,
	 *   telegram.me/, line.me/, discord.gg/).
	 */
	const SPAM_PATTERNS = array(
		'address' => '~https?://|\bwww\.|(?<![\p{L}\p{N}\-])(?=[\p{N}\-]*\p{L})[\p{L}\p{N}\-]{2,63}\.(?:[a-z]{2}|com|net|org|info|biz|xyz|top|online|site|shop|store|club|vip|app|link|live|pro|win|bet|casino|click|work|life|today|fun|space|website|icu|buzz|cyou|monster|rest|sbs)(?![\p{L}\p{N}\-])~iu',
		'phone'   => '~\d(?:[ ()+\-]{0,2}\d){6}~u',
		'handle'  => '~(?<![\p{L}\p{N}._%+\-])@[\p{L}\p{N}_.]{3,}|(?<![\p{L}\p{N}])(?:t|wa|telegram|line)\.me/|(?<![\p{L}\p{N}])discord\.gg/~iu',
	);

	/**
	 * The scripts each language writes besides Latin (Latin is always allowed), by the language part of the locale.
	 * PCRE script names.
	 */
	const SCRIPTS = array(
		'ru'  => array( 'Cyrillic' ),
		'uz'  => array( 'Cyrillic' ),
		'bs'  => array( 'Cyrillic' ),
		'uk'  => array( 'Cyrillic' ),
		'bg'  => array( 'Cyrillic' ),
		'sr'  => array( 'Cyrillic' ),
		'mk'  => array( 'Cyrillic' ),
		'be'  => array( 'Cyrillic' ),
		'kk'  => array( 'Cyrillic' ),
		'ky'  => array( 'Cyrillic' ),
		'tg'  => array( 'Cyrillic' ),
		'tt'  => array( 'Cyrillic' ),
		'mn'  => array( 'Cyrillic', 'Mongolian' ),
		'zh'  => array( 'Han', 'Bopomofo' ),
		'ja'  => array( 'Han', 'Hiragana', 'Katakana' ),
		'ko'  => array( 'Hangul', 'Han' ),
		'ar'  => array( 'Arabic' ),
		'ary' => array( 'Arabic' ),
		'fa'  => array( 'Arabic' ),
		'ur'  => array( 'Arabic' ),
		'ps'  => array( 'Arabic' ),
		'ckb' => array( 'Arabic' ),
		'ug'  => array( 'Arabic' ),
		'sd'  => array( 'Arabic' ),
		'he'  => array( 'Hebrew' ),
		'yi'  => array( 'Hebrew' ),
		'el'  => array( 'Greek' ),
		'th'  => array( 'Thai' ),
		'hi'  => array( 'Devanagari' ),
		'mr'  => array( 'Devanagari' ),
		'ne'  => array( 'Devanagari' ),
		'sa'  => array( 'Devanagari' ),
		'bn'  => array( 'Bengali' ),
		'as'  => array( 'Bengali' ),
		'ta'  => array( 'Tamil' ),
		'te'  => array( 'Telugu' ),
		'kn'  => array( 'Kannada' ),
		'ml'  => array( 'Malayalam' ),
		'gu'  => array( 'Gujarati' ),
		'pa'  => array( 'Gurmukhi' ),
		'or'  => array( 'Oriya' ),
		'si'  => array( 'Sinhala' ),
		'km'  => array( 'Khmer' ),
		'lo'  => array( 'Lao' ),
		'my'  => array( 'Myanmar' ),
		'ka'  => array( 'Georgian' ),
		'hy'  => array( 'Armenian' ),
		'am'  => array( 'Ethiopic' ),
		'ti'  => array( 'Ethiopic' ),
		'bo'  => array( 'Tibetan' ),
		'dv'  => array( 'Thaana' ),
	);

	/** The languages written in Latin letters only, by the language part of the locale. */
	const LATIN = array( 'af', 'an', 'az', 'ca', 'co', 'cs', 'cy', 'da', 'de', 'en', 'eo', 'es', 'et', 'eu', 'fi', 'fil', 'fo', 'fr', 'fur', 'fy', 'ga', 'gd', 'gl', 'ha', 'haw', 'hr', 'hu', 'id', 'ig', 'is', 'it', 'jv', 'kab', 'kl', 'la', 'lb', 'li', 'lt', 'lv', 'mg', 'mi', 'ms', 'mt', 'nb', 'nl', 'nn', 'oc', 'pl', 'pt', 'rm', 'ro', 'rw', 'sk', 'sl', 'sm', 'so', 'sq', 'su', 'sv', 'sw', 'szl', 'tl', 'tk', 'to', 'tr', 'vi', 'wo', 'xh', 'yo', 'zu' );

	/** The Sec-Fetch-Site values a shopper's visit sends: a page of this site, of the same site, or none (typed). */
	const VISIT_SITES = array( 'same-origin', 'same-site', 'none' );

	/**
	 * The Sec-Fetch-Mode values of a resource a page asks for (a fetch, an image, a script, a socket), never a
	 * navigation: from another site, such a request is no shopper's visit to the search page.
	 */
	const RESOURCE_MODES = array( 'cors', 'no-cors', 'same-origin', 'websocket' );

	/** What visit_state() returns when a header says the request is a shopper's visit. */
	const VISIT = 'visit';

	/** What visit_state() returns when a header says the request came from elsewhere (no shopper's visit). */
	const NO_VISIT = 'no_visit';

	/** What visit_state() returns when no header says either way. */
	const UNKNOWN = 'unknown';

	/**
	 * Why a search counts as automated, or '' when it is a shopper's: SCRIPT, SPAM or NOTHING, after the filter.
	 *
	 * @param mixed                           $phrase  What was searched.
	 * @param int                             $found   How many results it had.
	 * @param string|array<string,mixed>|null $request The request's headers (sec-fetch-site, sec-fetch-user,
	 *                                                 sec-fetch-mode, sec-fetch-dest, referer, in lower case), a
	 *                                                 referer alone ('' for none), or null to read them.
	 * @param string|null                     $locale  The site's language; get_locale() when null.
	 * @return string
	 */
	public static function reason( $phrase, $found, $request = null, $locale = null ) {
		$phrase  = is_scalar( $phrase ) ? (string) $phrase : '';
		$found   = max( 0, (int) $found );
		$reason  = '';
		$headers = null === $request ? self::request_headers() : ( is_array( $request ) ? $request : array( 'referer' => (string) $request ) );
		// A request that says it is a browser visit is a shopper's, whatever it holds, and runs no pattern. Any other
		// (no Sec-Fetch-Site: a script, or a browser that sends none; a resource another site's page asked for) is
		// automated with one sign of a robot.
		if ( ! self::browser_visit( $headers ) ) {
			if ( self::foreign_script( $phrase, null === $locale ? get_locale() : (string) $locale ) ) {
				$reason = self::SCRIPT;
			} elseif ( self::spam( $phrase ) ) {
				$reason = self::SPAM;
			} elseif ( 0 === $found ) {
				$reason = self::NOTHING;
			}
		}
		/**
		 * Whether a search counts as automated (kept out of the figures, counted on its own).
		 *
		 * @param bool   $automated The verdict of the rules.
		 * @param string $phrase    What was searched.
		 * @param int    $found     How many results it had.
		 * @param string $reason    script, spam, nothing or ''.
		 */
		$automated = (bool) apply_filters( 'gorilla_search_is_automated', '' !== $reason, $phrase, $found, $reason );
		if ( ! $automated ) {
			return '';
		}
		return '' !== $reason ? $reason : 'filter';
	}

	/**
	 * Whether the request says it is a browser visit: Sec-Fetch-Site present and visit_state() VISIT (same-origin,
	 * same-site or none, a click, or a navigation to a page from another site). A Referer alone never says so: a
	 * script can send any.
	 *
	 * @param array<string,mixed> $headers As visit_state().
	 * @return bool
	 */
	public static function browser_visit( array $headers ) {
		return '' !== self::header_value( $headers, 'sec-fetch-site' ) && self::VISIT === self::visit_state( $headers );
	}

	/**
	 * Whether a phrase looks like spam: longer than LONG characters, or one of SPAM_PATTERNS (a web address or domain,
	 * a phone number, a messaging handle). The patterns run only on a phrase of at most LONG characters.
	 *
	 * @param string $phrase The phrase.
	 * @return bool
	 */
	public static function spam( $phrase ) {
		$phrase = (string) $phrase;
		if ( '' === $phrase ) {
			return false;
		}
		if ( mb_strlen( $phrase, 'UTF-8' ) > self::LONG ) {
			return true;
		}
		foreach ( self::SPAM_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $phrase ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a header says the request is a shopper's visit (visit_state() is VISIT).
	 *
	 * @param array<string,mixed> $headers As visit_state().
	 * @return bool
	 */
	public static function visit( array $headers ) {
		return self::VISIT === self::visit_state( $headers );
	}

	/**
	 * What the headers say about a shopper's visit: VISIT for Sec-Fetch-Site same-origin, same-site or none, or any
	 * value with Sec-Fetch-User ?1 (a person clicked). Any other Sec-Fetch-Site (cross-site) with no click: VISIT for a
	 * navigation to a page (Sec-Fetch-Mode navigate and Sec-Fetch-Dest document: a meta refresh, a script's redirect, a
	 * prerender, none of which sends Sec-Fetch-User), NO_VISIT for a resource another site's page asked for
	 * (RESOURCE_MODES), whatever its Referer, else UNKNOWN (no mode, another site's frame). Without Sec-Fetch-Site, a
	 * Referer of this site (same_site()) is a VISIT; any other Referer, none, or one with no host is UNKNOWN: a link
	 * clicked in a browser without Fetch Metadata sends another site's Referer, so only Sec-Fetch-Site ever makes
	 * NO_VISIT.
	 *
	 * @param array<string,mixed> $headers referer, sec-fetch-site, sec-fetch-user, sec-fetch-mode and sec-fetch-dest
	 *                                     (lower-case names), each optional; a value that is not a string, or an
	 *                                     empty one, counts as absent.
	 * @return string VISIT, NO_VISIT or UNKNOWN.
	 */
	public static function visit_state( array $headers ) {
		$site = self::header_value( $headers, 'sec-fetch-site' );
		if ( '' !== $site ) {
			if ( in_array( $site, self::VISIT_SITES, true ) || '?1' === self::header_value( $headers, 'sec-fetch-user' ) ) {
				return self::VISIT;
			}
			$mode = self::header_value( $headers, 'sec-fetch-mode' );
			if ( 'navigate' === $mode && 'document' === self::header_value( $headers, 'sec-fetch-dest' ) ) {
				return self::VISIT;
			}
			return in_array( $mode, self::RESOURCE_MODES, true ) ? self::NO_VISIT : self::UNKNOWN;
		}
		// Without Fetch Metadata (an older browser or webview, a proxy that strips it), a link from a search engine or a
		// newsletter sends only another site's Referer: that is no sign of a script, so it leaves the visit unknown.
		$referer = isset( $headers['referer'] ) && is_string( $headers['referer'] ) ? trim( $headers['referer'] ) : '';
		return '' !== $referer && self::same_site( $referer ) ? self::VISIT : self::UNKNOWN;
	}

	/**
	 * A header's value from the headers visit_state() reads, trimmed and in lower case; '' when absent or not a string.
	 *
	 * @param array<string,mixed> $headers The headers.
	 * @param string              $name    A lower-case name.
	 * @return string
	 */
	private static function header_value( array $headers, $name ) {
		return isset( $headers[ $name ] ) && is_string( $headers[ $name ] ) ? strtolower( trim( $headers[ $name ] ) ) : '';
	}

	/**
	 * Whether the phrase holds a letter of a script the language does not write. False for a language the maps do not
	 * know (the rule is off there) and for a phrase with no letters.
	 *
	 * @param string $phrase The phrase.
	 * @param string $locale A WordPress locale, such as nl_NL or de_DE_formal.
	 * @return bool
	 */
	public static function foreign_script( $phrase, $locale ) {
		$pattern = self::pattern( $locale );
		if ( null === $pattern || '' === $phrase ) {
			return false;
		}
		// An invalid UTF-8 phrase fails the match (false) and is left to the other rule.
		return 1 === preg_match( $pattern, $phrase );
	}

	/**
	 * The pattern that finds a letter the language does not write, or null for a language the maps do not know: a
	 * letter (\p{L}) in none of the allowed scripts, Latin, Common and Inherited always among them (PCRE2 before 10.40
	 * reads \p{Katakana} as the Script property, where the long-vowel mark is Common; later versions read the Script
	 * Extensions). Digits, marks, spaces and symbols never count.
	 *
	 * @param string $locale A WordPress locale.
	 * @return string|null
	 */
	public static function pattern( $locale ) {
		$scripts = self::scripts( $locale );
		if ( null === $scripts ) {
			return null;
		}
		$allowed = '\p{Latin}\p{Common}\p{Inherited}';
		foreach ( $scripts as $script ) {
			$allowed .= '\p{' . $script . '}';
		}
		return '/(?=\p{L})[^' . $allowed . ']/u';
	}

	/**
	 * The scripts a locale writes besides Latin: an empty list for a Latin language, null for one the maps do not
	 * know.
	 *
	 * @param string $locale A WordPress locale.
	 * @return string[]|null
	 */
	public static function scripts( $locale ) {
		$language = strtolower( (string) strtok( (string) $locale, '_-' ) );
		if ( isset( self::SCRIPTS[ $language ] ) ) {
			return self::SCRIPTS[ $language ];
		}
		return in_array( $language, self::LATIN, true ) ? array() : null;
	}

	/**
	 * Whether a referer is a page of this site: its host is the site's, a leading www. aside, whatever the scheme or
	 * port, both compared in their ASCII form where PHP has idn_to_ascii() (a home stored as Unicode, a referer as
	 * browsers send it). '' (none) is not.
	 *
	 * @param string $referer The referer.
	 * @return bool
	 */
	public static function same_site( $referer ) {
		$referer = trim( (string) $referer );
		if ( '' === $referer ) {
			return false;
		}
		$host = wp_parse_url( $referer, PHP_URL_HOST );
		$home = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( ! is_string( $host ) || ! is_string( $home ) || '' === $host || '' === $home ) {
			return false;
		}
		return self::bare_host( $host ) === self::bare_host( $home );
	}

	/**
	 * Counts one automated search for today, at most once a minute (a write a minute at most).
	 *
	 * @param int|null $now Unix time; now when null.
	 */
	public static function record( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( wp_using_ext_object_cache() ) {
			// Every search counted: one atomic increment; the request that wins the lock moves the counters into the row.
			$key = self::PREFIX . 'c' . wp_date( 'Y-m-d', $now );
			if ( ! wp_cache_add( $key, 1, HourCount::GROUP, self::COUNTER_LIFE ) ) {
				wp_cache_incr( $key, 1, HourCount::GROUP );
			}
			self::flush( $now );
			return;
		}
		$row   = self::row();
		$ahead = $row['at'] - $now;
		if ( $ahead > 0 ? $ahead <= self::SKEW : $now - $row['at'] < self::EVERY ) {
			return;
		}
		self::save( $row, array( wp_date( 'Y-m-d', $now ) => 1 ), $now );
	}

	/**
	 * Moves the days' counters waiting in the cache into the row (persistent cache only) when this request wins the
	 * 60-second lock record() takes too, so no counter is moved twice. record(), a read of the figures (days()) and
	 * Pro's daily job call it, so a counter is moved well within its COUNTER_LIFE even when the searches stop. Nothing
	 * is written when no counter waits.
	 *
	 * @param int|null $now Unix time; now when null.
	 */
	public static function flush( $now = null ) {
		if ( ! wp_using_ext_object_cache() || ! wp_cache_add( self::PREFIX . 'lock', 1, HourCount::GROUP, self::EVERY ) ) {
			return;
		}
		$now     = null === $now ? time() : (int) $now;
		$waiting = self::counters( $now );
		if ( array() !== $waiting ) {
			self::save( self::row(), $waiting, $now );
		}
	}

	/**
	 * Adds searches to the row's days and writes it, the days past the 12 months left out. With a persistent cache the
	 * amounts are the counters' (counters()): each is taken off its counter first, so none is applied twice.
	 *
	 * @param array{at:int,d:array<string,int>} $row  The row as read.
	 * @param array<string,int>                 $add  Day (Y-m-d) => searches to add.
	 * @param int                               $now  Unix time.
	 */
	private static function save( array $row, array $add, $now ) {
		foreach ( $add as $date => $n ) {
			if ( wp_using_ext_object_cache() ) {
				wp_cache_decr( self::PREFIX . 'c' . $date, $n, HourCount::GROUP );
			}
			$row['d'][ $date ] = ( isset( $row['d'][ $date ] ) ? $row['d'][ $date ] : 0 ) + $n;
		}
		// The days past the 12 months go with the write.
		$from = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->modify( '-' . self::KEEP_MONTHS . ' months' )->format( 'Y-m-d' );
		foreach ( array_keys( $row['d'] ) as $day ) {
			if ( (string) $day < $from ) {
				unset( $row['d'][ $day ] );
			}
		}
		ksort( $row['d'] );
		update_option(
			self::OPTION,
			array(
				'at' => $now,
				'd'  => $row['d'],
			),
			false
		);
	}

	/**
	 * The automated searches of each day from $from to $to (Y-m-d, both included) that has some, the counters waiting
	 * in the cache included (moved into the row first where this request may: flush()).
	 *
	 * @param string $from The first day.
	 * @param string $to   The last day.
	 * @return array<string,int>
	 */
	public static function days( $from, $to ) {
		// The counters waiting in the cache go into the row first, when no other request holds the lock.
		self::flush();
		$out = array();
		foreach ( self::row()['d'] as $date => $count ) {
			if ( $date >= (string) $from && $date <= (string) $to ) {
				$out[ $date ] = $count;
			}
		}
		if ( wp_using_ext_object_cache() ) {
			// The searches still in the cache's counters, not yet moved into the row.
			foreach ( self::counters( time() ) as $date => $n ) {
				if ( $date >= (string) $from && $date <= (string) $to ) {
					$out[ $date ] = ( isset( $out[ $date ] ) ? $out[ $date ] : 0 ) + $n;
				}
			}
			ksort( $out );
		}
		return $out;
	}

	/**
	 * The days' counters of the last 8 days that hold searches (persistent cache only), read with one request.
	 *
	 * @param int $now Unix time.
	 * @return array<string,int> Day (Y-m-d) => searches.
	 */
	private static function counters( $now ) {
		$keys = array();
		for ( $back = 0; $back * DAY_IN_SECONDS < self::COUNTER_LIFE + DAY_IN_SECONDS; $back++ ) {
			$date                               = wp_date( 'Y-m-d', $now - $back * DAY_IN_SECONDS );
			$keys[ self::PREFIX . 'c' . $date ] = $date;
		}
		$out = array();
		foreach ( (array) wp_cache_get_multiple( array_keys( $keys ), HourCount::GROUP ) as $key => $n ) {
			if ( isset( $keys[ $key ] ) && is_numeric( $n ) && (int) $n > 0 ) {
				$out[ $keys[ $key ] ] = (int) $n;
			}
		}
		return $out;
	}

	/**
	 * The automated searches from $from to $to (Y-m-d, both included).
	 *
	 * @param string $from The first day.
	 * @param string $to   The last day.
	 * @return int
	 */
	public static function total( $from, $to ) {
		return (int) array_sum( self::days( $from, $to ) );
	}

	/**
	 * The automated searches of the last 7 days, today included, in the site's time zone (the free Overview's line).
	 *
	 * @param int|null $now Unix time; now when null.
	 * @return int
	 */
	public static function week_total( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return self::total( wp_date( 'Y-m-d', $now - 6 * DAY_IN_SECONDS ), wp_date( 'Y-m-d', $now ) );
	}

	/**
	 * The request's headers a browser visit is read from (Core\Request::header()), read and never kept:
	 * Sec-Fetch-Site, Sec-Fetch-User, Sec-Fetch-Mode and Sec-Fetch-Dest. The Referer is not read: it no longer decides.
	 *
	 * @return array{sec-fetch-site:string,sec-fetch-user:string,sec-fetch-mode:string,sec-fetch-dest:string}
	 */
	private static function request_headers() {
		return array(
			'sec-fetch-site' => Request::header( 'Sec-Fetch-Site', 20 ),
			'sec-fetch-user' => Request::header( 'Sec-Fetch-User', 4 ),
			'sec-fetch-mode' => Request::header( 'Sec-Fetch-Mode', 20 ),
			'sec-fetch-dest' => Request::header( 'Sec-Fetch-Dest', 20 ),
		);
	}

	/**
	 * A host in lower case, in its ASCII form where PHP can give it, without a leading www.
	 *
	 * @param string $host The host.
	 * @return string
	 */
	private static function bare_host( $host ) {
		$host = strtolower( rtrim( $host, '.' ) );
		// PHP's intl extension, where the server has it (UTS #46, its default since PHP 7.4).
		if ( extension_loaded( 'intl' ) && 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			$ascii = idn_to_ascii( $host );
			$host  = is_string( $ascii ) && '' !== $ascii ? strtolower( $ascii ) : $host;
		}
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * The row as stored, every value checked.
	 *
	 * @return array{at:int,d:array<string,int>}
	 */
	private static function row() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$days   = array();
		foreach ( isset( $stored['d'] ) && is_array( $stored['d'] ) ? $stored['d'] : array() as $date => $count ) {
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', (string) $date ) && is_numeric( $count ) ) {
				$days[ (string) $date ] = max( 0, (int) $count );
			}
		}
		return array(
			'at' => isset( $stored['at'] ) && is_int( $stored['at'] ) ? $stored['at'] : 0,
			'd'  => $days,
		);
	}
}
