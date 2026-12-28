<?php
/**
 * File: includes/Core/Index/Content.php
 * Version: 0.1.15
 * Description: The core's source: posts, pages and the public custom post
 *              types chosen on the Search tab, published and without a password, into <prefix>content. The
 *              same filter fields as products (listed, in_stock, visibility), so the browser's one scoped key works
 *              on both. Products belong to the WooCommerce part, attachments to nobody. A document holds a post's
 *              text only while "Search inside the text of posts and pages" is on (indexes_text(); off by default):
 *              a key a page prints can ask the collection whether a text starts with given letters, so a text that
 *              is not there is the only one it cannot rebuild. count() gives the rebuild's
 *              total in one COUNT query; a COUNT the database did not answer throws instead of a total of 0, which
 *              would ask the service to make an empty index live. Every statement is one prepare(). stamp() is
 *              the one rule for a document's date (the post's GMT publish time), which a plan's cap deletes by
 *              (Capped::cut_off()).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\Upgrade;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Posts, pages and custom post types.
 */
final class Content implements Countable_Source {

	/** Characters of text kept per document: enough to find a page by what it says, small enough to stay fast. */
	const TEXT_LENGTH = 5000;

	/**
	 * The documents' version beside the schema (Indexer::version()): raised when what a document holds changes, so
	 * an update from an older document rebuilds the content index once. 2: the excerpt comes only from a manual
	 * excerpt. 3: the text is held only where its search is switched on (indexes_text()).
	 */
	const DOCUMENT_VERSION = 3;

	/**
	 * When the text stopped being indexed while a content index may still hold it (Unix time), until an index built
	 * since then is live (text_leaving()). State, not a setting; not autoloaded.
	 */
	const TEXT_LEAVING = 'gorilla_search_text_leaving';

	/**
	 * The source's name.
	 *
	 * @return string
	 */
	public function name() {
		return 'content';
	}

	/**
	 * The collection's fields.
	 *
	 * @return array[]
	 */
	public function schema() {
		return array(
			array(
				'name' => 'wp_id',
				'type' => 'int64',
			),
			array(
				'name'  => 'post_type',
				'type'  => 'string',
				'facet' => true,
			),
			array(
				'name' => 'title',
				'type' => 'string',
			),
			array(
				'name'     => 'excerpt',
				'type'     => 'string',
				'optional' => true,
			),
			array(
				'name'     => 'content',
				'type'     => 'string',
				'optional' => true,
			),
			array(
				'name'     => 'category_ids',
				'type'     => 'int64[]',
				'facet'    => true,
				'optional' => true,
			),
			array(
				'name'     => 'tag_ids',
				'type'     => 'int64[]',
				'facet'    => true,
				'optional' => true,
			),
			array(
				'name' => 'date',
				'type' => 'int64',
			),
			array(
				'name'  => 'modified',
				'type'  => 'int64',
				'index' => false,
			),
			array(
				'name'     => 'url',
				'type'     => 'string',
				'index'    => false,
				'optional' => true,
			),
			array(
				'name'     => 'image',
				'type'     => 'string',
				'index'    => false,
				'optional' => true,
			),
			array(
				'name'  => 'listed',
				'type'  => 'bool',
				'facet' => true,
			),
			array(
				'name'  => 'in_stock',
				'type'  => 'bool',
				'facet' => true,
			),
			array(
				'name'  => 'visibility',
				'type'  => 'string',
				'facet' => true,
			),
			array(
				'name'     => 'fields_hash',
				'type'     => 'string',
				'index'    => false,
				'optional' => true,
			),
		);
	}

	/**
	 * A document's date: the post's GMT publish time (post_date_gmt) as a Unix time. The one rule, so a plan's cap
	 * deletes by the same number the index holds (Capped::cut_off()).
	 *
	 * @param string $gmt post_date_gmt.
	 * @return int
	 */
	public static function stamp( $gmt ) {
		return (int) strtotime( (string) $gmt . ' UTC' );
	}

	/**
	 * The post types this source indexes: the chosen public ones, never products or attachments.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$chosen = (array) Settings::get( 'post_types' );
		$public = Settings::searchable_post_types();
		return array_values( array_diff( array_intersect( $chosen, $public ), array( 'product', 'product_variation', 'attachment' ) ) );
	}

	/**
	 * Documents, the hash computed before the posts are read (a change in between is seen by the next check).
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,array|null>
	 */
	public function documents( array $ids ) {
		$ids    = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$out    = array_fill_keys( $ids, null );
		$hashes = $this->hashes( $ids );
		if ( ! $hashes ) {
			return $out;
		}
		_prime_post_caches( array_keys( $hashes ), true, true );
		// The switch read once for the batch.
		$with_text = self::indexes_text();
		foreach ( $hashes as $id => $hash ) {
			$post = get_post( $id );
			if ( $post ) {
				$out[ $id ] = $this->document( $post, $hash, $with_text );
			}
		}
		return $out;
	}

