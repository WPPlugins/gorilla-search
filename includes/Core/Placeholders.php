<?php
/**
 * File: includes/Core/Placeholders.php
 * Version: 0.1.1
 * Description: A translation whose placeholders do not fit its English text never reaches a format call. Every
 *              translation of the plugin's text domain (either edition's) passes guard() last among WordPress's gettext
 *              filters, where the English text is still at hand: a translation that asks for a value the English text
 *              does not give (an extra %s, a %2$s for one value, a stray %, a conversion PHP refuses), or reads a text
 *              value as a number (%d for %s), is replaced by the English text, so sprintf() and printf() never throw
 *              (ArgumentCountError, ValueError on PHP 8) and never print a raw placeholder; the search box's script
 *              gets the same checked words, and only those it fills as PHP does (for_script()). A translation that
 *              fits is kept as it is: its placeholders reordered by number (%2$s %1$s), one left out (a plural form
 *              without the count), a literal %%. An English text that is no format (no %, or one PHP would refuse)
 *              is never a format the code fills: its translation is kept (a plural only when neither form is one).
 *              Nothing is escaped here; every screen escapes at output as before. Loaded by includes/bootstrap.php
 *              before anything is translated, the PHP and WordPress floor's notice included, so it uses nothing newer
 *              than PHP 7.0.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The translation guard.
 */
final class Placeholders {

	/** Both editions' text domains: the free edition's and Pro's. */
	const DOMAINS = array( 'gorilla-search', 'gorilla-search-pro' );

	/**
	 * One conversion specification, as PHP's sprintf() reads it from its %: an argument number, flags (a custom
	 * padding character after a quote), a width, a precision and a conversion PHP 7.4 and 8 both know. A width or
	 * precision of more than three digits is no specification here, so its format is refused: %999999999999s throws
	 * ValueError on PHP 8.5, %300000000s exhausts memory (a fatal error) on 7.4 and 8.
	 */
	const SPEC = '/\G%(?:([0-9]+)\$)?(?:[-+ 0]|\'.)*[0-9]{0,3}(?:\.[0-9]{0,3})?([bcdeEfFgGosuxX])/';

	/**
	 * Hooks guard() into the domain filters of both editions, last, so a translation another plugin's filter gives
	 * is checked too.
	 *
	 * @return void
	 */
	public static function hook() {
		foreach ( self::DOMAINS as $domain ) {
			add_filter( 'gettext_' . $domain, array( __CLASS__, 'guard' ), PHP_INT_MAX, 2 );
			add_filter( 'gettext_with_context_' . $domain, array( __CLASS__, 'guard' ), PHP_INT_MAX, 2 );
			add_filter( 'ngettext_' . $domain, array( __CLASS__, 'guard_plural' ), PHP_INT_MAX, 4 );
			add_filter( 'ngettext_with_context_' . $domain, array( __CLASS__, 'guard_plural' ), PHP_INT_MAX, 4 );
		}
	}

	/**
	 * The translation of $text, or $text when the translation does not fit it.
	 *
	 * @param mixed $translation The translation so far.
	 * @param mixed $text        The English text (a string from WordPress; another filter may change it).
	 * @return mixed
	 */
	public static function guard( $translation, $text ) {
		if ( ! is_string( $translation ) || ! is_string( $text ) || $translation === $text || false === strpos( $translation, '%' ) ) {
			return $translation;
		}
		return self::fits( $translation, array( $text ) ) ? $translation : $text;
	}

	/**
	 * The plural translation, or the English form for $number (WordPress's English rule: one is singular) when the
	 * translation does not fit the two English forms.
	 *
	 * @param mixed $translation The translation so far.
	 * @param mixed $single      The English singular (a string from WordPress).
	 * @param mixed $plural      The English plural (a string from WordPress).
	 * @param mixed $number      The count.
	 * @return mixed
	 */
	public static function guard_plural( $translation, $single, $plural, $number ) {
		if ( ! is_string( $translation ) || ! is_string( $single ) || ! is_string( $plural ) || false === strpos( $translation, '%' ) ) {
			return $translation;
		}
		if ( self::fits( $translation, array( $single, $plural ) ) ) {
			return $translation;
		}
		return 1 === (int) $number ? $single : $plural;
	}

