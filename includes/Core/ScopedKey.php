<?php
/**
 * File: includes/Core/ScopedKey.php
 * Version: 0.1.15
 * Description: The key the shopper's browser gets: a Typesense scoped search key made from the search-only key,
 *              with the store's rules embedded so the browser cannot remove them (only listed documents: published,
 *              no password, visible in search; in stock unless the store shows out-of-stock ones; internal fields
 *              never returned; at most 250 hits; no curation). A key hides fields from an answer, it cannot stop a
 *              search from matching them, and a key once printed works until the search key changes: what must stay
 *              unread is kept out of the index itself (the text of posts, unless the owner switches its search on).
 *              It is made here with Typesense's own algorithm, needs no request,
 *              and has no expiry, so cached pages keep working; it is made again whenever those settings change. It is
 *              stored only over the connection it was made from (compare and swap): a handover meanwhile is never
 *              written over. A refresh also reads the products collection's attribute fields when they are not known
 *              for the node (Core\Search\Fields), remembers the host the store's attachments come from, and a new key
 *              empties the page caches.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Search\Fields;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Scoped search keys.
 */
final class ScopedKey {

	/**
	 * While true, the settings hook makes no key (a connect resetting the index; hold(), release()).
	 *
	 * @var bool
	 */
	private static $held = false;

	/**
	 * Fields the browser never receives. Leaving a field out of an answer does not keep it secret: a key can still ask
	 * whether it matches. So the text of posts (content) is indexed only where its search is switched on
	 * (Index\Content::indexes_text()); switched off, it leaves the index once the rebuild made after the switch is
	 * live (Index\Content::text_leaving()), not at once. Every key still names content here, in both cases, and that
	 * is meant: while the switch is on the text is searched and must never come back; while it is off the field is
	 * empty in every document indexed since.
	 */
	const INTERNAL_FIELDS = array( 'stock_quantity', 'total_sales', 'popularity', 'menu_order', 'modified', 'wp_id', 'fields_hash', 'content' );