	/**
	 * Whether the text of posts and pages is indexed and searched: the Settings tab's switch, off unless it is
	 * switched on, or on an updated site until the upgrade step decides (Upgrade::text_kept_meanwhile()). While
	 * it is off no document holds any text, so nothing a key could ask of the collection (a
	 * query, a filter, a sort, a highlight) can find or rebuild it.
	 *
	 * @return bool
	 */
	public static function indexes_text() {
		return (bool) Settings::get( 'body_text' ) || Upgrade::text_kept_meanwhile();
	}

	/**
	 * Notes that the text stopped being indexed while a content index may hold it (the switch went off, or an update
	 * left it off): until an index built since then serves searches, the text is still there (text_leaving()).
	 */
	public static function text_leaves() {
		update_option( self::TEXT_LEAVING, time(), false );
	}

	/**
	 * Forgets that note (the switch went on again, or the index without the text is live).
	 */
	public static function text_left() {
		delete_option( self::TEXT_LEAVING );
	}

	/**
	 * Since when the text of posts is switched off while the index that serves searches still holds it (Unix time),
	 * or 0 when that is not so: the switch is on, nothing was noted, the site has no content index, or a content index
	 * started since the note is complete and no rebuild is owed. The Settings row and Status say it; nothing else
	 * reads it (an admin view's read of the index state, never a visitor's).
	 *
	 * @return int
	 */
	public static function text_leaving() {
		if ( self::indexes_text() ) {
			return 0;
		}
		$since = (int) get_option( self::TEXT_LEAVING, 0 );
		if ( $since <= 0 ) {
			return 0;
		}
		$all = Indexer::state( true );
		if ( self::text_gone( isset( $all['content'] ) ? $all['content'] : null, $since ) ) {
			self::text_left();
			return 0;
		}
		return $since;
	}

	/**
	 * The index state was saved (update_option_gorilla_search_index): once a content index started since the note
	 * is complete, the note goes then, not only when a screen next reads it.
	 *
	 * @param mixed $old   The state before.
	 * @param mixed $value The state now.
	 */
	public static function text_built( $old, $value ) {
		$since = (int) get_option( self::TEXT_LEAVING, 0 );
		if ( $since > 0 && is_array( $value ) && self::text_gone( isset( $value['content'] ) && is_array( $value['content'] ) ? $value['content'] : null, $since ) ) {
			self::text_left();
		}
	}

	/**
	 * Whether no rebuild can take the text out now: no content type is searched, no usable connection (none, or a
	 * stopped one), or no background work.
	 *
	 * @return bool
	 */
	public static function text_rebuild_blocked() {
		return array() === self::post_types() || null === Connection::get() || ! Plugin::background();
	}

	/**
	 * Whether the content index no longer holds the text noted as leaving at $since: there is none, or one started
	 * since then is complete and no rebuild is owed.
	 *
	 * @param array|null $state The content index's state.
	 * @param int        $since When the note was made.
	 * @return bool
	 */
	private static function text_gone( $state, $since ) {
		return null === $state || ( isset( $state['status'], $state['started'] ) && 'done' === $state['status'] && empty( $state['rebuild_wanted'] ) && (int) $state['started'] >= $since );
	}

