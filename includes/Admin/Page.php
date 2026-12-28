<?php
/**
 * File: includes/Admin/Page.php
 * Version: 0.2.138
 * Description: The one admin page: WooCommerce > Search on a store, Settings > Search otherwise. The welcome
 *              screen until a connection exists, then the tabs Overview, Settings, Connection, Statistics (Pro's
 *              statistics; the free edition has no Statistics tab: tabs() leaves it out, an old address of it
 *              opens Overview and url() leads there), Tools and Help (the old names Status, Search and Advanced open
 *              their new tab), chosen by a whitelisted ?tab=. The
 *              setup views, the notices, the index's progress and its poll, the background and plan notices
 *              outside the page (notice_pages(), status_screen()), and
 *              the header's links live here too. Each tab's form posts to options.php with its
 *              _form name, so the one sanitizer changes only that form's settings. Views are fixed files: a tab
 *              name never becomes a path. The free plan's lines, the service's size notices and the plan's connect
 *              words come from PlanNotices, their one table of words. The header names a plan of the service in a
 *              small neutral pill ("Large plan", plan_pill()); the free edition's row on the Plugins screen offers Pro
 *              in one plain link until Gorilla Search Pro is installed (action_links()). The view ?tab=prefix asks
 *              which prefix an own-server connect uses when its prefix holds another site's index
 *              (views/prefix-in-use.php, PrefixInUse).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Edition;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Indexer;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Sources;
use GorillaSearch\Core\Licence;
use GorillaSearch\Core\LicenceKeys;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Request;
use GorillaSearch\Core\Settings;
use GorillaSearch\Core\Upgrade;
use GorillaSearch\Plugin;

/**
 * The admin page.
 */
final class Page {

	const SLUG = 'gorilla-search';

	const TABS = array( 'overview', 'settings', 'connection', 'statistics', 'tools', 'help' );

	/** The old tabs' names, which open their new tab, so links in the guide, notices and bookmarks keep working. */
	const OLD_TABS = array(
		'status'   => 'overview',
		'search'   => 'settings',
		'advanced' => 'settings',
	);

	/** The tabs that need a connection: without one, current_view() shows the setup screen. */
	const CONNECTED_TABS = array( 'overview', 'connection', 'statistics', 'tools' );

	/** Views that are not tabs. */
	const VIEWS = array( 'own', 'reconnect', 'cloud', 'switch', 'replace', 'licence', PrefixInUse::VIEW );

	/** What stands for a key's hidden characters before its last four, as the screens show a key: "*****572b". */
	const KEY_MASK = '*****';

	/** The progress poll's admin-ajax action and nonce action. */
	const PROGRESS = 'gorilla_search_progress';

	/** The background-work notice's "fine" verdict, kept 15 minutes when no heartbeat exists. */
	const BACKGROUND_FINE = 'gorilla_search_background_fine';

	/** User meta: the plan notices' state this user hid the plan notice in (plan_notice_state()). */
	const PLAN_NOTICE_HIDDEN = 'gorilla_search_plan_notice_hidden';

	/** The admin-post action and nonce action that hide the plan notice until its state changes. */
	const HIDE_PLAN_NOTICE = 'gorilla_search_dismiss_plan_notice';

	/** The admin-post action and nonce action of Hide on the free edition's upgrade line. */
	const HIDE_UPGRADE_LINE = 'gorilla_search_dismiss_upgrade';

	/** Set once the upgrade line is hidden: a site option, as the credit line's. */
	const UPGRADE_LINE_HIDDEN = 'gorilla_search_upgrade_line_hidden';

	/**
	 * Who may use the page.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::is_store() ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * The menu the page sits under.
	 *
	 * @return string
	 */
	public static function parent_slug() {
		return self::is_store() ? 'woocommerce' : 'options-general.php';
	}

	/**
	 * When a usable connection is stored (Connection::stored(): not a copy of the site, keys that decrypt) and
	 * background work has not run for two days (Queue::idle_since()), and that was
	 * seen idle for an hour: the line Status and the background-work notice show, in plain words, naming DISABLE_WP_CRON when the
	 * site defines it; else ''. Whenever nothing is idle, the time it was first seen is cleared, so the next idle
	 * spell waits its own hour.
	 *
	 * @param array|null $parts background_parts() when the caller has them, else read here.
	 * @return string
	 */
	public static function background_message( $parts = null ) {
		$parts = is_array( $parts ) ? $parts : self::background_parts();
		/* translators: 1: "Background work has not run since <date>", 2: what to do about it. */
		return '' === $parts[0] ? '' : rtrim( sprintf( __( '%1$s. %2$s', 'gorilla-search' ), $parts[0], $parts[1] ) );
	}

