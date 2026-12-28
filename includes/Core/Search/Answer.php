<?php
/**
 * File: includes/Core/Search/Answer.php
 * Version: 0.1.6
 * Description: The search page's answer, held for the rest of the request: the listing (found, the page's IDs)
 *              and the counts each filter interface asks for, all from the page's one Typesense request. The count
 *              hooks read it; nothing here when the page was not answered by Typesense. Also whether this request
 *              tried Typesense and fell back to WordPress (the administrator's note), and the late facet fetches made
 *              (at most two, none after a failure). refused() keeps why WordPress answered a search Gorilla Search
 *              could not follow (a reason key only) for the administrator's note; time_left() and spend() keep one
 *              time budget for all of a page's Typesense requests.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

defined( 'ABSPATH' ) || exit;

/**
 * One request's answer.
 */
final class Answer {

	/**
	 * Whether Typesense answered this request's main search.
	 *
	 * @var bool
	 */
	private static $answered = false;

	/**
	 * Products or content.
	 *
	 * @var string
	 */
	private static $kind = '';

	/**
	 * Counts by facet key (see WooCommerce\Results::plan()).
	 *
	 * @var array<string,mixed>
	 */
	private static $counts = array();

	/**
	 * What a late facet search needs: the request's parameters and the connection's client settings.
	 *
	 * @var array
	 */
	private static $context = array();

	/**
	 * Facets fetched after the page's request, by key (each at most once).
	 *
	 * @var array<string,bool>
	 */
	private static $late = array();

	/**
	 * Late fetches sent in this request.
	 *
	 * @var int
	 */
	private static $late_sent = 0;

	/**
	 * Whether a late fetch failed in this request.
	 *
	 * @var bool
	 */
	private static $late_failed = false;

	/**
	 * Whether this request tried Typesense and WordPress answered.
	 *
	 * @var bool
	 */
	private static $fell_back = false;

	/**
	 * Why WordPress answered a content search Gorilla Search could not follow ('' when it did not refuse).
	 *
	 * @var string
	 */
	private static $refused = '';

	/**
	 * Whether that reason is a plugin that hides posts from search.
	 *
	 * @var bool
	 */
	private static $refused_plugin = false;

	/**
	 * Which search was refused ('content' or 'products').
	 *
	 * @var string
	 */
	private static $refused_kind = 'content';

	/** Late fetches a request may send at most. */
	const MAX_LATE = 2;

	/** Seconds all of one page's Typesense requests may take together. */
	const BUDGET = 3.0;

	/**
	 * A page's request is sent only with this much of the budget left, in seconds: WordPress's cURL transport gives
	 * every request at least 1 s (its DNS timer counts whole seconds), so one sent with less would overrun the budget.
	 */
	const MIN_REQUEST = 1.0;

	/**
	 * Seconds this request has waited on Typesense so far.
	 *
	 * @var float
	 */
	private static $spent = 0.0;

	/**
	 * Forgets the answer (a new request). Like every per-request value here, the budget lives in PHP's statics,
	 * which end with the request (WordPress serves one request per PHP request).
	 */
	public static function reset() {
		self::$answered       = false;
		self::$kind           = '';
		self::$counts         = array();
		self::$context        = array();
		self::$late           = array();
		self::$late_sent      = 0;
		self::$late_failed    = false;
		self::$fell_back      = false;
		self::$refused        = '';
		self::$refused_plugin = false;
		self::$refused_kind   = 'content';
		self::$spent          = 0.0;
		Search::forget_memo();
	}

	/**
	 * What is left of this request's time budget for Typesense, in seconds: only the time spent waiting on
	 * Typesense counts, never the theme's own work between requests.
	 *
	 * @return float
	 */
	public static function time_left() {
		return max( 0.0, self::BUDGET - self::$spent );
	}

	/**
	 * Whether the budget has room for one more request (the one rule: Search::send() and the late counts).
	 *
	 * @return bool
	 */
	public static function can_send() {
		return self::time_left() >= self::MIN_REQUEST;
	}

