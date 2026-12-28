<?php
/**
 * File: includes/Admin/Status.php
 * Version: 0.1.78
 * Description: What the admin tabs (Overview, Connection, Tools, Help) say about search, and the Rebuild handler:
 *              - first_line(): the one state Overview and Tools show, with its icon and words, in this order: stopped,
 *                paused, background stalled, plan limit (a 429 seen by search within the hour on the Gorilla Search
 *                service), fallback (the breaker open, or half-open within ten minutes of opening; its words from
 *                the last failure's code), a refused key (the newest search problem while the breaker is not
 *                closed, or an indexing problem newer than the connection and the last batch that reached search),
 *                update rebuilding (a build runs while search is live), indexing, not in search yet, behind
 *                (changes queued or due more than two minutes ago), missing (the daily check's own measure), live;
 *              - numbers(): each chosen source in search (the index state's count, so drawing the tab sends no
 *                request to the search server) against the shop's count (Countable_Source, kept in SHOP_COUNTS
 *                until the next finished build or daily check; on a plan with an items cap the count of everything
 *                published, not only what the cap keeps), waiting to sync (changes counted by their IDs),
 *                the last change synced, the daily repair's last result; rebuild_sends() counts what the cap sends;
 *              - problems(): Core\Index\Queue's problems of the last 7 days, newest first, each in translated
 *                words from its source and error code only (its stored detail is never shown: it may name what a
 *                server said), the search box's two limits beside another plugin's hidden posts and product list
 *                among them, an own server's refusal to mark this site's index (SiteMark::claim()), and
 *                support_text(), the plain-text summary "Copy for support" copies (no key, token, licence, address
 *                or email), built from the values the tabs worked out;
 *              - handle_rebuild(): admin-post gorilla_search_rebuild, the page's capability and its nonce; without
 *                confirm=1 it goes back to the confirm card on Tools; confirmed, it queues a forced rebuild of every
 *                chosen source through Indexer::queue_rebuild() (search goes on as it is now until each new index
 *                is complete), refused while a build runs or a start is queued, when nothing is chosen, within
 *                an hour of the last rebuild, and while Action Scheduler is not loaded (nothing would run it);
 *                Rebuild anyway posts force=1, which lets a press past the hour and past a build that
 *                stopped moving (stalled(): Indexer::stalled() for every running source, no start queued), nothing else;
 *                never within 10 minutes of the last build's start (FORCE_FLOOR, next_forced()).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Edition;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Index\Capped;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Countable_Source;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Index\Sources;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\PendingRelease;
use GorillaSearch\Core\Search\Breaker;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\SiteMark;
use GorillaSearch\Plugin;

/**
 * What the admin tabs say about search, and the Rebuild handler.
 */
final class Status {

	/** The Rebuild form's admin-post action and nonce action. */
	const REBUILD = 'gorilla_search_rebuild';

	/** Changes waiting longer than this (seconds) make search "behind". */
	const BEHIND_AFTER = 120;

	/** The shop's counts per source, kept until the next finished build or daily check (not autoloaded). */
	const SHOP_COUNTS = 'gorilla_search_shop_counts';

	/** How long after a 429 Status says the plan's limit was reached (seconds). */
	const LIMIT_RECENT = 3600;


	/**
	 * This request's numbers (numbers() is read by the first line and the numbers card).
	 *
	 * @var array|null
	 */
	private static $numbers = null;

	/**
	 * Forgets this request's numbers (the tab reads them afresh each time it is drawn).
	 */
	public static function forget() {
		self::$numbers     = null;
		self::$changes     = null;
		self::$starts      = null;
		self::$background  = null;
		self::$index_state = null;
		self::$chosen      = null;
		// And Overview's live count past the free plan's limit.
		Overview::forget();
	}

	/**
	 * This view's chosen sources' names (Sources::chosen() built once per view).
	 *
	 * @var string[]|null
	 */
	private static $chosen = null;

	/**
	 * The chosen sources' names, once per view (needs_support(), next_rebuild()).
	 *
	 * @return string[]
	 */
	public static function chosen() {
		if ( null === self::$chosen ) {
			self::$chosen = array_keys( Sources::chosen() );
		}
		return self::$chosen;
	}

	/**
	 * This view's index state (Indexer::state() read fresh once per view).
	 *
	 * @var array|null
	 */
	private static $index_state = null;

	/**
	 * This view's index state, read fresh once (needs_support(), next_rebuild()), so the lines of one view agree.
	 *
	 * @return array
	 */
	public static function index_state() {
		if ( null === self::$index_state ) {
			self::$index_state = Indexer::state( true );
		}
		return self::$index_state;
	}

	/**
	 * This view's queued starts (Indexer::queued_start_list(), one query per view).
	 *
	 * @var array<string,bool>|null
	 */
	private static $starts = null;

	/**
	 * This view's background-work words (Page::background_parts(), once per view).
	 *
	 * @var array{0:string,1:string}|null
	 */
	private static $background = null;

	/**
	 * The starts queued now, read once per view: [ name => forced ].
	 *
	 * @return array<string,bool>
	 */
	public static function starts() {
		if ( null === self::$starts ) {
			self::$starts = Indexer::queued_start_list();
		}
		return self::$starts;
	}

	/**
	 * The background-work heading and instruction, read once per view (Page::background_parts(), its third part
	 * true when nothing is idle).
	 *
	 * @return array{0:string,1:string,2?:bool}
	 */
	public static function background() {
		if ( null === self::$background ) {
			self::$background = Page::background_parts();
		}
		return self::$background;
	}

	/**
	 * Overview's state: array( key, dashicon, words ). One state, in a fixed order (see the file header). The
	 * words have no full stop, like every heading; the stalled state's instruction is Page::background_parts()[1],
	 * printed under it.
	 *
	 * @param array $settings The settings.
	 * @return array{0:string,1:string,2:string}
	 */
	public static function first_line( array $settings ) {
		$store = Page::is_store();
		if ( null === Connection::get() ) {
			return array( 'stopped', 'warning', $store ? __( 'Stopped: your shop uses WordPress search', 'gorilla-search' ) : __( 'Stopped: your site uses WordPress search', 'gorilla-search' ) );
		}
		if ( ! empty( $settings['paused'] ) ) {
			return array( 'paused', 'controls-pause', $store ? __( 'Paused: your shop uses WordPress search', 'gorilla-search' ) : __( 'Paused: your site uses WordPress search', 'gorilla-search' ) );
		}
		$idle = self::background();
		if ( '' !== $idle[0] ) {
			return array( 'stalled', 'warning', $idle[0] );
		}
		if ( self::plan_limited() ) {
			// Neutral words until the nodes limit by plan: a 429 may be the per-address limit.
			return array( 'plan_limit', 'warning', __( 'Request limit reached: some searches used WordPress search', 'gorilla-search' ) );
		}
		$refused = __( 'The search server refused the key: connect again on the Connection tab (on your own server, check its details there)', 'gorilla-search' );
		if ( self::falling_back() ) {
			// The breaker's last failure says why searches use WordPress search.
			if ( in_array( Breaker::code(), array( 'unauthorized', 'forbidden' ), true ) ) {
				return array( 'fallback', 'warning', $refused );
			}
			return array( 'fallback', 'warning', $store ? __( 'The search server did not answer: your shop uses WordPress search for now', 'gorilla-search' ) : __( 'The search server did not answer: your site uses WordPress search for now', 'gorilla-search' ) );
		}
		if ( self::index_key_refused() ) {
			return array( 'key_refused', 'warning', $refused );
		}
		$live = ! empty( $settings['live'] );
		if ( self::building() ) {
			return $live
				? array( 'updating', 'update', __( 'Updating your search index: search keeps answering from the current one', 'gorilla-search' ) )
				: array( 'indexing', 'clock', Page::sells_products() ? __( 'Indexing: your products are going into search', 'gorilla-search' ) : __( 'Indexing: your content is going into search', 'gorilla-search' ) );
		}
		if ( ! $live ) {
			if ( self::needs_support() ) {
				// A chosen source stopped in the way only support clears keeps search off: the heading says so.
				// What happened and why; the What to do list carries the rest.
				return array( 'not_yet', 'warning', __( 'Connected: indexing stopped on an error support must clear', 'gorilla-search' ) );
			}
			return array( 'not_yet', 'clock', Page::sells_products() ? __( 'Connected: your products are not in search yet', 'gorilla-search' ) : __( 'Connected: your content is not in search yet', 'gorilla-search' ) );
		}
		$behind = self::behind();
		if ( $behind > 0 ) {
			/* translators: %s: how many changes wait to reach search. */
			return array( 'behind', 'clock', sprintf( _n( 'Behind: %s change waiting to reach search', 'Behind: %s changes waiting to reach search', $behind, 'gorilla-search' ), number_format_i18n( $behind ) ) );
		}
		foreach ( self::numbers() as $name => $row ) {
			if ( $row['missing'] > 0 ) {
				return array(
					'missing',
					'warning',
					'products' === $name
						/* translators: %s: how many products are not in search. */
						? sprintf( _n( '%s product is not in search', '%s products are not in search', $row['missing'], 'gorilla-search' ), number_format_i18n( $row['missing'] ) )
						/* translators: %s: how many posts, pages or other items are not in search. */
						: sprintf( _n( '%s content item is not in search', '%s content items are not in search', $row['missing'], 'gorilla-search' ), number_format_i18n( $row['missing'] ) ),
				);
			}
		}
		return array( 'live', 'yes-alt', $store ? __( 'Search is live on your shop', 'gorilla-search' ) : __( 'Search is live on your site', 'gorilla-search' ) );
	}

	/**
	 * Overview's banner tone for a state of first_line(), as the page draws it: live green, stopped red,
	 * paused grey, any warning amber, anything else the working tone. The poll's answer colours its own words by this
	 * rule too (Page::progress() names its outcome: live, stopped, paused or none).
	 *
	 * @param string $state A first_line() state.
	 * @param string $icon  Its icon.
	 * @return string
	 */
	public static function tone( $state, $icon ) {
		if ( 'live' === $state ) {
			return 'good';
		}
		if ( 'stopped' === $state ) {
			return 'stop';
		}
		if ( 'paused' === $state ) {
			return 'paused';
		}
		return 'warning' === $icon ? 'warn' : 'info';
	}

