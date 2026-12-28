<?php
/**
 * File: includes/Core/Search/FoundNothing.php
 * Version: 0.1.15
 * Description: The growth number "found nothing": the searches of the last 7 days
 *              (now minus 7 times 24 hours) that a results page answered by Gorilla Search found nothing for, with
 *              the 10 most common phrases among those kept. Kept on the site only, in two rows without autoload:
 *              the count row (hour => searches, under 4 KB) and the phrase row (at most 100 phrases, each with its
 *              last sample's time and its samples by day, under 30 KB). A phrase whose last sample is older than the
 *              7 times 24 hours goes at each write and at its own action, scheduled for the moment the oldest passes
 *              them (gorilla_search_found_nothing_trim in its own group, trim()); one sampled later than now stays. A phrase is cleaned (every \p{C} character collapses like
 *              whitespace, lower case) and cut to 100 bytes at a character boundary; one holding an @ or 6 digits of
 *              any script (anything but a letter between them ignored) is counted, never stored, and its search never
 *              reads the phrase row. A phrase is kept only when its search was counted, so the list never shows more
 *              than the figure, and by the count's own rule (HourCount::due()): the first EACH of an hour, then one a
 *              minute (measured on $now; the last write's time and the hour's phrases kept in the row), with a
 *              persistent object cache too, where none ever waits in the cache. A new phrase in a full row evicts the
 *              least-sampled, oldest one. The phrase check reads an NFKC-folded copy (look-alike digits, every @)
 *              and refuses a written-out at. The count is kept by HourCount (the same row and cache keys).
 *              summary() can start the phrases' days at a given time (Overview's calendar days).
 *              Search::pre_query() records; Status shows it to administrators only, as text; a disconnect and
 *              deactivation delete both rows, the copies of the phrases a parked feature kept
 *              (Upgrade::OLD_VISITOR_COPIES), the cache's counters and the action (forget()), uninstall the rows (the
 *              gorilla_search_ prefix) and the plugin's actions.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

use GorillaSearch\Core\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * The found-nothing count and its phrases.
 */
final class FoundNothing {

	/** The count row: array( hour number => searches ). */
	const OPTION = 'gorilla_search_found_nothing';

	/**
	 * The phrase row: array( 'w' => last write, 'h' => array( hour number => phrases taken ), 'p' => array( phrase =>
	 * array( 'l' => its last sample's time, 'd' => array( day number => samples ) ) ) ).
	 */
	const PHRASES = 'gorilla_search_found_nothing_phrases';

	/** The count's cache keys' prefix in HourCount's group (counters fn_c<hour>, the lock fn_lock). */
	const PREFIX = 'fn_';

	/** Phrases kept at most. */
	const MAX_PHRASES = 100;

	/** A phrase's length at most (bytes). */
	const MAX_BYTES = 100;

	/** The window (seconds): the last 7 times 24 hours. */
	const WINDOW = HourCount::WINDOW;

	/** Phrases shown. */
	const TOP = 10;

	/** The action that removes the phrases older than 7 days, at the moment the oldest one passes them. */
	const TRIM_HOOK = 'gorilla_search_found_nothing_trim';

	/**
	 * Its own Action Scheduler group, so Indexer::reset() (which cancels the gorilla-search group) never cancels it;
	 * forget() (a disconnect, deactivation) and uninstall do.
	 */
	const TRIM_GROUP = 'gorilla-search-found-nothing';

