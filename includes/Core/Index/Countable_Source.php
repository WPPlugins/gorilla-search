<?php
/**
 * File: includes/Core/Index/Countable_Source.php
 * Version: 0.1.2
 * Description: A source that can say how many documents a rebuild started now would index: the
 *              total behind Status's "N of M". Optional: Indexer::start() asks only a source that implements this
 *              interface, so a source registered through gorilla_search_index_sources with Source alone (or with an
 *              unrelated count() of its own) still loads and indexes, without a total. The core's Content and the
 *              WooCommerce part's Products implement it.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

/**
 * A source that counts what it would index.
 */
interface Countable_Source extends Source {

	/**
	 * How many documents a rebuild started now would index: one COUNT query over the rows next_ids() reads.
	 *
	 * @return int
	 */
	public function count();
}
