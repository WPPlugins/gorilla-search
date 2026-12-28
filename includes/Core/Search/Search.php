<?php
/**
 * File: includes/Core/Search/Search.php
 * Version: 0.1.54
 * Description: The results page answered by Typesense. For the main search query
 *              of a front-end request (and for a search query of a theme's or plugin's own that sets the query var
 *              gorilla_search to true), one multi_search in posts_pre_query gives the page's posts in Typesense's order
 *              and sets found_posts and max_num_pages; the theme renders its own page with them. Products go through
 *              the product hooks (gorilla_search_products_*), which the module that adds the products feature fills
 *              (the shop's filters, sort and counts); an ID list another plugin set on the main product search
 *              (post__in) is kept to exactly (product_list()); content (posts, pages, custom post types
 *              chosen on the Search tab) through search.php. When Typesense fails, is slow or the breaker is open,
 *              posts_pre_query gives null back and WordPress searches as without us. Only the node's
 *              own faults count for the breaker; a request the visitor made wrong never does. The
 *              posts shown pass WordPress's own visibility rules. A content search that found nothing while the index
 *              is kept to a plan's items cap with items past it is WordPress's (past_cap(), its verdict kept ten
 *              minutes, worked out by one view at a time, a failed read kept as no for a minute, which also gives the
 *              dropdown its words): the older items are not in the index. A membership plugin's restriction verdict is
 *              kept in a transient, deleted on a change of its meta keys (watch_member_meta()), and never kept when such
 *              a change came while it was worked out (MEMBER_CHANGED). The notes kept per query object are keyed by spl_object_id().
 *              A counted search fires gorilla_search_search_counted (its words and results), which Pro's statistics hook.
 *              An automated search (Automated) is counted on its own and reaches none of these counts.
 *              The administrator's note in the admin bar points to where the problems are listed: the Statistics tab
 *              where there is one (Pro), Tools otherwise, each at its problems (#gorilla-search-problems).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core\Search;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Client;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\FailureRun;
use GorillaSearch\Core\Identifiers;
use GorillaSearch\Core\Index\Capped;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Index\Queue;
use GorillaSearch\Core\Index\Sources;
use GorillaSearch\Core\Request;
use GorillaSearch\Core\Settings;
use GorillaSearch\Plugin;

/**
 * The search path.
 *
 * A node fault is recorded in Status's problems list for the first failure of a spell and when the breaker opens,
 * never for every failed search (Queue::search_problem()); a 200 answer whose search carries 401, 403, 429 or 5xx
 * gives that cause (code_error()). A stopped hosted store (Connection::get() null) searches with WordPress.
 *
 * A plain first-page search our code answered is counted for Overview's week (SearchCount); one that found nothing
 * is also counted by FoundNothing, never for a page whose parsed filters narrow it, the empty search or a user with
 * the admin page's capability.
 *
 * A content search on a WooCommerce site is answered: WooCommerce's clause hiding products set to be hidden from
 * search is the only tax clause the content collection accepts, since it never holds a product. A search this code
 * cannot answer exactly is refused and recorded with a reason key only, at most hourly (record_refusal()), shown on
 * Status and in the admin bar; it is also refused while a plugin known to hide content in SQL is active
 * (content_hidden_by()).
 *
 * Hits with no post behind them go into the strays record (an hour, at most 100 a source), which every search's
 * first ask leaves out; a page that finds a new stray asks once more without it. Nothing is queued from a visitor's
 * request.
 *
 * send() gives each request what is left of the page's 3 s budget (Answer::time_left()) and sends none with less
 * than a second left; a timeout cut short by the budget is not the node's fault. verdict() is the breaker's one
 * reading of an unanswered send(), and FailureRun hears each search's outcome.
 *
 * post__not_in IDs of a post of a type the search asks for go to Typesense as an exclusion (excluded_ids()); only
 * published posts without a password count toward MAX_EXCLUDED, since only those are in the content index.
 */
final class Search {

	/** Results per page at most (Typesense's per_page limit). */
	const MAX_PER_PAGE = 250;

	/**
	 * Stray documents found by searches: IDs with no post, per source, left out of every search until the
	 * record's hour is over (the daily self-repair deletes them from the index). A hint only: an ID whose post exists
	 * is never left out (strays()). Small and not autoloaded.
	 */
	const STRAYS = 'gorilla_search_strays';

	/** One results-page request's own time limit, in seconds. */
	const REQUEST_LIMIT = 2.0;

	/** Stray IDs kept per source at most. */
	const MAX_STRAYS = 100;

	/** IDs of post__not_in a content search sends to Typesense as an exclusion at most; beyond, WordPress answers. */
	const MAX_EXCLUDED = 250;

	/** Distinct post__not_in IDs whose post types a content search reads at most; beyond, WordPress answers. */
	const EXCLUDED_LOOKUP = 1000;

	/**
	 * IDs of another plugin's post__in list a product search sends to Typesense at most; beyond, WordPress answers.
	 * Measured on 96,899 products (Typesense 30.2): 19 ms for one search, 166 ms for a page of seven with filter counts.
	 */
	const MAX_INCLUDED = 10000;

	/**
	 * When a visitor's product search was last kept to another plugin's list (time; 0 when never, or only to lists
	 * that change nothing for shoppers) and when that was last checked (checked): written at most once an hour, not
	 * autoloaded, for Overview's line on the search box. Pro's product search writes it.
	 */
	const PRODUCTS_LIMITED = 'gorilla_search_products_limited';

	/**
	 * When a visitor's content search last left out posts another plugin excludes: array( time ), written at
	 * most once an hour, not autoloaded (Status reads it once per view), for Overview's line on the search box.
	 */
	const CONTENT_EXCLUDED = 'gorilla_search_content_excluded';

	/**
	 * The excluded IDs worked out per query object (excluded_ids()): its inputs' key and its answer.
	 *
	 * @var array<int,array{key:string,ids:int[]|null}>
	 */
	private static $excluded_memo = array();

	/**
	 * This request's stray IDs per source, checked against the posts table once.
	 *
	 * @var array<string,int[]>
	 */
	private static $strays_memo = array();

	/** The deepest result a page may start after: beyond it a page is empty, with no request. */
	const MAX_OFFSET = 10000;

	/** When search last got a 429 (the plan's limit on the Gorilla Search service; not autoloaded). */
	const LAST_429 = 'gorilla_search_last_429';

	/** A transient: a cut-off search was noted in the problems list within the last ten minutes. */
	const CUT_NOTED = 'gorilla_search_cutoff_noted';

	/** The query var a search plugin that replaces the results page marks its own query with. */
	const SEARCH_PLUGIN_MARK = Identifiers::SEARCH_QUERY_MARK;

	/** The longest search string sent (characters). */
	const MAX_QUERY = 200;

	/**
	 * The typo rules of every search, the results page's and the browser's (the same rules in both places): two
	 * typos only from 8 letters (Typesense allows them from 7, which let "sweater" find a water tray); the rest are
	 * Typesense's defaults, set explicitly so a change of default never makes the two disagree.
	 */
	const TYPO_RULES = array(
		'num_typos'             => 2,
		'min_len_1typo'         => 4,
		'min_len_2typo'         => 8,
		'typo_tokens_threshold' => 1,
		'drop_tokens_threshold' => 1,
		'exhaustive_search'     => false,
	);

	/**
	 * The fields a content search matches on, in order of priority: the title and the excerpt, and the text only
	 * while its search is switched on (content_rules()).
	 */
	const CONTENT_FIELDS = array( 'title', 'excerpt', 'content' );

	/**
	 * No curation on any search, by both names of the one switch: enable_curations on Typesense 30 and later,
	 * enable_overrides before (each server ignores the name it does not know).
	 */
	const NO_CURATION = array(
		'enable_curations' => false,
		'enable_overrides' => false,
	);

	/**
	 * Product-search vars the products collection cannot filter by: any of them set makes WordPress answer, whoever
	 * set it. A visitor's URL can set the public ones, which reaches nothing a plain `/?s=` does not reach already;
	 * the code does not try to tell a plugin's var from the URL's, which proved unreliable.
	 */
	const PRODUCT_VARS = array( 'author', 'author__in', 'author__not_in', 'author_name', 'date_query', 'year', 'monthnum', 'day', 'm', 'w', 'post_parent__in', 'post_parent__not_in', 'p', 'name', 'post_name__in', 'page_id', 'pagename', 'title', 'attachment_id', 'exact', 'sentence' );

	/** The narrowing vars no URL can carry (not public query vars): a product search refused for one was a plugin's. */
	const CODE_ONLY = array( 'post__in', 'author__in', 'author__not_in', 'date_query', 'post_parent__in', 'post_parent__not_in', 'post_name__in', 'title', 'post_parent' );

	/**
	 * The query var a theme's or plugin's own search query sets to true to be answered like the main search (asked()).
	 * Never a public query var: no address can set it.
	 */
	const OPT_IN = 'gorilla_search';

	/**
	 * The address parameter of the drop-down's "See all pages and posts" link on a shop (js/search.js sets it to
	 * 'content'): the page's main search is then the content search, though the shop's plain search is not (kind()).
	 */
	const IN = 'gs_in';

	/**
	 * Vars only code can set that change which posts a query of its own gives or their order, and that no answer to
	 * such a query follows: it stays WordPress's even when it opted in, and Status says why (own_query_refusal()).
	 * Its orderby is refused too unless it is relevance or, for content, the date.
	 */
	const OWN_QUERY_VARS = array( 'offset', 'post_status', 'perm', 'has_password', 'post_password', 'comment_count', 'post__not_in', 'meta_key', 'meta_value', 'meta_value_num' );

	/**
	 * The only vars a query of a theme's or plugin's own may hold set and still be answered (own_query_refusal()):
	 * what the answer follows (the search words, the type, the page and its size, the order, the fields, the opt-in),
	 * what the refusals read themselves (OWN_QUERY_VARS, the search columns, a tax query), and WordPress's own
	 * bookkeeping and WooCommerce's mark of its product query (wc_query), which change no post given. Any other var set (menu_order, author, a meta or date query, a parent,
	 * a single post, a taxonomy's own var, a var another plugin reads) leaves the query to WordPress.
	 */
	const OWN_QUERY_ALLOWED = array( 's', 'post_type', 'paged', 'posts_per_page', 'posts_per_archive_page', 'showposts', 'nopaging', 'orderby', 'order', 'fields', self::OPT_IN, 'search_columns', 'search_terms', 'search_terms_count', 'search_orderby_title', 'tax_query', 'suppress_filters', 'ignore_sticky_posts', 'cache_results', 'update_post_term_cache', 'update_post_meta_cache', 'update_menu_item_cache', 'lazy_load_term_meta', 'no_found_rows', 'comments_per_page', 'wc_query' );

	/** Vars WordPress sets to 0 on every query when they are not given: 0 there narrows nothing. */
	const ZERO_BY_DEFAULT = array( 'p', 'page_id', 'attachment_id', 'subpost_id', 'paged', 'year', 'monthnum', 'day', 'w', 'cat', 'tag_id', 'author' );

