<?php
/**
 * File: includes/Admin/Indexing.php
 * Version: 0.1.8
 * Description: The indexing screen's second layout: the model under it and the two
 *              pieces outside the plugin's page, all behind one switch (redesign(), off in this version; while it is
 *              off every screen stays as it is):
 *              - model(): a build's phase (getting ready, sending, finishing, live, stopped), its percentage from the
 *                first second (getting ready moves from 1 to 3 percent, then the items sent, at most 99 until search
 *                is live; a source done in this build while another still gets ready keeps the build sending, and a
 *                source getting ready counts its last known total, so the percentage does not fall back), the time
 *                left from the rate measured since the running sources started (none while a running source's state
 *                has not moved for ETA_STALE seconds; in hours above HOURS_AFTER minutes), and the three steps'
 *                states; poll_fields() puts it in the progress poll's answer;
 *              - the admin bar item while an index is built ("Gorilla Search: indexing 58%", every screen and the
 *                site itself, for the page's capability; its words say it all, with no hover text): an autoloaded
 *                flag (FLAG, '1' or '0', always present: Activation::add_rows()) mirrors whether a source runs, kept
 *                by note_state() on every write of the index state and written only when it changes, so a page that
 *                builds nothing reads no more than the autoloaded options; only while it is '1' is the item built,
 *                from the same model as the card (Page::progress() of the chosen sources). No item while every
 *                source is still getting ready (the flag follows a running source; getting ready is short, and a
 *                queued start is only known from the queue, one more query on every page). WordPress shows only its
 *                own items in the admin bar under 783 pixels, so the item does not show on a phone;
 *              - note_live() keeps the time search first went live (LIVE_SINCE, written once; 0 for a site that was
 *                live before this version, or that had built an index before it: note_returning()).
 *              Every new word of the redesign is here (words(), eta_words()), so a change to them is made in one
 *              place.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Repair;
use GorillaSearch\Core\Settings;
use GorillaSearch\Plugin;

/**
 * The indexing screen's model and its admin bar item.
 */
final class Indexing {

	/** Autoloaded and always present: '1' while a source of this edition runs, else '0' (note_state()). */
	const FLAG = 'gorilla_search_indexing';

	/** When search first went live (Unix time, written once, not autoloaded; 0: live before this version). */
	const LIVE_SINCE = 'gorilla_search_live_since';


	/** The admin bar item's id. */
	const BAR_ID = 'gorilla-search-indexing';

	/** The percentage while getting ready: from READY_MIN, one more every READY_STEP seconds, up to READY_MAX. */
	const READY_MIN = 1;

	/** The highest percentage while getting ready, and the lowest once items are sent. */
	const READY_MAX = 3;

	/** Seconds per percent while getting ready. */
	const READY_STEP = 30;

	/** Seconds of sending before a time left is said (the first batches' rate says little). */
	const ETA_AFTER = 20;

	/** A source last active within this many seconds before the build's first running source started is part of it. */
	const SAME_BUILD = 600;

	/** Seconds without a write of a running source's state after which no time left is said (it looks stalled). */
	const ETA_STALE = 300;

	/** Minutes left above which the time left is said in hours. */
	const HOURS_AFTER = 90;

	/**
	 * The switch: the redesigned indexing screen and its admin bar item. Off in this version, so neither shows; a
	 * later version turns it on here.
	 *
	 * @var bool
	 */
	private static $redesign = false;

	/**
	 * Whether the redesign shows.
	 *
	 * @return bool
	 */
	public static function redesign() {
		return self::$redesign;
	}

	// --- the words --------------------------------------------------------------------------------------------------

	/**
	 * Every fixed word of the redesign, in one place.
	 *
	 * @return array<string,string>
	 */
	public static function words() {
		return array(
			'close_shop'    => __( 'You can close this page: indexing goes on in the background, and your shop keeps its own search until search goes live.', 'gorilla-search' ),
			'close_site'    => __( 'You can close this page: indexing goes on in the background, and your site keeps its own search until search goes live.', 'gorilla-search' ),
			'close_rebuild' => __( 'You can close this page: indexing goes on in the background.', 'gorilla-search' ),
			'new_status'    => __( 'Show the new status', 'gorilla-search' ),
			// The current step's own label ends "(now)" and carries aria-current, so it has no hidden word.
			'step_done'     => __( 'Done:', 'gorilla-search' ),
			'step_next'     => __( 'Next:', 'gorilla-search' ),
			/* translators: %s: a number from 0 to 100. Write the percent sign as your language writes a percentage. */
			'percent'       => _x( '%s%%', 'a percentage', 'gorilla-search' ),
			/* translators: %s: how much of the search index is built, a percentage (for example 58%). */
			'bar'           => __( 'Gorilla Search: indexing %s', 'gorilla-search' ),
		);
	}

