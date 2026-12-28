<?php
/**
 * File: includes/Core/Index/Cap.php
 * Version: 0.1.9
 * Description: The plan's cap on published items: a hosted
 *              connection whose limits carry items_cap (the free plan sends 1,000; absent or 0 is no cap on any plan,
 *              since the plugin obeys only a cap the service states; never above ControlPlane::ITEMS_CAP_MAX) indexes at
 *              most that many content items, the newest kept and the oldest left out, and never stops. apply() is
 *              Sources::all()'s one step for a plan: the content source wrapped in Capped, so the first index, every
 *              update and the daily check all see the same newest items (the daily check never counts the items left
 *              out as missing, and removes from the index an item a newer one pushed out). On the free plan the
 *              service makes no products collection, so a Pro install on a free key indexes and searches content
 *              only (Plugin::products() asks free_plan()). newest() is the one query that picks the newest items: the
 *              same rule as Content (published, no password, the chosen post types), newest by GMT publish time
 *              (post_date_gmt, the documents' date: Content::stamp()), then by ID; newest_content() gives their IDs.
 *              A batch reads no list: edge() is the few rows at the cap's edge (the oldest within it and the first
 *              past it) and dated() the batch's own items with their times, two small queries (0.1.4). newest(), edge()
 *              and the tail of a site below its cap read through ordered(), the cap's one ordered query, written in
 *              place in $wpdb->prepare() as the index's other queries are (dated() is the other). The
 *              connection is read as stored (its limits are not encrypted), so nothing is decrypted for it.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;

defined( 'ABSPATH' ) || exit;

/**
 * The plan's items cap.
 */
final class Cap {

	/** The plan id of the free plan (/v1/plans). */
	const FREE_PLAN = 'free';

	/**
	 * The free plan's cap as the service states it (the free plan sends items_cap 1,000), for the words
	 * that describe the plan only: the cap obeyed is always the one the service sends (of()).
	 */
	const FREE_ITEMS = 1000;

	/**
	 * A connection's items_cap as the service states it: a whole number above 0, at most ControlPlane::ITEMS_CAP_MAX
	 * (also for a value stored by another path), or 0 for none. Nothing is assumed for a plan that states none, the
	 * free plan included: the service enforces its own cap.
	 *
	 * @param array|null $connection A connection (stored or from an answer).
	 * @return int
	 */
	public static function of( $connection ) {
		if ( ! is_array( $connection ) ) {
			return 0;
		}
		return isset( $connection['limits']['items_cap'] ) && is_int( $connection['limits']['items_cap'] ) ? min( ControlPlane::ITEMS_CAP_MAX, max( 0, $connection['limits']['items_cap'] ) ) : 0;
	}

	/**
	 * Whether a connection is on the free plan.
	 *
	 * @param array|null $connection A connection (stored or from an answer).
	 * @return bool
	 */
	public static function free( $connection ) {
		return is_array( $connection ) && isset( $connection['limits']['plan'] ) && is_scalar( $connection['limits']['plan'] ) && self::FREE_PLAN === (string) $connection['limits']['plan'];
	}