	/** Content-search vars the content collection cannot filter by: such a search is WordPress's. */
	const CONTENT_VARS = array( 'cat', 'category_name', 'tag', 'tag_id', 'author', 'author_name', 'year', 'monthnum', 'day', 'm', 'w' );

	/**
	 * Registers the search hooks (front-end requests: Plugin::boot()).
	 */
	public static function boot() {
		add_filter( 'posts_pre_query', array( __CLASS__, 'pre_query' ), 10, 2 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'pre_get_posts', array( __CLASS__, 'note_hiding' ), PHP_INT_MAX );
		// A search plugin that marks its query (SEARCH_PLUGIN_MARK) sets its own post__in at pre_get_posts 900001: what
		// the query held just before and just after tells an access plugin's list from its own.
		add_action( 'pre_get_posts', array( __CLASS__, 'before_search_plugin' ), 900000 );
		add_action( 'pre_get_posts', array( __CLASS__, 'after_search_plugin' ), 900002 );
	}

	/**
	 * The main search's post__in just before and just after the marking search plugin's hook (900001), by query.
	 *
	 * @var array<int,array{before:array,after:array}>
	 */
	private static $around_plugin = array();

	/**
	 * Notes the main search's post__in before the marking search plugin (pre_get_posts 900000).
	 *
	 * @param mixed $query Query.
	 */
	public static function before_search_plugin( $query ) {
		// The first run's note only: a main search run again through get_posts() already holds that plugin's own list.
		if ( $query instanceof \WP_Query && $query->is_main_query() && $query->is_search() && ! isset( self::$around_plugin[ spl_object_id( $query ) ] ) ) {
			self::$around_plugin[ spl_object_id( $query ) ] = array(
				'before' => self::id_list( $query->get( 'post__in' ) ),
				'after'  => array(),
			);
		}
	}

	/**
	 * Notes the main search's post__in after the marking search plugin (pre_get_posts 900002).
	 *
	 * @param mixed $query Query.
	 */
	public static function after_search_plugin( $query ) {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		$id = spl_object_id( $query );
		if ( isset( self::$around_plugin[ $id ] ) ) {
			self::$around_plugin[ $id ]['after'] = self::id_list( $query->get( 'post__in' ) );
		}
	}

	/**
	 * A post__in value as its set entries, in order.
	 *
	 * @param mixed $value The query var.
	 * @return array
	 */
	private static function id_list( $value ) {
		return array_values( array_filter( (array) $value, array( __CLASS__, 'is_set' ) ) );
	}

	/**
	 * Whether a membership plugin hides posts from this request's main search: its filter is added in pre_get_posts and
	 * removes itself when it runs, before posts_pre_query, so it is noted last in pre_get_posts.
	 *
	 * @var bool
	 */
	private static $member_hides = false;

	/**
	 * This request's membership verdict, once worked out (null before).
	 *
	 * @var bool|null
	 */
	private static $member_memo = null;

	/**
	 * Last in pre_get_posts: notes whether a membership plugin's hiding filter waits for this main search.
	 *
	 * @param mixed $query The query pre_get_posts passes.
	 */
	public static function note_hiding( $query ) {
		if ( ! self::asked( $query ) ) {
			return;
		}
		$hides = false !== has_filter( 'posts_where', Identifiers::MEMBERS_FILTER );
		// The main search's note stands; another query that opted in can only add to it.
		self::$member_hides = $query->is_main_query() ? $hides : ( self::$member_hides || $hides );
	}

	/**
	 * Whether a query is a search this code may answer: the main search, or another search query of a page view whose
	 * own code set the query var gorilla_search to true (a theme's or a block's second query on the page). Anything
	 * else stays WordPress's; applies() refuses every AJAX and REST request, so results a theme fetches while the
	 * visitor types are WordPress's even when they opt in.
	 *
	 * @param mixed $query Query.
	 * @return bool
	 */
	private static function asked( $query ) {
		return $query instanceof \WP_Query && $query->is_search() && ( $query->is_main_query() || true === $query->get( self::OPT_IN ) );
	}

	/**
	 * Whether Gorilla Search answers this query.
	 *
	 * @param mixed $query Query.
	 * @return bool
	 */
	public static function applies( $query ) {
		if ( ! self::asked( $query ) ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return false;
		}
		if ( $query->is_feed() || $query->is_embed() || $query->is_preview() ) {
			return false;
		}
		if ( '' === self::kind( $query ) || ! Settings::get( 'live' ) || Settings::get( 'paused' ) || null === Connection::get() ) {
			return false;
		}
		if ( 'open' === Breaker::state() ) {
			// Read only: the half-open trial is taken just before a request is sent (pre_query()).
			if ( $query->is_main_query() ) {
				Answer::fell_back();
			}
			return false;
		}
		/**
		 * Whether Gorilla Search answers this search (false: WordPress searches as without the plugin).
		 *
		 * @param bool      $answer Whether to answer.
		 * @param \WP_Query $query  The search query: the main one, or another that opted in.
		 */
		return (bool) apply_filters( 'gorilla_search_answer_search', true, $query );
	}

	/**
	 * What the query searches: products, content, or '' when we do not answer it.
	 *
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function kind( $query ) {
		$chosen = (array) Settings::get( 'post_types' );
		$asked  = array_values( array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ) ) );
		if ( array( 'product' ) === $asked ) {
			// Products are Pro's: the free edition leaves a product search to WordPress (and the shop's own search).
			return in_array( 'product', $chosen, true ) && Plugin::products() ? 'products' : '';
		}
		$content = array_values( array_diff( $chosen, array( 'product' ) ) );
		if ( array() === $content ) {
			return '';
		}
		if ( array() === $asked || array( 'any' ) === $asked ) {
			// The drop-down's "See all pages and posts" on a shop asks for what it counted. It chooses which of our
			// searches answers and nothing else: the types, the filter and every refusal are the content search's own.
			if ( 'content' === Request::query_choice( self::IN, array( 'content' ) ) && $query->is_main_query() ) {
				return 'content';
			}
			// A store that searches products and content: WordPress's own search mixes them on search.php; a
			// content-only site is ours. A shop whose products are not searched yet leaves such a search to
			// WordPress too (shop_without_products()): answering with content alone would hide its products. A search
			// limited to content types (below) stays ours.
			// A product choice counts only where products are searched: the free edition keeps a stored one for Pro's
			// return, and it must not hand a content site's searches to WordPress.
			return ( in_array( 'product', $chosen, true ) && Plugin::products() ) || self::shop_without_products() ? '' : 'content';
		}
		return array() === array_diff( $asked, $content ) ? 'content' : '';
	}

	/**
	 * Whether this shop leaves a search of no post type (or any) to WordPress because it cannot search products: the
	 * free edition on a shop. Pro never leaves such a search to WordPress, whatever edition the site came from (this is
	 * false there): a Pro shop that has not chosen Products answers its plain searches with content (the offer of
	 * Products on Overview changes no search). The search box's words follow it (SearchBox::text()).
	 *
	 * @return bool
	 */
	public static function shop_without_products() {
		if ( ! class_exists( 'WooCommerce', false ) ) {
			return false;
		}
		return ! Plugin::products();
	}