	/**
	 * Builds the search box's words with each translation also checked for js/search.js: $build runs with
	 * script_guard() on the plugin's domains, after guard(), so a translation the script would fill otherwise than PHP
	 * gives the English text.
	 *
	 * @param callable $build Makes the words (SearchBox's config).
	 * @return mixed What $build returns.
	 */
	public static function for_script( $build ) {
		$hooks = array();
		foreach ( self::DOMAINS as $domain ) {
			$hooks[] = 'gettext_' . $domain;
			$hooks[] = 'gettext_with_context_' . $domain;
		}
		foreach ( $hooks as $hook ) {
			add_filter( $hook, array( __CLASS__, 'script_guard' ), PHP_INT_MAX, 2 );
		}
		try {
			return $build();
		} finally {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook, array( __CLASS__, 'script_guard' ), PHP_INT_MAX );
			}
		}
	}

	/**
	 * The translation of $text for js/search.js, or $text when the script would not fill it as PHP does.
	 *
	 * @param mixed $translation The translation so far (guard() has run).
	 * @param mixed $text        The English text.
	 * @return mixed
	 */
	public static function script_guard( $translation, $text ) {
		if ( ! is_string( $translation ) || ! is_string( $text ) || false === strpos( $text, '%' ) || self::scripted( $translation ) ) {
			return $translation;
		}
		return $text;
	}

	/**
	 * Whether js/search.js fills $translation as PHP does: its only placeholders are %1$s, %2$s and one unnumbered
	 * %s (the script fills every unnumbered %s with the first value, and prints a width, a flag, another conversion
	 * or %% as it is).
	 *
	 * @param string $translation A translation.
	 * @return bool
	 */
	public static function scripted( $translation ) {
		$rest = preg_replace( '/%[12]\$s/', '', (string) $translation );
		return substr_count( $rest, '%s' ) <= 1 && false === strpos( str_replace( '%s', '', $rest ), '%' );
	}

	/**
	 * Whether $translation can be filled with the values its English texts are filled with: every placeholder it
	 * has is one PHP reads, takes a value the English texts take, and reads it as they do (or as text, %s, which
	 * prints any value). True only when no English text is a format; a plural whose one form is no format ('One
	 * item', '%d items') is checked against the forms that are.
	 *
	 * @param string   $translation The translation.
	 * @param string[] $originals   The English texts (a plural's two forms).
	 * @return bool
	 */
	public static function fits( $translation, array $originals ) {
		$allowed = array();
		$format  = false;
		foreach ( $originals as $original ) {
			$slots = false === strpos( $original, '%' ) ? null : self::slots( $original );
			if ( null === $slots ) {
				continue;
			}
			$format = true;
			foreach ( $slots as $arg => $conversions ) {
				$allowed[ $arg ] = ( isset( $allowed[ $arg ] ) ? $allowed[ $arg ] : array() ) + $conversions;
			}
		}
		if ( ! $format ) {
			return true;
		}
		$slots = self::slots( $translation );
		if ( null === $slots ) {
			return false;
		}
		foreach ( $slots as $arg => $conversions ) {
			if ( ! isset( $allowed[ $arg ] ) ) {
				return false;
			}
			foreach ( array_keys( $conversions ) as $conversion ) {
				if ( 's' !== $conversion && ! isset( $allowed[ $arg ][ $conversion ] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * The values a format reads, as PHP counts them: argument number => its conversions; a placeholder without a
	 * number takes the next value, counted apart from the numbered ones. Null when PHP would refuse the format.
	 *
	 * @param string $format A format.
	 * @return array<int,array<string,bool>>|null
	 */
	public static function slots( $format ) {
		$format = (string) $format;
		$slots  = array();
		$next   = 0;
		$pos    = strpos( $format, '%' );
		while ( false !== $pos ) {
			if ( '%' === substr( $format, $pos + 1, 1 ) ) {
				$pos = strpos( $format, '%', $pos + 2 );
				continue;
			}
			if ( 1 !== preg_match( self::SPEC, $format, $match, 0, $pos ) ) {
				return null;
			}
			$arg = '' !== $match[1] ? (int) $match[1] : ++$next;
			if ( $arg < 1 || $arg > 99 ) {
				return null;
			}
			$slots[ $arg ][ $match[2] ] = true;
			$pos                        = strpos( $format, '%', $pos + strlen( $match[0] ) );
		}
		return $slots;
	}
}