	/**
	 * Adds a Typesense request's wait to the budget spent.
	 *
	 * @param float $seconds How long the request took.
	 */
	public static function spend( $seconds ) {
		self::$spent += max( 0.0, (float) $seconds );
	}

	/**
	 * Records that this request tried Typesense and WordPress answered.
	 */
	public static function fell_back() {
		self::$fell_back = true;
	}

	/**
	 * Whether this request tried Typesense and WordPress answered.
	 *
	 * @return bool
	 */
	public static function did_fall_back() {
		return self::$fell_back;
	}

	/**
	 * Records that WordPress answered a search Gorilla Search could not follow, and why (a reason key).
	 *
	 * @param string $reason A variable or taxonomy name, or a plugin's key.
	 * @param bool   $plugin Whether the reason is a plugin that hides posts from search.
	 * @param string $kind   'content' or 'products'.
	 */
	public static function refused( $reason, $plugin = false, $kind = 'content' ) {
		self::$refused        = (string) $reason;
		self::$refused_plugin = (bool) $plugin;
		self::$refused_kind   = 'products' === $kind ? 'products' : 'content';
	}

	/**
	 * Which search this request's refusal was: 'content' or 'products' (a product search refuses a plugin's
	 * narrowing too).
	 *
	 * @return string
	 */
	public static function refused_kind() {
		return self::$refused_kind;
	}

	/**
	 * Whether this request's refusal was a plugin that hides posts from search.
	 *
	 * @return bool
	 */
	public static function refused_by_plugin() {
		return self::$refused_plugin;
	}

	/**
	 * Why WordPress answered a content search in this request, or ''.
	 *
	 * @return string
	 */
	public static function refused_reason() {
		return self::$refused;
	}

	/**
	 * Whether another late fetch may be sent: fewer than two so far and none failed.
	 *
	 * @return bool
	 */
	public static function may_fetch_late() {
		return ! self::$late_failed && self::$late_sent < self::MAX_LATE;
	}

	/**
	 * Records a late fetch and whether it worked.
	 *
	 * @param bool $ok Whether it worked.
	 */
	public static function late_sent( $ok ) {
		++self::$late_sent;
		if ( ! $ok ) {
			self::$late_failed = true;
		}
	}

	/**
	 * Records the answer of the page's request.
	 *
	 * @param string $kind    products or content.
	 * @param array  $counts  Counts by facet key.
	 * @param array  $context What a late facet search needs.
	 */
	public static function store( $kind, array $counts, array $context ) {
		self::$answered = true;
		self::$kind     = (string) $kind;
		self::$counts   = $counts;
		self::$context  = $context;
	}

	/**
	 * Whether Typesense answered this request's main search (of the kind, when given).
	 *
	 * @param string $kind products, content or '' for either.
	 * @return bool
	 */
	public static function answered( $kind = '' ) {
		return self::$answered && ( '' === $kind || $kind === self::$kind );
	}

	/**
	 * The counts of a facet, or null when the page's request did not fetch it.
	 *
	 * @param string $key Facet key.
	 * @return mixed
	 */
	public static function counts( $key ) {
		return array_key_exists( $key, self::$counts ) ? self::$counts[ $key ] : null;
	}

	/**
	 * Adds counts fetched later.
	 *
	 * @param array $counts Counts by facet key.
	 */
	public static function add( array $counts ) {
		self::$counts = array_merge( self::$counts, $counts );
	}

	/**
	 * The context of the page's request.
	 *
	 * @return array
	 */
	public static function context() {
		return self::$context;
	}

	/**
	 * Marks a facet as fetched late; false when it was already tried in this request.
	 *
	 * @param string $key Facet key.
	 * @return bool
	 */
	public static function try_late( $key ) {
		if ( isset( self::$late[ $key ] ) ) {
			return false;
		}
		self::$late[ $key ] = true;
		return true;
	}
}