	/**
	 * One post as a document.
	 *
	 * @param \WP_Post  $post      Post.
	 * @param string    $hash      Its fields hash.
	 * @param bool|null $with_text Whether the document holds the post's text (null: as the switch says now).
	 * @return array
	 */
	private function document( $post, $hash, $with_text = null ) {
		// The text only where its search is switched on; otherwise the field is sent empty, which also clears
		// the text an earlier document of the post held.
		$text = '';
		if ( null === $with_text ? self::indexes_text() : $with_text ) {
			$text = mb_substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ) ), 0, self::TEXT_LENGTH );
		}
		// Only a manual excerpt, which is written to be shown: one made from the text could carry what a membership
		// plugin hides.
		$excerpt = wp_strip_all_tags( (string) $post->post_excerpt );
		$image   = has_post_thumbnail( $post ) ? (string) get_the_post_thumbnail_url( $post, 'medium' ) : '';
		return array(
			'id'           => (string) $post->ID,
			'wp_id'        => (int) $post->ID,
			'post_type'    => (string) $post->post_type,
			'title'        => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'excerpt'      => $excerpt,
			'content'      => $text,
			'category_ids' => self::term_ids( $post->ID, 'category' ),
			'tag_ids'      => self::term_ids( $post->ID, 'post_tag' ),
			'date'         => self::stamp( $post->post_date_gmt ),
			'modified'     => (int) strtotime( $post->post_modified_gmt . ' UTC' ),
			'url'          => (string) get_permalink( $post ),
			'image'        => $image,
			'listed'       => true,
			'in_stock'     => true,
			'visibility'   => 'visible',
			'fields_hash'  => (string) $hash,
		);
	}

	/**
	 * The term IDs of a post in a taxonomy.
	 *
	 * @param int    $id       Post ID.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	private static function term_ids( $id, $taxonomy ) {
		$terms = get_the_terms( $id, $taxonomy );
		return is_array( $terms ) ? array_values( array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) ) : array();
	}

	/**
	 * Hashes of the indexable ones among some IDs.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string>
	 */
	public function hashes( array $ids ) {
		$ids = array_map( 'intval', $ids );
		return $ids ? $this->query( min( $ids ), max( $ids ) + 1, $ids ) : array();
	}

	/**
	 * Hashes of every indexable ID in [ $lo, $hi ).
	 *
	 * @param int $lo First ID.
	 * @param int $hi First ID after.
	 * @return array<int,string>
	 */
	public function range( $lo, $hi ) {
		return $this->query( $lo, $hi );
	}

	/**
	 * The next indexable IDs: published and without a password, of the chosen post types.
	 *
	 * @param int $after Last ID done.
	 * @param int $limit How many.
	 * @return int[]
	 */
	public function next_ids( $after, $limit ) {
		global $wpdb;
		$types = self::post_types();
		if ( ! $types ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not WP_Query: it runs other plugins' parse_query and pre_get_posts even with suppress_filters (a language or membership plugin narrows it), so its IDs would differ from the hash query's, and it has no "IDs after"; no cache: the index reads the posts as they are now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND post_password = '' AND ID > %d ORDER BY ID LIMIT %d",
				array_merge( array( $wpdb->posts ), $types, array( (int) $after, max( 1, (int) $limit ) ) )
			),
			ARRAY_N
		);
		return Hash::id_list( $rows );
	}

	/**
	 * The highest ID of the indexed post types (any status: a range must reach every ID the source could hold).
	 *
	 * @return int
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function max_id() {
		global $wpdb;
		$types = self::post_types();
		if ( ! $types ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not WP_Query: it runs other plugins' parse_query and pre_get_posts even with suppress_filters (a language or membership plugin narrows it), so its IDs would differ from the hash query's; no cache: the repair's last range must reach the IDs the database holds now.
		$highest = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(ID) FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')',
				array_merge( array( $wpdb->posts ), $types )
			)
		);
		return Hash::highest( $highest );
	}

	/**
	 * How many posts of the chosen types are indexable now (the rebuild's total).
	 *
	 * @return int
	 */
	public function count() {
		global $wpdb;
		$types = self::post_types();
		if ( ! $types ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not WP_Query: it runs other plugins' parse_query and pre_get_posts even with suppress_filters (a language or membership plugin narrows it), so its IDs would differ from the hash query's, and wp_count_posts() counts protected posts; no cache: the rebuild's total must count the posts as they are now.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND post_password = ''",
				array_merge( array( $wpdb->posts ), $types )
			)
		);
		return Hash::counted( $count );
	}

	/**
	 * The fields hashes of the indexable posts in [ $lo, $hi ), only those listed when given: the post row (with a
	 * hash of its content), its terms and its featured image, as Hash::sum() and Hash::row() build them, led by
	 * Hash::VERSION and by whether the documents hold the text (indexes_text()), so a change of that switch makes
	 * every document stale for the daily check.
	 *
	 * @param int   $lo  First ID.
	 * @param int   $hi  First ID after.
	 * @param int[] $ids Only these, or every ID of the range.
	 * @return array<int,string>
	 */
	private function query( $lo, $hi, array $ids = array() ) {
		global $wpdb;
		$types = self::post_types();
		if ( ! $types ) {
			return array();
		}
		// A range alone is "1 = 1 OR p.ID IN (0)", which MySQL reduces to true.
		$all = array() === $ids ? 1 : 0;
		$ids = array() === $ids ? array( 0 ) : array_map( 'intval', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- no WordPress function hashes rows in the database (in PHP it would load every post in full); no cache: the hashes must be read from the posts as they are now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, LEFT(SHA2(CONCAT_WS('|', %d, %d, p.post_type, p.post_modified_gmt, p.post_date_gmt, p.post_title, p.post_name, p.post_excerpt, p.menu_order, SHA2(p.post_content, 256),"
				. ' COALESCE(( SELECT SUM(CAST(CONV(LEFT(SHA2(tr.term_taxonomy_id, 256), 16), 16, 10) AS UNSIGNED)) FROM %i tr WHERE tr.object_id = p.ID ), \'~\'),'
				. " COALESCE(( SELECT MAX(pm.meta_value) FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id' ), '~')), 256), 16) AS h"
				. ' FROM %i p WHERE p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND p.post_status = 'publish' AND p.post_password = ''"
				. ' AND p.ID >= %d AND p.ID < %d AND ( %d = 1 OR p.ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )',
				array_merge(
					array( Hash::VERSION, self::indexes_text() ? 1 : 0, $wpdb->term_relationships, $wpdb->postmeta, $wpdb->posts ),
					$types,
					array( (int) $lo, (int) $hi, $all ),
					$ids
				)
			),
			ARRAY_N
		);
		return Hash::hashes( $rows );
	}
}