	/**
	 * What Rebuild sends, as the Tools tab says it: each chosen source with the site's count in words ("1,248 products, 37
	 * posts and pages"), the numbers localized; a source whose count cannot be read by its name alone. '' with nothing.
	 * On a plan's items cap, content counts what the cap sends (1,000 of 1,140 published).
	 *
	 * @return string
	 */
	public static function rebuild_sends() {
		$parts = array();
		$cap   = Cap::items();
		foreach ( self::numbers() as $name => $row ) {
			$count = (int) $row['shop'];
			if ( 'content' === $name && $cap > 0 && $count > $cap ) {
				$count = $cap;
			}
			if ( $count < 0 ) {
				$parts[] = $row['label'];
			} elseif ( 'products' === $name ) {
				/* translators: %s: how many products. */
				$parts[] = sprintf( _n( '%s product', '%s products', $count, 'gorilla-search' ), number_format_i18n( $count ) );
			} elseif ( array() === array_diff( Content::post_types(), array( 'post', 'page' ) ) ) {
				/* translators: %s: how many posts and pages. */
				$parts[] = sprintf( _n( '%s post or page', '%s posts and pages', $count, 'gorilla-search' ), number_format_i18n( $count ) );
			} else {
				/* translators: %s: how many items of content. */
				$parts[] = sprintf( _n( '%s item of content', '%s items of content', $count, 'gorilla-search' ), number_format_i18n( $count ) );
			}
		}
		if ( 2 === count( $parts ) ) {
			/* translators: 1: one count, such as "1,248 products", 2: another, such as "37 posts and pages". */
			return sprintf( _x( '%1$s, %2$s', 'two counts in a list', 'gorilla-search' ), $parts[0], $parts[1] );
		}
		return implode( ' ', $parts );
	}

	/**
	 * How long a full rebuild takes, in whole minutes (at least 1): the longest of the chosen sources' own last
	 * complete builds. A rebuild starts every chosen source at once (Indexer::start_all()), so the slowest source
	 * decides; each source counts with its own latest build, so a source rebuilt alone, quickly, never hides how long
	 * another one takes. A source with no complete build (never built, or still building) is left out; 0 when none
	 * has one: the tab then says "A few minutes".
	 *
	 * @return int
	 */
	public static function rebuild_minutes() {
		$state   = self::index_state();
		$longest = 0;
		foreach ( self::chosen() as $name ) {
			$source = isset( $state[ $name ] ) && is_array( $state[ $name ] ) ? $state[ $name ] : array();
			if ( ! isset( $source['status'], $source['started'], $source['finished'] ) || 'done' !== $source['status'] || (int) $source['started'] <= 0 ) {
				continue;
			}
			$longest = max( $longest, (int) $source['finished'] - (int) $source['started'] );
		}
		return $longest > 0 ? max( 1, (int) ceil( $longest / 60 ) ) : 0;
	}

	/**
	 * The Rebuild card's How long, from rebuild_minutes(): "About N minutes" up to 119 minutes, "About N hours" (rounded
	 * up) from 120 on, "A few minutes" only when no rebuild's times are known.
	 *
	 * @param int $minutes Minutes (rebuild_minutes()).
	 * @return string
	 */
	public static function rebuild_how_long( $minutes ) {
		$minutes = (int) $minutes;
		if ( $minutes >= 120 ) {
			$hours = (int) ceil( $minutes / 60 );
			/* translators: %s: a number of hours, two or more. */
			return sprintf( _n( 'About %s hour', 'About %s hours', $hours, 'gorilla-search' ), number_format_i18n( $hours ) );
		}
		if ( $minutes > 0 ) {
			/* translators: %s: a number of minutes. */
			return sprintf( _n( 'About %s minute', 'About %s minutes', $minutes, 'gorilla-search' ), number_format_i18n( $minutes ) );
		}
		return __( 'A few minutes', 'gorilla-search' );
	}

	/**
	 * What to do about a problem state, under "What to do": short
	 * lines in the words of the guide's troubleshooting page, for the plan or for an own server. array() for a state that
	 * is not a problem, or whose own lines already say it (missing, stalled).
	 *
	 * @param string $state The state (first_line()).
	 * @param string $title The state's heading (a refused search key shows as a fallback with the refused words).
	 * @return array<int,string|array{0:string,1:string,2:string}>
	 */
	public static function what_to_do( $state, $title = '' ) {
		$view    = Connection::public_view();
		$hosted  = isset( $view['source'] ) && 'hosted' === $view['source'];
		$store   = Page::is_store();
		$refused = __( 'The search server refused the key: connect again on the Connection tab (on your own server, check its details there)', 'gorilla-search' );
		if ( 'key_refused' === $state || ( 'fallback' === $state && $refused === $title ) ) {
			return $hosted
				? array( Texts::get( 'todo_key_refused' ) )
				: array( __( 'A key was changed or deleted on the server. On the Connection tab, press Change server details and enter the admin key again.', 'gorilla-search' ) );
		}
		switch ( $state ) {
			case 'fallback':
				return $hosted
					? array(
						__( 'Nothing yet. Gorilla Search tries again by itself and takes over as soon as the server answers.', 'gorilla-search' ),
						__( 'If this card is still here in an hour, contact support and add Copy for support.', 'gorilla-search' ),
					)
					: array(
						__( 'Check that the server is running and reachable over HTTPS from your site. The address is on the Connection tab.', 'gorilla-search' ),
						__( 'Gorilla Search tries again by itself and takes over as soon as the server answers.', 'gorilla-search' ),
					);
			case 'plan_limit':
				return array( $store ? __( 'Nothing is lost. If you see it often, contact support: your shop may need a larger plan or server.', 'gorilla-search' ) : __( 'Nothing is lost. If you see it often, contact support: your site may need a larger plan or server.', 'gorilla-search' ) );
			case 'not_yet':
				// Amber only for the stop only support can clear (an index stopped for good): nothing tries again.
				return array( __( 'Only support can clear this. Contact support and add Copy for support from the Help tab.', 'gorilla-search' ) );
			case 'stopped':
				return self::stopped_what_to_do();
		}
		return array();
	}

	/**
	 * What to do on a stopped store, by the reason it stopped (Licence::notices()'s code). An entry is a line, or array( a line with %s for a link, the link's address, its words ).
	 *
	 * @return array<int,string|array{0:string,1:string,2:string}>
	 */
	public static function stopped_what_to_do() {
		if ( Licence::blocked() ) {
			return array( Texts::get( 'todo_blocked' ) );
		}
		switch ( Licence::stop_reason() ) {
			case 'licence_ended':
				return array( __( 'Renew the plan in your account. Gorilla Search connects again by itself within a day.', 'gorilla-search' ) );
			case 'reconnect':
				return array(
					array(
						Texts::get( Page::is_store() ? 'todo_reconnect_shop' : 'todo_reconnect_site' ),
						Page::url( 'reconnect' ),
						__( 'Connect again', 'gorilla-search' ),
					),
				);
			case 'no_search_plan':
				return array( Texts::get( 'todo_no_search_plan' ) );
			case 'store_unknown':
				return array( Texts::get( 'todo_store_unknown' ) );
			// What to do once the 7 days are over, by cause: this site was removed from the account, or the key is gone.
			case 'site_gone':
			case 'licence_gone':
				return array(
					array(
						/* translators: %s: the link "Connect again". */
						__( 'Press %s: it adds this site back, or connects it with a valid key from your account.', 'gorilla-search' ),
						Page::url( 'reconnect' ),
						__( 'Connect again', 'gorilla-search' ),
					),
				);
			case 'site_not_allowed':
				return array( __( 'Remove a site you no longer use in your account (Manage sites), then connect again.', 'gorilla-search' ) );
		}
		return array( __( 'The notice above says why and what to do.', 'gorilla-search' ) );
	}

