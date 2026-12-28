<?php
/**
 * File: includes/Core/Index/Hash.php
 * Version: 0.1.11
 * Description: The pieces every source's fields-hash query is built from: SHA2, never MD5
 *              (MySQL 26.10 removed it); a one-to-many part as the sum of 64-bit row hashes (exact, independent of
 *              order, no GROUP_CONCAT cut); a hash as 16 hex characters. Each source writes one query per batch or
 *              range with these, the same for the indexer and the daily check. VERSION is part of the document
 *              schema: changing what a hash covers is a rebuild. counted() is a source's COUNT that throws when the
 *              database did not answer (never a total of 0, which would make an empty index live).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

/**
 * Fields-hash SQL helpers.
 */
final class Hash {

	const VERSION = 1;

	/**
	 * The code of the exception thrown when the database did not answer, so Sources::database_error() tells it from
	 * another plugin's plain RuntimeException.
	 */
	const NO_ANSWER = 7210;

	/**
	 * The order-independent sum of one SQL expression's row hashes, for a correlated subquery.
	 *
	 * @param string $expr SQL expression (columns and constants only).
	 * @return string
	 */
	public static function sum( $expr ) {
		return 'SUM(CAST(CONV(LEFT(SHA2(' . $expr . ', 256), 16), 16, 10) AS UNSIGNED))';
	}

	/**
	 * The final hash of the parts of one row, as a column `h`.
	 *
	 * @param string[] $parts SQL expressions.
	 * @return string
	 */
	public static function row( array $parts ) {
		return "LEFT(SHA2(CONCAT_WS('|', " . (int) self::VERSION . ', ' . implode( ', ', $parts ) . '), 256), 16) AS h';
	}

	/**
	 * An ID condition: the range, and only these IDs when given (integers only, so safe in SQL).
	 *
	 * @param string $column Column.
	 * @param int    $lo     First ID.
	 * @param int    $hi     First ID after the range.
	 * @param int[]  $ids    Only these, or all of the range.
	 * @return string
	 */
	public static function ids( $column, $lo, $hi, array $ids = array() ) {
		$sql = $column . ' >= ' . (int) $lo . ' AND ' . $column . ' < ' . (int) $hi;
		if ( $ids ) {
			$sql .= ' AND ' . $column . ' IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
		}
		return $sql;
	}

	/**
	 * A hash query's answer as [ id => hash ]. The source runs its own query, one $wpdb->prepare() with its
	 * placeholders, and passes the rows here at once, before any other query, so a failed read is seen.
	 *
	 * @param mixed $rows What $wpdb->get_results() gave with ARRAY_N for a source's hash query, whose rows are ( ID, h ).
	 * @return array<int,string>
	 * @throws \RuntimeException When the database did not answer (never read as "nothing indexable").
	 */
	public static function hashes( $rows ) {
		$out = array();
		foreach ( self::rows( $rows ) as $row ) {
			$out[ (int) $row[0] ] = (string) $row[1];
		}
		return $out;
	}

	/**
	 * An ID query's answer as a list of IDs, read as hashes() reads its rows.
	 *
	 * @param mixed $rows What $wpdb->get_results() gave with ARRAY_N for a source's ID query, one ID per row.
	 * @return int[]
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function id_list( $rows ) {
		$ids = array();
		foreach ( self::rows( $rows ) as $row ) {
			$ids[] = (int) $row[0];
		}
		return $ids;
	}

	/**
	 * The rows of a source's query, each a list of its columns, once the database is known to have answered.
	 *
	 * @param mixed $rows What $wpdb->get_results() gave with ARRAY_N.
	 * @return array<int,array<int,mixed>>
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function rows( $rows ) {
		self::check();
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A MAX query's answer as a number: 0 for an empty table (NULL with no error), an exception when the database did
	 * not answer (a failed read must never end the daily check's chain as if the store had no higher ID).
	 *
	 * @param mixed $answer What $wpdb->get_var() gave.
	 * @return int
	 * @throws \RuntimeException When $wpdb reports an error.
	 */
	public static function highest( $answer ) {
		self::check();
		return null === $answer ? 0 : max( 0, (int) $answer );
	}

	/**
	 * A COUNT query's answer as a number, or an exception when the database did not answer (wpdb then gives null and
	 * sets last_error): a failed count must never read as 0.
	 *
	 * @param mixed $answer What $wpdb->get_var() gave.
	 * @return int
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function counted( $answer ) {
		self::check();
		if ( ! is_numeric( $answer ) ) {
			throw self::no_answer();
		}
		return max( 0, (int) $answer );
	}

	/**
	 * The exception for a database that did not answer, with its code NO_ANSWER.
	 *
	 * @return \RuntimeException
	 */
	public static function no_answer() {
		return new \RuntimeException( 'Gorilla Search: the database did not answer an index query.', self::NO_ANSWER );
	}

	/**
	 * Throws when the last query failed: a lock timeout or a lost connection must stop a batch, or it would delete
	 * the documents it could not read.
	 *
	 * @throws \RuntimeException When $wpdb reports an error.
	 */
	private static function check() {
		global $wpdb;
		if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
			throw self::no_answer();
		}
	}
}