	/**
	 * The page's posts from Typesense (posts_pre_query), or what was given (null: WordPress searches). A search query
	 * of a theme's or plugin's own that opted in (OPT_IN) is answered by the same request, rules and checks; what is
	 * the page's alone stays the main search's: the administrator's note, the counts of searches, the page's filter
	 * counts.
	 *
	 * @param array|null $posts Posts another callback gave, or null.
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	public static function pre_query( $posts, $query ) {
		if ( null !== $posts || ! self::applies( $query ) ) {
			return $posts;
		}
		$main     = $query->is_main_query();
		$kind     = self::kind( $query );
		$per_page = self::per_page( $query );
		$page     = max( 1, (int) $query->get( 'paged' ) );
		$refusal  = 'content' === $kind ? self::content_refusal( $query ) : self::product_refusal( $query );
		$own      = false;
		if ( '' === $refusal && ! $main ) {
			$refusal = self::own_query_refusal( $query, $kind );
			$own     = '' !== $refusal;
		}
		if ( '' !== $refusal ) {
			if ( ! $main ) {
				// Never answered with the var left out: WordPress answers, and Status says which var (the reason key
				// only, at most hourly): always for a var only such a query's code sets (own_query_refusal()), else
				// where the main search would say it. A main search's refusal replaces it within the hour. The page's
				// own note stays the main search's.
				if ( $own || 'content' === $kind || in_array( $refusal, self::CODE_ONLY, true ) ) {
					self::record_refusal( $refusal, 'content' === $kind && self::content_hidden_by() === $refusal, $kind, true );
				}
				return $posts;
			}
			// WordPress answers a search narrowed in a way the collection cannot follow; administrators see why, on
			// the page and on Status (never silent). Only a reason key, never the search.
			$plugin = 'content' === $kind && self::content_hidden_by() === $refusal;
			Answer::refused( $refusal, $plugin, $kind );
			if ( 'content' === $kind || in_array( $refusal, self::CODE_ONLY, true ) ) {
				// A product search's refusal is kept only for a var no URL can carry: a plugin's, never a crawler's
				// `&year=`.
				self::record_refusal( $refusal, $plugin, $kind );
			}
			return $posts;
		}
		if ( ( $page - 1 ) * $per_page >= self::MAX_OFFSET ) {
			// Deeper than any shopper pages: an empty page (WordPress's 404 for a paged search), and no request.
			$query->found_posts   = 0;
			$query->max_num_pages = 0;
			return array();
		}
		$connection = Connection::get();
		$prefix     = (string) $connection['prefix'];
		// One request; a second only when Typesense said a field it lacks, now left out.
		$spec = self::spec( $kind, $query, $prefix, $per_page, $page );
		if ( null === $spec ) {
			return $posts;
		}
		if ( 'content' === $kind && $main ) {
			self::note_excluded( $query );
		}
		if ( ! Breaker::allows() ) {
			// Half-open, and another request holds the one trial.
			if ( $main ) {
				Answer::fell_back();
			}
			return $posts;
		}
		// The strays record's IDs left out, only once the breaker lets the search through.
		$source           = 'products' === $kind ? 'products' : 'content';
		$spec['searches'] = self::leave_strays_out( $spec['searches'], $source );
		$sent             = self::send( $connection, $spec['searches'] );
		/**
		 * Whether a products search Typesense refused for fields it lacks is worth asking again without them.
		 *
		 * @param bool     $again  Whether to ask again.
		 * @param string   $prefix The store's prefix.
		 * @param string[] $fields The fields Typesense named.
		 */
		if ( ! isset( $sent['results'] ) && array() !== $sent['missing'] && 'products' === $kind && true === apply_filters( 'gorilla_search_products_refused', false, $prefix, $sent['missing'] ) ) {
			$spec = self::spec( $kind, $query, $prefix, $per_page, $page );
			if ( null === $spec ) {
				// No search left to ask: the refusal is the verdict, and WordPress answers.
				self::verdict( $sent );
				if ( $main ) {
					Answer::fell_back();
				}
				return $posts;
			}
			$spec['searches'] = self::leave_strays_out( $spec['searches'], $source );
			$sent             = self::send( $connection, $spec['searches'] );
		}
		if ( ! isset( $sent['results'] ) ) {
			self::verdict( $sent );
			if ( $main ) {
				Answer::fell_back();
			}
			return $posts;
		}
		$results = $sent['results'];
		Breaker::success();
		if ( 'products' === $kind ) {
			/**
			 * A products answer: one from a collection rebuilt elsewhere stands, and the collection is read in the
			 * background.
			 *
			 * @param string $prefix  The store's prefix.
			 * @param array  $results The answer's results.
			 */
			do_action( 'gorilla_search_products_answered', $prefix, $results );
		}
		$missing = array();
		$shown   = self::shown( $results, $kind, $query, $source, $missing );
		if ( array() !== $missing ) {
			// Hits with no post behind them: kept in the strays record (shown()), so later searches leave them
			// out in their first ask, and this page asked once more without them. The daily self-repair deletes them.
			// The listing only (its hits, found count and own facet counts); the other searches' filter counts of the
			// first answer stand.
			$again = self::send( $connection, self::leave_out( array( $spec['searches'][0] ), $missing ) );
			if ( isset( $again['results'][0] ) ) {
				$results[0] = $again['results'][0];
				if ( 'products' === $kind ) {
					do_action( 'gorilla_search_products_answered', $prefix, $results );
				}
				$shown = self::shown( $results, $kind, $query, $source, $missing );
			} else {
				// The first answer stands; the breaker reads the re-ask as any send (verdict()), and after a fault no
				// late count follows it on this page (one slow node costs one more wait at most).
				self::verdict( $again );
				if ( ! empty( $again['fault'] ) ) {
					Answer::late_sent( false );
				}
			}
		}
		$found = isset( $results[0]['found'] ) && is_numeric( $results[0]['found'] ) ? max( 0, (int) $results[0]['found'] ) : 0;
		// Every hit not shown lowers the count, an ID the plugin never writes included.
		$hits  = isset( $results[0]['hits'] ) && is_array( $results[0]['hits'] ) ? count( $results[0]['hits'] ) : 0;
		$found = max( count( $shown ), $found - ( $hits - count( $shown ) ) );
		if ( 0 === $found && 'content' === $kind && self::past_cap() ) {
			// The index holds the plan's newest items only, and some lie past its cap: nothing found there may still be
			// an older item WordPress finds, so WordPress answers. Neither count hears of it: the weekly count is of pages
			// this code answered, and found nothing is not known (the index never held the older items).
			return $posts;
		}
		if ( $main ) {
			// The page's own: its filter counts, and its place in the counts of searches.
			self::page_answered( $kind, $query, $results, $spec, $page, $found );
		}
		$query->found_posts   = $found;
		$query->max_num_pages = (int) ceil( $found / $per_page );
		// WordPress would store this answer under its own SQL's key: a request we do not answer must never get it.
		$query->query_vars['cache_results'] = false;
		// And would count its own SQL's rows over ours (the fields=ids path calls set_found_posts()).
		$query->query_vars['no_found_rows'] = true;
		return 'ids' === $query->get( 'fields' ) ? wp_list_pluck( $shown, 'ID' ) : $shown;
	}

	/** The past-the-cap verdict kept between requests (a transient: 'yes' or 'no'), for the dropdown's words. */
	const PAST_CAP = 'gorilla_search_past_cap';

	/** Seconds the past-the-cap verdict is kept at most. */
	const PAST_CAP_FOR = 10 * MINUTE_IN_SECONDS;

	/** Seconds a "no" is kept after the cap's read failed, so a database that does not answer is not asked every view. */
	const PAST_CAP_FAILED_FOR = MINUTE_IN_SECONDS;

	/** The lock one view takes while it works the verdict out (an object cache entry, else a transient). */
	const PAST_CAP_LOCK = 'gorilla_search_past_cap_lock';

	/** Seconds the lock is held at most (the read takes well under a second). */
	const PAST_CAP_HOLD = 30;

	/**
	 * Whether the content index is kept to a plan's items cap with items past it (Capped::cut_off()): then the index
	 * lacks the older items. Asked for a content search that found nothing and for the dropdown's words. Without a cap
	 * no query is made; with one, the verdict is kept in PAST_CAP for PAST_CAP_FOR seconds, so the cap's sorted read
	 * runs for visitors at most once in that time, by one view at a time (PAST_CAP_LOCK: a view that finds it taken
	 * says yes without reading, so WordPress answers a content search that found nothing rather than miss an older
	 * item). A database that does not answer says no, kept PAST_CAP_FAILED_FOR seconds.
	 *
	 * @return bool
	 */
	public static function past_cap() {
		$source = Sources::get( 'content' );
		if ( ! $source instanceof Capped ) {
			return false;
		}
		$verdict = get_transient( self::PAST_CAP );
		if ( 'yes' === $verdict || 'no' === $verdict ) {
			return 'yes' === $verdict;
		}
		if ( ! self::past_cap_lock( true ) ) {
			// Another view is reading it now and no verdict is kept: this one reads nothing and lets WordPress answer (a
			// search that found nothing may be an older item past the cap; the dropdown says No suggestions).
			return true;
		}
		try {
			$past = '' !== $source->cut_off();
			set_transient( self::PAST_CAP, $past ? 'yes' : 'no', self::PAST_CAP_FOR );
		} catch ( \RuntimeException $e ) {
			$past = false;
			set_transient( self::PAST_CAP, 'no', self::PAST_CAP_FAILED_FOR );
		}
		self::past_cap_lock( false );
		return $past;
	}

	/**
	 * Takes (true when it was free) or lets go of the past-the-cap lock: an atomic add in a persistent object cache,
	 * else a short transient (a narrow window two views may share, never a pile of them).
	 *
	 * @param bool $take Take it, or let it go.
	 * @return bool
	 */
	private static function past_cap_lock( $take ) {
		$cached = wp_using_ext_object_cache();
		if ( ! $take ) {
			if ( $cached ) {
				wp_cache_delete( self::PAST_CAP_LOCK, 'gorilla_search' );
			} else {
				delete_transient( self::PAST_CAP_LOCK );
			}
			return true;
		}
		if ( $cached ) {
			return (bool) wp_cache_add( self::PAST_CAP_LOCK, 1, 'gorilla_search', self::PAST_CAP_HOLD );
		}
		if ( false !== get_transient( self::PAST_CAP_LOCK ) ) {
			return false;
		}
		set_transient( self::PAST_CAP_LOCK, 1, self::PAST_CAP_HOLD );
		return true;
	}

	/**
	 * What only the main search's answer does: keeps the page's filter counts for the shop's widgets, and counts a
	 * plain first-page search for Overview's week and, when it found nothing, for the found-nothing list.
	 *
	 * @param string    $kind    products or content.
	 * @param \WP_Query $query   The main search query.
	 * @param array     $results The answer's results.
	 * @param array     $spec    The request.
	 * @param int       $page    Page.
	 * @param int       $found   How many were found.
	 */
	private static function page_answered( $kind, $query, array $results, array $spec, $page, $found ) {
		$counts = 'products' === $kind ? apply_filters( 'gorilla_search_products_counts', array(), $results, $spec ) : array();
		$counts = is_array( $counts ) ? $counts : array();
		Answer::store( $kind, $counts, $spec );
		if ( 1 === $page && '*' !== self::q( $query ) && ! current_user_can( Page::capability() ) && ! ( 'products' === $kind && ! empty( $spec['narrowed'] ) ) ) {
			// A plain search our code answered; never one narrowed by a filter or category (a shopper's click, not a
			// new search, and its words say nothing), never the search of someone who runs the store. Counted for
			// Overview's week, and the growth number when it found nothing.
			// A re-sort reloads page 1 and counts again (a known limitation): a theme's form may carry orderby on a
			// first search, which must count.
			// An automated search (Automated::reason(): a request that does not say it is a browser visit, and that
			// found nothing, is in a script the site's language does not write, or looks like spam; a browser visit is
			// always a shopper's) is counted on its own and nowhere else: not in the week, not in the found-nothing
			// words, not in Pro's statistics.
			if ( '' !== Automated::reason( self::q( $query ), (int) $found ) ) {
				Automated::record();
				return;
			}
			// One moment for both records, so a minute that turns between them parts nothing.
			$now     = time();
			$counted = SearchCount::record( $now );
			if ( 0 === $found ) {
				FoundNothing::record( self::q( $query ), $now, $counted );
			}
			// A counted search, for an edition that keeps statistics (Pro's Statistics tab); the free edition hooks nothing.
			do_action( 'gorilla_search_search_counted', self::q( $query ), (int) $found );
		}
	}

	/**
	 * Why a search query of a theme's or plugin's own that opted in stays WordPress's, or '' when it is answered: a
	 * var of OWN_QUERY_VARS set to something that changes which posts it gives (an offset, a status other than
	 * published, posts with a password, a number of comments, a meta key or value, and for products excluded posts),
	 * an order the answer would not follow (an orderby other than relevance, or the date for content), a page size the
	 * answer cannot hold (all posts, no paging, more than MAX_PER_PAGE), fields other than posts or IDs, for products a
	 * taxonomy clause other than WooCommerce's visibility, or any other var set outside OWN_QUERY_ALLOWED. A content
	 * query's excluded posts are left out of its answer, as the main search's are (content_request()).
	 *
	 * @param \WP_Query $query A search query that is not the main one.
	 * @param string    $kind  products or content.
	 * @return string The var's name.
	 */
	private static function own_query_refusal( $query, $kind ) {
		foreach ( self::OWN_QUERY_VARS as $var ) {
			$value = $query->get( $var );
			if ( 'post_status' === $var && array() === array_filter( (array) $value, array( __CLASS__, 'is_other_status' ) ) ) {
				// Published only is what every answer holds.
				continue;
			}
			if ( 'post__not_in' === $var ) {
				if ( 'content' === $kind ) {
					continue;
				}
				$value = self::id_list( $value );
			}
			if ( null !== $value && '' !== $value && false !== $value && 0 !== $value && '0' !== $value && array() !== $value ) {
				return $var;
			}
		}
		$orderby = $query->get( 'orderby' );
		if ( ! is_string( $orderby ) || ( '' !== $orderby && 'relevance' !== strtolower( $orderby ) && ( 'content' !== $kind || 0 !== strpos( strtolower( $orderby ), 'date' ) ) ) ) {
			return 'orderby';
		}
		// A page the answer cannot hold: all of them, or more than one request returns.
		$size = (int) $query->get( 'posts_per_page' );
		if ( -1 === $size || $size > self::MAX_PER_PAGE ) {
			return 'posts_per_page';
		}
		if ( $query->get( 'nopaging' ) ) {
			return 'nopaging';
		}
		if ( ! in_array( $query->get( 'fields' ), array( '', 'all', 'ids' ), true ) ) {
			return 'fields';
		}
		if ( 'products' === $kind && self::columns_narrow( $query ) ) {
			// A product search over fewer columns than WordPress's three (the content query's own check is
			// content_refusal()'s).
			return 'search_columns';
		}
		if ( 'products' === $kind ) {
			// Only WooCommerce's own visibility clauses, which the products index follows (listed, in stock).
			$clauses = array_merge( (array) $query->get( 'tax_query' ), $query->tax_query instanceof \WP_Tax_Query ? (array) $query->tax_query->queries : array() );
			foreach ( $clauses as $key => $clause ) {
				if ( 'relation' === $key ) {
					continue;
				}
				if ( ! is_array( $clause ) || ! isset( $clause['taxonomy'] ) || 'product_visibility' !== $clause['taxonomy'] ) {
					return is_array( $clause ) && isset( $clause['taxonomy'] ) && is_string( $clause['taxonomy'] ) ? $clause['taxonomy'] : 'tax_query';
				}
			}
		}
		foreach ( (array) $query->query_vars as $var => $value ) {
			$var = (string) $var;
			if ( in_array( $var, self::OWN_QUERY_ALLOWED, true ) || in_array( $var, self::OWN_QUERY_VARS, true ) || ! self::own_var_set( $var, $value ) ) {
				continue;
			}
			return $var;
		}
		return '';
	}

	/**
	 * Whether the search columns narrow the search: only when they leave out one of WordPress's own three. As
	 * WordPress reads them (WP_Query::parse_search()): the query var or the three defaults, through the
	 * post_search_columns filter; only the three known columns count, and none known means all three.
	 *
	 * @param \WP_Query $query Query.
	 * @return bool
	 */
	private static function columns_narrow( $query ) {
		$defaults = array( 'post_title', 'post_excerpt', 'post_content' );
		$raw      = $query->get( 'search_columns' );
		$columns  = (array) apply_filters( 'post_search_columns', ! empty( $raw ) ? (array) $raw : $defaults, (string) $query->get( 's' ), $query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, applied as WP_Query applies it.
		$columns  = array_unique( array_intersect( array_map( 'strval', $columns ), $defaults ) );
		return array() !== $columns && count( $columns ) < 3;
	}

	/**
	 * Whether a var of a query of its own is set to something WordPress would narrow by: not empty, and not the 0
	 * WordPress gives a var of ZERO_BY_DEFAULT itself.
	 *
	 * @param string $name  The var's name.
	 * @param mixed  $value Its value.
	 * @return bool
	 */
	private static function own_var_set( $name, $value ) {
		if ( null === $value || '' === $value || false === $value ) {
			return false;
		}
		if ( is_array( $value ) ) {
			return array() !== array_filter( $value, array( __CLASS__, 'is_set' ) );
		}
		return ! ( ( 0 === $value || '0' === $value ) && in_array( $name, self::ZERO_BY_DEFAULT, true ) );
	}

	/**
	 * Tells the breaker what an unanswered send() says of the node: a fault is a failure; anything else (a request
	 * the budget cut short or did not send, a refusal of the search itself) is no verdict, and a half-open trial is
	 * given back (release()), so none is ever left held and no failure of other requests is wiped.
	 * Only an answer with results is a success.
	 *
	 * @param array $sent A send() result without results.
	 */
	public static function verdict( array $sent ) {
		if ( ! empty( $sent['fault'] ) ) {
			$error = isset( $sent['error'] ) ? (string) $sent['error'] : '';
			self::note( Breaker::failure( null, $error ), $error );
			return;
		}
		Breaker::release();
	}

	/**
	 * Records a node fault for Status: the first failure of a spell (with its error) and the breaker's opening in the
	 * problems list (the failures in between write nothing more than the breaker does), and the time of a 429
	 * (LAST_429, written at most once a minute) for the plan-limit line. The results page and the late facet fetch
	 * both call it.
	 *
	 * @param string $event What Breaker::failure() did.
	 * @param string $error The client's error code (rate_limited after a 429).
	 */
	public static function note( $event, $error ) {
		if ( 'rate_limited' === $error && time() - (int) get_option( self::LAST_429, 0 ) >= MINUTE_IN_SECONDS ) {
			update_option( self::LAST_429, time(), false );
		}
		if ( 'first' === $event ) {
			Queue::search_problem( '' !== $error ? $error : 'no_answer', 'A search fell back to WordPress search.' );
		} elseif ( 'opened' === $event ) {
			Queue::search_problem( 'breaker_open', 'Searches go to WordPress search for a minute.' );
		}
	}

	/**
	 * Whether a post_status value asks for more than published posts (anything that is not '' or 'publish').
	 *
	 * @param mixed $status One value of the query var.
	 * @return bool
	 */
	private static function is_other_status( $status ) {
		return ! is_string( $status ) || ! in_array( $status, array( '', 'publish' ), true );
	}

	/**
	 * The page's request for its kind, or null when we do not answer it.
	 *
	 * @param string    $kind     products or content.
	 * @param \WP_Query $query    Query.
	 * @param string    $prefix   The store's prefix.
	 * @param int       $per_page Per page.
	 * @param int       $page     Page.
	 * @return array|null
	 */
	private static function spec( $kind, $query, $prefix, $per_page, $page ) {
		if ( 'products' !== $kind ) {
			return self::content_request( $query, $prefix, $per_page, $page );
		}
		/**
		 * The products page's request: array( 'searches' => the multi_search's searches, the listing first, ... ), or
		 * null when it is not answered. Anything else is not answered either: the searches must be a list of search
		 * parameter sets, each on the store's products collection, with filter_by a string when it is given.
		 *
		 * @param array|null $spec     The request.
		 * @param \WP_Query  $query    The main search query.
		 * @param string     $prefix   The store's prefix.
		 * @param int        $per_page Per page.
		 * @param int        $page     Page.
		 */
		$spec = apply_filters( 'gorilla_search_products_request', null, $query, $prefix, $per_page, $page );
		if ( ! is_array( $spec ) || ! isset( $spec['searches'] ) || ! is_array( $spec['searches'] ) || array() === $spec['searches'] || array_values( $spec['searches'] ) !== $spec['searches'] ) {
			return null;
		}
		foreach ( $spec['searches'] as $search ) {
			if ( ! is_array( $search ) || ! isset( $search['collection'] ) || (string) $prefix . 'products' !== $search['collection'] || ( isset( $search['filter_by'] ) && ! is_string( $search['filter_by'] ) ) ) {
				return null;
			}
		}
		/**
		 * Whether a products request is narrowed by a filter or category (a shopper's click, not a new search).
		 * Asked once per request; page_answered() reads the answer.
		 *
		 * @param bool  $narrows Whether it is narrowed.
		 * @param array $spec    The page's request.
		 */
		$spec['narrowed'] = true === apply_filters( 'gorilla_search_products_narrows', false, $spec );
		if ( $query->is_main_query() ) {
			return $spec;
		}
		// A product search of a theme's own: the request reads the page's filters (the address, the filter blocks),
		// which are the main search's, so only a search nothing narrows is answered, with the listing alone.
		if ( $spec['narrowed'] ) {
			return null;
		}
		$spec['searches'] = array( $spec['searches'][0] );
		return $spec;
	}

	/**
	 * Sends searches: array( 'results' => the results ), or array( 'fault' => whether the node failed (it counts for the
	 * breaker), 'missing' => fields Typesense said it lacks, 'error' => the client's error code ).
	 *
	 * @param array $connection The connection.
	 * @param array $searches   Search parameter sets.
	 * @return array
	 */
	public static function send( array $connection, array $searches ) {
		$failed = array(
			'fault'   => true,
			'missing' => array(),
			'error'   => 'bad_answer',
		);
		// One time budget for all of the page's requests: each gets what is left, at most 2 s. WordPress's cURL
		// transport gives every request at least 1 s (its DNS timer counts whole seconds), so a request with less than
		// a second left is not sent: that part takes WordPress's answer, as on a failure, and the node is not blamed.
		$budget = array(
			'fault'   => false,
			'missing' => array(),
			'error'   => 'budget',
		);
		if ( ! Answer::can_send() ) {
			return $budget;
		}
		foreach ( $searches as $i => $search ) {
			// Every search of a results page, of either kind and whoever built it.
			$searches[ $i ] = array_merge( (array) $search, self::NO_CURATION );
		}
		$limit  = min( self::REQUEST_LIMIT, Answer::time_left() );
		$start  = microtime( true );
		$answer = Client::for_page( $connection )->multi_search( $searches, $limit );
		Answer::spend( microtime( true ) - $start );
		if ( ! $answer['ok'] && 'timeout' === $answer['error'] && $limit < self::REQUEST_LIMIT ) {
			// Cut short by the budget, not slower than a request's own limit: the node is not blamed.
			return $budget;
		}
		if ( ! $answer['ok'] ) {
			// The run of failures toward the early status call, by the same rule.
			FailureRun::record( $connection, $answer );
			$failed['fault'] = self::is_fault( (int) $answer['status'], (string) $answer['error'] );
			$failed['error'] = 429 === (int) $answer['status'] ? 'rate_limited' : sanitize_key( (string) $answer['error'] );
			return $failed;
		}
		if ( ! isset( $answer['body']['results'] ) || ! is_array( $answer['body']['results'] ) || count( $answer['body']['results'] ) !== count( $searches ) ) {
			return $failed;
		}
		$results = array_values( $answer['body']['results'] );
		$fault   = false;
		$wrong   = false;
		// For FailureRun: only a server's own fault (a 5xx, or no result at all); a 4xx or a 429 inside a 200 is an answer,
		// as at the top level.
		$server = false;
		$cut    = false;
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				$fault  = true;
				$server = true;
				continue;
			}
			if ( isset( $result['hits'] ) && ( ! is_array( $result['hits'] ) || count( $result['hits'] ) > self::MAX_PER_PAGE ) ) {
				// More hits than any page may ask for: a broken answer, the node's own fault (a failure for the run toward
				// the early status call too, never read as a 429), never drawn.
				$fault  = true;
				$server = true;
				continue;
			}
			if ( ! empty( $result['search_cutoff'] ) ) {
				// Stopped at the key's time limit (ScopedKey::PAGE_CUTOFF_MS): what it found may be nothing of what exists,
				// so WordPress answers this page. The breaker does not count it: a search between 1.5 and 2 s is the
				// node's answer, not its fault, so the run of failures neither counts nor ends on it. The limit is each
				// search's: a page of several searches can still pass the request's 2 s (threat model row 23).
				$cut = true;
				continue;
			}
			if ( ! isset( $result['error'] ) && ! ( isset( $result['code'] ) && (int) $result['code'] >= 400 ) ) {
				continue;
			}
			$code = isset( $result['code'] ) ? (int) $result['code'] : 0;
			if ( self::is_fault( $code, '' ) ) {
				$fault  = true;
				$server = $server || $code >= 500;
				// A search's own status in a 200 answer names the cause as an HTTP status would.
				$cause = self::code_error( $code );
				if ( '' !== $cause && 'bad_answer' === $failed['error'] ) {
					$failed['error'] = $cause;
				}
			} else {
				$wrong = true;
			}
			$message = isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : '';
			if ( preg_match( '/field named `([\p{L}\p{M}\p{N}_-]+)`/iu', $message, $m ) ) {
				$failed['missing'][] = strtolower( $m[1] );
			}
		}
		// A 200 whose searches carry a server's fault (a 5xx) is a failure of the node; one
		// carrying a 4xx or a 429 is an answer and ends nothing either.
		FailureRun::record(
			$connection,
			$server ? array(
				'ok'     => false,
				'status' => 503,
				'error'  => 'server_error',
			) : ( $fault || $wrong || $cut ? array(
				'ok'     => false,
				'status' => 429,
				'error'  => 'rate_limited',
			) : $answer )
		);
		if ( $cut && ! $fault && 'bad_answer' === $failed['error'] ) {
			// A real fault's cause outranks the cut-off's, a malformed answer's too.
			$failed['error'] = 'timeout';
		}
		if ( $cut && false === get_transient( self::CUT_NOTED ) ) {
			// Status learns that searches reach their time limit, at most once in ten minutes: WordPress answered
			// them, and Status says why.
			set_transient( self::CUT_NOTED, 1, 10 * MINUTE_IN_SECONDS );
			Queue::search_problem( 'cut_off', 'A search reached its time limit; WordPress search answered it.' );
		}
		if ( ! $fault && ! $wrong && ! $cut ) {
			// Never more hits than each search asked for: the rest is cut, in rank order.
			$asked = array_values( $searches );
			foreach ( $results as $i => $result ) {
				$per_page = isset( $asked[ $i ]['per_page'] ) ? max( 0, (int) $asked[ $i ]['per_page'] ) : self::MAX_PER_PAGE;
				if ( isset( $result['hits'] ) && count( $result['hits'] ) > $per_page ) {
					$results[ $i ]['hits'] = array_slice( $result['hits'], 0, $per_page );
				}
			}
			return array( 'results' => $results );
		}
		$failed['fault']   = $fault;
		$failed['missing'] = array_values( array_unique( $failed['missing'] ) );
		return $failed;
	}

	/**
	 * The client's error code for an HTTP status a search carried (401, 403, 429, 5xx), or ''.
	 *
	 * @param int $status HTTP status.
	 * @return string
	 */
	private static function code_error( $status ) {
		if ( 401 === $status ) {
			return 'unauthorized';
		}
		if ( 403 === $status ) {
			return 'forbidden';
		}
		if ( 429 === $status ) {
			return 'rate_limited';
		}
		return $status >= 500 ? 'server_error' : '';
	}

	/**
	 * Whether a failure is the node's own (it counts for the breaker) rather than a request it refused as wrong.
	 *
	 * @param int    $status HTTP status (0 when there was none).
	 * @param string $error  The client's error code.
	 * @return bool
	 */
	private static function is_fault( $status, $error ) {
		if ( in_array( $error, array( 'timeout', 'unreachable', 'unsafe_host', 'redirect', 'too_large', 'unauthorized', 'forbidden', 'rate_limited', 'server_error' ), true ) ) {
			return true;
		}
		if ( 401 === $status || 403 === $status || 429 === $status || $status >= 500 ) {
			return true;
		}
		// A 4xx the node gave for this request (a wrong filter, a missing collection): the request's own fault. An
		// unreadable answer with a 2xx status is the node's.
		return $status < 400;
	}

	/**
	 * Results per page: the query's, -1 (all) as the most a page may hold.
	 *
	 * @param \WP_Query $query Query.
	 * @return int
	 */
	private static function per_page( $query ) {
		$per_page = (int) $query->get( 'posts_per_page' );
		if ( -1 === $per_page || $query->get( 'nopaging' ) ) {
			return self::MAX_PER_PAGE;
		}
		if ( $per_page <= 0 ) {
			$per_page = (int) get_option( 'posts_per_page', 10 );
		}
		return max( 1, min( self::MAX_PER_PAGE, $per_page ) );
	}

	/**
	 * The posts that may be shown, in Typesense's order: WordPress's own rules on whatever the index said (published,
	 * no password, of the searched type; a product also visible in search and in another plugin's list when one limits
	 * the search), so a stale or hostile index never shows what WordPress's own search would not.
	 *
	 * @param int[]     $ids     IDs from Typesense.
	 * @param string    $kind    products or content.
	 * @param \WP_Query $query   Query.
	 * @param int[]     $missing Set to the IDs with no post at all (stray documents).
	 * @return \WP_Post[]
	 */
	private static function visible( array $ids, $kind, $query, &$missing ) {
		$missing = array();

		// hit_ids() gives positive post IDs only.
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$types = 'products' === $kind ? array( 'product' ) : self::content_types( $query );
		$list  = 'products' === $kind ? self::product_list( $query ) : null;
		$list  = null === $list ? null : array_flip( (array) $list );
		_prime_post_caches( $ids );
		$posts = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				$missing[] = $id;
				continue;
			}
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password || ! in_array( $post->post_type, $types, true ) || ( null !== $list && ! isset( $list[ $id ] ) ) ) {
				continue;
			}
			/**
			 * Whether a product may be shown in search results (its catalog visibility).
			 *
			 * @param bool $visible Whether it is shown.
			 * @param int  $id      Product ID.
			 */
			if ( 'products' === $kind && true !== apply_filters( 'gorilla_search_product_visible', false, $post->ID ) ) {
				continue;
			}
			$posts[] = $post;
		}
		return $posts;
	}

	/**
	 * The posts an answer's listing shows, and the IDs of its hits with no post, which go into the strays record.
	 *
	 * @param array     $results The multi_search answer's results.
	 * @param string    $kind    products or content.
	 * @param \WP_Query $query   Query.
	 * @param string    $source  products or content.
	 * @param int[]     $missing Set to the IDs with no post.
	 * @return \WP_Post[]
	 */
	private static function shown( array $results, $kind, $query, $source, &$missing ) {
		$shown = self::visible( self::hit_ids( $results ), $kind, $query, $missing );
		self::remember_strays( $source, $missing );
		return $shown;
	}

	/**
	 * The document IDs of an answer's listing, in rank order.
	 *
	 * @param array $results The multi_search answer's results.
	 * @return int[]
	 */
	private static function hit_ids( array $results ) {
		$ids = array();
		foreach ( isset( $results[0]['hits'] ) && is_array( $results[0]['hits'] ) ? $results[0]['hits'] : array() as $hit ) {
			$id = isset( $hit['document']['id'] ) ? $hit['document']['id'] : null;
			// Only an ID as the plugin writes it (a post ID in decimal, no sign or leading zero): any other could
			// never be left out or deleted by its cast value.
			if ( ( is_int( $id ) && $id > 0 ) || ( is_string( $id ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $id ) && (string) (int) $id === $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * Searches with the strays record's IDs of a source left out, for the results page and the late facet
	 * counts alike.
	 *
	 * @param array  $searches The multi_search searches.
	 * @param string $source   products or content.
	 * @return array
	 */
	public static function leave_strays_out( array $searches, $source ) {
		$known = self::strays( $source );
		return array() === $known ? $searches : self::leave_out( $searches, $known );
	}

	/**
	 * The stray IDs of a source still in the record's hour.
	 *
	 * @param string $source products or content.
	 * @return int[]
	 */
	public static function strays( $source ) {
		if ( isset( self::$strays_memo[ $source ] ) ) {
			return self::$strays_memo[ $source ];
		}
		$record = get_option( self::STRAYS, array() );
		$ids    = array();
		if ( is_array( $record ) && isset( $record['until'], $record[ $source ] ) && (int) $record['until'] >= time() && is_array( $record[ $source ] ) ) {
			foreach ( array_slice( $record[ $source ], 0, self::MAX_STRAYS ) as $id ) {
				if ( (int) $id > 0 ) {
					$ids[ (int) $id ] = true;
				}
			}
		}
		if ( $ids ) {
			// The record is a hint, never the authority: an ID whose post exists now (indexed since, or a read replica
			// that caught up, or a racing write that put it back) is searched again at once. One primary-key read per
			// request while the record holds any.
			// Not WP_Query: it runs other plugins' parse_query and pre_get_posts even with suppress_filters (a language or
			// membership plugin narrows it), and its "any" leaves out trashed posts and types hidden from search, so a
			// post that exists would stay left out. Not get_post(): it loads every row in full to read one column.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- which of these IDs exist now, any type and status; once per request.
			$exists = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), array_keys( $ids ) ) ) );
			$ids    = array_diff_key( $ids, array_flip( array_map( 'intval', (array) $exists ) ) );
		}
		self::$strays_memo[ $source ] = array_keys( $ids );
		return self::$strays_memo[ $source ];
	}

	/**
	 * Adds stray IDs to the record: written only when one is new and while fewer than MAX_STRAYS are kept, so a
	 * visitor's searches write at most once per real stray an hour.
	 *
	 * @param string $source products or content.
	 * @param int[]  $ids    Stray IDs.
	 */
	private static function remember_strays( $source, array $ids ) {
		if ( array() === $ids ) {
			return;
		}
		$record = get_option( self::STRAYS, array() );
		if ( ! is_array( $record ) || ! isset( $record['until'] ) || (int) $record['until'] < time() ) {
			$record = array( 'until' => time() + HOUR_IN_SECONDS );
		}
		$known  = isset( $record[ $source ] ) && is_array( $record[ $source ] ) ? array_map( 'intval', $record[ $source ] ) : array();
		$merged = array_slice( array_values( array_unique( array_merge( $known, array_map( 'intval', $ids ) ) ) ), 0, self::MAX_STRAYS );
		if ( count( $merged ) === count( $known ) ) {
			return;
		}
		$record[ $source ] = $merged;
		// Not autoloaded: a shopper's request never rewrites the shared alloptions entry, which concurrent requests would race on.
		update_option( self::STRAYS, $record, false );
		// The IDs just found have no post: this request's later searches (the late facet counts) leave them out too,
		// with no second read.
		if ( isset( self::$strays_memo[ $source ] ) ) {
			self::$strays_memo[ $source ] = array_values( array_unique( array_merge( self::$strays_memo[ $source ], array_map( 'intval', $ids ) ) ) );
		}
	}

	/**
	 * The page's searches with documents left out by ID: every search, so the counts leave them out too.
	 * The IDs are integers from the answer, written as numbers.
	 *
	 * @param array $searches The multi_search searches.
	 * @param int[] $ids      Document IDs.
	 * @return array
	 */
	private static function leave_out( array $searches, array $ids ) {
		$clause = 'id:!=[' . implode( ',', array_map( 'intval', $ids ) ) . ']';
		foreach ( $searches as $i => $search ) {
			if ( ! is_array( $search ) ) {
				continue;
			}
			$filter                      = isset( $search['filter_by'] ) ? (string) $search['filter_by'] : '';
			$searches[ $i ]['filter_by'] = '' === $filter ? $clause : $filter . ' && ' . $clause;
		}
		return $searches;
	}

	/**
	 * The content types a search covers: the chosen ones, only the one the URL names when it names one of them.
	 *
	 * @param \WP_Query $query Query.
	 * @return string[]
	 */
	private static function content_types( $query ) {
		$chosen = array_values( array_diff( (array) Settings::get( 'post_types' ), array( 'product' ) ) );
		$asked  = array_values( array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ) ) );
		return array() === $asked || array( 'any' ) === $asked ? $chosen : array_values( array_intersect( $chosen, $asked ) );
	}

	/** The last refused content search: array( reason, time ), not autoloaded, written at most once an hour. */
	const LAST_REFUSAL = 'gorilla_search_last_refusal';

	/** The last refused product search, the same shape (its own record, so neither pushes the other out). */
	const LAST_PRODUCT_REFUSAL = 'gorilla_search_last_product_refusal';

	/**
	 * Forgets what searches learned of the connection before (the last 429, the last refused search, the breaker):
	 * a disconnect, a new connection, a handover's keys or a renewed store start Status afresh (a fixed
	 * key must not read as refused for the breaker's ten minutes).
	 */
	public static function forget_connection_answers() {
		delete_option( self::LAST_429 );
		delete_option( self::LAST_REFUSAL );
		delete_option( self::LAST_PRODUCT_REFUSAL );
		delete_option( self::CONTENT_EXCLUDED );
		delete_option( self::PRODUCTS_LIMITED );
		Breaker::reset();
	}

	/**
	 * The found-nothing count and its phrases, and the weekly search count, belong to one place (source, server, prefix, store): a connection to
	 * another place forgets them, the same place keeps them. One rule for the connect and the handover.
	 *
	 * @param array|null $previous   The connection before, or null.
	 * @param array      $connection The connection now.
	 */
	public static function forget_found_nothing_elsewhere( $previous, array $connection ) {
		if ( ! is_array( $previous ) || ! Connection::same_place( $previous, $connection ) ) {
			FoundNothing::forget();
			SearchCount::forget();
		}
	}

	/**
	 * Keeps the last refused content (or product) search for Status, in its own small record (never the shared
	 * problems list); Results calls it for a product search its mapping refuses:
	 * written only when the stored one is missing or over an hour old, whatever its reason, so a busy site
	 * writes at most once an hour; a main search's refusal also replaces one a theme's or plugin's own query left
	 * ($own), so that never hides the main search's on Status. Not autoloaded: a visitor's request never rewrites the shared autoloaded set, and
	 * Status reads it once per view.
	 *
	 * @param string $reason A variable or registered taxonomy name, or a plugin's key.
	 * @param bool   $plugin Whether the reason is a plugin that hides posts from search.
	 * @param string $kind   'content' or 'products': each kind has its own record.
	 * @param bool   $own    Whether a theme's or plugin's own query was refused (not the main search).
	 */
	public static function record_refusal( $reason, $plugin = false, $kind = 'content', $own = false ) {
		$reason = sanitize_key( (string) $reason );
		$last   = self::last_refusal( $kind );
		$stored = 'products' === $kind ? get_option( self::LAST_PRODUCT_REFUSAL, array() ) : get_option( self::LAST_REFUSAL, array() );
		$fresh  = null !== $last && $last['time'] > time() - HOUR_IN_SECONDS;
		if ( '' === $reason || ( $fresh && ( $own || ! is_array( $stored ) || empty( $stored['own'] ) ) ) ) {
			return;
		}
		$row = array(
			'reason' => $reason,
			'time'   => time(),
			'plugin' => (bool) $plugin,
			'own'    => (bool) $own,
		);
		if ( 'products' === $kind ) {
			update_option( self::LAST_PRODUCT_REFUSAL, $row, false );
		} else {
			update_option( self::LAST_REFUSAL, $row, false );
		}
	}

	/**
	 * The last refused content (or product) search, or null.
	 *
	 * @param string $kind 'content' or 'products'.
	 * @return array{reason:string,time:int,plugin:bool}|null
	 */
	public static function last_refusal( $kind = 'content' ) {
		$last = 'products' === $kind ? get_option( self::LAST_PRODUCT_REFUSAL, array() ) : get_option( self::LAST_REFUSAL, array() );
		if ( ! is_array( $last ) || empty( $last['reason'] ) || empty( $last['time'] ) ) {
			return null;
		}
		return array(
			'reason' => sanitize_key( (string) $last['reason'] ),
			'time'   => (int) $last['time'],
			'plugin' => ! empty( $last['plugin'] ),
		);
	}

	/**
	 * Why the products collection cannot answer the query, or '' when it can: an author, date, parent, slug or
	 * single-post narrowing, or an ID list (`post__in`) another plugin set that the request cannot carry
	 * (product_list()), asks for the list's own order, or is on a theme's or plugin's own query.
	 * Categories, tags, attributes, visibility, meta and excluded posts are the products request's. The reason is a
	 * variable name only.
	 *
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	private static function product_refusal( $query ) {
		// The vars no URL can carry first, so a crawler's `&year=` never hides a plugin's narrowing from Overview.
		$vars = array_merge( array_intersect( self::PRODUCT_VARS, self::CODE_ONLY ), array_diff( self::PRODUCT_VARS, self::CODE_ONLY ) );
		// A parent narrows at 0 too (top-level only); WordPress itself sets it to '' on every request.
		if ( is_numeric( $query->get( 'post_parent' ) ) ) {
			return 'post_parent';
		}
		$list = self::product_list( $query );
		if ( null !== $list ) {
			// Typesense cannot sort by a list's own order.
			$orderby = $query->get( 'orderby' );
			if ( false === $list || ! $query->is_main_query() || ( is_string( $orderby ) && 'post__in' === strtolower( trim( $orderby ) ) ) ) {
				return 'post__in';
			}
		}
		foreach ( $vars as $var ) {
			$value = $query->get( $var );
			if ( '' !== $value && null !== $value && false !== $value && 0 !== $value && '0' !== $value && array() !== array_filter( (array) $value, array( __CLASS__, 'is_set' ) ) ) {
				return $var;
			}
		}
		// Hours, minutes and seconds narrow at 0 too.
		foreach ( array( 'hour', 'minute', 'second' ) as $var ) {
			$value = $query->get( $var );
			if ( null !== $value && '' !== $value && array() !== $value ) {
				return $var;
			}
		}
		return '';
	}

	/**
	 * The product IDs another plugin limits the query to (post__in), as WordPress reads them (absint, each once,
	 * sorted): null when nothing limits it (no list, or the marking search plugin's own, which is ignored), array( 0 )
	 * for a list that matches nothing (WordPress's idiom), false when the request cannot carry it (more than
	 * MAX_INCLUDED IDs, or no usable ID in it): such a search is WordPress's. A value that is no ID is dropped, so the
	 * list only ever gets shorter.
	 *
	 * @param \WP_Query $query Query.
	 * @return int[]|false|null
	 */
	public static function product_list( $query ) {
		$given = $query->get( 'post__in' );
		if ( empty( $given ) ) {
			return null;
		}
		$set = self::id_list( $given );
		if ( array() !== $set && self::search_plugins_own( $query, $set ) ) {
			return null;
		}
		if ( ! is_array( $given ) ) {
			return false;
		}
		$ids     = array();
		$nothing = false;
		foreach ( $given as $value ) {
			$id = self::whole_id( $value );
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			} elseif ( 0 === $value || '0' === $value ) {
				$nothing = true;
			}
		}
		if ( array() === $ids ) {
			return $nothing ? array( 0 ) : false;
		}
		if ( count( $ids ) > self::MAX_INCLUDED ) {
			return false;
		}
		ksort( $ids );
		return array_keys( $ids );
	}

	/**
	 * A value of an ID list as WordPress reads it (absint(), written out so only a true integer is kept): a float no
	 * integer can hold (and NAN, INF) is 0 before the cast, which would warn on PHP 8.5, and so is PHP_INT_MIN, whose
	 * absolute value is a float.
	 *
	 * @param mixed $value Value.
	 * @return int 0 for a value that is no ID.
	 */
	private static function whole_id( $value ) {
		$fits = is_scalar( $value ) && ( ! is_float( $value ) || ( is_finite( $value ) && abs( $value ) < PHP_INT_MAX ) );
		$int  = $fits ? (int) $value : 0;
		return $int < 0 && PHP_INT_MIN !== $int ? -$int : max( 0, $int );
	}

	/**
	 * Whether a post__in list is the marking search plugin's alone: its mark is on the query,
	 * post__in was empty before its hook (an access plugin's list it would intersect) and unchanged after it.
	 * Residual: an access plugin hooked at the same priority after it reads as its own (threat model row 23).
	 *
	 * @param \WP_Query $query Query.
	 * @param array     $ids   The list now.
	 * @return bool
	 */
	private static function search_plugins_own( $query, array $ids ) {
		$mark = $query->get( self::SEARCH_PLUGIN_MARK );
		if ( ! is_string( $mark ) || '' === $mark ) {
			return false;
		}
		$id     = spl_object_id( $query );
		$around = isset( self::$around_plugin[ $id ] ) ? self::$around_plugin[ $id ] : null;
		return null !== $around && array() === $around['before'] && $around['after'] === $ids;
	}

	/**
	 * Why the content collection cannot answer the query, or '' when it can: a category, tag, author, date, parent,
	 * single-post or exact-phrase narrowing, a taxonomy clause other than WooCommerce's own visibility clause (a
	 * custom taxonomy, a multilingual plugin's language), a meta query, excluded or included posts. The reason is a
	 * variable or taxonomy name only.
	 *
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	private static function content_refusal( $query ) {
		$hidden = self::content_hidden_by();
		if ( '' !== $hidden ) {
			return $hidden;
		}
		foreach ( self::CONTENT_VARS as $var ) {
			$value = $query->get( $var );
			if ( '' !== $value && null !== $value && 0 !== $value && '0' !== $value && array() !== $value ) {
				return $var;
			}
		}
		// Hours, minutes and seconds narrow at 0 too.
		foreach ( array( 'hour', 'minute', 'second' ) as $var ) {
			$value = $query->get( $var );
			if ( null !== $value && '' !== $value && array() !== $value ) {
				return $var;
			}
		}
		if ( self::columns_narrow( $query ) ) {
			return 'search_columns';
		}
		// A parent narrows at 0 too (top-level only); WordPress itself sets it to '' on every request.
		if ( is_numeric( $query->get( 'post_parent' ) ) ) {
			return 'post_parent';
		}
		foreach ( array( 'exact', 'sentence', 'p', 'name', 'page_id', 'pagename', 'title', 'attachment_id', 'post_mime_type', 'post_name__in', 'post__in', 'author__in', 'author__not_in', 'post_parent__in', 'post_parent__not_in', 'date_query', 'meta_query' ) as $var ) {
			$value = $query->get( $var );
			if ( '' !== $value && null !== $value && false !== $value && 0 !== $value && '0' !== $value && array() !== array_filter( (array) $value, array( __CLASS__, 'is_set' ) ) ) {
				return $var;
			}
		}
		if ( $query->tax_query instanceof \WP_Tax_Query ) {
			$reason = self::tax_refusal( (array) $query->tax_query->queries, $query );
			if ( '' !== $reason ) {
				return $reason;
			}
		}
		$reason = self::tax_refusal( (array) $query->get( 'tax_query' ), $query );
		if ( '' !== $reason ) {
			return $reason;
		}
		// Excluded posts last: every other narrowing var gives its own reason first, and post__not_in refuses only
		// when too many of its IDs are of the types searched to send as an exclusion.
		return null === self::excluded_ids( $query ) ? 'post__not_in' : '';
	}

	/**
	 * The IDs of post__not_in a content search leaves out in Typesense: each value read as WordPress reads it
	 * in its own NOT IN (absint, written out), only a true integer above zero kept (a value too large for one is dropped), each ID
	 * once, and only the IDs of a published post without a password whose type this search asks for
	 * (content_types()), as the content index holds them; an ID WordPress does not know, of another type, a draft, a
	 * trashed, private or protected post cannot be in the results. One prepared read of the posts table (IDs only, at most
	 * MAX_EXCLUDED + 1 rows), remembered for the query, so the request's second ask reads nothing. Null when more than
	 * MAX_EXCLUDED are left, when more than EXCLUDED_LOOKUP distinct IDs are given (before any read), or when the read
	 * fails: such a search is WordPress's, as before.
	 *
	 * @param \WP_Query $query Query.
	 * @return int[]|null
	 */
	private static function excluded_ids( $query ) {
		$given = array();
		foreach ( (array) $query->get( 'post__not_in' ) as $value ) {
			$id = self::whole_id( $value );
			if ( $id > 0 ) {
				$given[ $id ] = true;
			}
		}
		if ( array() === $given ) {
			return array();
		}
		if ( count( $given ) > self::EXCLUDED_LOOKUP ) {
			return null;
		}
		$types = array_values( array_unique( array_map( 'strval', self::content_types( $query ) ) ) );
		if ( array() === $types ) {
			return array();
		}
		ksort( $given );
		$ids = array_keys( $given );
		$qid = spl_object_id( $query );
		$key = implode( ',', $ids ) . '|' . implode( ',', $types );
		if ( isset( self::$excluded_memo[ $qid ] ) && $key === self::$excluded_memo[ $qid ]['key'] ) {
			return self::$excluded_memo[ $qid ]['ids'];
		}
		// Not WP_Query: a query nested in the search query runs other plugins' parse_query and pre_get_posts even with
		// suppress_filters (a language or membership plugin narrows it), so a post the theme asked to leave out could
		// stay in the results. Not get_post(): it loads every row in full to read one column.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- which of the IDs to leave out are searched now; once per query.
		$found = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status = 'publish' AND post_password = '' LIMIT %d", array_merge( array( $wpdb->posts ), $ids, $types, array( self::MAX_EXCLUDED + 1 ) ) ) );
		$kept  = array();
		foreach ( '' === self::db_error() ? (array) $found : array() as $id ) {
			if ( (int) $id > 0 ) {
				$kept[ (int) $id ] = true;
			}
		}
		// A failed read cannot tell which posts to leave out: WordPress answers (the safe side).
		$result = '' !== self::db_error() || count( $kept ) > self::MAX_EXCLUDED ? null : array_keys( $kept );

		self::$excluded_memo[ $qid ] = array(
			'key' => $key,
			'ids' => $result,
		);
		return $result;
	}

	/**
	 * Notes, at most once an hour, that a visitor's content search left out posts another plugin excludes: the
	 * search box's suggestions use one key for every visitor and cannot leave them out, so Overview says so. Only
	 * while the search box is on, and never for someone who runs the store (their own searches say nothing of a
	 * visitor's). Costs one option read per such search (the row is not autoloaded, so a visitor never rewrites the
	 * shared autoloaded set; only searches that exclude posts pay it).
	 *
	 * @param \WP_Query $query Query.
	 */
	private static function note_excluded( $query ) {
		if ( ! Settings::get( 'search_box' ) || current_user_can( Page::capability() ) ) {
			return;
		}
		$ids = self::excluded_ids( $query );
		if ( null === $ids || array() === $ids || self::last_excluded() > time() - HOUR_IN_SECONDS ) {
			return;
		}
		// Not autoloaded: a visitor's request never rewrites the shared autoloaded set; Status reads it once per view.
		update_option( self::CONTENT_EXCLUDED, array( 'time' => time() ), false );
	}

	/**
	 * When a visitor's content search last left out posts another plugin excludes, or 0.
	 *
	 * @return int
	 */
	public static function last_excluded() {
		$last = get_option( self::CONTENT_EXCLUDED, array() );
		return is_array( $last ) && isset( $last['time'] ) ? max( 0, (int) $last['time'] ) : 0;
	}

	/**
	 * When a visitor's product search was last kept to another plugin's list that shoppers notice, or 0.
	 *
	 * @return int
	 */
	public static function last_limited() {
		$last = get_option( self::PRODUCTS_LIMITED, array() );
		return is_array( $last ) && isset( $last['time'] ) ? max( 0, (int) $last['time'] ) : 0;
	}

	/**
	 * A plugin known to hide content inside WordPress's query (its SQL), whose hiding a content answer could not
	 * follow: a multilingual plugin (a language), a membership plugin while it hides for this request (for the search
	 * box, its site-wide setting), another membership plugin in its hide mode. Its key, or ''. The filter is told
	 * 'request' or 'box'.
	 * A site adds or removes one through gorilla_search_content_hidden_by; only short keys are kept (the rest
	 * of such plugins is a known limitation, with gorilla_search_answer_search as the site's way out).
	 *
	 * @param bool $request Whether this request's main search is known (a membership plugin's per-visitor state).
	 * @return string
	 */
	public static function content_hidden_by( $request = true ) {
		$keys = array();
		if ( defined( Identifiers::LANGUAGE_CONSTANT ) ) {
			$keys[] = Identifiers::LANGUAGE_KEY;
		}
		if ( ( $request ? self::$member_hides : self::member_hides_premium() ) && self::member_restricted() ) {
			$keys[] = Identifiers::MEMBERS_KEY;
		}
		// Only its "hide completely" mode takes restricted posts out of the query.
		if ( ( class_exists( Identifiers::MEMBERSHIPS_CLASS, false ) || function_exists( Identifiers::MEMBERSHIPS_FUNCTION ) ) && 'hide' === get_option( Identifiers::MEMBERSHIPS_OPTION ) ) {
			$keys[] = Identifiers::MEMBERSHIPS_KEY;
		}
		foreach ( (array) apply_filters( 'gorilla_search_content_hidden_by', $keys, $request ? 'request' : 'box' ) as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * A membership plugin's site-wide setting to hide premium posts from queries, for the search box, which has no
	 * request to look at (its own global, as it reads it; else its stored settings).
	 *
	 * @return bool
	 */
	private static function member_hides_premium() {
		if ( ! defined( Identifiers::MEMBERS_CONSTANT ) ) {
			return false;
		}
		$options = isset( $GLOBALS[ Identifiers::MEMBERS_GLOBAL ] ) ? $GLOBALS[ Identifiers::MEMBERS_GLOBAL ] : get_option( Identifiers::MEMBERS_OPTION );
		return is_array( $options ) && isset( $options[ Identifiers::MEMBERS_HIDES ] );
	}

	/**
	 * The membership verdict kept between requests (a transient: 'yes' or 'no'), so a page view asks the meta tables
	 * at most once in MEMBER_FOR seconds; forget_member_verdict() deletes it when a post's or a term's meta of one of
	 * the plugin's keys changes.
	 */
	const MEMBER_VERDICT = 'gorilla_search_member_verdict';

	/** Seconds the membership verdict is kept at most (a change outside WordPress's meta functions is seen then). */
	const MEMBER_FOR = 10 * MINUTE_IN_SECONDS;

	/**
	 * When meta of the membership plugin's keys last changed (an option, not autoloaded; forget_member_verdict() writes
	 * it): a verdict whose queries ran across a newer mark is not kept, so a request that read the tables just before a
	 * restriction was added cannot keep "nothing restricted" for MEMBER_FOR seconds after it.
	 */
	const MEMBER_CHANGED = 'gorilla_search_member_changed';

	/**
	 * Wires the deletion of the kept membership verdict on every request (SearchBox::boot()), only while that plugin
	 * is active: a post's or a term's meta added, changed or deleted.
	 */
	public static function watch_member_meta() {
		if ( ! defined( Identifiers::MEMBERS_CONSTANT ) ) {
			return;
		}
		foreach ( array( 'post', 'term' ) as $type ) {
			foreach ( array( 'added', 'updated', 'deleted' ) as $change ) {
				add_action( "{$change}_{$type}_meta", array( __CLASS__, 'forget_member_verdict' ), 10, 3 );
			}
		}
	}

	/**
	 * Deletes the kept membership verdict when the meta key is one the verdict reads.
	 *
	 * @param mixed $meta_id   The meta row's ID (or IDs).
	 * @param mixed $object_id The post or term.
	 * @param mixed $meta_key  The key.
	 */
	public static function forget_member_verdict( $meta_id = 0, $object_id = 0, $meta_key = '' ) {
		unset( $meta_id, $object_id );
		$keys = array_merge( array( Identifiers::MEMBERS_PAID_META[0], Identifiers::MEMBERS_TERM_META ), array_keys( Identifiers::MEMBERS_OPEN_META ) );
		if ( in_array( (string) $meta_key, $keys, true ) ) {
			// The mark first: a verdict being worked out now sees it changed and is not kept.
			update_option( self::MEMBER_CHANGED, (string) microtime( true ), false );
			delete_transient( self::MEMBER_VERDICT );
			self::$member_memo = null;
		}
	}

	/**
	 * The change mark as the database holds it now (never this request's cached copy, nor its "not an option" note,
	 * which another request's first write would not clear here).
	 *
	 * @return string
	 */
	private static function member_mark() {
		// WordPress's cached list of missing options dropped whole (never edited), and the row's own entry: at most
		// twice in MEMBER_FOR seconds. The row may not exist (no restriction changed yet), so not Options::fresh().
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::MEMBER_CHANGED, 'options' );
		return (string) get_option( self::MEMBER_CHANGED, '' );
	}

	/**
	 * Whether that membership plugin restricts any content at all: the conditions of its own query filter, a post's
	 * meta or a term's restriction. It turns hiding on by default at install, so a site
	 * that restricts nothing must not lose Gorilla Search. Any post or term counts (the safe side); at most two
	 * LIMIT 1 queries, once per request and at most once in MEMBER_FOR seconds (the verdict kept in MEMBER_VERDICT,
	 * deleted when meta of those keys changes). A failed query is never kept, nor a verdict whose queries ran while
	 * the change mark (MEMBER_CHANGED) moved.
	 *
	 * @return bool
	 */
	private static function member_restricted() {
		if ( null !== self::$member_memo ) {
			return self::$member_memo;
		}
		$kept = get_transient( self::MEMBER_VERDICT );
		if ( 'yes' === $kept || 'no' === $kept ) {
			self::$member_memo = 'yes' === $kept;
			return self::$member_memo;
		}
		$mark = self::member_mark();
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- only while the membership plugin hides, its verdict kept in a transient (MEMBER_VERDICT); no API asks "does any post carry this meta".
		$open  = Identifiers::MEMBERS_OPEN_META;
		$metas = array_keys( $open );
		$found = (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE ( meta_key = %s AND meta_value = %s ) OR ( meta_key = %s AND meta_value != %s ) OR ( meta_key = %s AND meta_value != %s ) OR ( meta_key = %s AND meta_value != %s ) LIMIT 1',
				$wpdb->postmeta,
				Identifiers::MEMBERS_PAID_META[0],
				Identifiers::MEMBERS_PAID_META[1],
				$metas[0],
				$open[ $metas[0] ],
				$metas[1],
				$open[ $metas[1] ],
				$metas[2],
				$open[ $metas[2] ]
			)
		);
		if ( ! $found && '' === self::db_error() ) {
			$found = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value != %s AND meta_value NOT LIKE %s LIMIT 1',
					$wpdb->termmeta,
					Identifiers::MEMBERS_TERM_META,
					'',
					'%' . $wpdb->esc_like( Identifiers::MEMBERS_TERM_OPEN ) . '%'
				)
			);
		}
		// phpcs:enable
		// A query that failed says nothing: counted as restricted (WordPress answers) for this request only.
		$failed            = '' !== self::db_error();
		self::$member_memo = $found || $failed;
		if ( ! $failed && self::member_mark() === $mark ) {
			// Kept only when no restriction changed while the tables were read (else the next view asks again).
			set_transient( self::MEMBER_VERDICT, $found ? 'yes' : 'no', self::MEMBER_FOR );
		}
		return self::$member_memo;
	}

	/**
	 * The database's last error ('' when the last query went through).
	 *
	 * @return string
	 */
	private static function db_error() {
		global $wpdb;
		return isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
	}

	/**
	 * Forgets this request's remembered membership verdict, checked strays and excluded IDs (a new request).
	 */
	public static function forget_memo() {
		self::$member_memo   = null;
		self::$strays_memo   = array();
		self::$around_plugin = array();
		self::$excluded_memo = array();
	}

	/**
	 * Whether a value in a narrowing variable counts (an ID 0 in a parent list does; an empty string does not).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_set( $value ) {
		return null !== $value && '' !== $value && array() !== $value;
	}

	/**
	 * Why a tax query stops the content collection, or '': no clause at all, or only the one WooCommerce adds to
	 * every search outside its shop: products set to be hidden from search left out. The content collection
	 * never holds a product, so that clause cannot change a content result; anything else (another taxonomy, other
	 * terms, another operator, a nested group, a second clause) gives its taxonomy's name, or tax_query.
	 *
	 * @param array     $queries The tax query's clauses (a relation key ignored).
	 * @param \WP_Query $query   Query.
	 * @return string
	 */
	private static function tax_refusal( array $queries, $query ) {
		unset( $queries['relation'] );
		$clauses = array_filter( $queries );
		if ( array() === $clauses ) {
			return '';
		}
		$other = array_filter(
			$clauses,
			static function ( $clause ) use ( $query ) {
				return ! self::is_woocommerce_visibility( $clause, $query );
			}
		);
		// Only WooCommerce's visibility clause (once, or twice when its logic ran twice): nothing to follow.
		if ( array() === $other ) {
			return '';
		}
		foreach ( $clauses as $clause ) {
			if ( is_array( $clause ) && isset( $clause['taxonomy'] ) && ! self::is_woocommerce_visibility( $clause, $query ) ) {
				// A registered taxonomy's name only: a name from the URL that is not registered is not stored.
				$name = sanitize_key( (string) $clause['taxonomy'] );
				return '' !== $name && taxonomy_exists( $name ) ? $name : 'tax_query';
			}
		}
		return 'tax_query';
	}

	/**
	 * Exactly WooCommerce's own clause for a search outside its shop (WC_Query::pre_get_posts()): product_visibility,
	 * by term_taxonomy_id, NOT IN the exclude-from-search term alone; and no content type searched is attached to
	 * product_visibility (a third party could attach one, and then the clause would narrow content).
	 *
	 * @param mixed     $clause A tax query clause.
	 * @param \WP_Query $query  Query.
	 * @return bool
	 */
	private static function is_woocommerce_visibility( $clause, $query ) {
		if ( ! is_array( $clause ) || ! class_exists( 'WooCommerce', false ) || ! function_exists( 'wc_get_product_visibility_term_ids' ) ) {
			return false;
		}
		$ids  = (array) wc_get_product_visibility_term_ids();
		$term = isset( $ids['exclude-from-search'] ) ? (int) $ids['exclude-from-search'] : 0;
		if ( $term <= 0 || ! isset( $clause['taxonomy'], $clause['terms'] ) ) {
			return false;
		}
		$field    = isset( $clause['field'] ) ? (string) $clause['field'] : '';
		$operator = isset( $clause['operator'] ) ? strtoupper( (string) $clause['operator'] ) : '';
		$terms    = array_values( array_map( 'intval', (array) $clause['terms'] ) );
		if ( 'product_visibility' !== $clause['taxonomy'] || 'term_taxonomy_id' !== $field || 'NOT IN' !== $operator || array( $term ) !== $terms ) {
			return false;
		}
		$taxonomy = get_taxonomy( 'product_visibility' );
		$attached = $taxonomy ? (array) $taxonomy->object_type : array();
		return array() === array_intersect( self::content_types( $query ), $attached );
	}

	/**
	 * What a search matches on: the fields in order of priority, their weights (Typesense's own default, 15 for the
	 * first field and one less for each next one, made explicit) and the typo rules. Used by the results page's
	 * request and embedded in the browser's key for the collection.
	 *
	 * @param string[] $fields Searched fields, in order of priority.
	 * @return array{query_by:string,query_by_weights:string}
	 */
	public static function rules( array $fields ) {
		$weights = array();
		foreach ( array_values( $fields ) as $i => $field ) {
			$weights[] = max( 0, 15 - $i );
		}
		return array_merge(
			array(
				'query_by'         => implode( ',', $fields ),
				'query_by_weights' => implode( ',', $weights ),
			),
			self::TYPO_RULES
		);
	}

	/**
	 * What a content search matches on, for the content results page and the browser's content key alike: the text
	 * of posts only while its search is switched on (Content::indexes_text()); otherwise no request and no
	 * key names that field, and the index holds none of it.
	 *
	 * @return array
	 */
	public static function content_rules() {
		return self::rules( Content::indexes_text() ? self::CONTENT_FIELDS : array_values( array_diff( self::CONTENT_FIELDS, array( 'content' ) ) ) );
	}

	/**
	 * The request of a content search: the content collection, the chosen post types, the posts post__not_in excludes.
	 *
	 * @param \WP_Query $query    Query.
	 * @param string    $prefix   The store's prefix.
	 * @param int       $per_page Per page.
	 * @param int       $page     Page.
	 * @return array{searches:array}|null
	 */
	public static function content_request( $query, $prefix, $per_page, $page ) {
		$quoted = array();
		foreach ( self::content_types( $query ) as $type ) {
			$quoted[] = '`' . sanitize_key( $type ) . '`';
		}
		$excluded = self::excluded_ids( $query );
		if ( array() === $quoted || null === $excluded ) {
			return null;
		}
		$orderby  = strtolower( (string) $query->get( 'orderby' ) );
		$sort     = 0 === strpos( $orderby, 'date' ) ? ( 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'date:asc' : 'date:desc' ) : '_text_match:desc,date:desc';
		$searches = array(
			array_merge(
				array(
					'collection' => $prefix . 'content',
					'q'          => self::q( $query ),
				),
				self::content_rules(),
				array(
					'filter_by'      => 'post_type:=[' . implode( ',', $quoted ) . ']',
					'sort_by'        => $sort,
					'include_fields' => 'id',
					'page'           => (int) $page,
					'per_page'       => (int) $per_page,
					'use_cache'      => true,
				)
			),
		);
		// The posts another plugin excludes (post__not_in), left out of the hits and the count; integers, in
		// the JSON body only.
		return array( 'searches' => array() === $excluded ? $searches : self::leave_out( $searches, $excluded ) );
	}

	/**
	 * The search string as the shopper typed it, at most 200 characters ('*' when empty); it travels in the JSON body
	 * only.
	 *
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function q( $query ) {
		$s = (string) $query->get( 's' );
		if ( '' === trim( $s ) && isset( $query->query['s'] ) && is_scalar( $query->query['s'] ) ) {
			// Another search plugin emptied `s` to stop WordPress's own search (at pre_get_posts 900001):
			// the shopper's phrase is still in the request's own vars.
			$s = (string) $query->query['s'];
		}
		$s = mb_substr( $s, 0, self::MAX_QUERY );
		return '' === trim( $s ) ? '*' : $s;
	}

	/**
	 * The administrator's note in the admin bar: on a search this request tried and WordPress answered.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public static function admin_bar( $bar ) {
		$refused = Answer::refused_reason();
		if ( ( ! Answer::did_fall_back() && '' === $refused ) || ! is_search() || ! current_user_can( Page::capability() ) ) {
			return;
		}
		if ( '' !== $refused && Answer::refused_by_plugin() ) {
			/* translators: %s: the key of a plugin that hides posts from search. */
			$why = sprintf( __( 'A plugin that hides posts from search is active (%s), so WordPress showed its own results.', 'gorilla-search' ), $refused );
		} elseif ( '' !== $refused && 'products' === Answer::refused_kind() && in_array( $refused, array_merge( self::CODE_ONLY, (array) apply_filters( 'gorilla_search_products_code_only', array() ) ), true ) ) {
			/* translators: %s: the query variable a plugin set, such as post__in. */
			$why = sprintf( __( 'A plugin narrowed this product search (%s), so WordPress showed its own results.', 'gorilla-search' ), $refused );
		} else {
			$why = '' !== $refused
			/* translators: %s: what narrows the search, a taxonomy or a query variable name. */
				? sprintf( __( 'This search uses a filter Gorilla Search does not apply yet (%s), so WordPress showed its own results.', 'gorilla-search' ), $refused )
				: __( 'The search server did not answer this search, so WordPress showed its own results.', 'gorilla-search' );
		}
		// Where the problems are listed: the Statistics tab's problems where there is one (Pro), Tools' problems
		// otherwise (the same heading id on either), under WooCommerce or Settings alike.
		$statistics = Page::statistics_tab();
		$why       .= ' ' . ( $statistics ? __( 'The Statistics tab of Gorilla Search says more.', 'gorilla-search' ) : __( 'The Tools tab of Gorilla Search says more.', 'gorilla-search' ) );
		$bar->add_node(
			array(
				'id'    => 'gorilla-search-fallback',
				'title' => esc_html__( 'Search: WordPress results', 'gorilla-search' ),
				'href'  => esc_url( Page::url( $statistics ? 'statistics' : 'tools' ) . '#gorilla-search-problems' ),
				'meta'  => array(
					'title' => esc_attr( $why ),
				),
			)
		);
	}
}