	/**
	 * Whether the service's plan-ending notice (licence_expired) is kept, whatever its date.
	 *
	 * @return bool
	 */
	public static function plan_notice() {
		foreach ( Licence::notices() as $notice ) {
			if ( 'licence_expired' === $notice['code'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The banner's tone and icon by tone()'s rule, with the plan-ending rule on top: a live search whose plan ends soon is
	 * amber with the warning icon, in Overview's card and in the poll's ending alike (one rule). Red stays for a stopped search.
	 *
	 * @param string $state The state (first_line()) or the poll's outcome.
	 * @param string $icon  Its dashicon.
	 * @return array{0:string,1:string} The tone, the icon.
	 */
	public static function tone_and_icon( $state, $icon ) {
		$tone = self::tone( $state, $icon );
		// Amber whenever the plan-ending notice is kept and search works: before the date and after it.
		if ( 'good' === $tone && null !== Connection::get() && self::plan_notice() ) {
			return array( 'warn', 'warning' );
		}
		return array( $tone, $icon );
	}

	/**
	 * Whether an index is being built or a start is queued (Rebuild waits, Status says "building").
	 *
	 * @return bool
	 */
	public static function building() {
		// From the view's one fresh read of the index state, as every other line of the view.
		if ( Indexer::running( self::index_state() ) ) {
			return true;
		}
		// A queued start counts when it is of every source ('*') or of a source this edition has (a products start left
		// by Pro says nothing in the free edition).
		return array() !== array_intersect_key( self::starts(), array_merge( array( '*' => true ), Sources::all() ) );
	}

	/** How long a half-open breaker no search has tried still counts as a fallback (seconds after it opened). */
	const HALF_OPEN_FOR = 600;

	/**
	 * Whether searches use WordPress search now: the breaker open, or half-open within HALF_OPEN_FOR of its
	 * opening (later, no search has tried since, so it says nothing about the server now).
	 *
	 * @return bool
	 */
	public static function falling_back() {
		$state = Breaker::state();
		if ( 'open' === $state ) {
			return true;
		}
		return 'half_open' === $state && time() - Breaker::opened_at() < self::HALF_OPEN_FOR;
	}

	/**
	 * Whether the search server refused the key to indexing: the newest indexing problem is a refused key, newer than
	 * the connection (made, or made again, since) and than the last index batch that reached search (an edit's or a
	 * rebuild's).
	 *
	 * @return bool
	 */
	public static function index_key_refused() {
		$index = null;
		foreach ( Queue::problems() as $entry ) {
			if ( 'products' === $entry['source'] && ! Plugin::pro() ) {
				continue;
			}
			// The start's own lines (no connection, no source, a refused layout, a source not on the plan) say nothing
			// about the key.
			if ( in_array( $entry['source'], array( 'products', 'content' ), true ) && ! in_array( $entry['error'], Indexer::START_PROBLEMS, true ) ) {
				$index = $entry;
				break;
			}
		}
		if ( null === $index || ! in_array( $index['error'], array( 'unauthorized', 'forbidden' ), true ) ) {
			return false;
		}
		$connection = Connection::stored();
		$since      = max( null !== $connection ? (int) $connection['connected_at'] : 0, self::last_reached( Queue::HOOK ), self::last_reached( Indexer::REBUILD_HOOK ) );
		return (int) $index['time'] > $since;
	}

	/**
	 * Whether search got a 429 within the hour (Search::LAST_429) on a store on the Gorilla Search service: the plan's
	 * limit.
	 *
	 * @return bool
	 */
	public static function plan_limited() {
		if ( null === Connection::get() || ! self::hosted() ) {
			return false;
		}
		return time() - (int) get_option( Search::LAST_429, 0 ) < self::LIMIT_RECENT;
	}

	/**
	 * Each chosen source's numbers: [ name => [ label, shop (the shop's count, or -1 when the source cannot count),
	 * missing (what the daily check last measured missing, when beyond the larger of 5 or 2% of the shop and measured
	 * after the index was last built; else 0) ] ]. Read once per request; no request to the search server.
	 *
	 * @return array<string,array{label:string,shop:int,missing:int,in_search:int}>
	 */
	public static function numbers() {
		if ( null !== self::$numbers ) {
			return self::$numbers;
		}
		self::$numbers = array();
		if ( null === Connection::get() ) {
			return self::$numbers;
		}
		$state  = self::index_state();
		$repair = Repair::result();
		$cache  = get_option( self::SHOP_COUNTS, array() );
		$cache  = is_array( $cache ) ? $cache : array();
		$wrote  = false;
		foreach ( Sources::chosen() as $name => $source ) {
			if ( ! in_array( $name, array( 'products', 'content' ), true ) ) {
				continue;
			}
			$check = isset( $repair[ $name ] ) ? $repair[ $name ] : array();
			// When the index that serves searches was built: read once.
			$finished = isset( $state[ $name ]['finished'] ) ? (int) $state[ $name ]['finished'] : 0;
			// The shop's count is worked out again only after a finished build or a new daily check (or another
			// choice of content types): a COUNT over the shop on every view would cost a large shop each time.
			$basis = ( isset( $check['started'] ) ? (int) $check['started'] : 0 ) . '|' . $finished . '|' . ( 'content' === $name ? implode( ',', Content::post_types() ) : '' );
			if ( isset( $cache[ $name ]['basis'], $cache[ $name ]['count'] ) && $basis === $cache[ $name ]['basis'] ) {
				$shop = (int) $cache[ $name ]['count'];
			} else {
				// Everything published, past a plan's cap too: Overview shows what the cap keeps out (Index\Capped).
				$shop           = self::shop_count( $source instanceof Capped ? $source->uncapped() : $source );
				$cache[ $name ] = array(
					'basis' => $basis,
					'count' => $shop,
				);
				$wrote          = true;
			}
			$counted = isset( $check['missing'] ) ? max( 0, (int) $check['missing'] ) : 0;
			$base    = $shop >= 0 ? $shop : ( isset( $check['checked'] ) ? (int) $check['checked'] : 0 );
			// The daily check's own measure, once the index it checked is the one built last.
			$current = isset( $state[ $name ]['status'] ) && 'done' === $state[ $name ]['status']
				&& ( isset( $check['time'] ) ? (int) $check['time'] : 0 ) >= $finished;
			$label   = 'products' === $name ? __( 'Products', 'gorilla-search' ) : Page::content_label( Content::post_types() );

			// In search, as the daily check counted it. A live count
			// would go stale between checks, so the line says where its figure comes from.
			// The documents the index held when the last daily check began, once that check began after the index was
			// built (a check that spans a switch reads the old one at its start): the count Typesense gave, so IDs the
			// site keeps out of the index are never in it (a database count would include them).
			// The index that serves searches, whatever a rebuild is doing meanwhile (running, failed to start, stopped):
			// its finish time stays in the state.
			// Content's chosen types may be what the rebuild changes, so its old figure waits for the new index; products keep
			// theirs.
			$serving   = 'products' === $name || ( isset( $state[ $name ]['status'] ) && 'done' === $state[ $name ]['status'] );
			$documents = $serving && $finished > 0 && isset( $check['documents'], $check['counted'] ) && (int) $check['counted'] > $finished ? (int) $check['documents'] : -1;

			self::$numbers[ $name ] = array(
				'label'     => $label,
				'shop'      => $shop,
				'missing'   => $current && $counted > max( 5, $base * 0.02 ) ? $counted : 0,
				'in_search' => $documents,
			);
		}
		if ( $wrote ) {
			update_option( self::SHOP_COUNTS, $cache, false );
		}
		return self::$numbers;
	}

	/**
	 * How many documents the shop has for a source (Countable_Source), or -1 when the source cannot count or its
	 * count fails: Status still shows, without that number.
	 *
	 * @param object $source The source.
	 * @return int
	 */
	public static function shop_count( $source ) {
		if ( ! $source instanceof Countable_Source ) {
			return -1;
		}
		try {
			return max( 0, (int) $source->count() );
		} catch ( \Throwable $e ) {
			// The database did not answer (Hash::check()), or a function the count needs is missing.
			return -1;
		}
	}

	/**
	 * One source's numbers line ("Products: 100 in your shop"); what is missing is the daily check's line.
	 *
	 * @param array $row A numbers() row.
	 * @return string
	 */
	public static function number_line( array $row ) {
		if ( $row['shop'] < 0 && isset( $row['in_search'] ) && $row['in_search'] >= 0 ) {
			/* translators: 1: Products, Posts and pages or Other content, 2: how many the last daily check found in search. */
			return sprintf( __( '%1$s: %2$s in search at the last daily check (the count of your shop could not be read)', 'gorilla-search' ), $row['label'], number_format_i18n( $row['in_search'] ) );
		}
		if ( $row['shop'] < 0 ) {
			/* translators: %s: Products, Posts and pages or Other content. */
			return sprintf( __( '%s: the count could not be read', 'gorilla-search' ), $row['label'] );
		}
		if ( isset( $row['in_search'] ) && $row['in_search'] >= 0 ) {
			return sprintf(
				Page::is_store()
					/* translators: 1: Products, Posts and pages or Other content, 2: how many the shop has, 3: how many of them the last daily check found in search. */
					? __( '%1$s: %2$s in your shop, %3$s in search at the last daily check', 'gorilla-search' )
					/* translators: 1: Posts and pages or Other content, 2: how many the site has, 3: how many of them the last daily check found in search. */
					: __( '%1$s: %2$s on your site, %3$s in search at the last daily check', 'gorilla-search' ),
				$row['label'],
				number_format_i18n( $row['shop'] ),
				number_format_i18n( $row['in_search'] )
			);
		}
		return sprintf(
			Page::is_store()
				/* translators: 1: Products, Posts and pages or Other content, 2: how many the shop has. */
				? __( '%1$s: %2$s in your shop', 'gorilla-search' )
				/* translators: 1: Posts and pages or Other content, 2: how many the site has. */
				: __( '%1$s: %2$s on your site', 'gorilla-search' ),
			$row['label'],
			number_format_i18n( $row['shop'] )
		);
	}

	/**
	 * How many changes (IDs) wait in index batches (pending, any date).
	 *
	 * @return int
	 */
	public static function waiting() {
		$changes = self::changes();
		return $changes['waiting'];
	}

	/**
	 * How many changes (IDs) have waited longer than BEHIND_AFTER.
	 *
	 * @return int
	 */
	public static function behind() {
		$changes = self::changes();
		return $changes['behind'];
	}

	/** The most batches read to count their changes (each read is a query; the rest are estimated from them). */
	const COUNT_BATCHES = 100;

	/**
	 * This request's count of waiting changes (changes() works it out once per page).
	 *
	 * @var array{waiting:int,behind:int}|null
	 */
	private static $changes = null;

	/**
	 * The changes (IDs) in pending index batches, all (waiting) and those queued or due more than BEHIND_AFTER ago
	 * (behind), through batch_ids() (actions, their arguments through get_args(); the library's ARRAY_A rows carry
	 * none). Once per page.
	 *
	 * @return array{waiting:int,behind:int}
	 */
	private static function changes() {
		if ( null !== self::$changes ) {
			return self::$changes;
		}
		self::$changes = array(
			'waiting' => 0,
			'behind'  => 0,
		);
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_Store' ) ) {
			return self::$changes;
		}
		$query = array(
			'hook'    => Queue::HOOK,
			'group'   => Queue::GROUP,
			'status'  => \ActionScheduler_Store::STATUS_PENDING,
			'orderby' => 'date',
			'order'   => 'ASC',
		);
		try {
			$ids = self::batch_ids( $query );
			// Behind: the batches queued (or due) more than BEHIND_AFTER ago. A 'date' query compares the row's
			// date, which for an async batch is the time it was queued (its schedule itself has no date).
			$late = self::batch_ids(
				$query + array(
					'date'         => as_get_datetime_object( time() - self::BEHIND_AFTER ),
					'date_compare' => '<=',
				)
			);
		} catch ( \Exception $e ) {
			return self::$changes;
		}
		// The IDs kept for the resend while the search server did not answer (Queue::kept_count()) waited through a
		// failure: they are behind too.
		$kept          = Queue::kept_count();
		self::$changes = array(
			'waiting' => $ids + $kept,
			'behind'  => $late + $kept,
		);
		return self::$changes;
	}

	/**
	 * The IDs in the pending batches a query matches: the first COUNT_BATCHES read as actions (their arguments
	 * through get_args(): the source, its IDs, the attempt), any further ones counted and taken at their average.
	 *
	 * @param array $query An Action Scheduler query.
	 * @return int
	 * @throws \Exception When Action Scheduler's store fails.
	 */
	private static function batch_ids( array $query ) {
		$actions = (array) as_get_scheduled_actions( $query + array( 'per_page' => self::COUNT_BATCHES ), OBJECT );
		$ids     = 0;
		foreach ( $actions as $action ) {
			$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
			$ids += isset( $args[1] ) && is_array( $args[1] ) ? count( $args[1] ) : 1;
		}
		$read = count( $actions );
		if ( $read >= self::COUNT_BATCHES ) {
			// More than were read: the rest at the average size of those read.
			$total = (int) \ActionScheduler::store()->query_actions( $query, 'count' );
			$ids  += (int) round( max( 0, $total - $read ) * $ids / $read );
		}
		return $ids;
	}

	/**
	 * When the last change reached search (the last index batch that completed), or 0.
	 *
	 * @return int
	 */
	public static function last_synced() {
		return self::last_reached( Queue::HOOK );
	}

	/**
	 * When the last action of $hook completed (an index batch reached search), or 0.
	 *
	 * @param string $hook Queue::HOOK (an edit's batch) or Indexer::REBUILD_HOOK (a rebuild's).
	 * @return int
	 */
	private static function last_reached( $hook ) {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return 0;
		}
		try {
			$store = \ActionScheduler::store();
			$ids   = $store->query_actions(
				array(
					'hook'     => (string) $hook,
					'group'    => Queue::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_COMPLETE,
					'orderby'  => 'modified',
					'order'    => 'DESC',
					'per_page' => 1,
				)
			);
			if ( ! $ids ) {
				return 0;
			}
			// A completed action's date is its last attempt.
			return (int) $store->get_date( (int) reset( $ids ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * A time in the site's zone and formats.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function when( $time ) {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $time );
	}

	/**
	 * The daily repair's last results summed over the sources, and the time of the latest.
	 *
	 * @return array{0:array{checked:int,missing:int,stale:int,stray:int},1:int}
	 */
	private static function repair_sum() {
		$sum  = array(
			'checked' => 0,
			'missing' => 0,
			'stale'   => 0,
			'stray'   => 0,
		);
		$time = 0;
		foreach ( Repair::result() as $result ) {
			foreach ( array_keys( $sum ) as $key ) {
				$sum[ $key ] += isset( $result[ $key ] ) ? max( 0, (int) $result[ $key ] ) : 0;
			}
			$time = max( $time, isset( $result['time'] ) ? (int) $result['time'] : 0 );
		}
		return array( $sum, $time );
	}

	/**
	 * The daily repair's last result in one line.
	 *
	 * @return string
	 */
	public static function repair_line() {
		list( $sum, $time ) = self::repair_sum();
		if ( 0 === $time ) {
			return __( 'Daily check: not run yet.', 'gorilla-search' );
		}
		return sprintf(
			Page::is_store()
				/* translators: 1: date and time, 2: documents checked, 3: missing ones, 4: out-of-date ones, 5: removed ones. */
				? __( 'Daily check on %1$s: %2$s checked, %3$s missing and %4$s out of date (sent again), %5$s removed from search (no longer in your shop)', 'gorilla-search' )
				/* translators: 1: date and time, 2: documents checked, 3: missing ones, 4: out-of-date ones, 5: removed ones. */
				: __( 'Daily check on %1$s: %2$s checked, %3$s missing and %4$s out of date (sent again), %5$s removed from search (no longer on your site)', 'gorilla-search' ),
			self::when( $time ),
			number_format_i18n( $sum['checked'] ),
			number_format_i18n( $sum['missing'] ),
			number_format_i18n( $sum['stale'] ),
			number_format_i18n( $sum['stray'] )
		);
	}

	/**
	 * The problems list for Status: [ time, when (site zone), line (translated), code (the stored error code, for
	 * Copy for support only; the screen shows the plain words) ], newest first (the 50 kept).
	 *
	 * @return array<int,array{time:int,when:string,line:string,code:string}>
	 */
	public static function problems() {
		$entries = Queue::problems();
		if ( ! Plugin::pro() ) {
			// The free edition never indexes or searches products: lines Pro left about them say nothing here.
			$entries = array_values(
				array_filter(
					$entries,
					static function ( $entry ) {
						return ! ( isset( $entry['source'] ) && 'products' === $entry['source'] );
					}
				)
			);
		}
		// The last searches WordPress answered because Gorilla Search cannot follow their narrowing, content and
		// products each in their own small record, never in the shared list (one
		// kind's writes cannot overwrite the other's), shown while from the last 7 days.
		foreach ( Plugin::pro() ? array( 'content', 'products' ) : array( 'content' ) as $kind ) {
			$last = Search::last_refusal( $kind );
			if ( null !== $last && $last['time'] > time() - 7 * DAY_IN_SECONDS ) {
				$entries = self::insert_line(
					$entries,
					array(
						'time'     => $last['time'],
						'source'   => 'search',
						'error'    => 'not_answered',
						'count'    => 0,
						'detail'   => $last['reason'],
						'attempts' => 1,
						'plugin'   => $last['plugin'],
						'kind'     => $kind,
					)
				);
			}
		}
		// A visitor's content search left out posts another plugin excludes: the search box's suggestions cannot.
		$excluded = Search::last_excluded();
		if ( $excluded > time() - 7 * DAY_IN_SECONDS && Settings::get( 'search_box' ) ) {
			$entries = self::insert_line(
				$entries,
				array(
					'time'     => $excluded,
					'source'   => 'search',
					'error'    => 'excluded',
					'count'    => 0,
					'detail'   => '',
					'attempts' => 1,
					'kind'     => 'content',
				)
			);
		}
		// A visitor's product search was kept to another plugin's list: the search box's suggestions cannot follow it.
		// Pro's search writes it, and the free edition deletes it when it takes over (Upgrade).
		$limited = Search::last_limited();
		if ( $limited > time() - 7 * DAY_IN_SECONDS && Settings::get( 'search_box' ) ) {
			$entries = self::insert_line(
				$entries,
				array(
					'time'     => $limited,
					'source'   => 'search',
					'error'    => 'limited',
					'count'    => 0,
					'detail'   => '',
					'attempts' => 1,
					'kind'     => 'products',
				)
			);
		}
		// The text of posts is switched off while the index that serves searches still holds it.
		$leaving = Content::text_leaving();
		if ( $leaving > 0 ) {
			$entries = self::insert_line(
				$entries,
				array(
					'time'     => $leaving,
					'source'   => 'content',
					'error'    => Content::text_rebuild_blocked() ? 'text_in_index_waits' : 'text_in_index',
					'count'    => 0,
					'detail'   => '',
					'attempts' => 1,
				)
			);
		}
		$out = array();
		foreach ( $entries as $entry ) {
			$out[] = array(
				'time' => (int) $entry['time'],
				'when' => self::when( (int) $entry['time'] ),
				'line' => self::problem_line( $entry ),
				'code' => isset( $entry['error'] ) ? sanitize_key( (string) $entry['error'] ) : '',
			);
		}
		return $out;
	}

	/**
	 * One line put into the problems list at its time (the list is newest first; after entries of the same second),
	 * so the other lines keep exactly their order.
	 *
	 * @param array $entries The list.
	 * @param array $line    The line.
	 * @return array
	 */
	private static function insert_line( array $entries, array $line ) {
		$entries = array_values( $entries );
		$at      = count( $entries );
		foreach ( $entries as $i => $entry ) {
			if ( (int) $entry['time'] < (int) $line['time'] ) {
				$at = $i;
				break;
			}
		}
		array_splice( $entries, $at, 0, array( $line ) );
		return $entries;
	}

	/** Error codes only support can tell apart: their line asks for Copy for support. */
	const SUPPORT_CODES = array( 'rejected', 'conflict', 'alias' );

	/** Error codes the line words itself (any other code asks for Copy for support too). */
	const KNOWN_CODES = array( 'timeout', 'cut_off', 'unreachable', 'unsafe_host', 'no_answer', 'unauthorized', 'forbidden', 'rate_limited', 'server_error', 'not_found', 'busy', 'bad_answer', 'database', 'count_failed', 'down', 'redirect', 'too_large', 'too_many_collections', 'collection_exists', 'index_missing', 'not_connected' );

	/**
	 * One problem in translated words, from its source, error code, count and attempts only: each line is one format
	 * string (a translator sees the whole sentence), its repeats through _n().
	 *
	 * @param array $entry A Queue::problems() entry.
	 * @return string
	 */
	public static function problem_line( array $entry ) {
		$source   = (string) $entry['source'];
		$error    = sanitize_key( (string) $entry['error'] );
		$count    = max( 0, (int) $entry['count'] );
		$attempts = isset( $entry['attempts'] ) ? max( 1, (int) $entry['attempts'] ) : 1;
		$times    = number_format_i18n( $attempts );
		$refused  = in_array( $error, array( 'unauthorized', 'forbidden' ), true );
		switch ( $source ) {
			case 'search':
				if ( 'breaker_open' === $error ) {
					return $attempts > 1
						/* translators: %s: how many times. */
						? sprintf( _n( 'Search: the search server failed three times within a minute, so WordPress search answered for a minute (%s time).', 'Search: the search server failed three times within a minute, so WordPress search answered for a minute (%s times).', $attempts, 'gorilla-search' ), $times )
						: __( 'Search: the search server failed three times within a minute, so WordPress search answered for a minute.', 'gorilla-search' );
				}
				if ( $refused ) {
					return $attempts > 1
						/* translators: %s: how many times. */
						? sprintf( _n( 'Search: the search server refused the key, so WordPress search answered (%s time); connect again on the Connection tab (on your own server, check its details there).', 'Search: the search server refused the key, so WordPress search answered (%s times); connect again on the Connection tab (on your own server, check its details there).', $attempts, 'gorilla-search' ), $times )
						: __( 'Search: the search server refused the key, so WordPress search answered; connect again on the Connection tab (on your own server, check its details there).', 'gorilla-search' );
				}
				if ( 'excluded' === $error ) {
					// Search::note_excluded(): the content case beside the product one below.
					return __( 'Search: another plugin hides some posts from this site\'s search; the results page leaves them out, but the search box\'s drop-down cannot, so turn the search box off under Settings if that matters.', 'gorilla-search' );
				}
				if ( 'limited' === $error ) {
					// The products' case of the same (Results::note_limited()).
					return __( 'Search: another plugin limits which products a search may show; the results page follows it, but the search box\'s drop-down cannot, so turn the search box off under Settings if that matters.', 'gorilla-search' );
				}
				if ( 'not_answered' === $error ) {
					if ( ! empty( $entry['plugin'] ) ) {
						/* translators: %s: the key of a plugin that hides posts from search. */
						return sprintf( __( 'Search: a plugin that hides posts from search is active (%s), so WordPress answers searches for posts and pages.', 'gorilla-search' ), sanitize_key( (string) ( isset( $entry['detail'] ) ? $entry['detail'] : '' ) ) );
					}
					// No count: the entry is written at most once an hour, so attempts are not searches.
					if ( isset( $entry['kind'] ) && 'products' === $entry['kind'] ) {
						// A plugin's narrowing (Search::product_refusal()): the suggestions cannot follow it (a known
						// limitation, listed in KNOWN_LIMITATIONS), so the site owner is told what to do if it limits what visitors may see.
						/* translators: %s: the query variable a plugin set, such as post__in. */
						return sprintf( __( 'Search: a plugin narrowed product searches (%s), so WordPress answered them. If that plugin limits which products each visitor may see, the search box\'s drop-down still lists every product: turn the search box off under Settings if that matters.', 'gorilla-search' ), sanitize_key( (string) ( isset( $entry['detail'] ) ? $entry['detail'] : '' ) ) );
					}
					/* translators: %s: what narrows the search, a taxonomy or a query variable name. */
					return sprintf( __( 'Search: a search used a filter Gorilla Search does not apply yet (%s), so WordPress search answered.', 'gorilla-search' ), sanitize_key( (string) ( isset( $entry['detail'] ) ? $entry['detail'] : '' ) ) );
				}

				if ( 'rate_limited' === $error && self::hosted() ) {
					return $attempts > 1
						/* translators: %s: how many times. */
						? sprintf( _n( 'Search: your plan\'s limit of searches per second was reached, so WordPress search answered (%s time).', 'Search: your plan\'s limit of searches per second was reached, so WordPress search answered (%s times).', $attempts, 'gorilla-search' ), $times )
						: __( 'Search: your plan\'s limit of searches per second was reached, so WordPress search answered.', 'gorilla-search' );
				}
				return $attempts > 1
					/* translators: 1: what went wrong, for example "the search server did not answer in time", 2: how many times. */
					? sprintf( _n( 'Search: %1$s, so WordPress search answered (%2$s time).', 'Search: %1$s, so WordPress search answered (%2$s times).', $attempts, 'gorilla-search' ), self::error_words( $error ), $times )
					/* translators: %s: what went wrong, for example "the search server did not answer in time". */
					: sprintf( __( 'Search: %s, so WordPress search answered.', 'gorilla-search' ), self::error_words( $error ) );
			case 'licence':
				// The service's own wait answers are named in the one entry's detail: their words, not "busy".
				$detail = isset( $entry['detail'] ) ? (string) $entry['detail'] : '';
				$error  = in_array( $detail, ControlPlane::WAIT_CODES, true ) ? $detail : $error;
				return $attempts > 1
					// The plan check in both editions' words (no license in the free one), and its consequence: none for search.
					/* translators: 1: what went wrong, for example "the Gorilla Search service did not answer", 2: how many times. */
					? sprintf( _n( 'Plan check: %1$s (%2$s time). Search goes on as before; the check runs again later by itself.', 'Plan check: %1$s (%2$s times). Search goes on as before; the check runs again later by itself.', $attempts, 'gorilla-search' ), self::service_words( $error ), $times )
					/* translators: %s: what went wrong, for example "the Gorilla Search service did not answer". */
					: sprintf( __( 'Plan check: %s. Search goes on as before; the check runs again later by itself.', 'gorilla-search' ), self::service_words( $error ) );
			case PendingRelease::PROBLEM_SOURCE:
				// More Disconnects were waiting for the service's confirmation than are kept, so the oldest is no
				// longer sent; the service may still count that site.
				return $attempts > 1
					/* translators: %s: how many. */
					? sprintf( _n( 'Disconnect: %s earlier Disconnect the Gorilla Search service never confirmed is no longer sent again, so that site may still count in your account. If it does, remove it there (Manage sites).', 'Disconnect: %s earlier Disconnects the Gorilla Search service never confirmed are no longer sent again, so those sites may still count in your account. If they do, remove them there (Manage sites).', $attempts, 'gorilla-search' ), $times )
					: __( 'Disconnect: an earlier Disconnect the Gorilla Search service never confirmed is no longer sent again, so that site may still count in your account. If it does, remove it there (Manage sites).', 'gorilla-search' );
			case 'background':
				return $attempts > 1
					/* translators: %s: how many times. */
					? sprintf( _n( 'Background work: WordPress\'s scheduled tasks did not run, so changes waited to reach search (%s time). Ask your host to run WordPress cron every minute.', 'Background work: WordPress\'s scheduled tasks did not run, so changes waited to reach search (%s times). Ask your host to run WordPress cron every minute.', $attempts, 'gorilla-search' ), $times )
					: __( 'Background work: WordPress\'s scheduled tasks did not run, so changes waited to reach search. Ask your host to run WordPress cron every minute.', 'gorilla-search' );
			case SiteMark::PROBLEM_SOURCE:
				// The server did not mark this site's index (SiteMark::claim()): search works, only the warning to a
				// second site on the same prefix depends on it. The admin key advice only for a refusal (401 or 403);
				// for a timeout or another error, a plainer line.
				if ( in_array( $error, array( 'unauthorized', 'forbidden' ), true ) ) {
					/* translators: %s: what went wrong, for example "the search server refused the key". */
					return sprintf( __( 'Own server: this site\'s index could not be marked as this site\'s (%s). Search works as before; a second site that connects with the same name prefix is not warned. Use an admin key that may change collections, then connect again on the Connection tab.', 'gorilla-search' ), self::error_words( $error ) );
				}
				/* translators: %s: what went wrong, for example "the search server did not answer in time". */
				return sprintf( __( 'Own server: this site\'s index could not be marked as this site\'s (%s). Search works as before; a second site that connects with the same name prefix is not warned. Connect again on the Connection tab to try once more.', 'gorilla-search' ), self::error_words( $error ) );
			case 'products':
			case 'content':
				$label = 'products' === $source ? __( 'Products', 'gorilla-search' ) : Page::content_label( Content::post_types() );
				if ( 'products' === $source && Indexer::LEFT_ON_SERVER === $error ) {
					// A change to the free plan whose deletion of the products collection failed (Indexer::drop_products()).
					return PlanNotices::words( 'products_left' );
				}
				if ( 'text_in_index' === $error ) {
					// "Search inside the text of posts and pages" is off and the rebuild without the text is not live yet.
					/* translators: %s: Posts and pages or Other content. */
					return sprintf( __( '%s: the text is still in the search index until the rebuild is done.', 'gorilla-search' ), $label );
				}
				if ( 'text_in_index_waits' === $error ) {
					// The same, while no rebuild can run (nothing of this kind searched, no usable connection, no background work).
					/* translators: %s: Posts and pages or Other content. */
					return sprintf( __( '%s: the text is still in the search index, and no rebuild can take it out now. It goes with the next rebuild once search is connected and running and posts or pages are searched.', 'gorilla-search' ), $label );
				}
				// The service's two support cases, in their own words.
				if ( 'blocked' === $error ) {
					return sprintf( Texts::get( 'blocked_source' ), $label );
				}
				if ( 'schema_refused' === $error ) {
					/* translators: %s: Products, Posts and pages or Other content. */
					return sprintf( __( '%s: the Gorilla Search service did not accept the layout of this search index, so it cannot be built. Copy for support and send it to us.', 'gorilla-search' ), $label );
				}
				// Indexing's own codes: code from another plugin or the theme failed while items were built or read, or a
				// rebuild kept stopping at one point. A count is always at least one item; build_failed's is the last
				// failing batch's (each batch's entry takes the place of the one before).
				if ( 'build_failed' === $error ) {
					/* translators: 1: Products, Posts and pages or Other content, 2: how many. */
					return sprintf( _n( '%1$s: in the last batch, %2$s item could not be prepared for search because code from another plugin or the theme failed. Copy for support and send it to us.', '%1$s: in the last batch, %2$s items could not be prepared for search because code from another plugin or the theme failed. Copy for support and send it to us.', max( 1, $count ), 'gorilla-search' ), $label, number_format_i18n( max( 1, $count ) ) );
				}
				if ( 'build_refused' === $error ) {
					/* translators: 1: Products, Posts and pages or Other content, 2: how many. */
					return sprintf( _n( '%1$s: the new index was not used because %2$s item could not be prepared for search; search goes on as before. Copy for support and send it to us.', '%1$s: the new index was not used because %2$s items could not be prepared for search; search goes on as before. Copy for support and send it to us.', max( 1, $count ), 'gorilla-search' ), $label, number_format_i18n( max( 1, $count ) ) );
				}
				if ( 'build_stopped' === $error ) {
					/* translators: %s: Products, Posts and pages or Other content. */
					return sprintf( __( '%s: the rebuild stopped because code from another plugin or the theme failed while the next items were read. It starts again later by itself; if this keeps happening, Copy for support and send it to us.', 'gorilla-search' ), $label );
				}
				if ( 'stalled' === $error ) {
					/* translators: %s: Products, Posts and pages or Other content. */
					return sprintf( __( '%s: the rebuild stopped at the same point several times, often because of the server\'s time or memory limit. It starts again later by itself; if this keeps happening, Copy for support and send it to us.', 'gorilla-search' ), $label );
				}
				if ( 'no_connection' === $error || 'no_source' === $error ) {
					return $attempts > 1
						/* translators: 1: Products, Posts and pages or Other content, 2: how many times. */
						? sprintf( _n( '%1$s: the index could not start (%2$s time); it starts again by itself.', '%1$s: the index could not start (%2$s times); it starts again by itself.', $attempts, 'gorilla-search' ), $label, $times )
						/* translators: %s: Products, Posts and pages or Other content. */
						: sprintf( __( '%s: the index could not start; it starts again by itself.', 'gorilla-search' ), $label );
				}
				if ( Queue::KEPT_ERROR === $error ) {
					// Batches given up while the server was down: their items are kept and the resend sends them.
					/* translators: 1: Products, Posts and pages or Other content, 2: how many. */
					return sprintf( _n( '%1$s: %2$s item did not reach search while the search server did not answer; it is sent again once the server answers.', '%1$s: %2$s items did not reach search while the search server did not answer; they are sent again once the server answers.', max( 1, $count ), 'gorilla-search' ), $label, number_format_i18n( max( 1, $count ) ) );
				}
				if ( $refused ) {
					return $count > 0
						/* translators: 1: Products, Posts and pages or Other content, 2: how many. */
						? sprintf( _n( '%1$s: %2$s item did not reach search: the search server refused the key. Connect again on the Connection tab (on your own server, check its details there).', '%1$s: %2$s items did not reach search: the search server refused the key. Connect again on the Connection tab (on your own server, check its details there).', $count, 'gorilla-search' ), $label, number_format_i18n( $count ) )
						/* translators: %s: Products, Posts and pages or Other content. */
						: sprintf( __( '%s: indexing stopped: the search server refused the key. Connect again on the Connection tab (on your own server, check its details there).', 'gorilla-search' ), $label );
				}
				if ( in_array( $error, self::SUPPORT_CODES, true ) || ! in_array( $error, self::KNOWN_CODES, true ) ) {
					return $count > 0
						/* translators: 1: Products, Posts and pages or Other content, 2: how many, 3: what went wrong. */
						? sprintf( _n( '%1$s: %2$s item did not reach search (%3$s). Copy for support and send it to us.', '%1$s: %2$s items did not reach search (%3$s). Copy for support and send it to us.', $count, 'gorilla-search' ), $label, number_format_i18n( $count ), self::error_words( $error ) )
						/* translators: 1: Products, Posts and pages or Other content, 2: what went wrong. */
						: sprintf( __( '%1$s: indexing did not go through (%2$s). Copy for support and send it to us.', 'gorilla-search' ), $label, self::error_words( $error ) );
				}
				return $count > 0
					/* translators: 1: Products, Posts and pages or Other content, 2: how many, 3: what went wrong. */
					? sprintf( _n( '%1$s: %2$s item did not reach search (%3$s); the daily check sends it again.', '%1$s: %2$s items did not reach search (%3$s); the daily check sends them again.', $count, 'gorilla-search' ), $label, number_format_i18n( $count ), self::error_words( $error ) )
					/* translators: 1: Products, Posts and pages or Other content, 2: what went wrong. */
					: sprintf( __( '%1$s: indexing did not go through (%2$s); it is tried again.', 'gorilla-search' ), $label, self::error_words( $error ) );
		}
		if ( 'not_on_plan' === $error ) {
			// A source added by a filter, on a plan.
			/* translators: %s: the source's name. */
			return sprintf( __( '%s: this source is not indexed on a Gorilla Search plan. It needs your own Typesense server or Typesense Cloud.', 'gorilla-search' ), $source );
		}
		// Whether search went on and whether anything is lost, then what to do.
		/* translators: %s: what went wrong. */
		return sprintf( __( 'Gorilla Search: %s. Search goes on, and nothing in WordPress is lost. Copy for support and send it to us, so we can find the cause.', 'gorilla-search' ), self::error_words( $error ) );
	}

	/**
	 * Whether the stored connection is on the Gorilla Search service.
	 *
	 * @return bool
	 */
	private static function hosted() {
		$connection = Connection::stored();
		return null !== $connection && 'hosted' === $connection['source'];
	}

	/**
	 * A search server's (or indexing's) error code in words; never "error <code>".
	 *
	 * @param string $error Error code.
	 * @return string
	 */
	private static function error_words( $error ) {
		switch ( $error ) {
			case 'timeout':
				return __( 'the search server did not answer in time', 'gorilla-search' );
			case 'cut_off':
				// A search reached its time limit on the search server: the server answered.
				return __( 'a search took longer than its time limit on the search server', 'gorilla-search' );
			case 'unreachable':
			case 'unsafe_host':
			case 'no_answer':
				return __( 'the search server did not answer', 'gorilla-search' );
			case 'unauthorized':
			case 'forbidden':
				return __( 'the search server refused the key', 'gorilla-search' );
			case 'rate_limited':
				return __( 'the search server\'s limit of requests was reached', 'gorilla-search' );
			case 'server_error':
				return __( 'the search server answered with an error', 'gorilla-search' );
			case 'not_found':
				return __( 'the search index was not found', 'gorilla-search' );
			case 'busy':
				return __( 'the Gorilla Search service was busy', 'gorilla-search' );
			case 'bad_answer':
				return __( 'the search server\'s answer could not be read', 'gorilla-search' );
			case 'database':
				return __( 'the database did not answer', 'gorilla-search' );
			case 'count_failed':
				return __( 'the items to index could not be counted', 'gorilla-search' );
			case 'down':
				return __( 'the search server did not answer several times in a row', 'gorilla-search' );
			case 'redirect':
				return __( 'the search server answered with a redirect, which is not followed', 'gorilla-search' );
			case 'too_large':
				return __( 'the search server\'s answer was too large', 'gorilla-search' );
			// The start codes of the service.
			case 'too_many_collections':
				return __( 'your plan holds as many search indexes as it can at once; old ones are removed first', 'gorilla-search' );
			case 'collection_exists':
				return __( 'a search index of that name was already there; a new name is used', 'gorilla-search' );
			case 'schema_too_large':
				return __( 'the layout of this search index is too large to send', 'gorilla-search' );
			case 'bad_request':
				return __( 'the Gorilla Search service did not accept the layout of this search index', 'gorilla-search' );
			case 'index_missing':
				return __( 'the search index was missing on the server and is being built again', 'gorilla-search' );
			case 'not_connected':
				return __( 'the connection changed or was stopped while it ran', 'gorilla-search' );
			case 'rejected':
				return __( 'the search server turned them down', 'gorilla-search' );
			case 'conflict':
				return __( 'the search server reported a conflict', 'gorilla-search' );
			case 'alias':
				return __( 'search could not be switched to the new index', 'gorilla-search' );
		}
		// Plain words, never a code on screen (not "code http_500"); Copy for support adds the
		// stored code after the line (support_text()).
		if ( 1 === preg_match( '/^http_5[0-9]{2}$/D', (string) $error ) ) {
			return __( 'the search server had an error of its own', 'gorilla-search' );
		}
		if ( 1 === preg_match( '/^http_4[0-9]{2}$/D', (string) $error ) ) {
			return __( 'the search server turned the request down', 'gorilla-search' );
		}
		if ( 0 === strpos( (string) $error, 'http_' ) ) {
			return __( 'the search server gave an answer this version does not know', 'gorilla-search' );
		}
		// Any other code this version does not know: neutral words, not the search server's fault; Copy for support
		// carries the code.
		return __( 'an unexpected error', 'gorilla-search' );
	}

	/**
	 * The licence check's error code in words: the Gorilla Search service, never the search server.
	 *
	 * @param string $error Error code.
	 * @return string
	 */
	private static function service_words( $error ) {
		switch ( $error ) {
			case 'timeout':
			case 'unreachable':
			case 'unsafe_host':
			case 'no_answer':
				return __( 'the Gorilla Search service did not answer', 'gorilla-search' );
			case 'busy':
			case 'server_error':
			case 'rate_limited':
				return __( 'the Gorilla Search service was busy', 'gorilla-search' );
			// The service's own wait answers.
			case 'unavailable':
				return __( 'the Gorilla Search service could not take the request just now', 'gorilla-search' );
			case 'too_many_requests':
				return __( 'the Gorilla Search service had too many requests from this site\'s server just now', 'gorilla-search' );
		}
		return __( 'the Gorilla Search service gave an answer this version could not use', 'gorilla-search' );
	}

	/**
	 * The last failed connects for Copy for support: one line for the site owner's and one for the automatic
	 * reconnect's, each while it is at most 7 days old (ControlPlane::last_failures()).
	 *
	 * @return string[]
	 */
	public static function failed_connect_lines() {
		$lines = array();
		foreach ( ControlPlane::last_failures() as $slot => $failed ) {
			$lines[] = self::failed_connect_line( $failed, ControlPlane::BY_AUTOMATIC === $slot );
		}
		return $lines;
	}

	/**
	 * One failed connect in words: who tried (the site owner, or the plugin's automatic reconnect), when, and what failed:
	 * no answer, the address refused before the request, a step after the service answered (the plugin's code), or
	 * the service's HTTP status and its error code (codes the plugin knows, or "other").
	 *
	 * @param array $failed    A reason (ControlPlane::last_failures()).
	 * @param bool  $automatic Whether it is the automatic reconnect's.
	 * @return string
	 */
	private static function failed_connect_line( array $failed, $automatic ) {
		$label = $automatic ? __( 'Last failed automatic reconnect', 'gorilla-search' ) : __( 'Last failed connect', 'gorilla-search' );
		$when  = self::when( $failed['at'] );
		if ( 0 === $failed['status'] && in_array( $failed['code'], array( '', 'busy' ), true ) ) {
			// A timeout, a dropped connection, or the built-in address not resolving.
			/* translators: 1: "Last failed connect" or "Last failed automatic reconnect", 2: date and time. */
			return sprintf( __( '%1$s: %2$s, no answer from the Gorilla Search service', 'gorilla-search' ), $label, $when );
		}
		if ( 0 === $failed['status'] ) {
			// No request could be made: the service's address refused by the checks, or none set.
			/* translators: 1: "Last failed connect" or "Last failed automatic reconnect", 2: date and time, 3: the plugin's code for the step, for support. */
			return sprintf( __( '%1$s: %2$s, it failed on this site at this step: %3$s', 'gorilla-search' ), $label, $when, $failed['code'] );
		}
		if ( 200 === $failed['status'] ) {
			/* translators: 1: "Last failed connect" or "Last failed automatic reconnect", 2: date and time, 3: the plugin's code for the step, for support. */
			return sprintf( __( '%1$s: %2$s, the service answered, then this step failed here: %3$s', 'gorilla-search' ), $label, $when, '' !== $failed['code'] ? $failed['code'] : 'other' );
		}
		$line = '' === $failed['code']
			/* translators: 1: "Last failed connect" or "Last failed automatic reconnect", 2: date and time, 3: an HTTP status code such as 503. */
			? sprintf( __( '%1$s: %2$s, HTTP %3$d, no error code', 'gorilla-search' ), $label, $when, $failed['status'] )
			/* translators: 1: "Last failed connect" or "Last failed automatic reconnect", 2: date and time, 3: an HTTP status code such as 503, 4: the service's error code, for support. */
			: sprintf( __( '%1$s: %2$s, HTTP %3$d, the service\'s error code %4$s', 'gorilla-search' ), $label, $when, $failed['status'], $failed['code'] );
		if ( isset( $failed['reason'] ) ) {
			// For support: the service's reason, a word from the service's own list.
			/* translators: %s: the service's reason, such as licence_slots, for support. */
			$line .= ', ' . sprintf( __( 'reason %s', 'gorilla-search' ), $failed['reason'] );
		}
		if ( isset( $failed['support_code'] ) ) {
			// The reference of the service's record of this refusal, always here, whether or not its notice shows it.
			/* translators: %s: the support code, such as GS-K7Q2M9. */
			$line .= ', ' . sprintf( __( 'support reference %s', 'gorilla-search' ), $failed['support_code'] );
		}
		return $line;
	}

	/**
	 * The plain-text summary "Copy for support" copies: the version, the state, the numbers and the problems, from the
	 * values the tab already worked out. Never a key, token, licence, e-mail address or the address
	 * of a server of the site's own; our own search server is named in full (store_line()).
	 *
	 * @param array $values state (the first line's words), numbers (numbers()), waiting (waiting(), or null when the
	 *                      index card is not shown), synced (last_synced()), repair (repair_line()), problems (problems()).
	 * @return string
	 */
	public static function support_text( array $values ) {
		global $wp_version;
		$connection = Connection::stored();
		$theme      = wp_get_theme();
		// One text for support, on Tools (or Help on a site not connected): the versions first, then the state.
		$lines = array(
			// The plugin's real name, never translated ("Gorilla Search Pro" and the version; Edition::name()).
			Edition::name() . ' ' . GORILLA_SEARCH_VERSION,
			'WordPress ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ),
			'WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '-' ),
			'PHP ' . PHP_VERSION,
			'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Language: ' . get_locale(),
			__( 'Status:', 'gorilla-search' ) . ' ' . $values['state'],
		);
		if ( null === $connection ) {
			$lines[] = __( 'Connection: none', 'gorilla-search' );
		} else {
			$view       = Connection::public_view();
			$lines[]    = 'hosted' === $connection['source']
				? self::service_line( (string) $view['plan'] )
				: __( 'Connection: own server', 'gorilla-search' );
			$store_line = 'hosted' === $connection['source'] ? self::store_line( $view ) : '';
			if ( '' !== $store_line ) {
				$lines[] = $store_line;
			}
		}
		$activation = self::activation_line();
		if ( '' !== $activation ) {
			$lines[] = $activation;
		}
		foreach ( self::failed_connect_lines() as $failed ) {
			$lines[] = $failed;
		}
		foreach ( $values['numbers'] as $row ) {
			$lines[] = self::number_line( $row );
		}
		if ( null !== $values['waiting'] ) {
			/* translators: %s: how many changes wait to reach search. */
			$lines[] = sprintf( __( 'Waiting to sync: %s', 'gorilla-search' ), number_format_i18n( $values['waiting'] ) );
			/* translators: %s: date and time. */
			$lines[] = $values['synced'] > 0 ? sprintf( __( 'Last change synced: %s', 'gorilla-search' ), self::when( $values['synced'] ) ) : __( 'Last change synced: no change since the last full index', 'gorilla-search' );
			$lines[] = $values['repair'];
		}
		$lines[] = '';
		$lines[] = __( 'Problems, newest first:', 'gorilla-search' );
		if ( ! $values['problems'] ) {
			$lines[] = __( 'None recorded.', 'gorilla-search' );
		}
		foreach ( $values['problems'] as $problem ) {
			// The plain words, then the stored code for support (the screen shows no code).
			$code    = isset( $problem['code'] ) ? (string) $problem['code'] : '';
			$lines[] = '- ' . $problem['when'] . ': ' . $problem['line'] . ( '' !== $code ? ' [' . $code . ']' : '' );
		}
		// Plain text only: no markup survives (the words are ours; this is a second guard).
		return wp_strip_all_tags( implode( "\n", $lines ), false );
	}

	/**
	 * The store and the server it is on, by its full name, for Copy for support: "Service ID: t12" and "Server:
	 * search.example.com". The Connection tab shows the id only. Neither is secret (the shoppers' browsers call the
	 * server).
	 *
	 * @param array $view Connection::public_view().
	 * @return string
	 */
	public static function store_line( array $view ) {
		$store = isset( $view['store_id'] ) ? (string) $view['store_id'] : '';
		$host  = isset( $view['host'] ) ? (string) $view['host'] : '';
		// One line each, no full stop after a value ("Service ID: t1042").
		$lines = array();
		if ( '' !== $store ) {
			/* translators: %s: this site's id on the Gorilla Search service, such as t12. */
			$lines[] = sprintf( __( 'Service ID: %s', 'gorilla-search' ), $store );
		}
		if ( '' !== $host ) {
			/* translators: %s: the search server's full name, such as search.example.com. */
			$lines[] = sprintf( __( 'Server: %s', 'gorilla-search' ), $host );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Copy for support's connection line on the service, with the plan by its name as the screens show it ("Connection:
	 * the Gorilla Search service (Medium)"); a plan id this version does not know by its id.
	 *
	 * @param string $plan The connection's plan id, or ''.
	 * @return string
	 */
	private static function service_line( $plan ) {
		if ( '' === $plan ) {
			return __( 'Connection: the Gorilla Search service', 'gorilla-search' );
		}
		$name = Setup::plan_name( $plan );
		/* translators: %s: the plan's name, such as Large. */
		return sprintf( __( 'Connection: the Gorilla Search service (%s)', 'gorilla-search' ), '' !== $name ? $name : $plan );
	}

	/**
	 * Why plugin updates cannot be installed on an own server whose licence is not activated for this site, in the
	 * reason's own words, or '': the line of the module that activates it (gorilla_search_activation_line); none
	 * without one.
	 *
	 * @return string
	 */
	public static function activation_line() {
		return (string) apply_filters( 'gorilla_search_activation_line', '' );
	}

	/**
	 * Whether searches are counted now (the weekly count and the found-nothing count): only while Gorilla Search answers
	 * the results pages, judged directly, not from the first line: live, not paused, connected and not stopped, the
	 * breaker closed. One rule for Overview's strip and its found-nothing group.
	 *
	 * @param array $settings The settings.
	 * @return bool
	 */
	public static function counting( array $settings ) {
		return ! empty( $settings['live'] ) && empty( $settings['paused'] ) && null !== Connection::get() && ! self::falling_back();
	}

	/**
	 * Whether search has not been live yet (neither live nor paused): Overview's cards and the support text then show
	 * no figures (one rule).
	 *
	 * @return bool
	 */
	public static function before_first_live() {
		return ! Settings::get( 'live' ) && ! Settings::get( 'paused' );
	}

	/**
	 * What Overview's cards and Copy for support show, worked out once (Tools and Help print the same text).
	 *
	 * @param string $state The first line's words.
	 * @return array{state:string,numbers:array,waiting:int|null,synced:int,repair:string,problems:array}
	 */
	public static function values( $state ) {
		// Stopped, or before search is first live: no figures, as Overview's cards show none then.
		$none = null === Connection::get() || self::before_first_live();
		return array(
			'state'    => (string) $state,
			'numbers'  => $none ? array() : self::numbers(),
			'waiting'  => $none ? null : self::waiting(),
			'synced'   => $none ? 0 : self::last_synced(),
			'repair'   => $none ? '' : self::repair_line(),
			'problems' => self::problems(),
		);
	}

	/**
	 * What search runs on, for Overview's "Runs on" line and the Connection tab: hosted, cloud or own;
	 * '' when not connected. Typesense Cloud is an own connection whose host ends in .typesense.net. The words are
	 * print_runs_on()'s.
	 *
	 * @return string
	 */
	public static function runs_on() {
		$view = Connection::public_view();
		if ( ! isset( $view['source'] ) ) {
			return '';
		}
		if ( 'hosted' === $view['source'] ) {
			return 'hosted';
		}
		return self::is_cloud( (string) $view['host'] ) ? 'cloud' : 'own';
	}

	/**
	 * Prints the "Runs on" line with its link to the Connection tab, one translatable sentence each with the link as a
	 * placeholder, so a translation may place it (no sentence built from pieces); escaped where it is printed. Nothing
	 * when no connection is stored.
	 *
	 * @param string $url  The Connection tab's address.
	 * @param string $text The link's words.
	 */
	public static function print_runs_on( $url, $text ) {
		$kind = self::runs_on();
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>';
		$html = '';
		if ( 'hosted' === $kind ) {
			$view = Connection::public_view();
			$plan = Setup::plan_name( $view['plan'] );
			$plan = '' !== $plan ? $plan : (string) $view['plan'];
			if ( Setup::is_own_server( $view['plan'] ) ) {
				/* translators: 1: the plan's name, such as "Own server, 2 CPU", 2: a link to the Connection tab. */
				$html = sprintf( esc_html__( 'Runs on the Gorilla Search service: %1$s. %2$s', 'gorilla-search' ), esc_html( $plan ), $link );
			} elseif ( '' !== $plan ) {
				/* translators: 1: the plan's name, such as Large, 2: a link to the Connection tab. */
				$html = sprintf( esc_html__( 'Runs on the Gorilla Search %1$s plan. %2$s', 'gorilla-search' ), esc_html( $plan ), $link );
			} else {
				/* translators: %s: a link to the Connection tab. */
				$html = sprintf( esc_html__( 'Runs on the Gorilla Search service. %s', 'gorilla-search' ), $link );
			}
		} elseif ( 'cloud' === $kind ) {
			/* translators: %s: a link to the Connection tab. */
			$html = sprintf( esc_html__( 'Runs on your Typesense Cloud cluster. %s', 'gorilla-search' ), $link );
		} elseif ( 'own' === $kind ) {
			/* translators: %s: a link to the Connection tab. */
			$html = sprintf( esc_html__( 'Runs on your own Typesense server. %s', 'gorilla-search' ), $link );
		}
		echo wp_kses( $html, array( 'a' => array( 'href' => true ) ) );
	}

	/**
	 * Whether a host is a Typesense Cloud cluster (its addresses end in .typesense.net).
	 *
	 * @param string $host The connection's host.
	 * @return bool
	 */
	public static function is_cloud( $host ) {
		$host = strtolower( rtrim( (string) $host, '.' ) );
		return '.typesense.net' === substr( $host, -14 );
	}

	/**
	 * The day the plan ends, when the service said it ends and that day is still to come (the licence_expired notice of
	 * Licence::notices()), else 0. Until then search works: it is never called expired before that day.
	 *
	 * @return int Unix time, or 0.
	 */
	public static function plan_ends() {
		foreach ( Licence::notices() as $notice ) {
			if ( 'licence_expired' === $notice['code'] && (int) $notice['until'] > time() ) {
				return (int) $notice['until'];
			}
		}
		return 0;
	}

	/**
	 * The plan-ending words, the one text for Overview's live card and the notice on the other tabs: when it ends and in
	 * how many days, then the advice. Plans renew by themselves, so the advice is the payment method, not "renew".
	 *
	 * @param int $until The day the plan ends (plan_ends()).
	 * @return array{0:string,1:string} The date line, the advice.
	 */
	public static function plan_ends_words( $until ) {
		$days = max( 1, (int) ceil( ( (int) $until - time() ) / DAY_IN_SECONDS ) );
		return array(
			sprintf(
				/* translators: 1: a date in the site's format, 2: how long until then, such as "in 3 days". */
				__( 'Your Gorilla Search plan ends on %1$s (%2$s).', 'gorilla-search' ),
				wp_date( (string) get_option( 'date_format' ), (int) $until ),
				/* translators: %s: a number of days. */
				sprintf( _n( 'in %s day', 'in %s days', $days, 'gorilla-search' ), number_format_i18n( $days ) )
			),
			// What to check before the plan renews.
			__( 'Plans renew by themselves: check that the payment method in your account is up to date.', 'gorilla-search' ),
		);
	}

	/**
	 * The words while the plan's end date has passed (or the service gave none) and search still works: it has not
	 * renewed yet, never "expired" or "renew" while search works; "ended" is for a stopped store only.
	 *
	 * @return array{0:string,1:string} The state, the advice.
	 */
	public static function plan_overdue_words() {
		return array(
			__( 'Your Gorilla Search plan has not renewed yet, and search keeps working for now.', 'gorilla-search' ),
			__( 'It renews by itself once your payment method works: check that it is up to date in your account.', 'gorilla-search' ),
		);
	}

	/**
	 * The daily check's last result for the Connection tab's row: the row's
	 * label with when it ran ("Daily check, today at 03:12"), the value ("1,248 checked, none missing") and its tone
	 * for the dot before the value (good: none missing; warn: something was missing, out of date or removed; '': not
	 * run yet, no dot). The full sentence stays in Copy for support (repair_line()).
	 *
	 * @return array{0:string,1:string,2:string} The label, the value, the tone.
	 */
	public static function daily_check_parts() {
		list( $sum, $time ) = self::repair_sum();
		if ( 0 === $time ) {
			return array( __( 'Daily check', 'gorilla-search' ), __( 'Not run yet', 'gorilla-search' ), '' );
		}
		$label = wp_date( 'Y-m-d', $time ) === wp_date( 'Y-m-d' )
			/* translators: %s: a time of day in the site's format. */
			? sprintf( __( 'Daily check, today at %s', 'gorilla-search' ), wp_date( (string) get_option( 'time_format' ), $time ) )
			/* translators: %s: a date and time in the site's format. */
			: sprintf( __( 'Daily check, %s', 'gorilla-search' ), self::when( $time ) );
		if ( 0 === $sum['missing'] + $sum['stale'] + $sum['stray'] ) {
			/* translators: %s: how many items were checked. */
			return array( $label, sprintf( __( '%s checked, none missing', 'gorilla-search' ), number_format_i18n( $sum['checked'] ) ), 'good' );
		}
		return array(
			$label,
			sprintf(
				/* translators: 1: checked, 2: missing, 3: out of date, 4: removed. */
				__( '%1$s checked, %2$s missing, %3$s out of date (sent again), %4$s removed', 'gorilla-search' ),
				number_format_i18n( $sum['checked'] ),
				number_format_i18n( $sum['missing'] ),
				number_format_i18n( $sum['stale'] ),
				number_format_i18n( $sum['stray'] )
			),
			'warn',
		);
	}

	/**
	 * Rebuild search index (admin-post gorilla_search_rebuild): the page's capability, then the nonce. Then, in one
	 * order: no usable connection, rebuild_not_now; no background-task library wired, rebuild_no_background; a build
	 * runs, rebuild_running; nothing chosen,
	 * rebuild_nothing_chosen; inside the hour (next_rebuild()), rebuild_cooldown; without confirm=1 back to the Tools
	 * tab's confirm card; confirmed, a forced rebuild of every chosen source is queued and the page says so. Search goes on
	 * as it is now until each new index is complete. With force=1 (Rebuild anyway) the hour and a stalled build are
	 * passed (rebuild_refusal()), never the capability, the nonce, the floor after the last start (next_forced()) or
	 * any other refusal; the confirm card keeps the flag.
	 */
	public static function handle_rebuild() {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REBUILD );
		// What this request knows of queued starts is read afresh.
		self::forget();
		// Rebuild lives on the Tools tab: its notices and its confirm card are shown there.
		$status = Page::url( 'tools' );
		// The capability and the nonce are checked above.
		$force  = isset( $_POST['force'] ) && is_string( $_POST['force'] ) && '1' === sanitize_key( wp_unslash( $_POST['force'] ) );
		$refuse = self::rebuild_refusal( $force );
		if ( '' !== $refuse ) {
			wp_safe_redirect( add_query_arg( 'gs_notice', $refuse, $status ) );
			exit;
		}
		$confirm = isset( $_POST['confirm'] ) && is_string( $_POST['confirm'] ) ? sanitize_key( wp_unslash( $_POST['confirm'] ) ) : '';
		if ( '1' !== $confirm ) {
			// Rebuild anyway's confirm card keeps the flag, so its question says why the press goes past the wait.
			$card = add_query_arg( 'gs_confirm', 'rebuild', $status );
			wp_safe_redirect( $force ? add_query_arg( 'gs_force', '1', $card ) : $card );
			exit;
		}
		foreach ( self::chosen() as $name ) {
			Indexer::queue_rebuild( $name );
		}
		wp_safe_redirect( add_query_arg( 'gs_notice', 'rebuild_queued', $status ) );
		exit;
	}

	/**
	 * Why Rebuild search index would be refused now, as its notice code, or '' when a press would start it: the one
	 * order of checks for the handler and the confirm card. No usable connection; no Action Scheduler loaded (nothing
	 * would run the rebuild, and the page says the plugin is needed instead); a build runs (one at a time: a forced start would throw it away); nothing chosen; inside the hour (a
	 * press rebuilds everything chosen, once every chosen source is out of its hour; one that failed or stopped is,
	 * and the recovery restarts it by itself meanwhile). $force (Rebuild anyway) passes only the hour, from
	 * FORCE_FLOOR after the last start on (next_forced()), and a build that stopped moving (stalled(): its forced
	 * start replaces it, the floor included); every other refusal stays.
	 *
	 * @param bool $force Rebuild anyway: the hour and a stalled build do not hold the press.
	 * @return string
	 */
	public static function rebuild_refusal( $force = false ) {
		if ( null === Connection::get() ) {
			return 'rebuild_not_now';
		}
		if ( ! Plugin::background() ) {
			return 'rebuild_no_background';
		}
		if ( self::building() && ! ( $force && self::stalled() ) ) {
			return 'rebuild_running';
		}
		if ( ! self::chosen() ) {
			return 'rebuild_nothing_chosen';
		}
		if ( $force ) {
			// Rebuild anyway passes the hour, never the floor after the last start (its own notice: a build began
			// less than 10 minutes ago, and the Tools tab shows when the press comes back). A stalled build is what
			// Rebuild anyway exists for: the floor does not hold it, as anyway() offers it while a build runs.
			if ( self::stalled() ) {
				return '';
			}
			return self::next_forced() > 0 ? 'rebuild_forced_wait' : '';
		}
		return self::next_rebuild() > 0 ? 'rebuild_cooldown' : '';
	}

	/** The floor between two forced rebuilds (Rebuild anyway): seconds after the last build's start. */
	const FORCE_FLOOR = 600;

	/**
	 * When Rebuild anyway can pass the hour: FORCE_FLOOR after the last chosen source's build started (the start
	 * next_rebuild() counts its hour from), so two forced rebuilds are never closer than that; 0 when it can now
	 * (outside the hour there is nothing to pass, and the ordinary press holds).
	 *
	 * @return int Unix time, or 0 for now.
	 */
	public static function next_forced() {
		$next = self::next_rebuild();
		if ( $next <= 0 ) {
			return 0;
		}
		$at = $next - Indexer::REBUILD_COOLDOWN + self::FORCE_FLOOR;
		return $at > time() ? $at : 0;
	}

	/**
	 * Whether the build that runs has stopped moving, so Rebuild anyway may replace it: at least one source of this
	 * edition is running and every running one is Indexer::stalled() (no move for Indexer::STALLED_AFTER), and no start
	 * is queued (a queued start waits for the background work, and a forced one would queue nothing new).
	 *
	 * @return bool
	 */
	public static function stalled() {
		$sources = Sources::all();
		if ( array() !== array_intersect_key( self::starts(), array_merge( array( '*' => true ), $sources ) ) ) {
			return false;
		}
		$running = false;
		foreach ( self::index_state() as $name => $state ) {
			if ( ! isset( $sources[ $name ] ) || ! is_array( $state ) || ! isset( $state['status'] ) || 'running' !== $state['status'] ) {
				continue;
			}
			if ( ! Indexer::stalled( $state ) ) {
				return false;
			}
			$running = true;
		}
		return $running;
	}

	/**
	 * What Rebuild anyway goes past now, for its line and its confirm question: 'stalled' (a build that stopped
	 * moving), 'hour' (a build began less than an hour ago, and at least FORCE_FLOOR ago), or '' (nothing: a press is
	 * an ordinary one, or the floor after the last start still holds).
	 *
	 * @return string
	 */
	public static function anyway() {
		if ( self::building() ) {
			return self::stalled() ? 'stalled' : '';
		}
		// Inside the floor after the last start there is nothing to offer yet (next_forced() says when).
		return self::next_rebuild() > 0 && 0 === self::next_forced() ? 'hour' : '';
	}

	/**
	 * Minutes without a move before a build counts as stopped (Indexer::STALLED_AFTER), for the words that say so.
	 *
	 * @return int
	 */
	public static function stalled_minutes() {
		return (int) ( Indexer::STALLED_AFTER / MINUTE_IN_SECONDS );
	}

	/**
	 * Whether a chosen source's index stopped in the one way the recovery leaves alone (Indexer::restarts() false:
	 * an older collection has the alias's name), so only support can make search live.
	 *
	 * @return bool
	 */
	public static function needs_support() {
		$state = self::index_state();
		foreach ( self::chosen() as $name ) {
			if ( isset( $state[ $name ] ) && is_array( $state[ $name ] ) && Indexer::stopped_for_good( $state[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The time of day Rebuild search index can be pressed again, in the site's zone (always within the hour).
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function clock( $time ) {
		$format = (string) get_option( 'time_format' );
		// Rounded up to the minute, with the minutes shown (a format without them, or none, reads H:i): the time shown
		// is never before the moment it names.
		$format = false === strpos( $format, 'i' ) ? 'H:i' : $format;
		return (string) wp_date( $format, (int) ( ceil( (int) $time / 60 ) * 60 ) );
	}

	/**
	 * When Rebuild search index can be pressed again: the one rule for the button, its handler and the
	 * missing-items line. A press rebuilds every chosen source, so it waits until the last of them is out of its hour
	 * (0: now).
	 *
	 * @return int Unix time, or 0 for now.
	 */
	public static function next_rebuild() {
		$state = self::index_state();
		$last  = 0;
		foreach ( self::chosen() as $name ) {
			$last = max( $last, Indexer::rebuild_allowed_at( $name, $state ) );
		}
		return $last;
	}
}
