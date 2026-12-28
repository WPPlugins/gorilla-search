<?php
/**
 * File: includes/Core/Index/Capped.php
 * Version: 0.1.5
 * Description: A source kept to a plan's items cap (Cap::apply()): the content source seen through the newest $cap
 *              items (Cap::newest()). An item past the cap is not indexable here: its document is null (the batch
 *              deletes it from the index), it has no hash (the daily check neither counts it missing nor keeps it, so
 *              an item a newer one pushed out is removed as stray), and the rebuild neither visits nor counts it. One
 *              read gives the newest items, the cut-off (the GMT publish time and ID of the cap-th newest, when an item
 *              lies past it) and the newest items in ID order (for the rebuild, sorted once per read). cut_off() is
 *              the filter that deletes from the index every item past the cap, however many newcomers pushed out and
 *              whichever batch runs first: older than the cut-off's time, or of that time with a lower ID (the
 *              documents' date is the same GMT time, Content::stamp()). A batch reads no list (0.1.3): the edge of the
 *              cap afresh (Cap::edge(), at most once a second: the oldest PAST items within it and the first past it,
 *              a few rows whatever the cap), which gives its cut-off and tail(), and its own items with their times
 *              (Cap::dated()); an item is within the cap when its time and ID are not below the cut-off's (newest()
 *              order), so a post published after the edge was read is never taken for one past the cap. hashes() asks
 *              the same way with an edge of the last minute. The daily check's ranges, the rebuild and Status's count
 *              use the whole list read in the last minute; a batch forgets only the edge (forget_edge()), so that
 *              list stays for a rebuild in the same request. tail() is the oldest items within the cap (on a site
 *              below its cap, its oldest items, read through Cap::ordered()): after a batch removed items from the index (trashed,
 *              unpublished, given a password, dated back), the ones that now enter the cap are queued. uncapped() is the source itself, for
 *              the count of everything published that Overview shows beside what is in search.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Index;

defined( 'ABSPATH' ) || exit;

/**
 * A source kept to the newest items.
 */
final class Capped implements Countable_Source {

	/** How long the newest items read are used again in one request (a long WP-CLI run reads them again). */
	const FRESH_FOR = 60;

	/** How long a batch's own read is used again: the batch's documents, its recheck and what it pushed out. */
	const FRESH_FOR_BATCH = 1;

	/** The most items tail() gives: a batch's worth (Queue::BATCH). */
	const PAST = Queue::BATCH;

	/**
	 * The source itself.
	 *
	 * @var Source
	 */
	private $inner;

	/**
	 * The cap.
	 *
	 * @var int
	 */
	private $cap;

	/**
	 * The newest items read in this request, by cap: when, the items within the cap (ID => true, newest first), the
	 * same IDs in ascending order, and the cut-off (the cap-th newest item's GMT publish time and ID) when an item lies
	 * past the cap, else null.
	 *
	 * @var array<int,array{at:int,ids:array<int,bool>,asc:int[],cut:array{0:int,1:int}|null}>
	 */
	private static $newest = array();

	/**
	 * The cap's edge read in this request, by cap: when, the oldest items within the cap (ID => true, newest first, at
	 * most PAST) and the cut-off (the cap-th newest item's GMT publish time and ID) when an item lies past the cap,
	 * else null.
	 *
	 * @var array<int,array{at:int,tail:int[],cut:array{0:int,1:int}|null}>
	 */
	private static $edge = array();

	/**
	 * Wraps a source.
	 *
	 * @param Source $inner The source.
	 * @param int    $cap   The plan's items cap (above 0).
	 */
	public function __construct( Source $inner, $cap ) {
		$this->inner = $inner;
		$this->cap   = max( 1, (int) $cap );
	}

	/**
	 * The source itself, uncapped.
	 *
	 * @return Source
	 */
	public function uncapped() {
		return $this->inner;
	}

	/**
	 * The cap.
	 *
	 * @return int
	 */
	public function cap() {
		return $this->cap;
	}