	/**
	 * Records one search that found nothing, its count and its phrase, only when the week's count took the same search:
	 * the share of the two is then right in a sampled hour, and the phrases are never more than the count.
	 *
	 * @param mixed    $phrase  What the shopper searched for.
	 * @param int|null $now     Unix time; now when null.
	 * @param bool     $counted Whether the week's count took this search (SearchCount::record()).
	 */
	public static function record( $phrase, $now = null, $counted = true ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! $counted || ! HourCount::add( self::OPTION, self::PREFIX, $now ) ) {
			return;
		}
		$phrase = self::clean( $phrase );
		if ( '' === $phrase ) {
			// Never stored: the phrase row is not even read.
			return;
		}
		$row = self::phrase_row();
		// The count's own rule: every phrase of a quiet hour, one a minute in a busy one.
		$hour  = intdiv( $now, HOUR_IN_SECONDS );
		$taken = HourCount::taken( $row['h'], $now );
		if ( HourCount::due( $row['w'], $taken[ $hour ], $now ) ) {
			++$taken[ $hour ];
			$phrases = self::add( self::prune( $row['p'], $now ), $phrase, $now );
			self::save_phrases( $phrases, $now, $taken );
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::TRIM_HOOK, null, self::TRIM_GROUP ) ) {
				self::schedule_trim( $phrases );
			}
		}
	}

	/**
	 * The searches that found nothing in the last 7 days and the 10 most sampled phrases, most first. With $since, a
	 * phrase sums only its days (UTC, as they are kept) from the day $since falls on, and one that sums to 0 there, or
	 * was last searched before $since, is left out: Overview's figure counts the chart's calendar days, so its phrases
	 * start on its first day too. The
	 * count is always the last 7 times 24 hours.
	 *
	 * @param int|null $now   Unix time; now when null.
	 * @param int|null $since Unix time the phrases' days start from; the whole window when null.
	 * @return array{count:int,phrases:array<int|string,int>}
	 */
	public static function summary( $now = null, $since = null ) {
		$now     = null === $now ? time() : (int) $now;
		$first   = null === $since ? null : intdiv( (int) $since, DAY_IN_SECONDS );
		$row     = self::phrase_row();
		$count   = HourCount::total( self::OPTION, self::PREFIX, $now );
		$phrases = array();
		foreach ( self::prune( $row['p'], $now ) as $phrase => $entry ) {
			$sum = 0;
			foreach ( $entry['d'] as $day => $samples ) {
				$sum += null === $first || $day >= $first ? (int) $samples : 0;
			}
			if ( null === $first || ( $sum > 0 && $entry['l'] >= (int) $since ) ) {
				$phrases[ $phrase ] = $sum;
			}
		}
		uksort(
			$phrases,
			function ( $a, $b ) use ( $phrases ) {
				$order = $phrases[ $b ] <=> $phrases[ $a ];
				return 0 !== $order ? $order : strcmp( (string) $a, (string) $b );
			}
		);
		return array(
			'count'   => $count,
			'phrases' => array_slice( $phrases, 0, self::TOP, true ),
		);
	}

	/**
	 * Adds a sample to a phrase, which moves last (the newest). A new phrase in a full row takes the place of the
	 * least-sampled one, the oldest among equals.
	 *
	 * @param array  $phrases Phrase => array( 'l' => last sample, 'd' => array( day => samples ) ), oldest first.
	 * @param string $phrase  The phrase.
	 * @param int    $now     Unix time.
	 * @return array
	 */
	private static function add( array $phrases, $phrase, $now ) {
		$days = array();
		if ( isset( $phrases[ $phrase ] ) ) {
			$days = $phrases[ $phrase ]['d'];
			unset( $phrases[ $phrase ] );
		} elseif ( count( $phrases ) >= self::MAX_PHRASES ) {
			$least  = null;
			$fewest = PHP_INT_MAX;
			foreach ( $phrases as $kept => $entry ) {
				if ( array_sum( $entry['d'] ) < $fewest ) {
					$least  = $kept;
					$fewest = array_sum( $entry['d'] );
				}
			}
			unset( $phrases[ $least ] );
		}
		$day                = intdiv( $now, DAY_IN_SECONDS );
		$days[ $day ]       = ( isset( $days[ $day ] ) ? $days[ $day ] : 0 ) + 1;
		$phrases[ $phrase ] = array(
			'l' => (int) $now,
			'd' => $days,
		);
		return $phrases;
	}

	/**
	 * The phrases of the last 7 times 24 hours: a phrase whose last sample is older goes, to the second (never kept
	 * for the rest of its day), and one sampled later than $now stays; a kept phrase's days before the window's
	 * first day go.
	 *
	 * @param array $phrases Phrase => array( 'l' => last sample, 'd' => array( day => samples ) ).
	 * @param int   $now     Unix time.
	 * @return array
	 */
	private static function prune( array $phrases, $now ) {
		$start = $now - self::WINDOW;
		$first = intdiv( $start, DAY_IN_SECONDS );
		foreach ( $phrases as $phrase => $entry ) {
			if ( $entry['l'] < $start ) {
				// Only what is older than the window goes; a sample later than $now (another server's clock) stays.
				unset( $phrases[ $phrase ] );
				continue;
			}
			foreach ( array_keys( $entry['d'] ) as $day ) {
				if ( $day < $first ) {
					unset( $entry['d'][ $day ] );
				}
			}
			$phrases[ $phrase ] = $entry;
		}
		return $phrases;
	}

	/**
	 * Deletes everything of the count (a disconnect, after its checks, and deactivation): both rows, the hour
	 * counters of the last 8 days and the flush lock in a persistent object cache, and the trim action.
	 */
	public static function forget() {
		HourCount::forget( self::OPTION, self::PREFIX );
		delete_option( self::PHRASES );
		// The copies of these phrases an earlier version kept for a feature this version no longer has: visitors' words.
		delete_option( Upgrade::OLD_VISITOR_COPIES );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::TRIM_HOOK, array(), self::TRIM_GROUP );
		}
	}

	/**
	 * The trim action (gorilla_search_found_nothing_trim): removes the phrases older than 7 times 24 hours from the
	 * stored row, and while any remains, schedules itself for the moment the next oldest passes them. The last write's
	 * time is kept, so the next search's sample is not held back.
	 *
	 * @param int|null $now Unix time; now when null.
	 */
	public static function trim( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$row  = self::phrase_row();
		$kept = self::prune( $row['p'], $now );
		if ( $kept !== $row['p'] ) {
			self::save_phrases( $kept, $row['w'], $row['h'] );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Exactly one waits afterwards (this one, if it is the action, is running and not touched).
			as_unschedule_all_actions( self::TRIM_HOOK, array(), self::TRIM_GROUP );
			self::schedule_trim( $kept );
		}
	}

	/**
	 * Schedules the trim action for the moment the oldest phrase passes 7 times 24 hours (none without a phrase).
	 *
	 * @param array $phrases Phrase => array( 'l' => last sample, 'd' => array( day => samples ) ).
	 */
	private static function schedule_trim( array $phrases ) {
		if ( array() === $phrases || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$oldest = min( array_column( $phrases, 'l' ) );
		as_schedule_single_action( $oldest + self::WINDOW + 1, self::TRIM_HOOK, array(), self::TRIM_GROUP );
	}

	/**
	 * Writes the phrase row with the time of this write.
	 *
	 * @param array          $phrases Phrase => array( 'l' => last sample, 'd' => array( day => samples ) ).
	 * @param int            $now     The write's time.
	 * @param array<int,int> $taken   Hour => phrases taken in it (HourCount::taken()).
	 */
	private static function save_phrases( array $phrases, $now, array $taken ) {
		update_option(
			self::PHRASES,
			array(
				'w' => (int) $now,
				'h' => $taken,
				'p' => $phrases,
			),
			false
		);
	}

	/**
	 * The phrase row, each entry checked for its shape (a damaged one is dropped).
	 *
	 * @return array{w:int,h:array<int,int>,p:array<int|string,array{l:int,d:array<int,int>}>}
	 */
	private static function phrase_row() {
		$stored  = get_option( self::PHRASES, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$phrases = array();
		foreach ( isset( $stored['p'] ) && is_array( $stored['p'] ) ? $stored['p'] : array() as $phrase => $entry ) {
			$kept = array();
			foreach ( isset( $entry['d'] ) && is_array( $entry['d'] ) ? $entry['d'] : array() as $day => $n ) {
				if ( is_int( $day ) && is_int( $n ) && $n > 0 ) {
					$kept[ $day ] = $n;
				}
			}
			if ( array() !== $kept && isset( $entry['l'] ) && is_int( $entry['l'] ) ) {
				$phrases[ $phrase ] = array(
					'l' => $entry['l'],
					'd' => $kept,
				);
			}
		}
		return array(
			'w' => isset( $stored['w'] ) && is_int( $stored['w'] ) ? $stored['w'] : 0,
			'h' => isset( $stored['h'] ) && is_array( $stored['h'] ) ? $stored['h'] : array(),
			'p' => $phrases,
		);
	}

	/**
	 * A phrase as it is kept: valid UTF-8 on one line, every control or format character (\p{C}) and whitespace
	 * collapsed to one space, lower case, at most 100 bytes cut at a character boundary. '' when it is not kept:
	 * one holding an @ (any form) or 6 digits (any script; anything but a letter between them ignored) may be an e-mail
	 * address or a phone, order or card number. Markup
	 * stays as typed (the phrase is only ever printed escaped, as text). Statistics keeps its words by the same rule.
	 *
	 * @param mixed $phrase The search string.
	 * @return string
	 */
	public static function clean( $phrase ) {
		if ( ! is_scalar( $phrase ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/[\s\p{C}]+/u', ' ', wp_check_invalid_utf8( (string) $phrase ) ) );
		// The check reads a folded copy (circled, superscript and full-width digits as digits, every @ as @) and keeps
		// what was typed, so circled digits and "(at)" cannot pass.
		$check = class_exists( 'Normalizer', false ) ? \Normalizer::normalize( $text, \Normalizer::FORM_KC ) : $text;
		// A fold that fails checks the text as typed, never nothing (fail closed).
		$check = is_string( $check ) && '' !== $check ? $check : $text;
		// 6 digits (any kind of number), whatever stands between them but a letter (a letter breaks the run); an @ in
		// any form, or a written-out one ("name (at) example").
		if ( preg_match( '/[@\x{FF20}\x{FE6B}]|\p{N}(?:[^\p{L}\p{N}]*\p{N}){5}|[\(\[\{<]\s*at\s*[\)\]\}>]|\w\s+at\s+[\w-]+(?:\s+dot\s+\w|\.[a-z]{2,})/iu', $check ) ) {
			return '';
		}
		if ( function_exists( 'mb_strtolower' ) ) {
			$text = mb_strtolower( $text, 'UTF-8' );
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return trim( mb_strcut( $text, 0, self::MAX_BYTES, 'UTF-8' ) );
		}
		// Without mbstring: a character cut in two at the end goes.
		$cut = substr( $text, 0, self::MAX_BYTES );
		return trim( preg_match( '//u', $cut ) ? $cut : (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut ) );
	}
}