	/**
	 * The background-work warning in two parts for Status: the short heading (no full stop) and the instruction under
	 * it; array( '', '' ) when there is nothing to say (the rules of background_message()), with a third part true
	 * when nothing is idle.
	 *
	 * @return array{0:string,1:string,2?:bool}
	 */
	public static function background_parts() {
		// Nothing runs the background work while a connection waits for it: the real cause, not WordPress's scheduled
		// tasks, and at once (nothing will start it by itself). The heading only: the Action Scheduler notice above the
		// page (Plugin::action_scheduler_notice()) says what to do, with its button, so it is said once.
		if ( ! Plugin::background() && null !== Connection::stored() ) {
			return array( __( 'Background work is not running: the Action Scheduler plugin is not active', 'gorilla-search' ), '' );
		}
		// Idle first (Queue::idle_since(), the one heartbeat rule): while work runs it reads only the heartbeat, so
		// nothing else is read (no connection, no queue).
		$since = Queue::idle_since();
		if ( 0 === $since ) {
			self::not_idle();
			// The third part: nothing is idle, a verdict the notice may keep.
			return array( '', '', true );
		}
		// A usable stored connection (not a copy of the site, its keys still decrypting): only that one's background
		// work is ours to warn about. Read only once idle.
		if ( null === Connection::stored() ) {
			// Not a verdict worth keeping: a connection made in the next 15 minutes is checked at once.
			self::not_idle();
			return array( '', '' );
		}
		// Shown only once the idle state was first seen on an admin page at least an hour ago and is still idle:
		// WP-Cron runs on page loads, so a quiet site's first visit may start the work itself.
		$seen = (int) get_option( Queue::IDLE_SEEN, 0 );
		if ( 0 === $seen ) {
			// Autoloaded, like the heartbeat: read on every admin screen while idle.
			update_option( Queue::IDLE_SEEN, time(), true );
			return array( '', '' );
		}
		if ( time() - $seen < HOUR_IN_SECONDS ) {
			return array( '', '' );
		}
		// Status's problems list holds the spell once: the time it was first seen tells one spell from the next (the
		// oldest due action may go and its date move, the spell stays the same).
		Queue::problem_once( 'background', 'stalled', 'Background work stalled, first seen idle at ' . gmdate( 'Y-m-d H:i', $seen ) . ' UTC.' );
		/* translators: %s: a date in the site's date format. */
		$heading = sprintf( __( 'Background work has not run since %s', 'gorilla-search' ), wp_date( (string) get_option( 'date_format' ), $since ) );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return array( $heading, __( 'Your site sets DISABLE_WP_CRON, so WordPress does not run its scheduled tasks by itself; ask your host to run WordPress cron every minute.', 'gorilla-search' ) );
		}
		return array( $heading, __( 'Your site\'s scheduled tasks look switched off; ask your host to run WordPress cron every minute.', 'gorilla-search' ) );
	}

	/**
	 * Why an index could not start, one translated line per source (Queue::not_started(): the latest no_connection
	 * or no_source problem of each source), for Status. Only the stored error code is read, never its stored words.
	 *
	 * @return string[]
	 */
	public static function not_started_lines() {
		$lines = array();
		foreach ( Queue::not_started() as $source => $error ) {
			if ( 'products' === $source && ! Plugin::pro() ) {
				// A line Pro left: the free edition never indexes products.
				continue;
			}
			if ( 'products' === $source ) {
				$lines[] = 'no_source' === $error
					? __( 'Your products could not be indexed: WooCommerce is not active. The index starts again by itself when WooCommerce is back.', 'gorilla-search' )
					: __( 'Your products are not being indexed, so your shop uses WordPress search for now. Open the Connection tab: it says what stopped and how to connect again. Indexing starts by itself once the shop is connected.', 'gorilla-search' );
			} elseif ( 'content' === $source ) {
				$lines[] = 'no_source' === $error
					? __( 'Your posts and pages could not be indexed: they are not available to search now. The index starts again by itself when they are back.', 'gorilla-search' )
					: __( 'Your posts and pages are not being indexed, so your site uses WordPress search for now. Open the Connection tab: it says what stopped and how to connect again. Indexing starts by itself once the site is connected.', 'gorilla-search' );
			}
		}
		return $lines;
	}

	/**
	 * The index's progress for Status's first card and its poll: counts and states only (never a key, a collection
	 * name or an address), read fresh, with no request to a server. On a usable connection (a stopped store builds
	 * nothing) each source that is available (products while WooCommerce is active; content while a content type is
	 * chosen) has one line: "getting ready" before its build has a state (right after a connect, a start queued),
	 * "N of M indexed" while it runs or once done, "stopped at N of M" when it failed or ended incomplete. Indexing
	 * means a source is getting ready or running; stopped means one failed or ended incomplete; the message is what
	 * the card says once nothing indexes.
	 *
	 * @param bool|null               $usable Whether the connection is usable, when the caller already read it (null: read here).
	 * @param array<string,bool>|null $starts The queued starts the caller already read (Indexer::queued_start_list()), or null.
	 * @param array|null              $state  The index state the caller already read fresh (Status::index_state()), or null.
	 * @param string[]|null           $names  The chosen sources' names the caller already has (Status::chosen()), or null.
	 * @return array{indexing:bool,stopped:bool,takes_over:bool,live:bool,usable:bool,message:string,icon:string,tone:string,sources:array<string,array{status:string,indexed:int,total:int,line:string,shown:bool}>,sent:int,total:int,ready:bool,summary:string}
	 */
	public static function progress( $usable = null, $starts = null, $state = null, $names = null ) {
		$usable   = null === $usable ? null !== Connection::get() : (bool) $usable;
		$state    = $usable ? ( null !== $state ? (array) $state : Indexer::state( true ) ) : array();
		$settings = Settings::get();
		$sources  = array();
		$indexing = false;
		$stopped  = false;
		$support  = false;
		$names    = $usable ? ( null !== $names ? (array) $names : array_keys( Sources::chosen() ) ) : array();
		$queued   = $usable ? Indexer::starts_of( null !== $starts ? (array) $starts : Indexer::queued_start_list(), true ) : array();
		// Products and content, the plugin's own sources (a source added through gorilla_search_index_sources has no
		// line here: it has no label or place on the page yet).
		foreach ( array( 'products', 'content' ) as $name ) {
			if ( ! in_array( $name, $names, true ) ) {
				continue;
			}
			$label  = 'products' === $name ? __( 'Products', 'gorilla-search' ) : self::content_label( Content::post_types() );
			$status = isset( $state[ $name ]['status'] ) ? (string) $state[ $name ]['status'] : '';
			if ( 'running' !== $status && ( isset( $queued['*'] ) || isset( $queued[ $name ] ) ) ) {
				// A start is queued (a rebuild asked for, a changed setting): getting ready, whatever came before.
				$status = '';
			}
			// Edits made during the rebuild can take the count past the total read at its start.
			$indexed = isset( $state[ $name ]['indexed'] ) ? max( 0, (int) $state[ $name ]['indexed'] ) : 0;
			$total   = isset( $state[ $name ]['total'] ) ? max( $indexed, (int) $state[ $name ]['total'] ) : 0;
			$count   = $total > 0
				/* translators: 1: how many are indexed, 2: how many there are. */
				? sprintf( _x( '%1$s of %2$s', 'indexed of total', 'gorilla-search' ), number_format_i18n( $indexed ), number_format_i18n( $total ) )
				: number_format_i18n( $indexed );
			if ( '' === $status ) {
				$status = 'ready';
				/* translators: %s: Products, Posts and pages, or Other content. */
				$line     = sprintf( __( '%s: getting ready', 'gorilla-search' ), $label );
				$indexing = true;
			} elseif ( in_array( $status, array( 'failed', 'incomplete' ), true ) ) {
				$stopped = true;
				if ( Indexer::stopped_for_good( $state[ $name ] ) ) {
					// The one stop the recovery leaves alone (Indexer::stopped_for_good()): only support can clear it.
					$support = true;
					/* translators: %s: Products, Posts and pages, or Other content. */
					$line = sprintf( __( '%s: stopped; an older index on the search server has the name this one needs. Contact support.', 'gorilla-search' ), $label );
				} elseif ( ! isset( $state[ $name ]['indexed'] ) ) {
					// A start that failed before its collection existed: nothing was counted yet.
					/* translators: %s: Products, Posts and pages, or Other content. */
					$line = sprintf( __( '%s: could not start yet; it starts again by itself.', 'gorilla-search' ), $label );
				} else {
					/* translators: 1: Products, Posts and pages, or Other content, 2: how many are indexed (for example "300 of 1,000"). */
					$line = sprintf( __( '%1$s: stopped at %2$s; it starts again by itself.', 'gorilla-search' ), $label, $count );
				}
			} elseif ( 'done' === $status ) {
				// Done: what search holds (skipped documents make it less than the total read at the start).
				/* translators: 1: Products, Posts and pages, or Other content, 2: how many are in search. */
				$line = sprintf( _n( '%1$s: %2$s in search', '%1$s: %2$s in search', $indexed, 'gorilla-search' ), $label, number_format_i18n( $indexed ) );
			} else {
				/* translators: 1: Products, Posts and pages, or Other content, 2: how many are indexed (for example "4,210 of 7,171"). */
				$line     = sprintf( _n( '%1$s: %2$s indexed', '%1$s: %2$s indexed', $total > 0 ? $total : $indexed, 'gorilla-search' ), $label, $count );
				$indexing = $indexing || 'running' === $status;
			}
			$sources[ $name ] = array(
				'status'  => $status,
				'indexed' => $indexed,
				'total'   => $total,
				'line'    => $line,
			);
		}
		$live = $usable && ! empty( $settings['live'] ) && empty( $settings['paused'] );
		// Neither live nor paused: the index's completion makes search live by itself. No source without a usable
		// connection, so a rule that needs a source needs no separate connection check.
		// The one first-live rule, shared with Status.
		$waiting = Status::before_first_live();
		// Every chosen source done (what Indexer::search_can_be_live() asks, read from this view's state) but
		// search not live yet (the last batch makes it live in its own request): still indexing, so the poll goes on
		// until live is written.
		$finishing = false;
		if ( $sources && ! $indexing && ! $stopped && $waiting ) {
			$indexing  = true;
			$finishing = true;
		}
		$store = self::is_store();
		// The heading's icon follows the same rule as the message: '' while indexing.
		$icon = 'warning';
		// The outcome as a state of the page's tone rule (Status::tone()): set where the words are chosen.
		$outcome = '';
		if ( $indexing ) {
			$message = '';
			$icon    = '';
		} elseif ( ! $usable && null === Connection::stored() ) {
			// Disconnected meanwhile (another tab): not a stop, so not red; the page still empties.
			$icon    = 'info-outline';
			$message = $store
				? __( 'Gorilla Search was disconnected: your shop uses WordPress search.', 'gorilla-search' )
				: __( 'Gorilla Search was disconnected: your site uses WordPress search.', 'gorilla-search' );
		} elseif ( ! $usable ) {
			$outcome = 'stopped';
			$message = $store
				? __( 'Gorilla Search is stopped: your shop uses WordPress search.', 'gorilla-search' )
				: __( 'Gorilla Search is stopped for this site: your site uses WordPress search.', 'gorilla-search' );
		} elseif ( $live ) {
			// Live stays live: a later rebuild that stops is named in its own line, and search answers meanwhile.
			$message = self::live_words();
			$icon    = 'yes-alt';
			$outcome = 'live';
		} elseif ( $support ) {
			$message = __( 'Indexing stopped: an older index on the search server has the name this one needs. Contact support.', 'gorilla-search' );
		} elseif ( $stopped ) {
			$message = __( 'Indexing stopped before the end; it starts again by itself.', 'gorilla-search' );
		} elseif ( ! empty( $settings['paused'] ) ) {
			$message = self::sells_products()
				? __( 'Your products are in search. Search is paused: show the new status to resume it.', 'gorilla-search' )
				: __( 'Your content is in search. Search is paused: show the new status to resume it.', 'gorilla-search' );
			$icon    = 'controls-pause';
			$outcome = 'paused';
		} else {
			// No source to index (nothing chosen on the Search tab).
			$message = __( 'Nothing is chosen for search yet: choose it in Settings.', 'gorilla-search' );
			// A step for the site owner: the default warning icon and its color.
		}
		// The one line and bar, and which source shows its own line (progress_summary()).
		$summary = self::progress_summary( $sources, $finishing );
		// The tone by the page's one rule, with the plan-ending amber Overview's card gives a live search.
		list( $tone, $icon ) = Status::tone_and_icon( $outcome, $icon );
		return array(
			'indexing'   => $indexing,
			'stopped'    => $stopped,
			// The one rule for the card's "...then Gorilla Search takes over by itself" line, read by the view and the
			// poll alike: a usable connection, search neither live nor paused, something chosen, and no stop only
			// support clears.
			'takes_over' => $waiting && array() !== $sources && ! $support,
			'live'       => $live,
			// Whether the connection is usable: once it is not (stopped or disconnected), the script empties the tab.
			'usable'     => $usable,
			'message'    => $message,
			// The heading's icon once nothing indexes, so the clock goes.
			'icon'       => $icon,
			// Overview's banner tone for this answer's own words and icon, once nothing indexes (the color repeats the
			// words the poll shows; the poll stays read-only, threat model row 40; Show the new status gives the rest).
			'tone'       => $indexing ? '' : $tone,
		) + $summary;
	}

	/**
	 * The one summary line and bar of a build, as drawn ("512 of 1,248 products sent."), and which source shows
	 * a line of its own (shown). One rule, no times compared:
	 * - the line and the bar sum only the sources running now; a source getting ready (its counts are the last
	 *   build's) adds nothing, and when every active source is getting ready the line says so and no bar is drawn;
	 * - a source getting ready beside a running one shows its own "getting ready" line;
	 * - a source that is done shows its own done line only while another source is still active (getting ready or
	 *   running);
	 * - a source that failed or ended incomplete always shows its own line;
	 * - every source done but search not live yet (finishing): the done lines and "Finishing up: search goes
	 *   live in a moment.", never an empty box;
	 * - running with nothing counted yet: "Starting: counting what to send." and no bar.
	 *
	 * @param array<string,array{status:string,indexed:int,total:int,line:string}> $sources   The sources' progress.
	 * @param bool                                                                 $finishing Every source done, search not live yet.
	 * @return array{sources:array,sent:int,total:int,ready:bool,summary:string}
	 */
	private static function progress_summary( array $sources, $finishing = false ) {
		$sent    = 0;
		$total   = 0;
		$running = array();
		$waiting = array();
		foreach ( $sources as $name => $source ) {
			if ( 'running' === $source['status'] ) {
				$running[] = $name;
				$sent     += $source['indexed'];
				$total    += max( $source['total'], $source['indexed'] );
			} elseif ( 'ready' === $source['status'] ) {
				$waiting[] = $name;
			}
		}
		$active = array() !== $running || array() !== $waiting || $finishing;
		foreach ( $sources as $name => $source ) {
			$status                    = $source['status'];
			$sources[ $name ]['shown'] = in_array( $status, array( 'failed', 'incomplete' ), true )
				|| ( 'done' === $status && $active )
				|| ( 'ready' === $status && array() !== $running );
		}
		$ready = array() === $running || 0 === $total;
		if ( array() !== $running && $total > 0 ) {
			if ( array( 'products' ) === $running ) {
				/* translators: 1: how many are sent, 2: how many there are. */
				$summary = sprintf( _n( '%1$s of %2$s product sent.', '%1$s of %2$s products sent.', $total, 'gorilla-search' ), number_format_i18n( $sent ), number_format_i18n( $total ) );
			} elseif ( array( 'content' ) === $running && array() === array_diff( Content::post_types(), array( 'post', 'page' ) ) ) {
				/* translators: 1: how many are sent, 2: how many there are. */
				$summary = sprintf( _n( '%1$s of %2$s post or page sent.', '%1$s of %2$s posts and pages sent.', $total, 'gorilla-search' ), number_format_i18n( $sent ), number_format_i18n( $total ) );
			} else {
				/* translators: 1: how many are sent, 2: how many there are. */
				$summary = sprintf( _n( '%1$s of %2$s item sent.', '%1$s of %2$s items sent.', $total, 'gorilla-search' ), number_format_i18n( $sent ), number_format_i18n( $total ) );
			}
		} elseif ( array() !== $running ) {
			// Running, nothing counted yet: never an empty box.
			$summary = __( 'Starting: counting what to send.', 'gorilla-search' );
		} elseif ( array() !== $waiting ) {
			// Every active source is getting ready.
			if ( self::sells_products() && in_array( 'products', $waiting, true ) ) {
				$summary = in_array( 'content', $waiting, true )
					? __( 'Getting ready to send your products and content.', 'gorilla-search' )
					: __( 'Getting ready to send your products.', 'gorilla-search' );
			} else {
				$summary = __( 'Getting ready to send your content.', 'gorilla-search' );
			}
		} elseif ( $finishing ) {
			// Every source done, and the last batch makes search live in its own request.
			$summary = __( 'Finishing up: search goes live in a moment.', 'gorilla-search' );
		} else {
			$summary = '';
		}
		return array(
			'sources' => $sources,
			'sent'    => $sent,
			'total'   => $total,
			'ready'   => $ready,
			'summary' => $summary,
		);
	}

	/**
	 * Whether the site is a store (WooCommerce active): the one check for the page's capability and menu, and its
	 * words (products and shop, else content and site).
	 *
	 * @return bool
	 */
	public static function is_store() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Whether this site's products are searched (Plugin::products(): Pro with WooCommerce): every line that speaks of
	 * products, prices or the shop's filters asks this, not is_store(), since the free edition on a shop searches its
	 * content only.
	 *
	 * @return bool
	 */
	public static function sells_products() {
		return Plugin::products();
	}

	/**
	 * Whether a connection's plan includes Gorilla Search Pro: a hosted connection on a plan other than the free one
	 * (every paid plan includes Pro). The free edition then says where to download it, once, on Overview.
	 *
	 * @param array<string,mixed>|null $connection Connection::public_view().
	 * @return bool
	 */
	public static function includes_pro( $connection ) {
		return is_array( $connection ) && isset( $connection['source'], $connection['plan'] ) && 'hosted' === $connection['source']
			&& '' !== (string) $connection['plan'] && 'free' !== (string) $connection['plan'];
	}

	/**
	 * The free edition's one upgrade line (no nagging): on the plugin's Overview tab only, never on its other
	 * tabs or a dashboard notice, hidden for good on this site by its Hide link. Only on a shop, since every Pro
	 * feature is a shop's; never on the welcome and reconnect views (the setup comes first; not connected, Overview is
	 * the welcome screen), nor when the connected plan already includes Pro. Pro shows none.
	 *
	 * @param string $view The view shown (Hide returns to it).
	 */
	public static function upgrade_line( $view ) {
		if ( 'overview' !== $view || Plugin::pro() || ! self::is_store() || 'hidden' === get_option( self::UPGRADE_LINE_HIDDEN, '' ) || self::includes_pro( Connection::public_view() ) ) {
			return;
		}
		$hide = add_query_arg(
			array(
				'action' => self::HIDE_UPGRADE_LINE,
				'tab'    => 'overview',
			),
			admin_url( 'admin-post.php' )
		);
		printf(
			'<p class="gd-upgrade-line">%1$s %2$s <a href="%3$s">%4$s<span class="screen-reader-text"> %5$s</span></a></p>',
			esc_html__( 'The free plugin searches your posts and pages, not your products. Gorilla Search Pro adds your products, with prices, stock and filters.', 'gorilla-search' ),
			wp_kses( self::new_tab_link( Links::PLANS, __( 'See the plans', 'gorilla-search' ) ), self::allowed_html() ),
			esc_url( wp_nonce_url( $hide, self::HIDE_UPGRADE_LINE ) ),
			esc_html__( 'Hide', 'gorilla-search' ),
			esc_html__( 'this line about Gorilla Search Pro', 'gorilla-search' )
		);
	}

	/**
	 * Pro's one line on Overview for a shop that came from the free edition without Products chosen (the upgrade step
	 * set Upgrade::PRODUCTS_OFFER): Products is offered, never chosen for the site owner, and the choice is made on Settings.
	 * Shown once the products index is built (search then answers product searches from it as soon as Products is
	 * saved); gone for good once Products is chosen. Never a dashboard notice; not while Overview's card about the
	 * upgrade on an own server (Upgrade::UPGRADE_CARD) has the same offer with its button.
	 *
	 * @param string $view The view shown.
	 */
	public static function products_line( $view ) {
		if ( 'overview' !== $view || ! Plugin::products() || ! get_option( Upgrade::PRODUCTS_OFFER, false ) ) {
			return;
		}
		if ( in_array( 'product', (array) Settings::get( 'post_types' ), true ) ) {
			delete_option( Upgrade::PRODUCTS_OFFER );
			return;
		}
		$state = Indexer::state();
		if ( ! isset( $state['products']['status'] ) || 'done' !== $state['products']['status'] ) {
			return;
		}
		printf(
			'<p class="gd-products-line">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Gorilla Search Pro can search your products: choose Products under Settings. Their index is already built, so product searches use it as soon as you save.', 'gorilla-search' ),
			esc_url( self::url( 'settings' ) ),
			esc_html__( 'Open Settings', 'gorilla-search' )
		);
	}

	/**
	 * Hides the upgrade line for good on this site (admin_post_gorilla_search_dismiss_upgrade): the page's capability,
	 * then the nonce, then back to the view it was hidden on. Its own state, never the settings row.
	 */
	public static function handle_dismiss_upgrade() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE_UPGRADE_LINE );
		// Autoloaded, as the credit line's: the plugin's screens read it on every view, and it is one short word.
		update_option( self::UPGRADE_LINE_HIDDEN, 'hidden', true );
		wp_safe_redirect( self::url( Request::query_choice( 'tab', array_merge( self::TABS, self::VIEWS ) ) ) );
		exit;
	}

	/**
	 * "Search is live" in the site's words (shop or site).
	 *
	 * @return string
	 */
	public static function live_words() {
		return self::is_store() ? __( 'Search is live on your shop.', 'gorilla-search' ) : __( 'Search is live on your site.', 'gorilla-search' );
	}

	/**
	 * The content source's name on the card: "Posts and pages" when the chosen types are post and/or page only, else
	 * "Other content".
	 *
	 * @param string[] $types The chosen content types (Content::post_types()).
	 * @return string
	 */
	public static function content_label( array $types ) {
		return array() === array_diff( $types, array( 'post', 'page' ) ) ? __( 'Posts and pages', 'gorilla-search' ) : __( 'Other content', 'gorilla-search' );
	}

	/**
	 * The progress poll (admin-ajax GET gorilla_search_progress, logged-in users only: no nopriv handler): the page's
	 * capability and the nonce, else 403 with nothing else; then progress() as JSON. Read-only. Once every source is
	 * done the settings are read fresh (the build's last batch, in another request, may have made search live since
	 * this one began): the row is not autoloaded, so only its own cache entry is dropped.
	 */
	public static function handle_progress() {
		if ( ! current_user_can( self::capability() ) || false === check_ajax_referer( self::PROGRESS, '_ajax_nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		// Accepted: a request nobody waits on, at whose end the admin fallback may move a rebuild (Queue::note_quiet()).
		Queue::note_quiet();
		$progress = self::progress();
		if ( self::all_done( $progress ) ) {
			// Every source done: whether search is live now is the one thing another request may have changed since
			// this one began (the last batch writes it). The alloptions entry is never touched: the settings row is not
			// in it.
			wp_cache_delete( Settings::OPTION, 'options' );
			$progress = self::progress();
		}
		if ( Indexing::redesign() ) {
			// The redesigned screen's percentage, time left and steps (Indexing::poll_fields()).
			$progress += Indexing::poll_fields( $progress );
		}
		wp_send_json_success( $progress );
	}

	/**
	 * Whether every source in a progress() answer is done.
	 *
	 * @param array $progress A progress() answer.
	 * @return bool
	 */
	private static function all_done( array $progress ) {
		if ( empty( $progress['sources'] ) ) {
			return false;
		}
		foreach ( $progress['sources'] as $source ) {
			if ( 'done' !== $source['status'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The poll's address, with its nonce (printed on Status only while something is indexing or getting ready),
	 * relative to the site as WordPress prints ajaxurl, so js/admin.js compares the two directly.
	 *
	 * @return string
	 */
	public static function progress_url() {
		return add_query_arg(
			array(
				'action'      => self::PROGRESS,
				'_ajax_nonce' => wp_create_nonce( self::PROGRESS ),
			),
			admin_url( 'admin-ajax.php', 'relative' )
		);
	}

	/**
	 * Nothing idle: the time an idle spell was first seen is deleted (one read, a write only when it is set).
	 *
	 * @return string ''
	 */
	private static function not_idle() {
		Queue::forget_idle_seen();
		return '';
	}

	/**
	 * The notices for administrators outside the plugin's page (admin_notices): a stored connection that can no longer
	 * be read, on the screens of notice_pages(), and the background-work line on status_screen().
	 */
	public static function background_notice() {
		self::unreadable_notice();
		if ( ! Plugin::background() ) {
			// The Action Scheduler notice already says what is missing (Plugin::action_scheduler_notice()).
			return;
		}
		global $pagenow;
		// The site's own admin only: not the network admin's or a user admin's (the store's state is not theirs).
		if ( self::status_screen() !== $pagenow || is_network_admin() || is_user_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Without a heartbeat the check asks Action Scheduler (up to six queries): a "fine" verdict is kept 15 minutes.
		// With one, it reads only that autoloaded option, and nothing is kept.
		$beat = 0 < (int) get_option( Queue::HEARTBEAT, 0 );
		if ( ! $beat && false !== get_transient( self::BACKGROUND_FINE ) ) {
			return;
		}
		$parts   = self::background_parts();
		$message = self::background_message( $parts );
		if ( '' === $message ) {
			if ( ! $beat && ! empty( $parts[2] ) ) {
				set_transient( self::BACKGROUND_FINE, 1, 15 * MINUTE_IN_SECONDS );
			}
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( $message ),
			esc_url( self::url( 'overview' ) ),
			esc_html__( 'Gorilla Search status', 'gorilla-search' )
		);
	}

	/**
	 * A stored connection that can no longer be read switches search off: said on the screens of notice_pages() to
	 * administrators, who can connect again. The plugin's own page says it in its place.
	 */
	private static function unreadable_notice() {
		if ( is_network_admin() || is_user_admin() || ! current_user_can( Connect::CAPABILITY ) ) {
			return;
		}
		if ( ! self::notice_screen() || self::own_page() ) {
			return;
		}
		if ( ! Connection::unreadable() ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( self::unreadable_words() ),
			esc_url( self::url() ),
			esc_html__( 'Connect again', 'gorilla-search' )
		);
	}

	/**
	 * The one sentence for a stored connection that can no longer be read, on the plugin's page and on every other
	 * screen.
	 *
	 * @return string
	 */
	private static function unreadable_words() {
		return __( 'The stored Gorilla Search connection can no longer be read: the site\'s security keys changed, or it was changed in the database. WordPress search answers until you connect again.', 'gorilla-search' );
	}

	/**
	 * Whether this screen shows the plugin's notices: the screens of notice_pages() and the plugin's own page, never
	 * every admin screen.
	 *
	 * @return bool
	 */
	public static function notice_screen() {
		global $pagenow;
		return in_array( $pagenow, self::notice_pages(), true ) || self::own_page();
	}

	/**
	 * WordPress's screens that show the plugin's notices, besides its own page: the Plugins screen, in both editions
	 * (Gorilla Search Pro puts nothing on the Dashboard either).
	 *
	 * @return string[] Values of $pagenow.
	 */
	public static function notice_pages() {
		return array( 'plugins.php' );
	}

	/**
	 * The one screen outside the plugin's page for the background-work line and the plan notice: the Plugins screen,
	 * in both editions.
	 *
	 * @return string A value of $pagenow.
	 */
	public static function status_screen() {
		return 'plugins.php';
	}

	/**
	 * WordPress's list of query args it takes out of the address after an admin page loads (removable_query_args),
	 * with the page's one-time message code gs_notice added once, as WordPress does for its own "Settings saved".
	 *
	 * @param mixed $args The args WordPress and other plugins listed.
	 * @return array
	 */
	public static function removable_query_args( $args ) {
		$args = is_array( $args ) ? $args : array();
		if ( self::keeps_free_key_alert() ) {
			return $args;
		}
		if ( ! in_array( 'gs_notice', $args, true ) ) {
			$args[] = 'gs_notice';
		}
		return $args;
	}

	/**
	 * Whether the address keeps gs_notice: the alert of another free key on this site, while it holds the only button
	 * to the replace step, stays through a reload and a save. One code is compared, not the whole notice table, since
	 * WordPress asks removable_query_args on every admin screen.
	 *
	 * @return bool
	 */
	public static function keeps_free_key_alert() {
		return ControlPlane::FREE_KEY_TAKEN === Request::query_choice( 'gs_notice', array( ControlPlane::FREE_KEY_TAKEN ), '' ) && '' !== Connect::replace_offer();
	}

	/**
	 * Whether this request is the plugin's own page.
	 *
	 * @return bool
	 */
	private static function own_page() {
		global $pagenow;
		return in_array( $pagenow, array( 'admin.php', 'options-general.php' ), true ) && self::SLUG === Request::query_choice( 'page', array( self::SLUG ), '' );
	}

	/**
	 * The words of every link to the customer's account on gorillaplugins.com.
	 *
	 * @return string
	 */
	public static function account_words() {
		return __( 'Your account', 'gorilla-search' );
	}

	/**
	 * The rebuild's one sentence, true whatever answers now (live, paused, not live yet, the breaker open): the
	 * confirm card, the button's help and the notice say it alike.
	 *
	 * @return string
	 */
	public static function rebuild_words() {
		return self::is_store() ? __( "Your shop's search goes on as it is now until the new index is complete.", 'gorilla-search' ) : __( "Your site's search goes on as it is now until the new index is complete.", 'gorilla-search' );
	}

	/**
	 * A screen's link to its page in the guide: a muted paragraph, the link opened in a new tab
	 * with a screen-reader note. The address comes from gorilla_search_docs_url() called with plain strings, so the
	 * links test can read every call.
	 *
	 * @param string $url  The guide's address (gorilla_search_docs_url()).
	 * @param string $text The link's words, saying what the reader gets.
	 */
	public static function guide_link( $url, $text ) {
		echo '<p class="gd-text-muted">';
		self::print_link( $url, $text );
		echo '</p>';
	}

	/**
	 * A link that opens in a new tab, escaped, with the external-link mark and the screen-reader note: the guide's
	 * links and the other outside links. It is external_link() with an optional class, so every outside link printed
	 * through it carries the one mark.
	 *
	 * @param string $url  An address (gorilla_search_docs_url() for the guide, which DocsLinksTest checks).
	 * @param string $text  The link's words.
	 * @param string $css_class A class for the link (such as "button"), or ''.
	 * @return string
	 */
	public static function new_tab_link( $url, $text, $css_class = '' ) {
		return self::external_link( $url, $text, '' !== $css_class ? array( 'class' => $css_class ) : array() );
	}

	/**
	 * A link that leaves the plugin (the guide, gorillaplugins.com, the account, support), escaped: it opens in a new
	 * tab with rel noopener noreferrer and ends with the one external-link mark (external_icon()) and the screen-reader
	 * note. Every link that leaves the plugin uses it.
	 *
	 * @param string               $url   The address (gorilla_search_docs_url() for the guide, or a Links constant).
	 * @param string               $text  The link's words, plain.
	 * @param array<string,string> $attrs More attributes, such as array( 'class' => 'button' ): only class, id,
	 *                                    aria-label, aria-describedby, aria-current and data-* are printed (what
	 *                                    allowed_html() keeps); any other name is dropped.
	 * @return string
	 */
	public static function external_link( $url, $text, array $attrs = array() ) {
		$extra = '';
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			// An allow-list, the same as allowed_html()'s for a link, so the printed link keeps every attribute.
			if ( ! in_array( $name, array( 'class', 'id', 'aria-label', 'aria-describedby', 'aria-current' ), true ) && 1 !== preg_match( '/^data-[a-z][a-z0-9-]*$/D', $name ) ) {
				continue;
			}
			$extra .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return sprintf(
			'<a href="%1$s"%2$s target="_blank" rel="noopener noreferrer">%3$s%4$s</a>',
			esc_url( $url ),
			$extra,
			esc_html( $text ),
			self::external_icon()
		);
	}

	/**
	 * The external-link mark: a small square with an arrow leaving it at its top right, drawn in the text's colour and
	 * hidden from screen readers, then the visually hidden "(opens in a new tab)". external_link() adds it; print it
	 * yourself only inside an element that opens in a new tab and cannot use external_link().
	 *
	 * @return string
	 */
	public static function external_icon() {
		return self::external_mark() . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'gorilla-search' ) . '</span>';
	}

	/**
	 * The external-link mark alone, hidden from screen readers (external_icon() without its words).
	 *
	 * @return string
	 */
	private static function external_mark() {
		return '<svg class="gd-external-icon" viewBox="0 0 12 12" width="11" height="11" aria-hidden="true" focusable="false">'
			. '<path d="M5 2H2v8h8V7" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>'
			. '<path d="M7 1h4v4M11 1L5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>'
			. '</svg>';
	}

	/**
	 * An address on our own sites, as the plugin's links open it: for our own addresses only (Links), never a visitor's.
	 *
	 * @param string $url      The address, from Links, without a fragment.
	 * @param string $place    Where the link is (a tab name).
	 * @param string $campaign What the link is.
	 * @return string
	 */
	public static function tagged( $url, $place, $campaign ) {
		return $url;
	}

	/**
	 * The footer line under every tab: "Made by Gorilla DevOps - More plugins", each link opening in a new tab with the
	 * external-link mark. A link's name carries "(opens in a new tab)" in its aria-label, so the line reads as one
	 * sentence; the dashes between the links are hidden from screen readers (aria-hidden), the look unchanged.
	 *
	 * @param string $tab The tab.
	 */
	private static function footer( $tab ) {
		$links = array(
			array( self::tagged( Links::COMPANY, $tab, 'footer' ), __( 'Gorilla DevOps', 'gorilla-search' ) ),
			array( self::tagged( Links::PLUGINS, $tab, 'footer' ), __( 'More plugins', 'gorilla-search' ) ),
		);
		$parts = array();
		foreach ( $links as $link ) {
			$parts[] = sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer" aria-label="%2$s">%3$s%4$s</a>',
				esc_url( $link[0] ),
				/* translators: %s: a link's words, such as More plugins. */
				esc_attr( sprintf( __( '%s (opens in a new tab)', 'gorilla-search' ), $link[1] ) ),
				esc_html( $link[1] ),
				self::external_mark()
			);
		}
		$first = array_shift( $parts );
		/* translators: %s: the link "Gorilla DevOps". */
		$line = sprintf( esc_html__( 'Made by %s', 'gorilla-search' ), $first );
		// The dashes between the links are for the eye only: a screen reader reads the links alone.
		echo '<p class="gd-footer gd-text-muted">' . wp_kses( implode( '<span aria-hidden="true"> - </span>', array_merge( array( $line ), $parts ) ), self::allowed_html() ) . '</p>';
	}

	/**
	 * The house help icon, the same on every screen of the plugin: a "?" whose help text shows on hover and on keyboard focus. With a guide
	 * address ($docs, from gorilla_search_docs_url() called with plain strings at the call, so DocsLinksTest checks it)
	 * the "?" is a link to the section that explains the row, opened in a new tab (rel noopener), and its help text sits
	 * beside the link, not in it; without one it is a button holding its text. Its name is "Help with <label>, in the
	 * guide (opens in a new tab)" for a link, "Help with <label>" for a button (aria-label), and its text is its
	 * description (aria-describedby), so a screen reader reads both. Put it in the label cell of a field or a setting,
	 * never in the field's own cell; escaped here, so a view echoes it as it is.
	 *
	 * @param string $text  The help text, plain.
	 * @param string $label The setting's or field's name, for screen readers ("Help with ..."), or ''.
	 * @param string $docs  The guide's section for this row (gorilla_search_docs_url( 'page', 'anchor' )), or '' for none.
	 * @return string
	 */
	public static function tooltip( $text, $label = '', $docs = '' ) {
		static $count = 0;
		++$count;
		$id  = 'gorilla-search-help-' . $count;
		$tip = '<span class="gd-tooltip-text" id="' . esc_attr( $id ) . '" role="tooltip">' . esc_html( (string) $text ) . '</span>';
		if ( '' !== (string) $docs ) {
			$name = '' === (string) $label
				? __( 'Help, in the guide', 'gorilla-search' )
				/* translators: %s: the name of a setting or a field. */
				: sprintf( __( 'Help with %s, in the guide', 'gorilla-search' ), (string) $label );
			$new = __( '(opens in a new tab)', 'gorilla-search' );
			// The link's name is its aria-label; the hidden note is the one every link that opens a new tab carries.
			return '<span class="gd-tooltip-wrapper"><a class="gd-tooltip" href="' . esc_url( (string) $docs ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $name . ' ' . $new ) . '" aria-describedby="' . esc_attr( $id ) . '">'
				. '<span aria-hidden="true">?</span><span class="screen-reader-text"> ' . esc_html( $new ) . '</span></a>'
				. $tip . '</span>';
		}
		$name = '' === (string) $label
			? __( 'Help', 'gorilla-search' )
			/* translators: %s: the name of a setting or a field. */
			: sprintf( __( 'Help with %s', 'gorilla-search' ), (string) $label );
		return '<span class="gd-tooltip-wrapper"><button type="button" class="gd-tooltip" aria-label="' . esc_attr( $name ) . '" aria-describedby="' . esc_attr( $id ) . '">'
			. '<span aria-hidden="true">?</span>'
			. $tip
			. '</button></span>';
	}

	/**
	 * Prints the house help icon (tooltip()), escaped where it is printed.
	 *
	 * @param string $text  The help text, plain.
	 * @param string $label The setting's or field's name, for screen readers ("Help with ..."), or ''.
	 * @param string $docs  The guide's section for this row (gorilla_search_docs_url( 'page', 'anchor' )), or ''.
	 */
	public static function print_tooltip( $text, $label = '', $docs = '' ) {
		echo wp_kses( self::tooltip( $text, $label, $docs ), self::allowed_html() );
	}

	/**
	 * Prints a link that leaves the plugin (external_link()), escaped where it is printed.
	 *
	 * @param string               $url   The address (gorilla_search_docs_url() for the guide, or a Links constant).
	 * @param string               $text  The link's words, plain.
	 * @param array<string,string> $attrs More attributes, as external_link() takes them.
	 */
	public static function print_link( $url, $text, array $attrs = array() ) {
		echo wp_kses( self::external_link( $url, $text, $attrs ), self::allowed_html() );
	}

	/**
	 * A sentence with its one link in the place of its one %s, filled without printf(): a translation or a filtered
	 * text that adds a placeholder or a stray % ("%s %s", "100% free") can never end the page with an error. The
	 * sentence is read from left to right as printf() reads it: "%%" is one %, so "%%%s" is a % and then the link; the
	 * first %s (or %1$s) is the link; a second one, or a numbered one this sentence cannot fill (%2$s), is dropped; a
	 * lone % is text. A sentence without a place for the link gets it after it, one space between. The sentence is
	 * escaped as text.
	 *
	 * @param string $sentence The sentence, plain, with one %s (or %1$s).
	 * @param string $link     The link's markup, built escaped (external_link(), or an a element with esc_url()).
	 * @return string
	 */
	public static function link_sentence( $sentence, $link ) {
		$text   = esc_html( (string) $sentence );
		$tokens = preg_split( '/(%%|%[0-9]+\$s|%s)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out    = '';
		$placed = false;
		foreach ( is_array( $tokens ) ? $tokens : array( $text ) as $token ) {
			if ( '%%' === $token ) {
				$out .= '%';
			} elseif ( ! $placed && ( '%s' === $token || '%1$s' === $token ) ) {
				$out   .= $link;
				$placed = true;
			} elseif ( 1 !== preg_match( '/^%(?:[0-9]+\$)?s$/D', $token ) ) {
				$out .= $token;
			}
		}
		if ( $placed ) {
			return $out;
		}
		$out = rtrim( $out );
		return '' === $out ? $link : $out . ' ' . $link;
	}

	/**
	 * A key as the screens show it, by its last four characters only: "*****572b" (masked_key_html() prints it bold).
	 * The texts that name a key take it as their %s.
	 *
	 * @param string $last4 The key's last four characters.
	 * @return string Plain text.
	 */
	public static function masked_key( $last4 ) {
		return self::KEY_MASK . (string) $last4;
	}

	/**
	 * A whole key as the screens show it (masked_key()), with the one rule for short keys: a key of 8 characters or
	 * fewer shows nothing of itself, only the mask. Every screen that names a stored, kept or pasted key uses it.
	 *
	 * @param string $key The key.
	 * @return string Plain text.
	 */
	public static function masked_key_of( $key ) {
		$key = (string) $key;
		return self::masked_key( strlen( $key ) > 8 ? substr( $key, -4 ) : '' );
	}

	/**
	 * A text that may name a key by masked_key(), escaped, with each masked key in bold: the one place that turns a
	 * key's mask into markup, so a translation never brings its own. The last four may be any character of a key's
	 * alphabet (letters, digits, - and _). The mask is kept left to right in a right-to-left language (bdi), and a
	 * screen reader hears "ending in 572b" in place of the asterisks (the mask hidden from it, the words in
	 * WordPress's screen-reader-text). The mask alone (a key of 8 characters or fewer) is bold too, heard as "hidden". Print it through wp_kses() with masked_key_allowed_html().
	 *
	 * @param string $text The text, plain.
	 * @return string Escaped markup, with no element but strong, bdi and span.
	 */
	public static function masked_key_html( $text ) {
		$html = esc_html( (string) $text );
		$out  = preg_replace_callback(
			'/' . preg_quote( esc_html( self::KEY_MASK ), '/' ) . '([A-Za-z0-9_-]{4})?(?![A-Za-z0-9_-])/',
			function ( $found ) {
				if ( isset( $found[1] ) ) {
					/* translators: %s: a key's last four characters, such as 572b; screen readers say this in place of the masked key *****572b. */
					$heard = sprintf( __( 'ending in %s', 'gorilla-search' ), $found[1] );
				} else {
					// A key of 8 characters or fewer: the mask alone (masked_key_of()), heard as one word.
					/* translators: Screen readers say this in place of a masked key shown as asterisks alone (*****). */
					$heard = __( 'hidden', 'gorilla-search' );
				}
				return '<strong><bdi aria-hidden="true">' . $found[0] . '</bdi><span class="screen-reader-text">' . esc_html( $heard ) . '</span></strong>';
			},
			$html
		);
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * The allowed-HTML list for wp_kses() wherever masked_key_html() is printed: its elements and attributes only.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function masked_key_allowed_html() {
		return array(
			'strong' => array(),
			'bdi'    => array( 'aria-hidden' => true ),
			'span'   => array( 'class' => true ),
		);
	}

	/**
	 * Prints a text that may name a key (masked_key_html()), through wp_kses with masked_key_allowed_html().
	 *
	 * @param string $text The text, plain.
	 */
	public static function print_masked_key_text( $text ) {
		echo wp_kses( self::masked_key_html( $text ), self::masked_key_allowed_html() );
	}

	/**
	 * Prints a sentence with its one link (link_sentence()), escaped where it is printed.
	 *
	 * @param string $sentence The sentence, plain, with one %s.
	 * @param string $link     The link's markup (external_link(), or an a element with esc_url()).
	 */
	public static function print_link_sentence( $sentence, $link ) {
		echo wp_kses( self::link_sentence( $sentence, $link ), self::allowed_html() );
	}

	/**
	 * The one allowed-HTML list for wp_kses() wherever the markup of external_link(), external_icon() or tooltip() is
	 * printed: their elements and attributes, nothing more.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html() {
		return array(
			'a'      => array(
				'href'             => true,
				'target'           => true,
				'rel'              => true,
				'class'            => true,
				'id'               => true,
				'aria-label'       => true,
				'aria-describedby' => true,
				'aria-current'     => true,
				'data-*'           => true,
			),
			'button' => array(
				'type'             => true,
				'class'            => true,
				'aria-label'       => true,
				'aria-describedby' => true,
			),
			'span'   => array(
				'class'       => true,
				'id'          => true,
				'role'        => true,
				'aria-hidden' => true,
			),
			'svg'    => array(
				'class'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'path'   => array(
				'd'               => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
		);
	}

	/**
	 * Prints the Gorilla Search mark (a placeholder until the designer's): a magnifier holding the Gorilla
	 * Plugins bars, the middle one green. Decorative: hidden from screen readers.
	 *
	 * @param int $size Width and height in pixels.
	 */
	public static function mark( $size = 64 ) {
		$size = max( 16, (int) $size );
		printf(
			'<svg class="gd-mark" viewBox="0 0 64 64" width="%1$d" height="%1$d" aria-hidden="true" focusable="false">'
			. '<circle cx="27" cy="27" r="22" fill="#1f2328"/>'
			. '<rect x="43" y="44" width="8" height="20" rx="4" transform="rotate(-45 47 54)" fill="#1f2328"/>'
			. '<rect x="14" y="16" width="22" height="5.5" rx="2.75" fill="#fff"/>'
			. '<rect x="18" y="24.3" width="22" height="5.5" rx="2.75" fill="#1a7f37"/>'
			. '<rect x="14" y="32.6" width="22" height="5.5" rx="2.75" fill="#fff"/>'
			. '</svg>',
			(int) $size
		);
	}

	/**
	 * The page's address, on a tab when given.
	 *
	 * @param string $tab One of TABS, or '' for the default view.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		$base = 'woocommerce' === self::parent_slug() ? 'admin.php' : 'options-general.php';
		$args = array( 'page' => self::SLUG );
		// A tab this edition does not show (the free edition's Statistics) leads to Overview.
		$tab = in_array( $tab, self::TABS, true ) && ! in_array( $tab, self::tabs(), true ) ? 'overview' : $tab;
		if ( in_array( $tab, array_merge( self::TABS, self::VIEWS ), true ) ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( $base ) );
	}

	/**
	 * The plugin's name where the page shows it: Gorilla Search Pro in Pro (the plugin this repository ships), the
	 * edition's name (Edition::title()).
	 *
	 * @return string
	 */
	private static function product_name() {
		return Edition::title();
	}

	/**
	 * Adds the page (admin_menu).
	 */
	public static function add_menu() {
		add_submenu_page(
			self::parent_slug(),
			self::product_name(),
			__( 'Search', 'gorilla-search' ),
			self::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" beside Deactivate on the Plugins screen: it opens the Settings tab.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		// Always the Settings tab, in every case, with nothing read on the Plugins screen: the setup screen links to
		// Settings and Help, so both stay reachable before connecting.
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'gorilla-search' ) . '</a>' );
		if ( 'free' === Edition::slug() && current_user_can( 'install_plugins' ) && ! self::pro_installed() ) {
			// The free edition's one link to Pro, plain words with no color (an action link,
			// never a banner), until Gorilla Search Pro is installed, active or not. While Pro is active the free
			// edition stands aside and adds no link at all.
			$links[] = '<a href="' . esc_url( Links::PRO ) . '">' . esc_html__( 'Get Pro', 'gorilla-search' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Whether Gorilla Search Pro is installed on this site, active or not: a plugin whose main file is
	 * gorilla-search-pro.php, in any folder. WordPress's list of plugins is read only on the Plugins screen, where it is
	 * already loaded.
	 *
	 * @return bool
	 */
	private static function pro_installed() {
		gorilla_search_admin_api( 'plugin' );
		$main = Edition::DATA['pro']['main'];
		foreach ( array_keys( (array) get_plugins() ) as $plugin ) {
			if ( basename( (string) $plugin ) === $main ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The header's plan pill: "Large plan" for a usable connection to the service whose plan this version names, else
	 * '' (none once the license has ended or the connection is stopped: Connection::get() is null then). Plain text in a
	 * neutral pill: the words say it, never a color alone.
	 *
	 * @return string Markup, escaped.
	 */
	public static function plan_pill() {
		if ( ! self::is_connected() || null === Connection::get() ) {
			return '';
		}
		$view = Connection::public_view();
		$name = isset( $view['source'], $view['plan'] ) && 'hosted' === $view['source'] ? Setup::plan_name( $view['plan'] ) : '';
		if ( '' === $name ) {
			return '';
		}
		/* translators: %s: the plan's name, such as Large. */
		$words = Setup::is_own_server( $view['plan'] ) ? $name : sprintf( __( '%s plan', 'gorilla-search' ), $name );
		return '<span class="gd-plan-pill">' . esc_html( $words ) . '</span> ';
	}

	/**
	 * The plan expiring or ended, outside the plugin's page too (admin_notices), on status_screen(). For
	 * administrators only, in the Status tab's words, with a link there
	 * and one that hides it until its state changes. Never on other admin pages; the other licence notices stay on the
	 * plugin's own page.
	 */
	public static function dashboard_plan_notice() {
		global $pagenow;
		if ( self::status_screen() !== $pagenow || is_network_admin() || is_user_admin() || ! current_user_can( Connect::CAPABILITY ) ) {
			return;
		}
		// The connection is read (and decrypted) only when a plan notice may apply, never on an ordinary screen load.
		if ( ! Licence::may_have_plan_notice() ) {
			return;
		}
		// The notices read once (each read decrypts the connection): for the state and for the words.
		$notices = Licence::notices();
		$state   = self::plan_notice_state( $notices );
		if ( '' === $state || self::plan_notice_hidden( $state ) ) {
			return;
		}
		foreach ( $notices as $notice ) {
			if ( ! in_array( $notice['code'], array( 'licence_expired', 'licence_ended' ), true ) ) {
				continue;
			}
			$message = self::licence_notice( $notice['code'], $notice['until'] );
			if ( null === $message ) {
				continue;
			}
			// No live-region role: the notice is there on every load of its screen, as WordPress's own notices are.
			printf(
				'<div class="notice notice-%1$s"><p>%2$s</p><p>%3$s <a href="%4$s">%5$s</a> <a href="%6$s">%7$s<span class="screen-reader-text"> %8$s</span></a></p></div>',
				esc_attr( $message[0] ),
				esc_html( $message[1] ),
				wp_kses( self::new_tab_link( (string) $message[2], (string) $message[3] ), self::allowed_html() ),
				esc_url( self::url( 'overview' ) ),
				esc_html__( 'Gorilla Search status', 'gorilla-search' ),
				esc_url( wp_nonce_url( add_query_arg( 'action', self::HIDE_PLAN_NOTICE, admin_url( 'admin-post.php' ) ), self::HIDE_PLAN_NOTICE ) ),
				esc_html__( 'Hide', 'gorilla-search' ),
				esc_html__( 'this Gorilla Search notice, for you', 'gorilla-search' )
			);
		}
	}

	/**
	 * Whether this user hid the plan notice in $state. A number is the earlier "hide for a day" (a time):
	 * hidden until then, whatever the state. A state kept in the shorter form, whose expiring plan carries no stretch of days
	 * left, still hides the same notice: it is compared with the state's stretches left out.
	 *
	 * @param string $state plan_notice_state().
	 * @return bool
	 */
	private static function plan_notice_hidden( $state ) {
		$hidden = get_user_meta( get_current_user_id(), self::PLAN_NOTICE_HIDDEN, true );
		if ( is_numeric( $hidden ) ) {
			return (int) $hidden > time();
		}
		if ( ! is_string( $hidden ) || '' === $hidden ) {
			return false;
		}
		if ( 1 !== preg_match( '/licence_expired:\d+:/', $state ) ) {
			// A state without a stretch of days left (the free edition's; Pro's expiring state always has one): a Hide
			// stored with one hides the same end date.
			$hidden = (string) preg_replace( '/(licence_expired:\d+):[a-z0-9]+/', '$1', $hidden );
		}
		if ( $hidden === $state ) {
			return true;
		}
		// The shorter form: every expiring entry is licence_expired:<date> with nothing after it.
		return 1 !== preg_match( '/licence_expired:\d+:/', $hidden ) && (string) preg_replace( '/(licence_expired:\d+):[a-z0-9]+/', '$1', $state ) === $hidden;
	}

	/**
	 * The plan notices as they stand, in one line (each code with its date, the ended plan with the time its stop was
	 * written), or '' when none applies: the state Hide keeps, so a change (the plan ends, a new date, a renewal that
	 * ends again) shows the notice again.
	 *
	 * @param array<int,array{code:string,until:int}>|null $notices Licence::notices(), when already read.
	 * @return string
	 */
	public static function plan_notice_state( $notices = null ) {
		$state = array();
		foreach ( null === $notices ? Licence::notices() : $notices as $notice ) {
			if ( 'licence_expired' === $notice['code'] ) {
				$until = (int) $notice['until'];
				$entry = 'licence_expired:' . $until;
				$state[] = $entry;
			} elseif ( 'licence_ended' === $notice['code'] ) {
				$stop    = Connection::stop_row( Connection::stop_raw() );
				$state[] = 'licence_ended:' . ( null !== $stop ? $stop['at'] : 0 );
			}
		}
		return implode( ',', $state );
	}

	/**
	 * Hides the plan notice outside the plugin's page for this user only until its state changes
	 * (admin_post_gorilla_search_dismiss_plan_notice): the capability and the nonce first; back to status_screen().
	 */
	public static function handle_dismiss_plan_notice() {
		if ( ! current_user_can( Connect::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE_PLAN_NOTICE );
		update_user_meta( get_current_user_id(), self::PLAN_NOTICE_HIDDEN, self::plan_notice_state() );
		wp_safe_redirect( admin_url( self::status_screen() ) );
		exit;
	}

	/**
	 * The page's stylesheet, on this page only (admin_enqueue_scripts).
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, self::SLUG ) ) {
			return;
		}
		// WordPress's icon font, named so the state cards' marks always draw.
		wp_enqueue_style( 'gorilla-search-admin', GORILLA_SEARCH_URL . 'css/admin.css', array( 'dashicons' ), GORILLA_SEARCH_VERSION );
		wp_enqueue_script( 'gorilla-search-admin', GORILLA_SEARCH_URL . 'js/admin.js', array(), GORILLA_SEARCH_VERSION, true );
	}

	/**
	 * Whether a connection is stored.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return Connection::is_connected();
	}

	/**
	 * The message for a notice code, with its kind; null for an unknown code.
	 *
	 * @param string $code    Notice code.
	 * @param string $detail  A detail kept for this user (the other site's address).
	 * @param array  $refusal A refused connect's reason, support code and wait (ControlPlane::refusal()): the reason
	 *                        words a 429, a 503 and a site_not_allowed, and the support code is the small reference
	 *                        line of a refusal where support may be needed (PlanNotices::SUPPORT_REFERENCE).
	 * @return array{0:string,1:string,2?:string,3?:string,4?:string,5?:string}|null Kind (success, error, info), message, a link's address and text, the lead the message starts with, and the support reference line.
	 */
	public static function notice( $code, $detail = '', array $refusal = array() ) {
		return PlanNotices::with_support_code( self::notice_words( $code, $detail, $refusal ), $refusal, (string) $code );
	}

	/**
	 * The message for a notice code before its support code (notice()).
	 *
	 * @param string $code    Notice code.
	 * @param string $detail  A detail kept for this user.
	 * @param array  $refusal A refused connect's reason and support code.
	 * @return array{0:string,1:string,2?:string,3?:string,4?:string}|null
	 */
	private static function notice_words( $code, $detail, array $refusal ) {
		$account = Links::ACCOUNT;
		$own     = array( self::url( 'own' ), __( 'I run my own server', 'gorilla-search' ) );
		// The switch's own words for three refusals, the view read once.
		$switch = 'switch' === self::current_view();
		// Change licence key on the Connection tab (a refusal comes back there, view=connection) never points to an own
		// server: the plan's words, as on the switch. Every other view (the welcome screen, ?tab=reconnect) keeps its
		// words and the own-server link.
		$on_plan = $switch || 'connection' === self::current_view();
		$store   = self::is_store();
		// Pro's license field on its own (Overview's card, the Connection tab) has nothing to leave empty.
		$alone = in_array( self::current_view(), array( 'overview', 'connection' ), true );
		// After a hosted connection (detail 'hosted'): connecting again builds a new index, as the question said.
		$built_again = $store ? __( 'Disconnected. Your shop uses WordPress search until you connect again and the search index is built again.', 'gorilla-search' ) : __( 'Disconnected. Your site uses WordPress search until you connect again and the search index is built again.', 'gorilla-search' );
		$messages    = array(
			// A connection that kept a live index (Connect again with the same licence, the same server saved again)
			// says so, as the handler found it (detail 'kept', read once); a new one says what happens next.
			'connected'              => array( 'success', self::connected_words( $detail, self::sells_products() ) ),
			'disconnected'           => array( 'info', ( 'hosted' === $detail ? $built_again : ( $store ? __( 'Disconnected. Your shop uses WordPress search. The search index on the server is kept.', 'gorilla-search' ) : __( 'Disconnected. Your site uses WordPress search. The search index on the server is kept.', 'gorilla-search' ) ) ) . ( 'held' === $detail ? ' ' . Texts::get( 'held_note' ) : '' ) ),
			// The edition's word for the key (the free edition's "key", Pro's "license key"): Texts.
			'key_missing'            => array( 'error', Texts::get( 'key_missing' ) ),
			'licence_forgotten'      => array( 'info', Texts::get( 'licence_forgotten' ) ),
			'licence_forgotten_own'  => array( 'info', Texts::get( 'licence_forgotten_own' ) ),
			'licence_other_used'     => array( 'info', Texts::get( 'other_used' ) ),
			'not_a_licence_key_own'  => array( 'error', __( 'The license key field holds something that is not a license key: a license key is 32 letters and digits from your account. Your server\'s keys go in the fields above it; leave the license field empty if you have no license key. Nothing was sent.', 'gorilla-search' ) ),
			// A key not on the website's list of issued keys yet has its own words (PlanNotices).
			'licence_unknown'        => isset( $refusal['reason'] ) && 'key_not_issued' === $refusal['reason']
				? PlanNotices::connect_notice( 'key_not_issued', '', $refusal )
				: array( 'error', Texts::get( 'licence_unknown' ) ),
			// On the switch the site already has its own server: what is wanted is a plan's licence key.
			'not_a_licence_key'      => $on_plan
				? array( 'error', Texts::get( 'not_a_key_plan' ), Links::PLANS, __( 'Get a plan', 'gorilla-search' ) )
				: array( 'error', Texts::get( 'not_a_key' ), $own[0], $own[1] ),
			// By its reason: the key in use elsewhere, or this store still in use at its own site.
			'site_not_allowed'       => PlanNotices::connect_notice( 'site_not_allowed', $detail, $refusal ),
			// A repeat inside the service's 10 seconds also says when to press again after a change in the account
			// (PlanNotices::just_changed()).
			'licence_ended'          => PlanNotices::just_changed( array( 'error', __( 'Your plan has ended. Renew it in your account, then connect again.', 'gorilla-search' ), $account, self::account_words() ), $refusal ),
			// On the switch, the site is already on its own Typesense: the plan's licence key is what is missing.
			'no_search_plan'         => PlanNotices::just_changed(
				$on_plan
					? array( 'error', Texts::get( 'no_plan_switch' ), Links::PLANS, __( 'Get a plan', 'gorilla-search' ) )
					: array( 'error', Texts::get( 'no_plan_connect' ), $own[0], $own[1] ),
				$refusal
			),
			// The service's connect gate (not open to new sites; the free plan's until it opens, with the
			// date the service named) and a blocked licence; a second free key on one site (the website's refusal).
			'not_open'               => PlanNotices::connect_notice( 'not_open', $detail ),
			'blocked'                => self::blocked_words(),
			'move_unavailable'       => array( 'error', __( 'Nothing was moved: this site no longer carries the connection it was copied with. Press Connect to give it a search index of its own.', 'gorilla-search' ) ),
			'move_other_licence'     => array( 'error', Texts::get( 'move_other_licence' ) ),
			'blocked_key'            => array( 'error', Texts::get( 'blocked_key' ), Links::SUPPORT, __( 'Support', 'gorilla-search' ) ),
			'contract'               => array( 'error', __( 'This version of Gorilla Search is too old to connect. Update it, then connect again.', 'gorilla-search' ), admin_url( 'plugins.php' ), __( 'Plugins', 'gorilla-search' ) ),
			'not_available'          => $switch
				? array( 'info', __( 'Switching to a Gorilla Search plan is not available on this site. Your own Typesense server keeps working as it is.', 'gorilla-search' ) )
				: array( 'info', __( 'Connecting with a Gorilla Search plan is not available on this site. You can connect your own server or Typesense Cloud now.', 'gorilla-search' ), $own[0], $own[1] ),
			// What happened in bold, then why and what to do (PlanNotices).
			'busy'                   => PlanNotices::connect_notice( 'busy' ),
			// The service answered, and asked to wait (503 unavailable, 429 too_many_requests on connect): worded by its
			// reason, with the wait it gave.
			'unavailable'            => PlanNotices::connect_notice( 'unavailable', $detail, $refusal ),
			'too_many_requests'      => PlanNotices::connect_notice( 'too_many_requests', $detail, $refusal ),
			// An answer of the service this version does not know: a refusal, never "did not answer"; a 400 bad_request
			// whose reason is site_address has its own words.
			'refused'                => PlanNotices::connect_notice( 'refused', $detail, $refusal ),
			// A free key pasted on a site on a paid plan: refused, the plan kept (Connect::hosted()).
			'paid_plan_active'       => PlanNotices::connect_notice( 'paid_plan_active' ),
			'service_unreachable'    => PlanNotices::connect_notice( 'service_unreachable' ),
			'bad_answer'             => PlanNotices::connect_notice( 'bad_answer' ),
			'service_key'            => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */ __( 'Not connected: the Gorilla Search service sent a search key that can do more than search.', 'gorilla-search' ), Connect::STOPPED === $detail ? __( 'Shoppers\' browsers receive that key, so it was not stored, and the old keys no longer work: search is stopped and your site uses WordPress search until you connect again. Try again later; if it keeps happening, contact support.', 'gorilla-search' ) : __( 'Shoppers\' browsers receive that key, so nothing was stored, and your site keeps the search it had. Try again later; if it keeps happening, contact support.', 'gorilla-search' ), Links::SUPPORT, __( 'Support', 'gorilla-search' ) ),
			'fields_missing'         => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentence follows it in the same paragraph. */ __( 'Not connected: the server address or the admin key is empty.', 'gorilla-search' ), __( 'Enter both, then connect.', 'gorilla-search' ) ),
			'unsafe_host'            => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentence follows it in the same paragraph. */ __( 'Not connected: this address points into a private network.', 'gorilla-search' ), __( 'Shoppers and the search server cannot reach it. Use the server\'s public address.', 'gorilla-search' ) ),
			/* translators: %s: the ports allowed, such as "443, 8108". */
			'unreachable'            => array( 'error', sprintf( __( 'Cannot use this address. Check that it starts with https://, that the server is running, and that it can be reached from the internet on one of these ports: %s.', 'gorilla-search' ), implode( ', ', Connect::own_ports() ) ) ),
			'key_refused'            => array( 'error', __( 'The server refused the admin key. Copy it again from your Typesense dashboard (Typesense Cloud: the API keys of your cluster).', 'gorilla-search' ) ),
			'prefix_refused'         => array( 'error', __( 'The admin key works, but not for names starting with this prefix. Use the prefix the key was made for, or a key for this prefix.', 'gorilla-search' ) ),
			// The choice of a prefix came after its ten minutes, from another user, or twice (PrefixInUse).
			'prefix_choice_expired'  => array( 'error', __( 'That choice is no longer open, and nothing was changed. Fill in the form again to connect.', 'gorilla-search' ) ),
			'alias_refused'          => array( 'error', __( 'The admin key may create collections but not create or delete aliases, and every new index switches an alias. Give the key the alias rights, or use a key that has them.', 'gorilla-search' ) ),
			'names_refused'          => array( 'error', __( 'The admin key cannot read the names your searches use: the prefix followed by products and content (for example myshop_products). Give the key the right to read collections, for the whole prefix (myshop_.*), or use a key that has it.', 'gorilla-search' ) ),
			'search_key_needed'      => array( 'error', __( 'The admin key may not create a search-only key. Paste a search-only key under More options.', 'gorilla-search' ) ),
			'search_key_refused'     => array( 'error', __( 'The server refused the search-only key, or it is not for this prefix. Copy it again, or leave it empty.', 'gorilla-search' ) ),
			'search_key_too_strong'  => array( 'error', __( 'That key can do more than search, or reaches other collections. Shoppers\' browsers receive this key: paste a search-only key for this prefix, or leave it empty.', 'gorilla-search' ) ),
			'ipv6_literal'           => array( 'error', __( 'Use the server\'s host name: WordPress cannot send requests to an IPv6 address written as numbers.', 'gorilla-search' ) ),
			// The own-server connect activates its licence for this site first; nothing is changed when it cannot.
			// Pro's own-server license field only (its module asks for the activation; the free zip has neither).
			'activation_expired'     => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */ __( 'Not saved: your license key has expired.', 'gorilla-search' ), $alone ? __( 'It cannot be used for this site\'s plugin updates. Renew it in your account. Your connection was not changed.', 'gorilla-search' ) : __( 'It cannot be used for this site\'s plugin updates. Renew it in your account, or leave the license field empty. Your connection was not changed.', 'gorilla-search' ), $account, self::account_words() ),
			'activation_no_sites'    => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */ __( 'Not saved: your license key has no site left for this one.', 'gorilla-search' ), __( 'It is in use on another site. Disconnect Gorilla Search there, or choose a plan with more sites in your account. Your connection was not changed.', 'gorilla-search' ), $account, self::account_words() ),
			'activation_refused'     => PlanNotices::told( 'error', /* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */ __( 'Not saved: gorillaplugins.com did not accept this license key.', 'gorilla-search' ), $alone ? __( 'Check for a missing or wrong character. Your connection was not changed.', 'gorilla-search' ) : __( 'Check for a missing or wrong character, or leave the license field empty. Your connection was not changed.', 'gorilla-search' ) ),
			'save_failed'            => PlanNotices::connect_notice( 'save_failed' ),
			// One sentence true whatever answers now.
			'rebuild_queued'         => array( 'success', __( 'The search index is being rebuilt.', 'gorilla-search' ) . ' ' . self::rebuild_words() ),
			'rebuild_nothing_chosen' => array( 'info', __( 'Nothing is chosen for search, so there is nothing to rebuild. Choose what to search in Settings.', 'gorilla-search' ) ),
			'rebuild_cooldown'       => array( 'info', __( 'A build of the search index began less than an hour ago. The Tools tab shows when you can start another rebuild.', 'gorilla-search' ) ),
			'rebuild_forced_wait'    => array( 'info', __( 'A build of the search index began less than 10 minutes ago. The Tools tab shows when you can rebuild anyway.', 'gorilla-search' ) ),
			'rebuild_running'        => array( 'info', __( 'An index is being built now. When it is complete, the Tools tab shows when you can start another rebuild.', 'gorilla-search' ) ),
			'rebuild_not_now'        => PlanNotices::connect_notice( 'rebuild_not_now' ),
			'rebuild_no_background'  => array( 'error', __( 'The search index cannot be rebuilt now: the Action Scheduler plugin, which runs the rebuild in the background, is not installed and active. Install or activate it, then rebuild.', 'gorilla-search' ) ),
		);
		if ( in_array( $code, array( ControlPlane::FREE_KEY_TAKEN, 'free_key_replaced', 'replace_expired', 'replace_refused', 'replace_wait', 'replace_unknown', 'replace_in_progress' ), true ) ) {
			// A second free key on this site (the website's refusal) and its replacement's outcomes.
			return PlanNotices::connect_notice( $code, $detail, $refusal );
		}
		return isset( $messages[ $code ] ) ? $messages[ $code ] : null;
	}

	/**
	 * The blocked licence's notice: the same words after a connect refused and on every view since.
	 *
	 * @return array
	 */
	private static function blocked_words() {
		return array( 'error', Texts::get( self::is_store() ? 'blocked_shop' : 'blocked_site' ), Links::SUPPORT, __( 'Support', 'gorilla-search' ) );
	}

	/**
	 * The words for a licence notice the daily status check kept (Core\Licence::notices()), or null.
	 *
	 * @param string $code  licence_ended, no_search_plan, store_unknown, reconnect, licence_expired or connected_again.
	 * @param int    $until The date search stops (licence_expired), the date of the new connection (connected_again), or 0.
	 * @return array{0:string,1:string,2:string,3:string}|null Kind, message, a link's address and text.
	 */
	public static function licence_notice( $code, $until = 0 ) {
		$account = self::account_words();
		switch ( $code ) {
			case 'licence_ended':
				return array( 'error', self::sells_products() ? __( 'Your Gorilla Search plan has ended, so your products are no longer sent to search and your shop uses WordPress search. Renew it in your account: Gorilla Search connects again by itself within a day.', 'gorilla-search' ) : __( 'Your Gorilla Search plan has ended, so your content is no longer sent to search and your site uses WordPress search. Renew it in your account: Gorilla Search connects again by itself within a day.', 'gorilla-search' ), Links::ACCOUNT, $account );
			case 'no_search_plan':
				return array( 'error', Texts::get( self::sells_products() ? 'no_plan_stop_shop' : 'no_plan_stop_site' ), self::url( 'own' ), __( 'I run my own server', 'gorilla-search' ) );
			case 'reconnect':
				return array( 'error', Texts::get( self::sells_products() ? 'reconnect_shop' : 'reconnect_site' ), self::url( 'reconnect' ), __( 'Connect again', 'gorilla-search' ) );
			case 'store_unknown':
				return array( 'error', Texts::get( 'store_unknown' ), self::url( 'connection' ), __( 'Connection', 'gorilla-search' ) );
			case 'connected_again':
				// A note with its date, nothing to do: no link.
				return (int) $until > 0
					? array( 'info', sprintf( Texts::get( 'connected_again' ), wp_date( (string) get_option( 'date_format' ), (int) $until ) ), '', '' )
					: null;
			case 'licence_expired':
				$until = (int) $until;
				// Before the day it ends the plan has not expired: say when it ends and what to check, as Overview's live
				// card does; after it, that it has expired.
				return array(
					'warning',
					$until > time()
						? implode( ' ', Status::plan_ends_words( $until ) )
						// Past the date (or none given) while search works: not renewed yet, never "expired".
						: ( null !== Connection::get()
							? implode( ' ', Status::plan_overdue_words() )
							: __( 'Your Gorilla Search plan has ended. Renew it in your account to search with Gorilla Search again.', 'gorilla-search' ) ),
					Links::ACCOUNT,
					$account,
				);
		}
		return null;
	}

	/**
	 * Prints one notice (a connect notice or a licence notice): the role from the kind (an error is an alert), the
	 * link only when the notice has one.
	 *
	 * @param array  $message Kind, message, and optionally a link's address and text, the lead the message starts
	 *                        with, printed bold (what happened, then why and what to do: PlanNotices), and the support
	 *                        reference, printed as its own small line.
	 * @param string $id          The element's id, or ''.
	 * @param string $role        The role, or '' for the kind's (a lasting state is a status).
	 * @param bool   $dismissible Whether it carries WordPress's own close button (is-dismissible): a one-time message
	 *                            of the address's gs_notice, never a lasting state.
	 */
	private static function print_notice( array $message, $id = '', $role = '', $dismissible = false ) {
		$text = (string) $message[1];
		$lead = isset( $message[4] ) ? (string) $message[4] : '';
		$lead = '' !== $lead && 0 === strpos( $text, $lead ) ? $lead : '';
		printf(
			'<div%1$s class="notice notice-%2$s%6$s" role="%3$s"><p>%4$s%5$s',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			esc_attr( (string) $message[0] ),
			esc_attr( '' !== $role ? $role : ( 'error' === $message[0] ? 'alert' : 'status' ) ),
			'' !== $lead ? '<strong>' . esc_html( $lead ) . '</strong> ' : '',
			// Escaped; a key named by masked_key() in bold.
			wp_kses( self::masked_key_html( '' !== $lead ? ltrim( substr( $text, strlen( $lead ) ) ) : $text ), self::masked_key_allowed_html() ),
			$dismissible ? ' is-dismissible' : ''
		);
		if ( isset( $message[2], $message[3] ) && '' !== (string) $message[2] ) {
			// A link that leaves the plugin (Your account, Support, the website's prices) opens in a new tab with the one
			// external-link mark; a link to one of this page's views stays a plain link.
			if ( 0 === strpos( (string) $message[2], admin_url() ) ) {
				printf( ' <a href="%1$s">%2$s</a>', esc_url( (string) $message[2] ), esc_html( (string) $message[3] ) );
			} else {
				echo ' ';
				self::print_link( (string) $message[2], (string) $message[3] );
			}
		}
		echo '</p>';
		PlanNotices::print_reference( $message );
		echo '</div>';
	}

	/**
	 * The connected notice's words: a connection that kept a live index says so (the redirect's detail 'kept', read
	 * once), a new one says what happens next. Without Action Scheduler both say the index waits for that plugin.
	 * After the choice on the page "This prefix is already in use": the prefix chosen ('new_prefix'), or the other
	 * site's index replaced ('replaced').
	 *
	 * @param string $detail The notice's detail ('kept', 'not_moved', 'new_prefix', 'replaced' or '').
	 * @param bool   $store  Whether the site's products are searched (sells_products()).
	 * @return string
	 */
	private static function connected_words( $detail, $store ) {
		if ( 'replaced' === $detail ) {
			// Another site's index on the own server's prefix, replaced by choice (PrefixInUse). This site cannot switch
			// the other one off: it keeps its keys and reads and writes through the same alias, now this site's index.
			return __( 'Connected. The other site\'s index was replaced. If that site is still connected, it now uses this site\'s index: disconnect it there, or connect it again with its own prefix.', 'gorilla-search' );
		}
		if ( 'new_prefix' === $detail ) {
			// Another prefix chosen instead of another site's index: the one now stored.
			$prefix = (string) ( Connection::public_view() + array( 'prefix' => '' ) )['prefix'];
			return sprintf(
				Plugin::background()
					/* translators: %s: the name prefix this site now uses on the server, such as myshop_k7p2_. */
					? __( 'Connected with the prefix %s. The other site was not touched. Your search index is being built.', 'gorilla-search' )
					/* translators: %s: the name prefix this site now uses on the server, such as myshop_k7p2_. */
					: __( 'Connected with the prefix %s. The other site was not touched. Your search index is built once the Action Scheduler plugin is installed and active.', 'gorilla-search' ),
				$prefix
			);
		}
		if ( ! Plugin::background() ) {
			// Nothing reaches the index without Action Scheduler: the connection is saved, the build waits for it.
			if ( 'kept' === $detail && Settings::get( 'live' ) ) {
				return __( 'Connected again. Your search index is kept, but changes reach it only once the Action Scheduler plugin is installed and active.', 'gorilla-search' );
			}
			return $store
				? __( 'Connected. Your products go into search once the Action Scheduler plugin is installed and active; until then your shop keeps its own search.', 'gorilla-search' )
				: __( 'Connected. Your content goes into search once the Action Scheduler plugin is installed and active; until then your site keeps its own search.', 'gorilla-search' );
		}
		if ( 'not_moved' === $detail ) {
			// The move was asked, and the service made this site an index of its own.
			return $store
				? __( 'Connected with a search index of its own: the original address still uses its search index, so it was not moved. Your products go into search next; your shop keeps its own search until its search index is complete.', 'gorilla-search' )
				: __( 'Connected with a search index of its own: the original address still uses its search index, so it was not moved. Your content goes into search next; your site keeps its own search until its search index is complete.', 'gorilla-search' );
		}
		if ( 'kept' === $detail && Settings::get( 'live' ) ) {
			return Settings::get( 'paused' )
				? __( 'Connected again. Your search index is kept; search stays paused until you resume it.', 'gorilla-search' )
				: __( 'Connected again. Your search index is kept and goes on answering searches.', 'gorilla-search' );
		}
		return $store
			? __( 'Connected. Your products go into search next; your shop keeps its own search until its search index is complete.', 'gorilla-search' )
			: __( 'Connected. Your content goes into search next; your site keeps its own search until its search index is complete.', 'gorilla-search' );
	}

	/**
	 * Every notice code the page shows: the one list the URL's gs_notice is checked against.
	 *
	 * @return string[]
	 */
	public static function notice_codes() {
		$codes = array( 'connected', 'disconnected', 'key_missing', 'licence_unknown', 'not_a_licence_key', 'site_not_allowed', 'licence_ended', 'no_search_plan', 'contract', 'not_available', 'busy', 'unavailable', 'too_many_requests', 'service_unreachable', 'bad_answer', 'service_key', 'fields_missing', 'unsafe_host', 'unreachable', 'key_refused', 'prefix_refused', 'alias_refused', 'names_refused', 'search_key_needed', 'search_key_refused', 'search_key_too_strong', 'ipv6_literal', 'not_a_licence_key_own', 'not_a_licence_alone', 'licence_added', 'licence_saved', 'products_on', 'activation_expired', 'activation_no_sites', 'activation_refused', 'save_failed', 'rebuild_queued', 'rebuild_cooldown', 'rebuild_forced_wait', 'rebuild_running', 'rebuild_nothing_chosen', 'rebuild_not_now', 'rebuild_no_background', 'licence_forgotten', 'licence_forgotten_own', 'licence_other_used', 'not_open', 'blocked', 'blocked_key', 'move_other_licence', 'move_unavailable', ControlPlane::FREE_KEY_TAKEN, 'free_key_replaced', 'replace_expired', 'replace_refused', 'replace_wait', 'replace_unknown', 'replace_in_progress', 'paid_plan_active', 'refused', 'prefix_choice_expired' );
		return array_values(
			array_filter(
				$codes,
				function ( $code ) {
					return null !== self::notice( $code );
				}
			)
		);
	}

	/**
	 * Which form field a notice is about, for aria-invalid (the field's id).
	 *
	 * @param string $code Notice code.
	 * @return string
	 */
	public static function notice_field( $code ) {
		$fields = array(
			'key_missing'           => 'gorilla-search-key',
			'licence_unknown'       => 'gorilla-search-key',
			'not_a_licence_key'     => 'gorilla-search-key',
			'licence_ended'         => 'gorilla-search-key',
			'no_search_plan'        => 'gorilla-search-key',
			'site_not_allowed'      => 'gorilla-search-key',
			'blocked'               => 'gorilla-search-key',
			'blocked_key'           => 'gorilla-search-key',
			'move_other_licence'    => 'gorilla-search-key',
			'paid_plan_active'      => 'gorilla-search-key',
			'fields_missing'        => 'gorilla-search-server',
			'unsafe_host'           => 'gorilla-search-server',
			'unreachable'           => 'gorilla-search-server',
			'ipv6_literal'          => 'gorilla-search-server',
			'key_refused'           => 'gorilla-search-admin-key',
			'prefix_refused'        => 'gorilla-search-prefix',
			'alias_refused'         => 'gorilla-search-admin-key',
			'names_refused'         => 'gorilla-search-admin-key',
			'search_key_needed'     => 'gorilla-search-search-key',
			'search_key_refused'    => 'gorilla-search-search-key',
			'search_key_too_strong' => 'gorilla-search-search-key',
			'not_a_licence_key_own' => 'gorilla-search-licence',
			'not_a_licence_alone'   => 'gorilla-search-licence',
			'activation_expired'    => 'gorilla-search-licence',
			'activation_no_sites'   => 'gorilla-search-licence',
			'activation_refused'    => 'gorilla-search-licence',
		);
		if ( ControlPlane::FREE_KEY_TAKEN === $code ) {
			// The key field: another free key is this site's.
			return 'gorilla-search-key';
		}
		return isset( $fields[ $code ] ) ? $fields[ $code ] : '';
	}

	/**
	 * The attributes that tie a field to the notice about it.
	 *
	 * @param string $field  The field's id.
	 * @param string $notice The current notice code.
	 * @param string $help   The id of the field's own help line.
	 */
	public static function field_state( $field, $notice, $help ) {
		$describedby = $help;
		if ( '' !== $notice && self::notice_field( $notice ) === $field ) {
			echo ' aria-invalid="true"';
			$describedby = 'gorilla-search-notice ' . $help;
		}
		// A field with no help of its own (the own-server form's admin key) names nothing until a notice is about it.
		if ( '' !== trim( $describedby ) ) {
			echo ' aria-describedby="' . esc_attr( trim( $describedby ) ) . '"';
		}
	}

	/**
	 * Which view to show: a tab when asked for, the welcome screen while not connected, else Status.
	 *
	 * @return string
	 */
	public static function current_view() {
		$tab = Request::query_choice( 'tab', array_merge( self::TABS, self::VIEWS, array_keys( self::OLD_TABS ) ) );
		$tab = isset( self::OLD_TABS[ $tab ] ) ? self::OLD_TABS[ $tab ] : $tab;
		if ( 'statistics' === $tab && ! in_array( $tab, self::tabs(), true ) ) {
			// The free edition has no Statistics tab: an old address or bookmark opens Overview.
			$tab = 'overview';
		}
		if ( '' === $tab || 'licence' === $tab ) {
			$first = 'overview';
			return self::is_connected() ? $first : 'welcome';
		}
		// A tab about a connection (Overview, Connection, Tools) has nothing to show without one, also when the stored
		// keys no longer decrypt: the setup screen instead. Settings and Help stay reachable, as the setup screen links
		// them.
		if ( in_array( $tab, self::CONNECTED_TABS, true ) && ! self::is_connected() ) {
			return 'welcome';
		}
		return $tab;
	}

	/**
	 * Renders the page.
	 */
	public static function render() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to use this page.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		$gs_view        = self::current_view();
		$gs_settings    = Settings::get();
		$gs_notice      = Request::query_choice( 'gs_notice', self::notice_codes() );
		$gs_can_connect = current_user_can( Connect::CAPABILITY );

		$gs_er_step = false;
		?>
		<div class="wrap" id="gd-admin">
			<?php // The header with the version on the tabs and the setup screen; the own-server form, the reconnect view and the switch show none. ?>
			<?php if ( in_array( $gs_view, self::TABS, true ) || in_array( $gs_view, array( 'welcome', 'licence' ), true ) ) : ?>
				<?php // The approved header: the mark, the name and version, and the three outside links at the right, each with the external-link mark. ?>
				<div class="gd-header">
					<?php self::mark( 32 ); ?>
					<?php // The plan's name in a small neutral pill, centered with the title (no "Pro" pill: the title says it). ?>
					<h1><?php echo esc_html( self::product_name() ); ?> <?php echo wp_kses( self::plan_pill(), array( 'span' => array( 'class' => true ) ) ); ?><span class="gd-version">v<?php echo esc_html( GORILLA_SEARCH_VERSION ); ?></span></h1>
					<nav class="gd-header-links" aria-label="<?php esc_attr_e( 'Gorilla Search links', 'gorilla-search' ); ?>">
						<?php
						self::print_link( gorilla_search_docs_url(), __( 'Guide', 'gorilla-search' ) );
						self::print_link( Links::SUPPORT, __( 'Support', 'gorilla-search' ) );
						self::print_link( Links::ACCOUNT, self::account_words() );
						?>
					</nav>
				</div>
			<?php else : ?>
				<h1><?php echo esc_html( self::product_name() ); ?></h1>
			<?php endif; ?>
			<?php // WordPress's common.js moves notices after this line; without it, after the first h1, inside the header's row. ?>
			<hr class="wp-header-end" />
			<?php
			if ( 'woocommerce' === self::parent_slug() ) {
				// Under Settings, WordPress prints the saved message itself.
				settings_errors();
			}
			$gs_message = null;
			$gs_pro_on  = false;
			if ( '' !== $gs_notice ) {
				$gs_detail = (string) get_transient( 'gorilla_search_notice_' . get_current_user_id() );
				delete_transient( 'gorilla_search_notice_' . get_current_user_id() );
				// A refused connect's reason and support code, read once and checked again (Connect::REFUSAL).
				$gs_refusal = get_transient( Connect::REFUSAL . get_current_user_id() );
				$gs_refusal = is_array( $gs_refusal ) ? ControlPlane::refusal( $gs_refusal ) : array();
				delete_transient( Connect::REFUSAL . get_current_user_id() );
				// The redesigned indexing screen's first step says "Connected" in place of the notice, and where search is
				// live already the card under it says so.
				$gs_message = Indexing::hides_connected_notice( $gs_view, $gs_notice, $gs_detail ) ? null : self::notice( $gs_notice, $gs_detail, $gs_refusal );
				// The step after a connect says "Search is connected" in its heading: the plain notice is not said twice.
				$gs_message = $gs_er_step && 'connected' === $gs_notice && '' === $gs_detail ? null : $gs_message;
				if ( $gs_message && ControlPlane::FREE_KEY_TAKEN === $gs_notice ) {
					// Another free key: its alert carries the replace button while the site is still connected.
					PlanNotices::free_key_notice( 'gorilla-search-notice', $gs_refusal );
				} elseif ( $gs_message && ! ( $gs_pro_on && 'connected' === $gs_notice ) ) {
					// A one-time message: WordPress's close button, and WordPress takes gs_notice out of the address
					// (removable_query_args()).
					self::print_notice( $gs_message, 'gorilla-search-notice', '', true );
				}
			}
			if ( ( ! is_array( $gs_message ) || 'error' !== $gs_message[0] ) && Licence::blocked() ) {
				// Until a connect succeeds; not beside an error notice, which is about what was just tried (the redirect's own
				// blocked notice says it once), on every other view.
				// A state shown on every view, not news: read when reached, not announced each time.
				self::print_notice( self::blocked_words(), '', 'status' );
			}
			if ( Connection::site_moved() ) {
				// Connect on a copy gives it an index of its own; the move button
				// beside it sends the copied token, so the search index follows the site when the old address no longer uses
				// it (staging made live keeps its index). An own server's copy connects on its own, as before.
				// One whole sentence per case for translators.
				// One choice of words: a shop manager is told who connects; on a copy whose
				// form offers the move, the views that show the button (welcome and reconnect) name it and the others point
				// to the welcome screen; an own server's copy connects on its own.
				$gs_move_offered = Connect::empty_field()['copy'];
				if ( ! current_user_can( Connect::CAPABILITY ) ) {
					$gs_copy_words = __( 'This site has a different address than the one that was connected (a copy, such as a staging site?). It uses WordPress search and does not write to the search index. An administrator of this site can connect it.', 'gorilla-search' );
				} elseif ( $gs_move_offered && in_array( $gs_view, array( 'welcome', 'reconnect' ), true ) ) {
					$gs_copy_words = __( 'This site has a different address than the one that was connected (a copy, such as a staging site?). It uses WordPress search and does not write to the search index. To use Gorilla Search here, press Connect: this site gets a search index of its own, as long as your plan has room for another site. If this site takes the place of the original one, press "This site replaces ..." beside Connect instead, so the search index follows the site.', 'gorilla-search' );
				} elseif ( $gs_move_offered ) {
					$gs_copy_words = __( 'This site has a different address than the one that was connected (a copy, such as a staging site?). It uses WordPress search and does not write to the search index. To use Gorilla Search here, open the welcome screen: Connect gives this site a search index of its own, and "This site replaces ..." moves the search index here.', 'gorilla-search' );
				} else {
					$gs_copy_words = __( 'This site has a different address than the one that was connected (a copy, such as a staging site?). It uses WordPress search and does not write to the search index. Connect it on its own to use Gorilla Search here.', 'gorilla-search' );
				}
				echo '<div class="notice notice-warning" role="status"><p>' . esc_html( $gs_copy_words ) . '</p></div>';
			} elseif ( Connection::unreadable() ) {
				echo '<div class="notice notice-warning" role="status"><p>' . esc_html( self::unreadable_words() ) . '</p></div>';
			}
			foreach ( Licence::notices() as $gs_licence ) {
				if ( 'overview' === $gs_view && 'licence_expired' === $gs_licence['code'] && Status::plan_ends() > 0 && self::is_connected() ) {
					// Said once, inside Overview's live card with its advice.
					continue;
				}
				// The service's size notices in PlanNotices' words, the others here.
				$gs_licence_message = PlanNotices::licence_notice( $gs_licence );
				$gs_licence_message = null !== $gs_licence_message ? $gs_licence_message : self::licence_notice( $gs_licence['code'], $gs_licence['until'] );
				if ( $gs_licence_message ) {
					self::print_notice( $gs_licence_message );
				}
			}
			// The word an update left for an administrator (the text of posts kept searched), said once, here only.
			Upgrade::tell_text_kept();
			// The free edition's one line about Pro, on Overview only.
			self::upgrade_line( $gs_view );
			// Near the plan's items cap: one line on the tabs, until hidden; never beside the red line of a site past
			// the free plan's limit (the near line reads the kept count, the red line the live one).
			if ( null === Overview::past_free() ) {
				PlanNotices::near_line( $gs_view );
			}
			// Past the free plan's limit, the red line on the tabs but Overview.
			Overview::above_tabs( $gs_view );
			// Pro's one line offering Products to a shop that came from the free edition.
			self::products_line( $gs_view );
			if ( 'welcome' === $gs_view || 'reconnect' === $gs_view ) {
				// The setup wizard; reconnect shows its key form while the store is still connected (the reconnect
				// notice's link).
				include __DIR__ . '/views/welcome.php';
			} elseif ( 'own' === $gs_view || 'cloud' === $gs_view ) {
				include __DIR__ . '/views/connect-own.php';
			} elseif ( 'switch' === $gs_view ) {
				include __DIR__ . '/views/switch.php';
			} elseif ( PrefixInUse::VIEW === $gs_view ) {
				// Another site's index on the own server's prefix: the choice, in place of the setup card.
				include __DIR__ . '/views/prefix-in-use.php';
			} elseif ( 'replace' === $gs_view ) {
				// The confirm step of an old free key's replacement, in place of the setup card.
				include __DIR__ . '/views/replace-key.php';
			} else {
				self::render_tabs( $gs_view );
				echo '<div class="gd-settings-wrap">';
				switch ( $gs_view ) {
					case 'settings':
						include __DIR__ . '/views/tab-settings.php';
						break;
					case 'connection':
						include __DIR__ . '/views/tab-connection.php';
						break;
					case 'statistics':
						// Pro's statistics draw it; without them (the free edition) current_view() never shows it.
						do_action( 'gorilla_search_statistics_tab_render', $gs_settings );
						break;
					case 'tools':
						include __DIR__ . '/views/tab-tools.php';
						break;
					case 'help':
						include __DIR__ . '/views/tab-help.php';
						break;
					default:
						include __DIR__ . '/views/tab-overview.php';
				}
				echo '</div>';
				// The one footer line on every tab, never on the setup screen.
				self::footer( $gs_view );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Whether Pro's statistics draw the Statistics tab, with the problems (the filter gorilla_search_statistics_tab);
	 * never in the free edition, which keeps its problems on Tools and links there, and has no Statistics tab
	 * (tabs()).
	 *
	 * @return bool
	 */
	public static function statistics_tab() {
		return true === apply_filters( 'gorilla_search_statistics_tab', false );
	}

	/**
	 * The tabs this edition shows, in the order of TABS: without Pro's statistics (the free edition) no Statistics.
	 *
	 * @return string[]
	 */
	public static function tabs() {
		return self::statistics_tab() ? self::TABS : array_values( array_diff( self::TABS, array( 'statistics' ) ) );
	}

	/**
	 * The tab bar: every tab once connected; before that Setup first, back to the setup screen, then Settings and Help,
	 * the setup screen's own links (the other tabs would open the setup screen again, current_view()).
	 *
	 * @param string $current The current tab.
	 */
	private static function render_tabs( $current ) {
		// In the order of TABS.
		$labels = array(
			'overview'   => __( 'Overview', 'gorilla-search' ),
			'settings'   => __( 'Settings', 'gorilla-search' ),
			'connection' => __( 'Connection', 'gorilla-search' ),
			'statistics' => __( 'Statistics', 'gorilla-search' ),
			'tools'      => __( 'Tools', 'gorilla-search' ),
			'help'       => __( 'Help', 'gorilla-search' ),
		);
		// Only this edition's tabs: the free edition has no Statistics tab.
		$labels = array_intersect_key( $labels, array_flip( self::tabs() ) );
		if ( ! self::is_connected() ) {
			// The page's own address opens the setup screen while the site is not connected (current_view()).
			$labels = array( '' => __( 'Setup', 'gorilla-search' ) ) + array_diff_key( $labels, array_flip( self::CONNECTED_TABS ) );
		}
		echo '<nav class="gd-nav-tab-wrapper" aria-label="' . esc_attr__( 'Gorilla Search sections', 'gorilla-search' ) . '">';
		foreach ( $labels as $tab => $label ) {
			$tab = (string) $tab;
			printf(
				'<a href="%1$s" class="gd-nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * What support needs to know about this site, as plain text lines. Never a key, an address or personal data.
	 *
	 * @return string
	 */
	public static function system_info() {
		// The same text as Status's Copy for support: one text for support.
		$state = self::is_connected() ? Status::first_line( Settings::get() )[2] : __( 'Not connected yet', 'gorilla-search' );
		return Status::support_text( Status::values( $state ) );
	}

	/**
	 * The line on the licence used for updates, on Help and in the Connection tab's table: its last four
	 * characters only, masked ("The key *****572b"; nothing of a key of 8 characters or fewer), and only to
	 * administrators; or where to add one. The free edition, which WordPress.org updates, names the connection's
	 * licence (the free plan's key too) and never speaks of updates. Plain text: print it with
	 * print_masked_key_text() (or masked_key_html()), so the masked key shows in bold.
	 *
	 * @param bool $with_plan Whether to name the plan of a hosted connection beside the key (Help).
	 * @param bool $here      Whether it is on the Connection tab, where Pro's field for an own server's license is right under it.
	 * @return string
	 */
	public static function licence_line( $with_plan = false, $here = false ) {
		$pro = Plugin::pro();
		// The licence for updates, as the module that takes updates from the store names it by its fingerprint (also
		// wp-config.php's); without one, the connection's. The hook never carries the key itself.
		$licence = LicenceKeys::updates_licence( (string) apply_filters( 'gorilla_search_updates_licence', LicenceKeys::fingerprint( Connection::licence_key() ) ) );
		if ( ! current_user_can( Connect::CAPABILITY ) ) {
			// A shop manager learns that updates are set up, never any character of the licence.
			if ( '' !== $licence ) {
				return __( 'Set up by an administrator.', 'gorilla-search' );
			}
			if ( '' !== LicenceKeys::reconnect_licence() ) {
				return $pro ? __( 'None while disconnected. An administrator connects again to get updates.', 'gorilla-search' ) : __( 'None while disconnected.', 'gorilla-search' );
			}
		}
		if ( strlen( $licence ) > 8 ) {
			// Help names the plan beside it, as drawn: "The licence key *****579e (Gorilla Search Medium plan)"; only
			// when the key shown is the connection's own (wp-config.php's or an earlier one is not that plan's).
			$connection = Connection::public_view();
			$own        = LicenceKeys::same_licence( Connection::licence_key(), $licence );
			$plan       = $with_plan && $own && isset( $connection['source'], $connection['plan'] ) && 'hosted' === $connection['source'] ? Setup::plan_name( $connection['plan'] ) : '';
			// The edition's word for the key (the free edition's "key", Pro's "license key"): Texts.
			if ( '' !== $plan ) {
				if ( Setup::is_own_server( $connection['plan'] ) ) {
					return sprintf( Texts::get( 'licence_line_own' ), self::masked_key_of( $licence ), $plan );
				}
				return sprintf( Texts::get( 'licence_line_plan' ), self::masked_key_of( $licence ), $plan );
			}
			return sprintf( Texts::get( 'licence_line' ), self::masked_key_of( $licence ) );
		}
		if ( '' !== $licence ) {
			return Texts::get( 'licence_stored' );
		}
		$kept = LicenceKeys::reconnect_licence();
		if ( '' !== $kept ) {
			// The same rule as the stored key's: nothing of a key of 8 characters or fewer (the mask alone).
			$masked = self::masked_key_of( $kept );
			return $pro
				/* translators: %s: the kept license key, masked to its last four characters, such as *****572b. */
				? sprintf( __( 'None while disconnected. Connect again to get updates: your license key %s is kept, so you need not paste it.', 'gorilla-search' ), $masked )
				: sprintf( Texts::get( 'kept_line' ), $masked );
		}
		if ( ! $pro ) {
			// On its own server the free edition needs no licence (4.3).
			return Setup::is_own() ? __( 'None needed on your own server.', 'gorilla-search' ) : __( 'None.', 'gorilla-search' );
		}
		if ( $here && Setup::is_own() && current_user_can( Connect::CAPABILITY ) && null !== Connection::get() ) {
			return __( 'None: this plugin gets no updates.', 'gorilla-search' );
		}
		return Setup::is_own()
			? __( 'None, so this plugin gets no updates. An administrator adds the license key on the Connection tab.', 'gorilla-search' )
			: __( 'None. Updates come once a license key is stored.', 'gorilla-search' );
	}

	/**
	 * The text this plugin suggests for the site's privacy policy (admin_init): what a search sends and what the
	 * found-nothing count keeps.
	 */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'The words of each search are sent to the search server this site uses, to find the results. For the drop-down under the search box, the visitor\'s browser sends what they type, as they type, straight to that search server, which sees their IP address.', 'gorilla-search' ) . '</p>'
			. '<p>' . esc_html__( 'Searches that found nothing are counted, and the words of some of them (in a busy hour at most one a minute, at most 100 phrases) are kept on this site for 7 days, so the site owner can add what visitors look for. A phrase with an @ or a long number in it is never kept; the phrases are not linked to any visitor and never sent anywhere.', 'gorilla-search' ) . '</p>'
			. '<p>' . esc_html__( 'The number of searches per hour is also kept on this site for 7 days, with no search words and nothing about the visitor, so the site owner can see how much search is used.', 'gorilla-search' ) . '</p>';
		/**
		 * The privacy policy text this plugin suggests, as escaped paragraphs: an edition's own features add theirs.
		 *
		 * @param string $text The paragraphs.
		 */
		$text = wp_kses_post( (string) apply_filters( 'gorilla_search_privacy_policy', $text ) );
		wp_add_privacy_policy_content( self::product_name(), $text );
	}

	/**
	 * The post types the Search tab offers, with their names.
	 *
	 * @return array<string,string> Post type => plural name.
	 */
	public static function post_type_choices() {
		$choices = array();
		$types   = Settings::searchable_post_types();
		if ( in_array( 'product', $types, true ) ) {
			// On a store, products come first.
			$types = array_merge( array( 'product' ), array_diff( $types, array( 'product' ) ) );
		}
		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			if ( $object ) {
				$choices[ $type ] = (string) $object->labels->name;
			}
		}
		return $choices;
	}

	/**
	 * The hidden fields every tab form carries.
	 *
	 * @param string $form The form's name (search, advanced, status).
	 */
	public static function form_fields( $form ) {
		// settings_fields() without its return address, which is this page's address as requested: options.php goes back
		// to it after a save, so a one-time message closed on this page would show again. The same address without
		// gs_notice instead.
		printf( '<input type="hidden" name="option_page" value="%s" />', esc_attr( Settings::OPTION ) );
		echo '<input type="hidden" name="action" value="update" />';
		wp_nonce_field( Settings::OPTION . '-options', '_wpnonce', false );
		$back = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( '' !== $back ) {
			printf( '<input type="hidden" name="_wp_http_referer" value="%s" />', esc_attr( self::keeps_free_key_alert() ? $back : remove_query_arg( 'gs_notice', $back ) ) );
		}
		printf( '<input type="hidden" name="%s[_form]" value="%s" />', esc_attr( Settings::OPTION ), esc_attr( $form ) );
		// The house validator's marker for which tab a form belongs to (WordPress returns to it through _wp_http_referer).
		printf( '<input type="hidden" name="_wp_http_referer_tab" value="%s" />', esc_attr( $form ) );
	}

	/**
	 * Carries a switch Settings does not show (a product setting where products are not searched) with its stored
	 * value: a hidden field when it is on, nothing when it is off, as the switch itself would post. The one sanitizer
	 * reads a missing toggle as unchecked, so this keeps the stored value through a save instead of wiping it.
	 *
	 * @param string              $key      The setting.
	 * @param array<string,mixed> $settings The settings.
	 */
	public static function kept_toggle( $key, array $settings ) {
		if ( ! empty( $settings[ $key ] ) ) {
			printf( '<input type="hidden" name="%s" value="1" />', esc_attr( Settings::OPTION . '[' . $key . ']' ) );
		}
	}
}