	/**
	 * Forgets the newest items read (a test, or a request that changed what is published and asks again).
	 */
	public static function forget() {
		self::$newest = array();
		self::$edge   = array();
	}

	/**
	 * Forgets the cap's edge only, so the next batch reads it afresh (Queue::run_batch()): the whole list a rebuild
	 * read in this request stays (within() drops it once it meets an item the list lacks).
	 */
	public static function forget_edge() {
		self::$edge = array();
	}

	/**
	 * The newest items as read, read again when older than $max_age seconds (-1: always).
	 *
	 * @param int $max_age Seconds.
	 * @return array{at:int,ids:array<int,bool>,asc:int[],cut:array{0:int,1:int}|null}
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function read( $max_age = self::FRESH_FOR ) {
		$kept = isset( self::$newest[ $this->cap ] ) ? self::$newest[ $this->cap ] : null;
		if ( null === $kept || $max_age < 0 || time() - $kept['at'] > $max_age ) {
			// One more than the cap: whether anything lies past it.
			$list = Cap::newest( $this->cap + 1 );
			$ids  = array_slice( array_keys( $list ), 0, $this->cap );
			$asc  = $ids;
			sort( $asc );
			$last                       = count( $list ) > $this->cap ? $ids[ $this->cap - 1 ] : 0;
			$kept                       = array(
				'at'  => time(),
				'ids' => array_fill_keys( $ids, true ),
				'asc' => $asc,
				'cut' => $last ? array( Content::stamp( $list[ $last ] ), $last ) : null,
			);
			self::$newest[ $this->cap ] = $kept;
		}
		return $kept;
	}

	/**
	 * The cap's edge as read, read again when older than $max_age seconds: a few rows, whatever the cap.
	 *
	 * @param int $max_age Seconds.
	 * @return array{at:int,tail:int[],cut:array{0:int,1:int}|null}
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function edge( $max_age ) {
		$kept = isset( self::$edge[ $this->cap ] ) ? self::$edge[ $this->cap ] : null;
		if ( null === $kept || time() - $kept['at'] > $max_age ) {
			$within = min( $this->cap, self::PAST );
			// From the $within-th last item within the cap to the first one past it (one more row when any).
			$rows = Cap::edge( $this->cap, $within );
			$ids  = array_keys( $rows );
			$tail = array_slice( $ids, 0, $within );
			$last = count( $ids ) > $within ? $ids[ $within - 1 ] : 0;
			if ( count( $ids ) < $within ) {
				// Fewer items than the cap (removals took the site below it): the edge's offset reads past the oldest,
				// so the tail is the oldest items themselves, newest first as above. How many there are: the edge's
				// offset and its rows, or when it read none, the source's count.
				$all  = $ids ? $this->cap - $within + count( $ids ) : ( $this->inner instanceof Countable_Source ? $this->inner->count() : 0 );
				$tail = $all > 0 ? array_map( 'intval', array_keys( Cap::ordered( $within, max( 0, $all - $within ) ) ) ) : array();
			}
			$kept                     = array(
				'at'   => time(),
				'tail' => $tail,
				'cut'  => $last ? array( Content::stamp( $rows[ $last ] ), $last ) : null,
			);
			self::$edge[ $this->cap ] = $kept;
		}
		return $kept;
	}

	/**
	 * The IDs among $ids within the cap: content items Content indexes whose GMT publish time and ID are not below the
	 * cut-off's (newest() order), read by ID (Cap::dated()), so an item published after the edge was read counts.
	 *
	 * @param int[] $ids     IDs.
	 * @param int   $max_age How old the edge may be (seconds).
	 * @return int[]
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function within( array $ids, $max_age = self::FRESH_FOR ) {
		$dated = Cap::dated( $ids );
		if ( ! $dated ) {
			return array();
		}
		$cut = $this->edge( $max_age )['cut'];
		$out = array();
		foreach ( $dated as $id => $gmt ) {
			$at = Content::stamp( $gmt );
			if ( null === $cut || $at > $cut[0] || ( $at === $cut[0] && (int) $id >= $cut[1] ) ) {
				$out[] = (int) $id;
			}
		}
		if ( isset( self::$newest[ $this->cap ] ) && array_diff_key( array_flip( $out ), self::$newest[ $this->cap ]['ids'] ) ) {
			// An item within the cap that the whole list read earlier lacks (published since): that list is old, so
			// the daily check's ranges, the rebuild and the count read it again.
			unset( self::$newest[ $this->cap ] );
		}
		return $out;
	}

	/**
	 * The source's name.
	 *
	 * @return string
	 */
	public function name() {
		return $this->inner->name();
	}