	/**
	 * The time left in words ("About 4 minutes left.", above HOURS_AFTER minutes "About 5 hours left."), or '' when
	 * none is known.
	 *
	 * @param int $seconds Seconds left (0: unknown).
	 * @return string
	 */
	public static function eta_words( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds <= 0 ) {
			return '';
		}
		if ( $seconds > self::HOURS_AFTER * MINUTE_IN_SECONDS ) {
			$hours = max( 2, (int) round( $seconds / HOUR_IN_SECONDS ) );
			/* translators: %s: a number of hours. */
			return sprintf( _n( 'About %s hour left.', 'About %s hours left.', $hours, 'gorilla-search' ), number_format_i18n( $hours ) );
		}
		$minutes = max( 1, (int) ceil( $seconds / 60 ) );
		/* translators: %s: a number of minutes. */
		return sprintf( _n( 'About %s minute left.', 'About %s minutes left.', $minutes, 'gorilla-search' ), number_format_i18n( $minutes ) );
	}

	/**
	 * A percentage in words ("58%", as the language writes it).
	 *
	 * @param int $percent The percentage.
	 * @return string
	 */
	public static function percent_words( $percent ) {
		$words = self::words();
		return sprintf( $words['percent'], number_format_i18n( (int) $percent ) );
	}

	/**
	 * The one line under the bar: the page can be closed, and on the first index that the site keeps its own search
	 * meanwhile.
	 *
	 * @param bool $first Search has not been live yet (the first index).
	 * @param bool $store The site is a store.
	 * @return string
	 */
	public static function close_line( $first, $store ) {
		$words = self::words();
		if ( ! $first ) {
			return $words['close_rebuild'];
		}
		return $store ? $words['close_shop'] : $words['close_site'];
	}

	// --- the model --------------------------------------------------------------------------------------------------

	/**
	 * The build as the redesigned screen draws it, from Page::progress()'s answer and the index state.
	 *
	 * @param array    $progress    A Page::progress() answer.
	 * @param array    $state       The index state (Indexer::state()), for when each source started.
	 * @param int|null $ready_since When getting ready began (Unix time; 0 unknown; null: the connection's time on the
	 *                              first index).
	 * @param int|null $now         The time now (null: time()).
	 * @return array{phase:string,percent:int,eta:int,steps:string[]}
	 */
	public static function model( array $progress, array $state, $ready_since = null, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$phase   = self::phase( $progress );
		$sources = isset( $progress['sources'] ) ? (array) $progress['sources'] : array();
		$waiting = array();
		foreach ( $sources as $name => $source ) {
			if ( isset( $source['status'] ) && 'ready' === $source['status'] ) {
				$waiting[] = (string) $name;
			}
		}
		$sums = self::sums( $state, array_keys( $sources ), $waiting );
		if ( 'ready' === $phase && $sums['sent'] > 0 && $sums['last'] >= $now - self::SAME_BUILD ) {
			// A source of this build is done and another is still getting ready: still sending, so the percentage
			// keeps what was sent and never falls back to getting ready's 1 to 3.
			$phase = 'sending';
		}
		$ready = 0;
		if ( 'ready' === $phase ) {
			if ( null === $ready_since ) {
				$ready_since = self::ready_since();
			}
			$ready = $ready_since > 0 ? max( 0, $now - (int) $ready_since ) : 0;
		}
		return array(
			'phase'   => $phase,
			'percent' => self::percent( $phase, $sums['sent'], $sums['total'], $ready ),
			'eta'     => 'sending' === $phase ? self::eta( $sums, $now ) : 0,
			'steps'   => self::steps( $phase ),
		);
	}

	/**
	 * The fields the progress poll adds to its answer while the redesign shows (Page::handle_progress()).
	 *
	 * @param array $progress A Page::progress() answer.
	 * @return array{phase:string,percent:int,percent_words:string,eta_words:string,steps:string[]}
	 */
	public static function poll_fields( array $progress ) {
		$model = self::model( $progress, Indexer::state() );
		return array(
			'phase'         => $model['phase'],
			'percent'       => $model['percent'],
			'percent_words' => self::percent_words( $model['percent'] ),
			'eta_words'     => self::eta_words( $model['eta'] ),
			'steps'         => $model['steps'],
		);
	}

	/**
	 * The build's phase: ready (every active source getting ready), sending (a source runs), finishing (every source
	 * done, search not live yet), live, stopped, or idle. model() also counts as sending a source done within this
	 * build while another is still getting ready.
	 *
	 * @param array $progress A Page::progress() answer.
	 * @return string
	 */
	public static function phase( array $progress ) {
		if ( empty( $progress['indexing'] ) ) {
			if ( ! empty( $progress['live'] ) ) {
				return 'live';
			}
			return empty( $progress['stopped'] ) ? 'idle' : 'stopped';
		}
		$statuses = array();
		foreach ( isset( $progress['sources'] ) ? (array) $progress['sources'] : array() as $source ) {
			$statuses[] = isset( $source['status'] ) ? (string) $source['status'] : '';
		}
		if ( in_array( 'running', $statuses, true ) ) {
			return 'sending';
		}
		return in_array( 'ready', $statuses, true ) ? 'ready' : 'finishing';
	}

	/**
	 * The percentage: getting ready moves from READY_MIN to READY_MAX; sending follows the items sent, never under
	 * READY_MAX (so the bar never goes back) and at most 99; finishing 99; live 100; stopped where it stopped.
	 *
	 * @param string $phase A phase().
	 * @param int    $sent  Items sent in this build.
	 * @param int    $total Items this build sends.
	 * @param int    $ready Seconds spent getting ready.
	 * @return int
	 */
	public static function percent( $phase, $sent, $total, $ready = 0 ) {
		$sent  = max( 0, (int) $sent );
		$total = max( 0, (int) $total );
		switch ( $phase ) {
			case 'live':
				return 100;
			case 'finishing':
				return 99;
			case 'ready':
				return min( self::READY_MAX, self::READY_MIN + intdiv( max( 0, (int) $ready ), self::READY_STEP ) );
			case 'sending':
				return $total > 0 ? max( self::READY_MAX, min( 99, intdiv( min( $sent, $total ) * 100, $total ) ) ) : self::READY_MAX;
			case 'stopped':
				return $total > 0 ? min( 99, intdiv( min( $sent, $total ) * 100, $total ) ) : 0;
		}
		return 0;
	}

	/**
	 * The three steps' states (connected, building, live), whatever the screen shows of them.
	 *
	 * @param string $phase A phase().
	 * @return string[]
	 */
	public static function steps( $phase ) {
		return 'live' === $phase ? array( 'done', 'done', 'done' ) : array( 'done', 'current', 'next' );
	}

	/**
	 * This build's counts from the index state, for the chosen sources $names: the running sources, and those done or
	 * stopped since shortly before the first of them started (their last write, so a source done earlier in the same
	 * build keeps its items and the bar never goes back when it ends); with none running, the latest stopped or done
	 * build. A source getting ready ($waiting) sends nothing yet: its state is the last build's, so only that build's
	 * total counts, as what it will send. The running sources' own counts, start and last write give the rate.
	 *
	 * @param array    $state   The index state.
	 * @param string[] $names   The chosen sources' names.
	 * @param string[] $waiting The names among them getting ready (a start queued, or no state yet).
	 * @return array{sent:int,total:int,run_sent:int,run_total:int,run_from:int,run_seen:int,last:int}
	 */
	public static function sums( array $state, array $names, array $waiting = array() ) {
		$rows   = array();
		$anchor = 0;
		$run    = 0;
		$seen   = 0;
		$ahead  = 0;
		foreach ( $names as $name ) {
			if ( ! isset( $state[ $name ] ) || ! is_array( $state[ $name ] ) ) {
				continue;
			}
			$row     = $state[ $name ];
			$status  = isset( $row['status'] ) ? (string) $row['status'] : '';
			$started = isset( $row['started'] ) ? (int) $row['started'] : 0;
			$indexed = isset( $row['indexed'] ) ? max( 0, (int) $row['indexed'] ) : 0;
			// Edits made during the build can take the count past the total read at its start.
			$total = max( isset( $row['total'] ) ? max( 0, (int) $row['total'] ) : 0, $indexed );
			if ( in_array( $name, $waiting, true ) ) {
				$ahead += $total;
				continue;
			}
			if ( ! in_array( $status, array( 'running', 'done', 'failed', 'incomplete' ), true ) ) {
				continue;
			}
			// The source's last sign of life: its last write of the state, its end, or its start.
			$last          = max( $started, isset( $row['finished'] ) ? (int) $row['finished'] : 0, isset( $row['updated'] ) ? (int) $row['updated'] : 0 );
			$rows[ $name ] = array( $status, $last, $indexed, $total );
			if ( 'running' === $status && $started > 0 ) {
				$run  = 0 === $run ? $started : min( $run, $started );
				$seen = 0 === $seen ? $last : min( $seen, $last );
			}
			$anchor = max( $anchor, $started );
		}
		// With a source running, the build began when its first running source started; else the latest build.
		$anchor = $run > 0 ? $run : $anchor;
		$sums   = array(
			'sent'      => 0,
			'total'     => $ahead,
			'run_sent'  => 0,
			'run_total' => 0,
			'run_from'  => $run,
			'run_seen'  => $seen,
			'last'      => 0,
		);
		foreach ( $rows as $row ) {
			list( $status, $last, $indexed, $total ) = $row;
			if ( 'running' === $status ) {
				$sums['run_sent']  += $indexed;
				$sums['run_total'] += $total;
			} elseif ( $last < $anchor - self::SAME_BUILD ) {
				// An earlier build's source.
				continue;
			}
			// A done source counts whole (skipped documents leave its count under the total read at its start).
			$sums['sent']  += 'done' === $status ? $total : $indexed;
			$sums['total'] += $total;
			$sums['last']   = max( $sums['last'], $last );
		}
		return $sums;
	}

	/**
	 * Seconds left at the rate measured since the running sources started, or 0 when it says nothing yet, or while a
	 * running source's state has not been written for ETA_STALE seconds (stalled: its time left would only grow).
	 *
	 * @param array{sent:int,total:int,run_sent:int,run_total:int,run_from:int,run_seen?:int} $sums A sums() answer.
	 * @param int                                                                             $now  The time now.
	 * @return int
	 */
	public static function eta( array $sums, $now ) {
		$elapsed = (int) $now - (int) $sums['run_from'];
		$left    = (int) $sums['run_total'] - (int) $sums['run_sent'];
		if ( (int) $sums['run_from'] <= 0 || $elapsed < self::ETA_AFTER || (int) $sums['run_sent'] <= 0 || $left <= 0 ) {
			return 0;
		}
		if ( ! empty( $sums['run_seen'] ) && (int) $now - (int) $sums['run_seen'] > self::ETA_STALE ) {
			return 0;
		}
		return (int) ceil( $left * $elapsed / (int) $sums['run_sent'] );
	}

	/**
	 * When the first index began getting ready: the time the store connected, while search has not been live yet; else
	 * unknown (0).
	 *
	 * @return int
	 */
	private static function ready_since() {
		if ( ! Status::before_first_live() ) {
			return 0;
		}
		$connection = Connection::get();
		return null !== $connection && isset( $connection['connected_at'] ) ? (int) $connection['connected_at'] : 0;
	}

	// --- the admin bar ------------------------------------------------------------------------------------------------

	/**
	 * Keeps FLAG in step with the index state (update_option_ and add_option_ of the index state): '1' while a source
	 * of this edition runs, else '0'; written only when that changes (and once when the row is missing), so it stays
	 * present and autoloaded and no request reads it from the database.
	 *
	 * @param mixed $old_value The state before (or, on add_option_, the option's name).
	 * @param mixed $value     The state now.
	 */
	public static function note_state( $old_value, $value ) {
		$want = is_array( $value ) && Indexer::running( $value ) ? '1' : '0';
		$have = (string) get_option( self::FLAG, '' );
		if ( $have !== $want ) {
			update_option( self::FLAG, $want, true );
		}
	}

	/**
	 * The admin bar item's data while an index is built, for a user with the page's capability: array( title, href ),
	 * or null. Reads the index state only while FLAG is '1' (a flag the state no longer bears out is set to '0'), and
	 * then draws the same model as Overview's card: Page::progress() of the chosen sources.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function bar_item() {
		if ( ! current_user_can( Page::capability() ) || '1' !== (string) get_option( self::FLAG, '0' ) ) {
			return null;
		}
		$state = Indexer::state();
		if ( ! Indexer::running( $state ) ) {
			update_option( self::FLAG, '0', true );
			return null;
		}
		$model = self::model( Page::progress( null, null, $state ), $state );
		if ( ! in_array( $model['phase'], array( 'ready', 'sending', 'finishing' ), true ) ) {
			// Nothing of the chosen sources is being built (a source no longer chosen still runs out).
			return null;
		}
		$words = self::words();
		return array( sprintf( $words['bar'], self::percent_words( $model['percent'] ) ), Page::url( 'overview' ) );
	}

	/**
	 * The admin bar item while an index is built (admin_bar_menu), when the redesign shows. Its words are all there is
	 * (no hover text, which a keyboard or a touch screen cannot reach); it is drawn when the page loads.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::redesign() ) {
			return;
		}
		$item = self::bar_item();
		if ( null === $item ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => self::BAR_ID,
				'title' => '<span class="ab-icon dashicons dashicons-search" aria-hidden="true"></span><span class="ab-label">' . esc_html( $item[0] ) . '</span>',
				'href'  => esc_url( $item[1] ),
			)
		);
	}

	// --- when search first went live -----------------------------------------------------------------------------------

	/**
	 * Keeps the time search first went live (update_option_ of the settings): written once, when live turns on; a
	 * save while search was already live and nothing is kept yet (a site live before this version) keeps 0.
	 *
	 * @param mixed $old_value The settings before.
	 * @param mixed $value     The settings now.
	 */
	public static function note_live( $old_value, $value ) {
		$was = is_array( $old_value ) && ! empty( $old_value['live'] );
		$is  = is_array( $value ) && ! empty( $value['live'] );
		if ( ( ! $was && ! $is ) || false !== get_option( self::LIVE_SINCE, false ) ) {
			return;
		}
		add_option( self::LIVE_SINCE, $was ? 0 : time(), '', false );
	}

	/**
	 * At the update from an earlier version (Upgrade::maybe_run()): a site that is live, or that has built an index
	 * before, keeps 0 as the time search first went live, so going live again (a reconnect, a switch of edition) is not
	 * a first time.
	 */
	public static function note_returning() {
		if ( false !== get_option( self::LIVE_SINCE, false ) ) {
			return;
		}
		if ( Settings::get( 'live' ) || Repair::built() ) {
			add_option( self::LIVE_SINCE, 0, '', false );
		}
	}

	/**
	 * Keeps the time search first went live when the settings row is first added live (add_option_ of the settings).
	 *
	 * @param string $option The option's name.
	 * @param mixed  $value  The settings.
	 */
	public static function note_live_added( $option, $value ) {
		self::note_live( array(), $value );
	}

	// --- the page ---------------------------------------------------------------------------------------------------

	/**
	 * Whether Overview draws the redesign's close line, which also says the site keeps its own search meanwhile (so
	 * the card's own sentence about it is left out): the redesign shows and an index is being built.
	 *
	 * @param array|null $progress A Page::progress() answer, or null (stopped).
	 * @return bool
	 */
	public static function says_close( $progress ) {
		return self::redesign() && is_array( $progress ) && ! empty( $progress['indexing'] );
	}

	/**
	 * Whether the page leaves out the "Connected." notice above the tabs, on Overview, for the plain connected notice:
	 * while a first index runs, since its first step says "Connected" (the redesign's steps, and today's steps when they
	 * are drawn: a first index that is indexing), and the notice would stand out of date above "Search is live" once the
	 * build ends; and where search is live already (a small site's index is built at once), since "goes into search
	 * next" would stand above "Search is live".
	 *
	 * @param string $view   The view shown.
	 * @param string $notice The notice code in the address.
	 * @param string $detail The notice's detail.
	 * @return bool
	 */
	public static function hides_connected_notice( $view, $notice, $detail ) {
		if ( 'overview' !== $view || 'connected' !== $notice || '' !== (string) $detail ) {
			return false;
		}
		if ( self::redesign() && Status::before_first_live() && Plugin::background() ) {
			return true;
		}
		if ( Status::before_first_live() && Plugin::background() && null !== Connection::get() ) {
			// The same answer Overview draws its steps from (views/tab-overview.php). Without background work the
			// notice stays: it says why nothing is built yet.
			$progress = Page::progress( true, Status::starts(), Status::index_state(), Status::chosen() );
			if ( ! empty( $progress['indexing'] ) ) {
				return true;
			}
		}
		return 'live' === Status::first_line( Settings::get() )[0];
	}
}