	/**
	 * The stored hosted connection's limits, read from the row as stored; none for an own server, nothing stored, or a
	 * copy of the site (it writes nothing to the index).
	 *
	 * @return array
	 */
	private static function limits() {
		$stored = get_option( Connection::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['source'], $stored['limits'] ) || 'hosted' !== $stored['source'] || ! is_array( $stored['limits'] ) || Connection::site_moved( $stored ) ) {
			return array();
		}
		return $stored['limits'];
	}

	/**
	 * The stored connection's cap on published items, 0 for none.
	 *
	 * @return int
	 */
	public static function items() {
		return self::of( array( 'limits' => self::limits() ) );
	}

	/**
	 * Whether the stored connection is on the free plan.
	 *
	 * @return bool
	 */
	public static function free_plan() {
		return self::free( array( 'limits' => self::limits() ) );
	}

	/**
	 * Whether the stored connection's plan can be read now: a hosted connection, not a copy of the site, whose limits
	 * name a plan. A caller that would act on "not free" asks this first (Indexer::drop_now()).
	 *
	 * @return bool
	 */
	public static function plan_known() {
		$limits = self::limits();
		return isset( $limits['plan'] ) && is_scalar( $limits['plan'] ) && '' !== (string) $limits['plan'];
	}

	/**
	 * The sources a plan indexes, after its cap: on the free plan content only; with a cap, content kept to the newest
	 * items. Sources::all() asks this for a hosted connection only.
	 *
	 * @param array<string,Source> $sources The sources the plan allows.
	 * @return array<string,Source>
	 */
	public static function apply( array $sources ) {
		if ( self::free_plan() ) {
			// The service refuses a free store's products collection: the free plan searches content only.
			$sources = array_intersect_key( $sources, array( 'content' => true ) );
		}
		$cap = self::items();
		if ( $cap > 0 && isset( $sources['content'] ) && ! $sources['content'] instanceof Capped ) {
			$sources['content'] = new Capped( $sources['content'], $cap );
		}
		return $sources;
	}

	/**
	 * The IDs of the newest $cap content items that Content indexes (published, no password, the chosen post types),
	 * newest first.
	 *
	 * @param int $cap How many.
	 * @return int[]
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function newest_content( $cap ) {
		return array_keys( self::newest( $cap ) );
	}

	/**
	 * The newest $cap content items that Content indexes with their GMT publish times, newest first by that time (the
	 * documents' date), then by ID: [ ID => post_date_gmt ]. One prepared query; an empty list when no type is chosen.
	 *
	 * @param int $cap How many.
	 * @return array<int,string>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function newest( $cap ) {
		return (int) $cap < 1 ? array() : self::ordered( (int) $cap, 0 );
	}

	/**
	 * The rows at the cap's edge, in newest() order: from the $count-th last item within $cap to the first item past
	 * it, at most $count + 1 rows ([ ID => post_date_gmt ]). The query skips the rows before them (OFFSET), so PHP
	 * gets a handful of rows whatever the cap.
	 *
	 * @param int $cap   The cap.
	 * @param int $count How many of the oldest items within the cap (at least 1).
	 * @return array<int,string>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function edge( $cap, $count ) {
		$cap   = (int) $cap;
		$count = max( 1, min( $cap, (int) $count ) );
		return $cap < 1 ? array() : self::ordered( $count + 1, $cap - $count );
	}

	/**
	 * $limit content items that Content indexes in newest() order, after skipping the $offset newest:
	 * [ ID => post_date_gmt ]. The one ordered query of the cap (newest(), edge(), and the tail of a site below its
	 * cap, Capped::edge()); an empty list when no type is chosen.
	 *
	 * @param int $limit  How many (at least 1).
	 * @param int $offset How many of the newest to skip.
	 * @return array<int,string>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function ordered( $limit, $offset ) {
		global $wpdb;
		$types = Content::post_types();
		if ( ! $types ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not WP_Query: it runs other plugins' parse_query and pre_get_posts even with suppress_filters (a language or membership plugin narrows it), so the cap would differ from the items the index's own queries read; no cache: the cap follows the posts as they are now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_date_gmt FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND post_password = '' ORDER BY post_date_gmt DESC, ID DESC LIMIT %d OFFSET %d",
				array_merge( array( $wpdb->posts ), $types, array( max( 1, (int) $limit ), max( 0, (int) $offset ) ) )
			),
			ARRAY_N
		);
		return Hash::hashes( $rows );
	}

	/**
	 * Which of $ids are content items Content indexes (published, no password, the chosen post types), with their GMT
	 * publish times: [ ID => post_date_gmt ]. One prepared query by ID, no order.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,string>
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function dated( array $ids ) {
		global $wpdb;
		$types = Content::post_types();
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $types || ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not get_posts(): it runs other plugins' query filters, and its post objects would be loaded in full to read one column; no cache: a batch reads its items as they are now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_date_gmt FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND post_password = ''",
				array_merge( array( $wpdb->posts ), $ids, $types )
			),
			ARRAY_N
		);
		return Hash::hashes( $rows );
	}
}