	/**
	 * The collection's fields.
	 *
	 * @return array[]
	 */
	public function schema() {
		return $this->inner->schema();
	}

	/**
	 * Documents: those within the cap built by the source, the rest null (deleted from the index). The cap's edge is
	 * read afresh for the batch (once a second at most).
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,array|null>
	 */
	public function documents( array $ids ) {
		$out    = array_fill_keys( array_map( 'intval', $ids ), null );
		$within = $this->within( $ids, self::FRESH_FOR_BATCH );
		if ( $within ) {
			foreach ( $this->inner->documents( $within ) as $id => $doc ) {
				$out[ (int) $id ] = $doc;
			}
		}
		return $out;
	}

	/**
	 * Hashes of those within the cap.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,string>
	 */
	public function hashes( array $ids ) {
		$within = $this->within( $ids );
		return $within ? $this->inner->hashes( $within ) : array();
	}

	/**
	 * Hashes of every item within the cap in [ $lo, $hi ).
	 *
	 * @param int $lo First ID.
	 * @param int $hi First ID after.
	 * @return array<int,string>
	 */
	public function range( $lo, $hi ) {
		return array_intersect_key( $this->inner->range( $lo, $hi ), $this->read()['ids'] );
	}

	/**
	 * The next items within the cap above $after, in ascending order (the read's sorted list, searched by halves).
	 *
	 * @param int $after Last ID done.
	 * @param int $limit How many.
	 * @return int[]
	 */
	public function next_ids( $after, $limit ) {
		$asc = $this->read()['asc'];
		$lo  = 0;
		$hi  = count( $asc );
		while ( $lo < $hi ) {
			$mid = (int) ( ( $lo + $hi ) / 2 );
			if ( $asc[ $mid ] > (int) $after ) {
				$hi = $mid;
			} else {
				$lo = $mid + 1;
			}
		}
		return array_slice( $asc, $lo, max( 1, (int) $limit ) );
	}

	/**
	 * The filter that deletes every item past the cap from the index, from the batch's edge: older than the cap-th
	 * newest item's GMT publish time, or of that time with a lower ID (the order Cap::newest() reads). '' when nothing
	 * lies past the cap. One bounded deletion, however many items newcomers pushed out.
	 *
	 * @return string
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function cut_off() {
		$cut = $this->edge( self::FRESH_FOR_BATCH )['cut'];
		return null === $cut ? '' : sprintf( '(date:<%1$d || (date:=%1$d && wp_id:<%2$d))', $cut[0], $cut[1] );
	}

	/**
	 * The $count oldest items within the cap, from the batch's edge (read after the change the batch sends): those that
	 * entered it when the batch removed items from the index. On a site below its cap they are its oldest items (the
	 * removals may have taken it more than a batch below the cap, and those past it before are now within).
	 *
	 * @param int $count How many.
	 * @return int[]
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function tail( $count ) {
		$count = max( 0, min( self::PAST, (int) $count ) );
		return $count ? array_slice( $this->edge( self::FRESH_FOR_BATCH )['tail'], -$count ) : array();
	}

	/**
	 * The highest ID the source could hold: the source's own, so the daily check reaches every item it may have to
	 * remove.
	 *
	 * @return int
	 */
	public function max_id() {
		return $this->inner->max_id();
	}

	/**
	 * How many items a rebuild started now indexes: those within the cap.
	 *
	 * @return int
	 */
	public function count() {
		return count( $this->read()['ids'] );
	}
}