	/**
	 * A scoped key: base64( base64( HMAC-SHA256( search key, parameters ) ) . key prefix . parameters ).
	 *
	 * @param string $search_key The search-only key.
	 * @param array  $embedded   Parameters to embed.
	 * @return string
	 */
	public static function make( $search_key, array $embedded ) {
		$params = (string) wp_json_encode( $embedded );
		$digest = base64_encode( hash_hmac( 'sha256', $params, (string) $search_key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Typesense's scoped key format.
		return base64_encode( $digest . substr( (string) $search_key, 0, 4 ) . $params ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Typesense's scoped key format.
	}

	/**
	 * The rules embedded for the store's settings.
	 *
	 * @param array $settings Settings::get().
	 * @return array
	 */
	public static function embedded_for( array $settings ) {
		// Both collections carry listed and in_stock (content is always in stock), so one key works on both.
		$filter = 'listed:=true';
		if ( self::hides_out_of_stock( $settings ) ) {
			$filter .= ' && in_stock:=true';
		}
		$internal = self::INTERNAL_FIELDS;
		return array(
			'filter_by'            => $filter,
			'exclude_fields'       => implode( ',', $internal ),
			// Snippets only of the title: no part of another field comes back as a highlight.
			'highlight_fields'     => 'title',
			'limit_hits'           => 250,
			// Typesense applies the embedded filter_by to curated and pinned hits only with this (measured on Typesense
			// 30.2): without it, pinned_hits=<id>:1 returns a document the filter excludes.
			'filter_curated_hits'  => true,
			// A key made for one collection stays useless on the other. Both come from the same search key, and what keeps
			// the products key off the posts is that they lack the product fields it searches. Typesense refuses such a
			// search, unless the request says validate_field_names=false: it then leaves out the missing field and
			// answers. A value in the key wins over the request's (measured on Typesense 30.2). True is Typesense's own
			// default, so no search of the plugin changes.
			'validate_field_names' => true,
		) + Search::NO_CURATION;
	}

	/**
	 * Whether search leaves out-of-stock products out: the Search tab says so or WooCommerce hides them. The one
	 * rule for the key and the results page's filters.
	 *
	 * @param array $settings Settings::get().
	 * @return bool
	 */
	public static function hides_out_of_stock( array $settings ) {
		return empty( $settings['show_out_of_stock'] ) || 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );
	}

	/** The results page's search time limit in milliseconds. */
	const PAGE_CUTOFF_MS = 1500;

	/**
	 * The key the results page searches with: the browser's rules without its hit limit, since the shop pages
	 * through every result. Made from the search key on each call: an HMAC, no request.
	 *
	 * @param array $connection A connection with its search key.
	 * @return string
	 */
	public static function for_page( array $connection ) {
		$embedded = self::embedded_for( Settings::get() );
		unset( $embedded['limit_hits'] );
		// A time limit below the request's own 2 s: what one query may cost the node is bounded (the
		// worst query measured on 100,000 products: 77 ms). A cut-off answer is WordPress's (Search::send()), since
		// what was found by then may be nothing of what exists; it is no node fault and opens no breaker.
		$embedded['search_cutoff_ms'] = self::PAGE_CUTOFF_MS;
		return self::make( isset( $connection['search_key'] ) ? (string) $connection['search_key'] : '', $embedded );
	}

	/**
	 * The settings hook (update_option_gorilla_search, add_option_gorilla_search, WooCommerce's out-of-stock option).
	 * A change of "Search inside the text of posts and pages" also builds the content index again at once, so the
	 * text leaves the index (or enters it) without waiting for the daily check. PageCache empties the page caches,
	 * whose pages carry a content key made for the other choice.
	 *
	 * @param mixed $old The settings before the save (an update), the option's name (a row added anew), else whatever
	 *                   the hook gives.
	 */
	public static function on_settings_saved( $old = null ) {
		// A row added anew held nothing before: the text was off.
		$was = is_array( $old ) ? ! empty( $old['body_text'] ) : ( Settings::OPTION === $old ? false : null );
		$now = (bool) Settings::get( 'body_text' );
		// Not when the upgrade step writes down that an earlier version searched the text: the index holds it already.
		if ( null !== $was && $now !== $was && ! Settings::previous_write() ) {
			self::rebuild_content( $now );
		}
		if ( self::$held ) {
			return;
		}
		self::refresh();
	}

	/**
	 * The text of posts was switched on or off: a content index that exists owes a rebuild. It is marked as wanted
	 * first, so it comes even when nothing can be queued or sent now (no usable connection, no Action Scheduler):
	 * the recovery starts it forced once it can, and a start that succeeds writes a state without the mark. Then it is
	 * queued at once where that is possible. Search goes on with the present index until the new one is complete;
	 * switched off, the text is still in the present index until then (Content::text_leaving()).
	 *
	 * @param bool $on What the switch says now.
	 */
	private static function rebuild_content( $on ) {
		$all = Indexer::state( true );
		if ( ! isset( $all['content'] ) ) {
			// No content index: its first build holds what the switch says.
			return;
		}
		if ( $on ) {
			Content::text_left();
		} else {
			Content::text_leaves();
		}
		Indexer::want_rebuild( 'content' );
		if ( null !== Connection::get() && Plugin::background() ) {
			Indexer::queue_rebuild( 'content' );
		}
	}

	/**
	 * Holds the settings hook back: a connect resets the index and writes the settings without waiting on the node,
	 * then calls release() and refresh() once.
	 */
	public static function hold() {
		self::$held = true;
	}

	/**
	 * Lets the settings hook make keys again.
	 */
	public static function release() {
		self::$held = false;
	}

	/**
	 * Makes and stores the scoped key for the current connection and settings; nothing when not connected or the
	 * connection has no search key.
	 *
	 * @return bool Whether a key was stored.
	 */
	public static function refresh() {
		$connection = Connection::get();
		if ( null === $connection ) {
			return false;
		}
		if ( Plugin::products() ) {
			// The products collection's attribute fields, which the browser's product key embeds: read here
			// when not known for this node (a connect, an update of the plugin), never on a shopper's page view.
			Fields::ensure( $connection, $connection['prefix'] . 'products' );
		}
		SearchBox::remember_media_host();
		if ( '' === (string) $connection['search_key'] ) {
			return false;
		}
		$scoped = self::make( $connection['search_key'], self::embedded_for( Settings::get() ) );
		if ( $scoped === $connection['scoped_key'] ) {
			return false;
		}
		if ( Connection::fresh() !== $connection ) {
			// The connection changed while the key was made (a handover, a reconnect): never written back over it;
			// the next settings save or update makes it again.
			return false;
		}
		$connection['scoped_key'] = $scoped;
		$saved                    = Connection::save( $connection );
		// Cached pages hold keys made from the old rules or search key.
		PageCache::purge();
		return $saved;
	}
}
