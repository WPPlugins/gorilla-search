<?php
/**
 * File: includes/Core/Index/Source.php
 * Version: 0.1.1
 * Description: What the index asks of a kind of content: its collection's
 *              name and schema, its documents built now, and the SQL-side fields hash of some IDs or of
 *              a range of them. The core's Content and the WooCommerce part's Products implement it; nothing else in
 *              the index knows what a post or a product is.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

/**
 * A source of documents.
 */
interface Source {

	/**
	 * The source's name, which is also its collection's name after the prefix: 'products' or 'content'.
	 *
	 * @return string
	 */
	public function name();

	/**
	 * The Typesense fields of the source's collection.
	 *
	 * @return array[]
	 */
	public function schema();

	/**
	 * The documents of some IDs, built now: every ID asked for is answered, null meaning "not indexable: delete it".
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,array|null>
	 */
	public function documents( array $ids );

	/**
	 * The fields hash of the indexable ones among some IDs, from one SQL query.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,string>
	 */
	public function hashes( array $ids );

	/**
	 * The fields hash of every indexable ID in [ $lo, $hi ).
	 *
	 * @param int $lo First ID.
	 * @param int $hi First ID after the range.
	 * @return array<int,string>
	 */
	public function range( $lo, $hi );

	/**
	 * Up to $limit indexable IDs above $after, in ascending order (the rebuild's next batch).
	 *
	 * @param int $after Last ID done.
	 * @param int $limit How many.
	 * @return int[]
	 */
	public function next_ids( $after, $limit );

	/**
	 * The highest ID the source could hold (the repair's last range).
	 *
	 * @return int
	 */
	public function max_id();
}
