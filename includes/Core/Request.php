<?php
/**
 * File: includes/Core/Request.php
 * Version: 0.1.13
 * Description: The read-only request reader: every query-string value is read by name against a whitelist or a
 *              type, and shortcode attributes, which authors write, go through the same kind of whitelist
 *              (attributes()). The query string is read with filter_input(), as the request came. A form handler
 *              reads its own posted fields, after its capability and nonce checks: this class reads no post. The
 *              request's method (method()), a request header (header(): plain text, cut to a length) and the body's
 *              declared length (content_length(): a whole number) for the code that needs them.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Validated access to request parameters.
 */
final class Request {

	/**
	 * A query-string value that must be one of the allowed values.
	 *
	 * @param string   $name    Parameter name.
	 * @param string[] $allowed Allowed values.
	 * @param string   $fallback Returned when absent or not allowed.
	 * @return string
	 */
	public static function query_choice( $name, array $allowed, $fallback = '' ) {
		$raw = self::raw( $name );
		return self::choice( null === $raw ? null : sanitize_key( $raw ), $allowed, $fallback );
	}

	/**
	 * A query-string value as a list: split at commas, each item cleaned to a slug-like key, empty ones dropped, at
	 * most $max items (a public search URL, so its size stays bounded).
	 *
	 * @param string $name Parameter name.
	 * @param int    $max  Most items kept.
	 * @return string[]
	 */
	public static function query_list( $name, $max = 20 ) {
		$raw = self::raw( $name );
		return self::items( null === $raw ? null : sanitize_text_field( $raw ), $max );
	}

	/**
	 * A query-string value as a finite number within bounds, or null when absent or not a number.
	 *
	 * @param string $name Parameter name.
	 * @param float  $min  Least value.
	 * @param float  $max  Greatest value.
	 * @return float|null
	 */
	public static function query_number( $name, $min, $max ) {
		$raw = self::raw( $name );
		return self::number( null === $raw ? null : sanitize_text_field( $raw ), $min, $max );
	}

	/**
	 * A query-string value as one line of plain text (sanitize_text_field()), at most $max bytes cut at a character
	 * boundary, or '' when absent (an admin list's find box).
	 *
	 * @param string $name Parameter name.
	 * @param int    $max  Most bytes kept.
	 * @return string
	 */
	public static function query_text( $name, $max = 100 ) {
		$raw = self::raw( $name );
		if ( null === $raw ) {
			return '';
		}
		$text = sanitize_text_field( $raw );
		if ( function_exists( 'mb_strcut' ) ) {
			return trim( mb_strcut( $text, 0, max( 0, (int) $max ), 'UTF-8' ) );
		}
		$cut = substr( $text, 0, max( 0, (int) $max ) );
		return trim( preg_match( '//u', $cut ) ? $cut : (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut ) );
	}

	/**
	 * Whether a query-string parameter is present (its value is never used).
	 *
	 * @param string $name Parameter name.
	 * @return bool
	 */
	public static function has_query( $name ) {
		return null !== filter_input( INPUT_GET, $name, FILTER_UNSAFE_RAW );
	}

	/**
	 * A query-string value as the request carries it, or null when absent or not a string (an array parameter).
	 * Read with filter_input() from the request itself, so the value is the visitor's own and was never slashed;
	 * nothing is trusted yet: every caller cleans it (sanitize_key() or sanitize_text_field()) before its rule.
	 *
	 * @param string $name Parameter name.
	 * @return string|null
	 */
	private static function raw( $name ) {
		$value = filter_input( INPUT_GET, $name, FILTER_UNSAFE_RAW );
		return is_string( $value ) ? $value : null;
	}


	/**
	 * A value cleaned to a key that must be one of the allowed values.
	 *
	 * @param string|null $value    The value (sanitize_key()), or null when absent.
	 * @param string[]    $allowed  Allowed values.
	 * @param string      $fallback Returned when absent or not allowed.
	 * @return string
	 */
	private static function choice( $value, array $allowed, $fallback ) {
		return null !== $value && in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * A plain-text value as a list: split at commas, each item cleaned to a slug-like key, empty ones dropped,
	 * duplicates dropped, at most $max items.
	 *
	 * @param string|null $text The value (sanitize_text_field()), or null when absent.
	 * @param int         $max  Most items kept.
	 * @return string[]
	 */
	private static function items( $text, $max ) {
		if ( null === $text ) {
			return array();
		}
		$out = array();
		foreach ( explode( ',', $text ) as $item ) {
			$item = sanitize_title( trim( $item ) );
			if ( '' !== $item ) {
				$out[] = $item;
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * A plain-text value as a finite number within bounds, or null when absent or not a number.
	 *
	 * @param string|null $text The value (sanitize_text_field()), or null when absent.
	 * @param float       $min  Least value.
	 * @param float       $max  Greatest value.
	 * @return float|null
	 */
	private static function number( $text, $min, $max ) {
		if ( null === $text ) {
			return null;
		}
		$text = trim( $text );
		if ( '' === $text || ! is_numeric( $text ) || ! is_finite( (float) $text ) ) {
			return null;
		}
		return max( (float) $min, min( (float) $max, (float) $text ) );
	}

	/**
	 * Shortcode attributes, which authors write: only the allowed names are kept, each a plain text value
	 * cleaned and cut to its length; anything else is dropped.
	 *
	 * @param mixed             $atts    The attributes as WordPress parsed them (an array, or '' when there are none).
	 * @param array<string,int> $allowed Allowed name => longest value kept.
	 * @return array<string,string>
	 */
	public static function attributes( $atts, array $allowed ) {
		$atts = is_array( $atts ) ? $atts : array();
		$out  = array();
		foreach ( $allowed as $name => $max ) {
			if ( ! isset( $atts[ $name ] ) || ! is_scalar( $atts[ $name ] ) ) {
				continue;
			}
			$value        = trim( sanitize_text_field( (string) $atts[ $name ] ) );
			$out[ $name ] = mb_substr( $value, 0, (int) $max );
		}
		return $out;
	}

	/**
	 * A request header as plain text (sanitize_text_field(), at most $max bytes), '' when the request has none. Read,
	 * never kept by this class.
	 *
	 * @param string $name The header, such as Referer or Sec-Fetch-Site.
	 * @param int    $max  The longest value kept.
	 * @return string
	 */
	public static function header( $name, $max = 2048 ) {
		$key   = 'HTTP_' . strtoupper( str_replace( '-', '_', (string) $name ) );
		$value = isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
		return substr( $value, 0, max( 0, (int) $max ) );
	}

	/**
	 * The request's method in capitals (GET, POST), '' when unknown.
	 *
	 * @return string
	 */
	public static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	}

	/**
	 * The length of the request's body as the client declared it (Content-Length), a whole number; 0 when absent.
	 *
	 * @return int
	 */
	public static function content_length() {
		return isset( $_SERVER['CONTENT_LENGTH'] ) && is_scalar( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
	}

	/**
	 * Whether this is a GET request (a page view, not a form being saved).
	 *
	 * @return bool
	 */
	public static function is_get() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
	}
}
