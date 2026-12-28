<?php
/**
 * File: includes/Core/SearchBox.php
 * Version: 0.1.66
 * Description: The search box: the theme's own search forms taken over, never
 *              replaced. While search is live (the setting `live`, not paused, connected) the forms of get_search_form,
 *              get_product_search_form and the blocks core/search and woocommerce/product-search are marked
 *              (data-gorilla-search on the form; post_type=product on a store) so the script attaches to them and gives
 *              the input its combobox role and ARIA attributes (without the script nothing says combobox); nothing
 *              visible changes. A form another search plugin owns is left alone. The first marked box enqueues
 *              js/search.js (defer) and css/search.css and its config once (JSON with JSON_HEX_TAG); a page without a
 *              box gets nothing of these. While there is something to suggest, WordPress's resource hints in the head
 *              carry a preconnect to the search server (resource_hints(); a dns-prefetch for a server on another port).
 *              The config holds one scoped key per collection
 *              searched, made on each page view (an HMAC, no request), each embedding the store's listing rules and its
 *              collection's searched fields, weights and typo rules, the results page's own, and the results page's order of equal matches (SORT_BY); the store's price format,
 *              or no price (neither in the key nor in the fields asked for) where the dropdown shows none or the shop
 *              displays prices otherwise than the index holds them.
 *              A box printed after the footer's scripts (a search modal in wp_footer) gets them printed after
 *              it. With `live` off no form filter is
 *              added at all. [gorilla_search] prints the store's own search form on every request; it carries the
 *              marks only while search is live. The grouped dropdown's config
 *              (grouped_config()) and its script js/search-grouped.js come only while the grouped suggestions are on
 *              (grouped(): the Settings switch "Group the drop-down by type", or the wp-config.php constant
 *              GORILLA_SEARCH_GROUPED when it is true or false, which then wins): two searches a request as the flat
 *              dropdown's, the products search
 *              unchanged and one content search whose key embeds the grouping by post type (the groups' sizes applied
 *              in the drawing); with WP_DEBUG, a console note when it is on but cannot apply; off, nothing changes.
 *              With suggest_time on, show.time and the timing line's translated words (time_text()) join the config.
 *              A page not found (Core\NotFound): the content's search box is filled with the words of
 *              the missing address and carries data-gorilla-search-open, so js/search.js opens its suggestions on
 *              load; [gorilla_search value="from-address"] does the same wherever it is placed.
 *              Forms are found and changed with WordPress's own HTML API (WP_HTML_Tag_Processor):
 *              it reads tags, comments, raw text and attribute values as a browser does; the plugin follows each form
 *              to its end tag and its controls (inside it, or tied by form="<id>"), and leaves alone what it cannot
 *              follow (foreign content, a select, a noscript, a nested form, a form in a table row, tables nested
 *              past DEPTH). Only an enabled input named s that a browser reads as text (NOT_TEXT) is a search box.
 *              A page-builder theme's header search form and Search module, which it prints itself, are taken over
 *              too (builder_header(), builder_form(); the class's comment).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\Search\Search;
use GorillaSearch\Plugin;

/**
 * The theme's search boxes, marked for the suggestions script, and [gorilla_search].
 *
 * The Search tab's switch search_box off leaves the theme's boxes exactly the theme's (no filter added), while
 * [gorilla_search] still works and the results page follows Pause, not this switch. The header search a theme prints
 * through its own filter (THEME_NAVIGATION_SEARCH: the menu's search, its off-canvas panel, the mobile header) is
 * marked like get_search_form's, at the same priority and under the same switches.
 *
 * While a plugin that hides posts from search is active, the browser's config holds no content collection
 * (Search::content_hidden_by()); with nothing to suggest, no form is marked and no asset is printed (suggests()).
 * The thumbnails' host is kept beside the attachments' (an image service may serve only resized images). When the
 * key searches only the 40 most used attribute fields, an empty answer reads "No suggestions", not "No products
 * found". A shop whose plain searches are WordPress's (the free edition on a shop) never says nothing was found,
 * since its results page lists products.
 *
 * With credit_link on, the config carries one fixed link to gorillaplugins.com with a campaign tag and nothing of
 * the store; the script prints it as the translated pattern 'Powered by %s' with the name apart (never translated,
 * shown in bold; credit_name(), per edition) and a note "(opens in a new tab)" for screen readers. The config's
 * boolean `sponsored` says whether the script adds "sponsored" to the link's rel: never for the plain address.
 *
 * A page-builder theme (Identifiers::BUILDER_THEME, a child theme of it included) prints its header search form and
 * its Search module itself, without get_search_form(). The module (its version 4 filter, its version 5 block) is
 * marked here like every other form. The header form has no filter, only an action inside it, where builder_header()
 * prints one hidden, disabled field (data-gorilla-search-theme) and queues js/search-theme.js before the script; that
 * script takes the form over after the server's own checks. Nothing of this runs under another theme or while the
 * theme's visual builder is open.
 */
final class SearchBox {

	/** The script's handle. */
	const HANDLE = 'gorilla-search';

	/** The grouped dropdown's script (js/search-grouped.js), a dependency of HANDLE only while it is switched on. */
	const GROUPED_HANDLE = 'gorilla-search-grouped';

	/** The handle of js/search-theme.js (a page-builder theme's header search form, builder_header()). */
	const THEME_HANDLE = 'gorilla-search-theme';

	/** The handle of js/search-404.js (a page not found on a classic theme: the held block, NotFound::footer()). */
	const NOT_FOUND_HANDLE = 'gorilla-search-404';

	/** Inside SVG or MathML, these start tags put the browser back in HTML: the plugin stops following the markup. */
	const BREAKOUT = array( 'B', 'BIG', 'BLOCKQUOTE', 'BODY', 'BR', 'CENTER', 'CODE', 'DD', 'DIV', 'DL', 'DT', 'EM', 'EMBED', 'FONT', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEAD', 'HR', 'I', 'IMG', 'LI', 'LISTING', 'MENU', 'META', 'NOBR', 'OL', 'P', 'PRE', 'RUBY', 'S', 'SMALL', 'SPAN', 'STRONG', 'STRIKE', 'SUB', 'SUP', 'TABLE', 'TT', 'U', 'UL', 'VAR' );

	/** Inside SVG or MathML, the elements whose content is HTML again. */
	const INTEGRATION = array( 'FOREIGNOBJECT', 'DESC', 'TITLE', 'MI', 'MO', 'MN', 'MS', 'MTEXT', 'ANNOTATION-XML' );

	/** The table elements whose start or end decides whether a form start tag sits in a table row (not a cell). */
	const TABLE_PARTS = array( 'TABLE', 'TBODY', 'THEAD', 'TFOOT', 'TR', 'TD', 'TH', 'CAPTION' );

	/** The most table parts open at once that walk() follows; past it the markup is left as written. */
	const DEPTH = 500;

	/** The open table parts a start tag closes first, as a browser does (a cell its sibling cell, a row its row). */
	const CLOSES = array(
		'TD'      => array( 'TD', 'TH', 'CAPTION' ),
		'TH'      => array( 'TD', 'TH', 'CAPTION' ),
		'TR'      => array( 'TD', 'TH', 'TR', 'CAPTION' ),
		'TBODY'   => array( 'TD', 'TH', 'TR', 'TBODY', 'THEAD', 'TFOOT', 'CAPTION' ),
		'THEAD'   => array( 'TD', 'TH', 'TR', 'TBODY', 'THEAD', 'TFOOT', 'CAPTION' ),
		'TFOOT'   => array( 'TD', 'TH', 'TR', 'TBODY', 'THEAD', 'TFOOT', 'CAPTION' ),
		'CAPTION' => array( 'TD', 'TH', 'TR', 'TBODY', 'THEAD', 'TFOOT', 'CAPTION' ),
	);

	/** The input types a browser knows that are not a text box; any other type, unknown ones too, is text. */
	const NOT_TEXT = array( 'hidden', 'submit', 'button', 'image', 'reset', 'checkbox', 'radio', 'file', 'color', 'range', 'date', 'datetime-local', 'month', 'time', 'week', 'number', 'email', 'url', 'tel', 'password' );

	/** What a suggestion shows of a product: the fields the suggestions request asks for. */
	const PRODUCT_FIELDS = 'id,title,url,image,price,price_max,on_sale,regular_price,stock_status';

	/** The product fields that hold a price: the browser's key returns them only when the dropdown shows prices. */
	const PRICE_FIELDS = array( 'price', 'price_max', 'regular_price' );

	/** What a suggestion shows of a post or page. */
	const CONTENT_FIELDS = 'id,title,url';

	/**
	 * What a browser key pins besides the store's rules, so a key copied from a page cannot run costly searches (each
	 * value proven to override a request on Typesense 30.2 by the plugin's own tests against a live server): two
	 * searches a request, no exhaustive search, few candidates, no facets, a time limit, the server's cache, and no curation (a pinned hit passes the key's filter only
	 * through ScopedKey::embedded_for()'s filter_curated_hits, and the key answers for its own collection only through its
	 * validate_field_names). enable_overrides is the same switch's name before Typesense 30.
	 */
	const LIMITS = array(
		'limit_multi_searches' => 2,
		'exhaustive_search'    => false,
		'max_candidates'       => 4,
		'facet_by'             => '',
		'max_facet_values'     => 2,
		'search_cutoff_ms'     => 500,
		// No grouping: a request's group_by would make per_page count groups (99 a group gave 594 documents on Typesense
		// 30.2; an embedded empty group_by overrides the request's, measured).
		'group_by'             => '',
		'group_limit'          => 1,
		'use_cache'            => true,
		'enable_curations'     => false,
		'enable_overrides'     => false,
	);

	/** The credit link's address: the product page, the same on every store, a fixed campaign tag, nothing of the store. */
	const CREDIT_URL = Links::PRO . '?utm_source=plugin&utm_medium=suggestions&utm_campaign=search-credit';

	/**
	 * Each collection's order of equal matches, the results page's own for relevance (Results::sort_by() for products,
	 * Search::content_request() for posts and pages): without it Typesense broke the drop-down's ties by its own
	 * insertion order, and the drop-down and the results page listed equal matches in two orders.
	 * Embedded in each browser key, so a request cannot change it.
	 */
	const SORT_BY = array(
		'products' => '_text_match:desc,popularity:desc,wp_id:desc',
		'content'  => '_text_match:desc,date:desc',
	);

	/** Suggestions per collection: six products, three posts or pages. */
	const PER_PAGE = array(
		'products' => 6,
		'content'  => 3,
	);

	/**
	 * The grouped dropdown's constant: a site that defines it as true or false in wp-config.php decides there, over the
	 * Settings switch (grouped()); any other value, or none, leaves it to the switch.
	 */
	const GROUPED_SWITCH = 'GORILLA_SEARCH_GROUPED';

	/** Hits per group in the grouped dropdown; a post type not named here shows GROUPED_LIMIT_OTHER. */
	const GROUPED_LIMITS = array(
		'products' => 6,
		'post'     => 3,
		'page'     => 2,
		'topic'    => 2,
	);

	/** Hits of a group of another post type. */
	const GROUPED_LIMIT_OTHER = 3;

	/** Groups of posts and pages at most: the chosen post types past the last one share it ("More results"). */
	const GROUPED_CONTENT_GROUPS = 4;

	/**
	 * Post types the grouped dropdown searches at most (the Search tab's first ones): the content key's groups a page,
	 * so a copied key returns at most this many groups (and topics) of GROUPED_LIMIT_OTHER. Types past it are left to
	 * the results page.
	 */
	const GROUPED_TYPES_MOST = 8;

	/** The post_type value of a topic's document (a category, its own document), once the index holds topics. */
	const TOPIC_TYPE = 'gs_topic';

	/** What a grouped suggestion may show of a post or page, each asked only when the content schema has it. */
	const GROUPED_CONTENT_FIELDS = array( 'id', 'title', 'url', 'post_type', 'date', 'category', 'badge' );

	/** What a topic's suggestion may show, each asked only when the content schema has it. */
	const GROUPED_TOPIC_FIELDS = array( 'id', 'title', 'url', 'count' );

	/** The option holding the host the store's attachments are served from (read at the key's refresh). */
	const MEDIA_HOST = 'gorilla_search_media_host';

	/**
	 * Plugins that change the price a shopper sees from the one the index holds: common currency
	 * switchers, price-by-country and B2B price plugins, by a class or constant each defines.
	 */
	const PRICE_PLUGINS = Identifiers::PRICE_CHANGERS;

	/**
	 * The filter a common theme prints its header search through (the menu's search, its off-canvas panel and mobile
	 * header) instead of get_search_form.
	 */
	const THEME_NAVIGATION_SEARCH = Identifiers::THEME_SEARCH_FILTER;

	/** Marks of a box another search plugin renders : the class or attribute each such plugin's box carries. */
	const OTHER_PLUGINS = Identifiers::SEARCH_BOX_MARKS;

	/**
	 * What the browser gets once search is live (url, search key, prefix), array() when it is not; null until first
	 * asked. The search-only key stays here: only the scoped keys made from it reach the page.
	 *
	 * @var array|null
	 */
	private static $front = null;

	/**
	 * Whether the script and its config are in the page already.
	 *
	 * @var bool
	 */
	private static $attached = false;

	/**
	 * Whether the form being marked keeps the post type it sends (a page-builder Search module its author narrowed:
	 * builder_form()), so edit() adds no product post type to it.
	 *
	 * @var bool
	 */
	private static $keep_type = false;

	/**
	 * Whether this edition and plan search products, asked once in boot() and kept for the request's later hooks.
	 *
	 * @var bool
	 */
	private static $products = false;

	/**
	 * Registers [gorilla_search] (every request) and, on the front end while search is live and not paused, with the
	 * Search tab's switch on, the filters that mark the theme's forms (init). With the switch off the theme's boxes are
	 * left as the theme prints them.
	 */
	public static function boot() {
		add_shortcode( 'gorilla_search', array( __CLASS__, 'shortcode' ) );
		// In every request, the admin's included: a restriction added or removed there deletes the box's kept verdict.
		Search::watch_member_meta();
		if ( is_admin() || ! Settings::get( 'live' ) || Settings::get( 'paused' ) ) {
			return;
		}
		// The shortcode's box has the suggestions too, whatever the switch below says.
		foreach ( Identifiers::KEPT_STYLESHEET_FILTERS as $filter ) {
			add_filter( $filter, array( __CLASS__, 'keep_stylesheet' ) );
		}
		if ( ! Settings::get( 'search_box' ) ) {
			return;
		}
		// The connection to the search server opened early, through WordPress's own hints in the head.
		add_filter( 'wp_resource_hints', array( __CLASS__, 'resource_hints' ), 10, 2 );
		// Late, so a plugin that replaces the theme's form has done it and its box is recognised.
		add_filter( 'get_search_form', array( __CLASS__, 'filter_form' ), 20 );
		add_filter( 'render_block_core/search', array( __CLASS__, 'filter_form' ), 20 );
		// A theme's own header search form; a product search form there is left alone in free by rewrite().
		add_filter( self::THEME_NAVIGATION_SEARCH, array( __CLASS__, 'filter_form' ), 20 );
		if ( self::builder_theme() ) {
			// A page-builder theme's own forms: its header search (an action inside the form) and its Search module.
			add_action( Identifiers::BUILDER_HEADER_ACTION, array( __CLASS__, 'builder_header' ), 20 );
			add_filter( Identifiers::BUILDER_MODULE_FILTER, array( __CLASS__, 'builder_module' ), 20, 2 );
			add_filter( 'render_block_' . Identifiers::BUILDER_BLOCK, array( __CLASS__, 'builder_form' ), 20 );
		}
		// A page not found: its content's box filled with the words of the address, or a small one added (NotFound).
		add_action( 'template_redirect', array( NotFound::class, 'boot' ) );
		self::$products = Plugin::products();
		if ( self::$products ) {
			// The shop's product search forms only where products are searched (Pro); free leaves them to WordPress.
			add_filter( 'get_product_search_form', array( __CLASS__, 'filter_form' ), 20 );
			add_filter( 'render_block_woocommerce/product-search', array( __CLASS__, 'filter_form' ), 20 );
		}
	}

	/**
	 * Keeps css/search.css on a page whose unused CSS is removed: the drop-down is built while people type, so its
	 * rules look unused when the page is made.
	 *
	 * @param mixed $kept The texts by which stylesheet links are kept.
	 * @return array
	 */
	public static function keep_stylesheet( $kept ) {
		$kept   = is_array( $kept ) ? $kept : array();
		$kept[] = self::HANDLE . '-css';
		return $kept;
	}

	/**
	 * Marks the forms of a theme's search form or search block (get_search_form, get_product_search_form,
	 * render_block_core/search, render_block_woocommerce/product-search, THEME_NAVIGATION_SEARCH).
	 *
	 * @param mixed $html The form's markup.
	 * @return mixed
	 */
	public static function filter_form( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<form' ) || ! self::active() ) {
			return $html;
		}
		// On a page not found, the content's first box gets the words of the address (NotFound); '' anywhere else.
		$content = NotFound::on() && NotFound::content_box( (string) current_filter() );
		// Nothing to suggest: the form is not marked, but keeps the Advanced placeholder, as the shortcode's does.
		$out = self::edit( $html, self::suggests(), (string) Settings::get( 'placeholder' ), $content ? NotFound::words() : '', NotFound::holding() ? NotFound::title() : '', false );
		if ( $content && $out['box'] ) {
			// The content has a search box (taken over, or only filled where it is left to WordPress): no block.
			NotFound::taken();
		}
		return $out['html'];
	}

	/**
	 * The store's own search form, marked, its box filled with $value and opening its suggestions on load (the block
	 * NotFound adds to a page not found), named $label for assistive technology (the page has a search of its own).
	 *
	 * @param string $value The box's words, or '' for an empty box.
	 * @param string $label The form's accessible name, or '' for none.
	 * @return string
	 */
	public static function form_with( $value, $label = '' ) {
		return self::rewrite( self::own_form(), self::suggests(), (string) Settings::get( 'placeholder' ), (string) $value, (string) $label );
	}

	/**
	 * Prints the store's own search form through WordPress's printing functions, so the search box's own filter
	 * marks and fills it (the held block a classic theme's page not found gets at its footer, NotFound::footer()).
	 */
	public static function print_own_form() {
		if ( self::searches_products() && function_exists( 'get_product_search_form' ) ) {
			get_product_search_form();
			return;
		}
		get_search_form();
	}

	/**
	 * Whether the store's own search form comes back marked (the held block on a classic theme's page not found,
	 * NotFound::footer(): a form another plugin keeps, or the take-over filter refuses, gets no block).
	 *
	 * @return bool
	 */
	public static function own_form_marked() {
		$forms = self::read( self::own_form() );
		foreach ( null === $forms ? array() : $forms as $form ) {
			if ( $form['marked'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A page not found on a block theme (NotFound::group_end()): the main group's markup with the first search form
	 * this filter never saw (one written into the template as HTML) taken over and filled with $value as the filter
	 * would have done, through WordPress's HTML API (read(), edit()). Only a search of this site counts
	 * (searches_site()); a form the filter refuses (another plugin's) is left as printed and the next one is tried.
	 * Null when the markup holds no search form of this site; the markup unchanged when it holds only ones that are
	 * not ours to take, or when it cannot be followed (then it counts as having a box: no block when unsure).
	 *
	 * @param string $html  The content's markup.
	 * @param string $value The words of the address.
	 * @return string|null
	 */
	public static function take_first_form( $html, $value ) {
		$out = self::edit( (string) $html, self::suggests(), (string) Settings::get( 'placeholder' ), (string) $value, '', true );
		return $out['box'] ? $out['html'] : null;
	}

	/**
	 * A tag processor (WordPress's HTML API) that can also say where its current token is and add markup before it
	 * (the hidden post type field before a form's end tag): the HTML API's own bookmarks and text replacements.
	 *
	 * @param string $html Markup.
	 * @return \WP_HTML_Tag_Processor|null Null where the HTML API is not loaded.
	 */
	private static function processor( $html ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return null;
		}
		// The added methods carry the prefix gs_, so a method WordPress adds later cannot clash with them.
		return new class( $html ) extends \WP_HTML_Tag_Processor {
			/**
			 * The markup as the processor holds it now (its own updates made when it had too many queued), the one
			 * gs_span()'s offsets are in.
			 *
			 * @return string
			 */
			public function gs_html() {
				return (string) $this->html;
			}

			/**
			 * The current token's place in the markup (gs_html()), [ offset, length ], or null.
			 *
			 * @return int[]|null
			 */
			public function gs_span() {
				if ( ! $this->set_bookmark( 'gorilla_search' ) ) {
					return null;
				}
				$span = $this->bookmarks['gorilla_search'];
				$this->release_bookmark( 'gorilla_search' );
				return array( (int) $span->start, (int) $span->length );
			}

			/**
			 * Adds markup right before the current token.
			 *
			 * @param string $markup Markup the plugin wrote.
			 * @return bool
			 */
			public function gs_insert_before( $markup ) {
				// Its updates made first when it is about to make them itself: past 1,000 the processor does so after
				// this tag and would read this tag again, with the markup inserted before it.
				if ( count( $this->lexical_updates ) >= 1000 ) {
					$this->get_updated_html();
				}
				$span = $this->gs_span();
				if ( null === $span ) {
					return false;
				}
				$this->lexical_updates[] = new \WP_HTML_Text_Replacement( $span[0], 0, $markup );
				return true;
			}
		};
	}

	/**
	 * Walks the tags of the processor's markup as a browser builds the page, calling
	 * $visit( $processor, $tag, $closer, $row, $n ) for each tag that is on the page ($row: a table row, not a cell, is
	 * open; $n: the tag's ordinal among those visited, the same in every walk of the same markup). The content of a template and of a noscript
	 * (raw text for a browser running scripts) is skipped. False when the markup cannot be followed: a start tag in an
	 * SVG or MathML element whose content is HTML again, a start tag that puts the browser back in HTML, a form
	 * control in a select, a noscript whose content holds "</noscript" before its end tag (the browser ends it
	 * there), plaintext, a frameset, more than DEPTH table parts open at once, or an unfinished tag or comment at the
	 * end. Raw text (script, style, textarea, title, iframe, xmp) and comments are the HTML API's.
	 *
	 * @param mixed    $p     The processor (processor()).
	 * @param callable $visit Called per tag.
	 * @return bool
	 */
	private static function walk( $p, $visit ) {
		$template = 0;
		$noscript = -1;
		$select   = false;
		$foreign  = '';
		$depth    = 0;
		$point    = '';
		$table    = array();
		$n        = 0;
		while ( $p->next_token() ) {
			if ( '#tag' !== $p->get_token_type() ) {
				continue;
			}
			$tag    = strtoupper( (string) $p->get_tag() );
			$closer = $p->is_tag_closer();
			$self   = $p->has_self_closing_flag();
			if ( '' !== $foreign ) {
				if ( '' !== $point ) {
					if ( ! $closer || $tag !== $point ) {
						return false;
					}
					$point = '';
					continue;
				}
				if ( ( ! $closer && in_array( $tag, self::BREAKOUT, true ) ) || ( $closer && in_array( $tag, array( 'P', 'BR' ), true ) ) ) {
					return false;
				}
				if ( $tag === $foreign ) {
					$depth += $closer ? -1 : ( $self ? 0 : 1 );
					if ( 0 === $depth ) {
						$foreign = '';
						$p->change_parsing_namespace( 'html' );
					}
				} elseif ( ! $closer && ! $self && in_array( $tag, self::INTEGRATION, true ) ) {
					$point = $tag;
				}
				continue;
			}
			if ( in_array( $tag, array( 'SVG', 'MATH' ), true ) ) {
				if ( ! $closer && ! $self ) {
					$foreign = $tag;
					$depth   = 1;
					$p->change_parsing_namespace( strtolower( $tag ) );
				}
				continue;
			}
			if ( $noscript >= 0 ) {
				if ( $closer && 'NOSCRIPT' === $tag ) {
					$span = $p->gs_span();
					if ( null === $span || false !== stripos( substr( $p->gs_html(), $noscript, $span[0] - $noscript ), '</noscript' ) ) {
						return false;
					}
					$noscript = -1;
				}
				continue;
			}
			if ( 'NOSCRIPT' === $tag && ! $closer ) {
				$span     = $p->gs_span();
				$noscript = null === $span ? -1 : $span[0] + $span[1];
				if ( $noscript < 0 ) {
					return false;
				}
				continue;
			}
			if ( in_array( $tag, array( 'PLAINTEXT', 'FRAMESET' ), true ) ) {
				return false;
			}
			if ( 'TEMPLATE' === $tag ) {
				$template = max( 0, $template + ( $closer ? -1 : 1 ) );
				continue;
			}
			if ( $template > 0 ) {
				continue;
			}
			if ( $select && in_array( $tag, array( 'FORM', 'INPUT', 'BUTTON', 'SELECT', 'TEXTAREA', 'KEYGEN' ), true ) && ! ( $closer && 'SELECT' === $tag ) ) {
				return false;
			}
			if ( 'SELECT' === $tag ) {
				$select = ! $closer;
			}
			if ( in_array( $tag, self::TABLE_PARTS, true ) ) {
				if ( ! $closer ) {
					while ( isset( self::CLOSES[ $tag ] ) && in_array( end( $table ), self::CLOSES[ $tag ], true ) ) {
						array_pop( $table );
					}
					$table[] = $tag;
					if ( count( $table ) > self::DEPTH ) {
						return false;
					}
				} elseif ( in_array( $tag, $table, true ) ) {
					while ( array_pop( $table ) !== $tag ) {
						continue;
					}
				}
			}
			$row = array() !== $table && ! in_array( end( $table ), array( 'TD', 'TH', 'CAPTION' ), true );
			$visit( $p, $tag, $closer, $row, $n );
			++$n;
		}
		return $noscript < 0 && ! $p->paused_at_incomplete_token();
	}

	/**
	 * The forms of $html as a browser reads them, in order, each with: open and close ([ offset, length ] of its
	 * start and end tags; close null when it has none), clean (false for a nested form start, a form in a table row,
	 * or no end tag), marked, method, action, id, and from its controls (inside it unless they name another form, or
	 * anywhere with form="<its id>"): search (the first enabled text input name=s, NOT_TEXT: [ offset, length,
	 * ordinal ]; open and close carry the ordinal too), role and autocomplete
	 * (that input's role and aria-autocomplete), post_type (a field named post_type), for_shop (an input post_type
	 * with the value product), elsewhere (a button or input with formaction, formmethod or formtarget). Null when the
	 * HTML API is missing or the markup cannot be followed (walk()).
	 *
	 * @param string $html Markup.
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function read( $html ) {
		$p = self::processor( $html );
		if ( null === $p ) {
			return null;
		}
		$forms = array();
		$open  = -1;
		$ids   = array();
		$owned = array();
		$text  = function ( $name ) use ( $p ) {
			$value = $p->get_attribute( $name );
			return is_string( $value ) ? $value : ( null === $value ? null : '' );
		};
		// A tag's place: [ offset, length, its ordinal in the walk (apply() finds it by this) ], or null.
		$place = function ( $p, $n ) {
			$span = $p->gs_span();
			return null === $span ? null : array( $span[0], $span[1], $n );
		};
		$ok    = self::walk(
			$p,
			function ( $p, $tag, $closer, $row, $n ) use ( &$forms, &$open, &$ids, &$owned, $text, $place ) {
				if ( ! $closer ) {
					$id = $text( 'id' );
					if ( null !== $id && '' !== $id && ! isset( $ids[ $id ] ) ) {
						$ids[ $id ] = 'FORM' === $tag && $open < 0 ? count( $forms ) : -1;
					}
				}
				if ( 'FORM' === $tag ) {
					if ( $closer ) {
						if ( $open >= 0 ) {
							$forms[ $open ]['close'] = $place( $p, $n );
							$forms[ $open ]['clean'] = $forms[ $open ]['clean'] && ! $row;
							$open                    = -1;
						}
						return;
					}
					if ( $open >= 0 ) {
						// A form inside a form: the browser ignores the inner start tag.
						$forms[ $open ]['clean'] = false;
						return;
					}
					$forms[] = array(
						'open'         => $place( $p, $n ),
						'close'        => null,
						'clean'        => ! $row,
						'marked'       => null !== $p->get_attribute( 'data-gorilla-search' ),
						'method'       => (string) $text( 'method' ),
						'action'       => (string) $text( 'action' ),
						'search'       => null,
						'role'         => '',
						'autocomplete' => false,
						'post_type'    => false,
						'for_shop'     => false,
						'elsewhere'    => false,
					);
					$open    = count( $forms ) - 1;
					return;
				}
				if ( $closer || ! in_array( $tag, array( 'INPUT', 'BUTTON', 'SELECT', 'TEXTAREA' ), true ) ) {
					return;
				}
				$control = array(
					'tag'          => $tag,
					'span'         => $place( $p, $n ),
					'name'         => $text( 'name' ),
					'value'        => $text( 'value' ),
					'type'         => strtolower( (string) $text( 'type' ) ),
					'disabled'     => null !== $p->get_attribute( 'disabled' ),
					'role'         => (string) $text( 'role' ),
					'autocomplete' => null !== $p->get_attribute( 'aria-autocomplete' ),
					'elsewhere'    => null !== $p->get_attribute( 'formaction' ) || null !== $p->get_attribute( 'formmethod' ) || null !== $p->get_attribute( 'formtarget' ),
				);
				$owner   = $text( 'form' );
				if ( null !== $owner ) {
					$owned[] = array( $owner, $control );
				} elseif ( $open >= 0 ) {
					$forms[ $open ] = self::with_control( $forms[ $open ], $control );
				}
			}
		);
		if ( ! $ok ) {
			return null;
		}
		foreach ( $owned as $tie ) {
			if ( isset( $ids[ $tie[0] ] ) && $ids[ $tie[0] ] >= 0 ) {
				$forms[ $ids[ $tie[0] ] ] = self::with_control( $forms[ $ids[ $tie[0] ] ], $tie[1] );
			}
		}
		foreach ( $forms as $i => $form ) {
			if ( null === $form['close'] || null === $form['open'] ) {
				$forms[ $i ]['clean'] = false;
			}
		}
		return $forms;
	}

	/**
	 * A form (read()) with one of its controls taken in.
	 *
	 * @param array<string,mixed> $form    The form.
	 * @param array<string,mixed> $control The control.
	 * @return array<string,mixed>
	 */
	private static function with_control( array $form, array $control ) {
		$form['elsewhere'] = $form['elsewhere'] || $control['elsewhere'];
		if ( 'post_type' === $control['name'] ) {
			$form['post_type'] = true;
			$form['for_shop']  = $form['for_shop'] || ( 'INPUT' === $control['tag'] && 'product' === $control['value'] );
		}
		// The search box is a text box, as the browser reads its type (never a hidden field or a button), not disabled.
		$box = 'INPUT' === $control['tag'] && ! in_array( $control['type'], self::NOT_TEXT, true ) && ! $control['disabled'];
		if ( null === $form['search'] && $box && 's' === $control['name'] && null !== $control['span'] ) {
			$form['search']       = $control['span'];
			$form['role']         = $control['role'];
			$form['autocomplete'] = $control['autocomplete'];
		}
		return $form;
	}

	/**
	 * Whether a form written into a page searches this site: sent with GET (no method, or get), to an empty or
	 * relative address or one on the site's own host and port, and no button or input of it that sends it elsewhere
	 * (formaction, formmethod, formtarget). The values come decoded from the HTML API. A newsletter's POST form or a
	 * form to another host is never taken over. js/search.js checks the address again as the browser reads it.
	 *
	 * @param array<string,mixed> $form A form (read()).
	 * @return bool
	 */
	private static function searches_site( array $form ) {
		$method = strtolower( trim( (string) $form['method'] ) );
		if ( ( '' !== $method && 'get' !== $method ) || $form['elsewhere'] ) {
			return false;
		}
		// As a browser reads it: controls and spaces at both ends and tabs and line breaks dropped, a backslash a slash.
		$action = str_replace( '\\', '/', (string) preg_replace( '#[\t\n\r]#', '', trim( (string) $form['action'], "\x00..\x20" ) ) );
		if ( '' === $action ) {
			return true;
		}
		$parts = wp_parse_url( $action );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		if ( ! isset( $parts['host'] ) ) {
			// A relative address; a scheme without a host (javascript:, mailto:) is not a search.
			return ! isset( $parts['scheme'] ) && 0 !== strpos( $action, '//' );
		}
		if ( isset( $parts['scheme'] ) ? ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) : 0 !== strpos( $action, '//' ) ) {
			// Another scheme; or a host with neither scheme nor // (host:port), which a browser reads as a scheme.
			return false;
		}
		$home = wp_parse_url( home_url( '/' ) );
		$host = is_array( $home ) && isset( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';
		$port = is_array( $home ) && isset( $home['port'] ) ? (int) $home['port'] : 0;
		return strtolower( (string) $parts['host'] ) === $host && ( isset( $parts['port'] ) ? (int) $parts['port'] : 0 ) === $port;
	}

	/**
	 * [gorilla_search]: the store's own search form, marked while search is live. Its attributes are read through the
	 * request layer's whitelist: placeholder, which wins over the Settings one, and value, whose only meaning is
	 * value="from-address" (NotFound::FROM_ADDRESS): on a page not found only, the box filled with the words of the
	 * address and opening its suggestions on load, for a page-not-found page a site builds itself; there it is the
	 * page's box, so no block is added. On any other page, and for any other value, the box is empty.
	 *
	 * @param mixed $atts The shortcode's attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts        = Request::attributes(
			$atts,
			array(
				'placeholder' => self::placeholder_max(),
				'value'       => strlen( NotFound::FROM_ADDRESS ),
			)
		);
		$placeholder = isset( $atts['placeholder'] ) && '' !== $atts['placeholder'] ? $atts['placeholder'] : (string) Settings::get( 'placeholder' );
		$value       = isset( $atts['value'] ) && NotFound::FROM_ADDRESS === $atts['value'] ? NotFound::shortcode_words() : '';
		return self::rewrite( self::own_form(), self::suggests(), $placeholder, $value );
	}

	/**
	 * Whether search is live for the browser: switched on, not paused, connected with a search key.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( null === self::$front ) {
			self::$front = array();
			$connection  = Settings::get( 'live' ) && ! Settings::get( 'paused' ) ? Connection::get() : null;
			if ( null !== $connection && '' !== (string) $connection['search_key'] ) {
				self::$front = array(
					'url'        => Connection::base_url( $connection, 'search_host' ),
					'search_key' => (string) $connection['search_key'],
					'prefix'     => (string) $connection['prefix'],
				);
			}
		}
		return array() !== self::$front;
	}

	/**
	 * Whether the search box has anything to suggest: search is live and products are searched, or content types are
	 * and no plugin that hides posts from search is active. Without it, no form is
	 * marked and no script, stylesheet, config or preconnect is printed.
	 *
	 * @return bool
	 */
	public static function suggests() {
		if ( ! self::active() ) {
			return false;
		}
		if ( self::searches_products() ) {
			return true;
		}
		return array() !== array_diff( (array) Settings::get( 'post_types' ), array( 'product' ) ) && '' === Search::content_hidden_by( false );
	}


	/**
	 * The search server in WordPress's resource hints (wp_resource_hints, printed in the head) while there is something
	 * to suggest, so the first suggestion request finds the connection open: a preconnect to its origin, crossorigin
	 * since the script's requests are anonymous CORS requests. WordPress's preconnect hint keeps no port, so a server
	 * on another port than its scheme's gets a dns-prefetch of its host instead. On every front page, not only those
	 * known to hold a search box: the theme's box can be on any page (a header, a sidebar, a widget), and the head is
	 * printed before the page's forms are known.
	 *
	 * @param mixed  $urls     The hints of the relation.
	 * @param string $relation The relation (preconnect, dns-prefetch, ...).
	 * @return mixed
	 */
	public static function resource_hints( $urls, $relation = '' ) {
		if ( ! is_array( $urls ) || ! in_array( $relation, array( 'preconnect', 'dns-prefetch' ), true ) || ! self::suggests() || empty( self::$front['url'] ) ) {
			return $urls;
		}
		$url   = (string) self::$front['url'];
		$moved = null !== wp_parse_url( $url, PHP_URL_PORT );
		if ( 'preconnect' === $relation && ! $moved ) {
			$urls[] = array(
				'href'        => $url,
				'crossorigin' => 'anonymous',
			);
		} elseif ( 'dns-prefetch' === $relation && $moved ) {
			$urls[] = $url;
		}
		return $urls;
	}

	/**
	 * The store's own search form: the core/search block on a block theme, WooCommerce's product search form on a
	 * store, WordPress's search form otherwise.
	 *
	 * @return string
	 */
	private static function own_form() {
		$products = self::searches_products();
		if ( wp_is_block_theme() ) {
			// The same word for the hidden label and the button.
			$search = __( 'Search', 'gorilla-search' );
			$attrs  = array(
				'label'      => $search,
				'showLabel'  => false,
				'buttonText' => $search,
			);
			if ( $products ) {
				$attrs['query'] = array( 'post_type' => 'product' );
			}
			return (string) render_block(
				array(
					'blockName'    => 'core/search',
					'attrs'        => $attrs,
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			);
		}
		if ( $products && function_exists( 'get_product_search_form' ) ) {
			return (string) get_product_search_form( false );
		}
		return (string) get_search_form( array( 'echo' => false ) );
	}

	/**
	 * Every form of $html with an input name=s that no other search plugin owns: marked when $mark, and its
	 * placeholder set when one is given (edit()).
	 *
	 * @param string $html        Markup.
	 * @param bool   $mark        Whether to mark the forms for the script (search is live).
	 * @param string $placeholder The search input's placeholder, or '' to keep the theme's.
	 * @param string $value       The words to fill the first marked box with, or '' to leave the boxes as printed.
	 * @param string $label       An accessible name for the marked forms (a page not found's block), or '' for none.
	 * @return string
	 */
	private static function rewrite( $html, $mark, $placeholder, $value = '', $label = '' ) {
		$out = self::edit( $html, $mark, $placeholder, $value, $label, false );
		return $out['html'];
	}

	/**
	 * The forms of $html (read()) with an input name=s that no other search plugin owns: marked when $mark, and their
	 * placeholder set when one is given, through the HTML API's set_attribute() on the theme's own tags; on a store a
	 * hidden post_type=product added before the form's end tag where the form has no post type of its own; nothing
	 * else changes. With $value (a page not found), the first form marked gets it as its box's value and
	 * data-gorilla-search-open, so the script opens its suggestions on load. With $site (markup written into a
	 * template), only unmarked forms that search this site are considered and only the first one changed.
	 * Returns html (the markup), box (whether $html holds such a search box: always true when it cannot be followed,
	 * since then nothing is changed and no second box should be added).
	 *
	 * @param string $html        Markup.
	 * @param bool   $mark        Whether to mark the forms for the script (search is live).
	 * @param string $placeholder The search input's placeholder, or '' to keep the theme's.
	 * @param string $value       The words to fill the first marked box with, or '' to leave the boxes as printed.
	 * @param string $label       An accessible name for the marked forms, or '' for none.
	 * @param bool   $site        Whether the markup was written into a template (block themes' page not found).
	 * @return array{html:string,box:bool}
	 */
	private static function edit( $html, $mark, $placeholder, $value, $label, $site ) {
		$html  = (string) $html;
		$forms = false === stripos( $html, '<form' ) ? array() : self::read( $html );
		if ( null === $forms ) {
			return array(
				'html' => $html,
				'box'  => true,
			);
		}
		$store    = self::searches_products();
		$products = Plugin::products();
		$marked   = false;
		$filled   = false;
		$box      = false;
		$edits    = array();
		foreach ( $forms as $form ) {
			if ( null === $form['search'] ) {
				continue;
			}
			if ( $site && ( $form['marked'] || ! self::searches_site( $form ) ) ) {
				continue;
			}
			$box = true;
			if ( ! $form['clean'] ) {
				continue;
			}
			$start = $form['open'][0] + $form['open'][1];
			$open  = substr( $html, $form['open'][0], $form['open'][1] );
			$inner = substr( $html, $start, $form['close'][0] - $start );
			$at    = $form['search'][2];
			if ( $form['for_shop'] && ! $products ) {
				// A product search form (WooCommerce's Product Search block is a core search with post_type=product, and
				// themes have their own): the free edition searches no products, so it leaves the form to WordPress.
				// On a page not found its box still gets the words (no suggestions: WordPress answers Enter), unless
				// another plugin owns it or the take-over filter keeps it as printed.
				if ( '' !== $value && ! $filled && self::is_free( $open, $inner, $form ) ) {
					$filled                = true;
					$edits[ $at ]['value'] = $value;
					if ( $site ) {
						break;
					}
				}
				continue;
			}
			if ( ( ! $form['marked'] && ! self::is_free( $open, $inner, $form ) ) || ( ! $mark && '' === $placeholder ) ) {
				continue;
			}
			// The input's role and ARIA attributes are the script's: without it the box says
			// nothing of a combobox. The server sets only the placeholder, and on a page not found the value.
			$fill   = $mark && ! $filled && '' !== $value;
			$filled = $filled || $fill;
			if ( '' !== $placeholder ) {
				$edits[ $at ]['placeholder'] = $placeholder;
			}
			if ( $fill ) {
				$edits[ $at ]['value'] = $value;
			}
			if ( $mark ) {
				$edits[ $form['open'][2] ]['data-gorilla-search'] = '';
				// The held block's box (NotFound::holding()) opens only once js/search-404.js shows it.
				if ( $fill && ! NotFound::holding() ) {
					$edits[ $form['open'][2] ]['data-gorilla-search-open'] = '';
				}
				// The block's form is a second search on the page: its own name, the block's title.
				if ( '' !== $label ) {
					$edits[ $form['open'][2] ]['aria-label'] = $label;
				}
				if ( $store && ! $form['post_type'] && ! self::$keep_type ) {
					// Enter opens the product results page (hidden: nothing a person sees changes).
					$edits[ $form['close'][2] ]['#before'] = '<input type="hidden" name="post_type" value="product" />';
				}
				$marked = true;
			}
			if ( $site ) {
				break;
			}
		}
		$out = array() === $edits ? $html : self::apply( $html, $edits );
		if ( $marked && $out !== $html ) {
			self::attach();
		}
		return array(
			'html' => $out,
			'box'  => $box,
		);
	}

	/**
	 * $html with $edits made through the HTML API: per tag (by its ordinal in the walk, which stays right when the
	 * processor makes its queued updates midway, as it does past 1,000), the attributes to set (set_attribute(), which
	 * escapes the value) and '#before', markup to add before it. The markup unchanged when it cannot be walked again.
	 *
	 * @param string                          $html  Markup.
	 * @param array<int,array<string,string>> $edits The changes.
	 * @return string
	 */
	private static function apply( $html, array $edits ) {
		$p = self::processor( $html );
		if ( null === $p ) {
			return $html;
		}
		$ok = self::walk(
			$p,
			function ( $p, $tag, $closer, $row, $n ) use ( $edits ) {
				if ( ! isset( $edits[ $n ] ) ) {
					return;
				}
				foreach ( $edits[ $n ] as $name => $value ) {
					if ( '#before' === $name ) {
						$p->gs_insert_before( $value );
					} else {
						$p->set_attribute( $name, $value );
					}
				}
			}
		);
		return $ok ? $p->get_updated_html() : $html;
	}

	/**
	 * Whether a form is free for us to take over: not a box another search plugin renders or scripts. The filter
	 * sees the form's own markup, as printed.
	 *
	 * @param string              $open  The form's start tag.
	 * @param string              $inner The form's content.
	 * @param array<string,mixed> $form  The form (read()): its search input's role and aria-autocomplete.
	 * @return bool
	 */
	private static function is_free( $open, $inner, array $form ) {
		// Another script's autocomplete already owns this input.
		// Not autocomplete="off": themes set it on their own search boxes too, which would then never be taken over.
		if ( 'combobox' === strtolower( (string) $form['role'] ) || $form['autocomplete'] ) {
			return false;
		}
		$markup = strtolower( $open . $inner );
		foreach ( self::OTHER_PLUGINS as $marker ) {
			if ( false !== strpos( $markup, $marker ) ) {
				return false;
			}
		}
		return self::take_over( $open . $inner . '</form>' );
	}

	/**
	 * The take-over filter's answer for a form's markup.
	 *
	 * @param string $markup The form's markup, as printed (a page-builder theme's header form: as the theme prints it).
	 * @return bool
	 */
	private static function take_over( $markup ) {
		/**
		 * Whether Gorilla Search takes over this search form (false: the form stays exactly as printed).
		 *
		 * @param bool   $take_over Whether to take it over.
		 * @param string $form      The form's markup.
		 */
		return (bool) apply_filters( 'gorilla_search_take_over_form', true, (string) $markup );
	}

	/**
	 * Whether the active theme is the page-builder theme that prints its search forms itself (Identifiers): its own
	 * folder, or its Name header in another folder; a child theme of it counts, since the parent is the template.
	 *
	 * @return bool
	 */
	public static function builder_theme() {
		if ( ! function_exists( 'get_template' ) || ! function_exists( 'wp_get_theme' ) ) {
			return false;
		}
		$template = (string) get_template();
		return Identifiers::BUILDER_THEME === $template || Identifiers::BUILDER_THEME === wp_get_theme( $template )->get( 'Name' );
	}

	/**
	 * The page-builder theme's header search form (its action inside the form, before the form's end tag): it has no
	 * filter, so the server cannot mark it. While there is something to suggest, the visual builder is closed and the
	 * take-over filter agrees (it sees the form as the theme prints it), one hidden field is printed, disabled so it
	 * sends nothing until js/search-theme.js takes the form over after its own checks (GET, this site, no other
	 * script's box): on a store it is the post type field (post_type=product, as edit() adds to the other boxes),
	 * otherwise a field without a name. It carries the Advanced placeholder when one is set, and
	 * data-gorilla-search-with-products while this edition and plan search products: without it the script leaves a
	 * product search form (an input post_type=product) to WordPress, as edit() does. Then js/search-theme.js and the
	 * script are queued. Nothing while another search plugin's integration replaces this form (builder_replaced()).
	 */
	public static function builder_header() {
		if ( self::builder_editing() || self::builder_replaced() || ! self::suggests() || ! self::take_over( sprintf( Identifiers::BUILDER_HEADER_FORM, esc_url( home_url( '/' ) ) ) ) ) {
			return;
		}
		$placeholder = (string) Settings::get( 'placeholder' );
		echo '<input type="hidden" disabled data-gorilla-search-theme=""'
			. ( self::searches_products() ? ' name="post_type" value="product"' : '' )
			. ( self::$products ? ' data-gorilla-search-with-products=""' : '' )
			. ( '' !== $placeholder ? ' data-gorilla-search-placeholder="' . esc_attr( $placeholder ) . '"' : '' )
			. ' />';
		// Before js/search.js in the page, so the form is marked when that script looks for forms.
		wp_enqueue_script(
			self::THEME_HANDLE,
			GORILLA_SEARCH_URL . 'js/search-theme.js',
			array(),
			GORILLA_SEARCH_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		self::attach();
	}

	/**
	 * The page-builder theme's module markup (its version 4 module filter): the Search module's form taken over as
	 * every other form (builder_form()); every other module's markup unchanged.
	 *
	 * @param mixed $output The module's markup.
	 * @param mixed $slug   The module's slug.
	 * @return mixed
	 */
	public static function builder_module( $output, $slug = '' ) {
		return Identifiers::BUILDER_MODULE === $slug ? self::builder_form( $output ) : $output;
	}

	/**
	 * The page-builder theme's Search module (version 4's module, version 5's block): marked by filter_form() under
	 * its checks. On a store its form gets post_type=product like the other boxes, so the theme's own narrowing field,
	 * with which the theme would replace that post type by posts and pages, is disabled in the marked form; the
	 * module's other fields stay. A module its author narrowed (builder_narrowed(): posts, pages or categories
	 * excluded) keeps what it searches: marked for the suggestions, no product post type, its narrowing field on.
	 * Nothing while the visual builder is open.
	 *
	 * @param mixed $html The module's markup.
	 * @return mixed
	 */
	public static function builder_form( $html ) {
		if ( self::builder_editing() ) {
			return $html;
		}
		$narrowed        = is_string( $html ) && self::builder_narrowed( $html );
		self::$keep_type = $narrowed;
		try {
			$out = self::filter_form( $html );
		} finally {
			self::$keep_type = false;
		}
		if ( $narrowed || ! is_string( $out ) || $out === $html || ! self::searches_products() || false === strpos( $out, Identifiers::BUILDER_NARROWING_FIELD ) ) {
			return $out;
		}
		$p    = new \WP_HTML_Tag_Processor( $out );
		$form = false;
		while ( $p->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $p->get_tag();
			if ( 'FORM' === $tag ) {
				$form = ! $p->is_tag_closer() && null !== $p->get_attribute( 'data-gorilla-search' );
			} elseif ( $form && 'INPUT' === $tag && Identifiers::BUILDER_NARROWING_FIELD === $p->get_attribute( 'name' ) ) {
				$p->set_attribute( 'disabled', true );
			}
		}
		return $p->get_updated_html();
	}

	/**
	 * Whether the Search module in $html was narrowed by its author: it holds the theme's narrowing field but not both
	 * include fields (posts or pages excluded), or a non-empty excluded categories field.
	 *
	 * @param string $html The module's markup.
	 * @return bool
	 */
	private static function builder_narrowed( $html ) {
		if ( false === strpos( $html, Identifiers::BUILDER_NARROWING_FIELD ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return false;
		}
		$p     = new \WP_HTML_Tag_Processor( $html );
		$names = array();
		while ( $p->next_tag( array( 'tag_name' => 'input' ) ) ) {
			$name = $p->get_attribute( 'name' );
			if ( is_string( $name ) ) {
				$value          = $p->get_attribute( 'value' );
				$names[ $name ] = is_string( $value ) ? $value : '';
			}
		}
		if ( ! isset( $names[ Identifiers::BUILDER_NARROWING_FIELD ] ) ) {
			return false;
		}
		foreach ( Identifiers::BUILDER_INCLUDE_FIELDS as $field ) {
			if ( ! isset( $names[ $field ] ) ) {
				return true;
			}
		}
		return isset( $names[ Identifiers::BUILDER_EXCLUDED_FIELD ] ) && '' !== trim( $names[ Identifiers::BUILDER_EXCLUDED_FIELD ] );
	}

	/**
	 * Whether another search plugin's own integration for this theme replaces its header search form on window load
	 * (that plugin loaded and its setting on): the header form then gets no field and no js/search-theme.js.
	 *
	 * @return bool
	 */
	private static function builder_replaced() {
		if ( ! defined( Identifiers::BUILDER_REPLACER_CONSTANT ) ) {
			return false;
		}
		$settings = get_option( Identifiers::BUILDER_REPLACER_OPTION );
		return is_array( $settings ) && isset( $settings[ Identifiers::BUILDER_REPLACER_KEY ] ) && 'on' === $settings[ Identifiers::BUILDER_REPLACER_KEY ];
	}

	/**
	 * Whether the page-builder theme's visual builder is open on this page (its forms are then left alone).
	 *
	 * @return bool
	 */
	private static function builder_editing() {
		return self::says_yes( Identifiers::BUILDER_EDITING_FUNCTION );
	}

	/**
	 * Enqueues the script and its config, once per page.
	 */
	private static function attach() {
		if ( self::$attached || ! self::active() ) {
			return;
		}
		// Words the script would fill otherwise than PHP (two unnumbered %s, a width, a %%) give the English text.
		$config = Placeholders::for_script(
			static function () {
				return self::config();
			}
		);
		$json   = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return;
		}
		self::$attached = true;
		$deps           = array();
		if ( isset( $config['grouped'] ) ) {
			// The grouped dropdown's script, printed before js/search.js, only while it is switched on.
			wp_register_script(
				self::GROUPED_HANDLE,
				GORILLA_SEARCH_URL . 'js/search-grouped.js',
				array(),
				GORILLA_SEARCH_VERSION,
				array(
					'strategy'  => 'defer',
					'in_footer' => true,
				)
			);
			$deps[] = self::GROUPED_HANDLE;
		}
		if ( NotFound::holds() ) {
			// A page not found on a classic theme: the held block is placed (or removed) before the boxes open.
			wp_register_script(
				self::NOT_FOUND_HANDLE,
				GORILLA_SEARCH_URL . 'js/search-404.js',
				array(),
				GORILLA_SEARCH_VERSION,
				array(
					'strategy'  => 'defer',
					'in_footer' => true,
				)
			);
			$deps[] = self::NOT_FOUND_HANDLE;
		}
		wp_enqueue_script(
			self::HANDLE,
			GORILLA_SEARCH_URL . 'js/search.js',
			$deps,
			GORILLA_SEARCH_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_enqueue_style( self::HANDLE, GORILLA_SEARCH_URL . 'css/search.css', array(), GORILLA_SEARCH_VERSION );
		// JSON_HEX_TAG: no value (a currency symbol, a placeholder) can close the script tag.
		wp_add_inline_script( self::HANDLE, 'window.gorillaSearchConfig = ' . $json . ';', 'before' );
		$note = self::grouped_note( $config );
		if ( '' !== $note && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// For developers only: the grouped dropdown is switched on but cannot apply here (no visible change).
			wp_add_inline_script( self::HANDLE, 'console.info(' . wp_json_encode( $note ) . ');', 'before' );
		}
		if ( did_action( 'wp_print_footer_scripts' ) ) {
			// A box printed after the footer's scripts (a theme's search modal in wp_footer):
			// what was enqueued would never reach the page, so it is printed after the box, still in wp_footer.
			if ( doing_action( 'wp_footer' ) ) {
				add_action( 'wp_footer', array( __CLASS__, 'print_late' ), PHP_INT_MAX );
			} else {
				add_action( 'shutdown', array( __CLASS__, 'print_late' ), 0 );
			}
		}
	}

	/**
	 * Prints the stylesheet, the config and the script of a box marked after WordPress printed the footer's scripts
	 * (once: WordPress prints a handle only once a page).
	 */
	public static function print_late() {
		wp_print_styles( array( self::HANDLE ) );
		wp_print_scripts( array( self::HANDLE ) );
	}

	/**
	 * What the script needs: the search server, one scoped key per collection searched (never another key), the
	 * collections by alias, the fields each search returns, what the dropdown shows, the store's home (links are
	 * followed only on its host), the hosts images may come from, the store's price format (the symbol decoded from
	 * WooCommerce's entity) and the words it shows.
	 *
	 * @return array
	 */
	private static function config() {
		// Prices reach the browser ($prices) only when the dropdown shows them and the shop shows them as the index
		// holds them: otherwise the key returns none, so a key copied from the page reads no price either.
		$settings = Settings::get();
		$rules    = ScopedKey::embedded_for( $settings );
		$excerpt  = $settings['suggest_excerpt'] ? ',excerpt' : '';
		$prices   = self::searches_products() && $settings['suggest_price'] && self::prices_as_indexed();
		$config   = array(
			'url'         => self::$front['url'],
			'home'        => home_url( '/' ),
			'collections' => array(),
			'show'        => array(
				'price'   => (bool) $settings['suggest_price'],
				'image'   => (bool) $settings['suggest_image'],
				'excerpt' => (bool) $settings['suggest_excerpt'],
			),
			'imageHosts'  => self::image_hosts(),
			// The hosts whose image addresses may carry a query (image services sizing by it).
			'imageQuery'  => self::image_query_hosts(),
			'text'        => self::text(),
		);
		if ( $settings['suggest_time'] ) {
			// "Show how fast search answered": the scripts' timing line, and its words; nothing of it while off.
			$config['show']['time'] = true;
			$config['text']         = array_merge( $config['text'], self::time_text() );
		}
		if ( $settings['credit_link'] ) {
			// Only when switched on (off by default): the script prints it under the suggestions.
			// The plain address, not sponsored.
			$credit = array(
				'url'       => self::CREDIT_URL,
				'sponsored' => false,
			);
			$config['credit'] = array(
				'url'       => $credit['url'],
				'sponsored' => (bool) $credit['sponsored'],
				/* translators: %s: the plugin's name, Gorilla Search Pro (never translated), which the script shows in bold. Keep exactly one %s. */
				'text'      => __( 'Powered by %s', 'gorilla-search' ),
				'name'      => self::credit_name(),
				'note'      => __( '(opens in a new tab)', 'gorilla-search' ),
			);
		}
		// Each key embeds its own collection's fields: Typesense refuses a content search whose query_by names the
		// products' fields.
		$capped = false;
		if ( self::searches_products() ) {
			/**
			 * The products collection's search rules for a scoped key (the browser's: $browser true).
			 *
			 * @param array  $rules   Rules.
			 * @param string $prefix  The store's prefix.
			 * @param bool   $browser For the browser's key.
			 */
			$product_rules                     = apply_filters( 'gorilla_search_products_rules', array(), self::$front['prefix'], true );
			$config['collections']['products'] = array(
				'name'   => self::$front['prefix'] . 'products',
				'key'    => self::key( $rules, (array) $product_rules, 'products', $prices ? array() : self::PRICE_FIELDS ),
				'fields' => ( $prices ? self::PRODUCT_FIELDS : implode( ',', array_diff( explode( ',', self::PRODUCT_FIELDS ), self::PRICE_FIELDS ) ) ) . $excerpt,
			);
			/**
			 * Whether the browser's key searches only the most used of more attribute fields than it can name.
			 *
			 * @param bool   $capped Whether it is capped.
			 * @param string $prefix The store's prefix.
			 */
			$capped = true === apply_filters( 'gorilla_search_products_capped', false, self::$front['prefix'] );
			if ( $capped ) {
				// The key searches the 40 most used attribute fields of more: "no products" could be untrue.
				/* translators: %s: what the shopper typed. */
				$config['text']['none'] = __( 'No suggestions for "%s"', 'gorilla-search' );
			}
		}
		$types = array();
		foreach ( array_diff( (array) $settings['post_types'], array( 'product' ) ) as $type ) {
			$types[] = '`' . sanitize_key( $type ) . '`';
		}
		// While a plugin that hides posts from search is active, the browser gets no content key at all:
		// suggestions could not follow its hiding.
		if ( array() !== $types && '' === Search::content_hidden_by( false ) ) {
			// Only the chosen post types, and the excerpt returned only when the dropdown shows it. The key searches
			// the text of posts only while that search is switched on (Search::content_rules()); the text
			// itself is never returned.
			$content                          = $rules;
			$content['filter_by']             = $rules['filter_by'] . ' && post_type:=[' . implode( ',', $types ) . ']';
			$config['collections']['content'] = array(
				'name'   => self::$front['prefix'] . 'content',
				'key'    => self::key( $content, Search::content_rules(), 'content', $settings['suggest_excerpt'] ? array() : array( 'excerpt' ) ),
				'fields' => self::CONTENT_FIELDS . $excerpt,
			);
			if ( Search::past_cap() ) {
				// The index holds a plan's newest items only and older ones lie past its cap: "nothing found" could be
				// untrue, as on a capped products key.
				$capped = true;
				/* translators: %s: what the shopper typed. */
				$config['text']['none'] = __( 'No suggestions for "%s"', 'gorilla-search' );
			}
		}
		if ( isset( $config['collections']['products'] ) && $prices ) {
			$config['price'] = array(
				'symbol'   => html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'position' => (string) get_option( 'woocommerce_currency_pos', 'left' ),
				'decimals' => (int) wc_get_price_decimals(),
				// WooCommerce keeps the separators as typed, often an entity (&nbsp;): decoded for the script's text.
				'decimal'  => self::decoded( wc_get_price_decimal_separator() ),
				'thousand' => self::decoded( wc_get_price_thousand_separator() ),
				// WooCommerce's own filter: "10.00" shown as "10".
				'trim'     => (bool) apply_filters( 'woocommerce_price_trim_zeros', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
			) + self::price_words();
		}
		if ( isset( $config['collections']['products'] ) && $settings['suggest_image'] && function_exists( 'wc_placeholder_img_src' ) ) {
			// WooCommerce's placeholder for a product without an image.
			$config['placeholder'] = sanitize_url( (string) wc_placeholder_img_src( 'woocommerce_thumbnail' ) );
		}
		if ( self::grouped() && isset( $config['collections']['content'] ) ) {
			// Only with the switch on: without it the config holds nothing of the grouped dropdown.
			$grouped = self::grouped_config( $rules, $settings, $config['collections'], $capped );
			if ( array() !== $grouped ) {
				$config['grouped'] = $grouped;
			}
		}
		if ( self::builder_theme() ) {
			// The page-builder theme's header form is taken over in the browser, with the same marks as is_free().
			$config['others'] = self::OTHER_PLUGINS;
		}
		return $config;
	}

	/*
	 * The grouped dropdown (the website's request for grouped suggestions). Behind the Settings switch "Group
	 * suggestions by type" (off for a site that updates, on for a new install; the constant GROUPED_SWITCH wins when it
	 * is true or false): while it is off, nothing below runs. Both editions: the free edition groups posts, pages and
	 * the site's own types, Pro adds products. One multi_search a keystroke holds two searches at most, as the flat dropdown's: the products search
	 * exactly as the flat dropdown makes it (its key, its fields, its six), and one search of the content collection
	 * whose key embeds the grouping: the store's rules, the chosen post types (and topics once the index holds them)
	 * added to the embedded filter, grouped by post type (GROUPED_BY), the largest group's size a group, as many groups
	 * a page as there are post types, and every other cost limit of LIMITS with its two searches a request. That
	 * grouping is the one deliberate exception to LIMITS' group_by '': embedded, so a request cannot change it
	 * (measured on Typesense 30.2: the embedded grouping, hits a group and groups a page beat a request's). Each
	 * group's own size (GROUPED_LIMITS) is applied in the drawing.
	 *
	 * Developers: with the switch on and no content search to group (a store that searches only products, a plugin
	 * that hides posts from search, so the page has no content key, or only post types the site no longer has), the
	 * flat dropdown stays; with WP_DEBUG on the
	 * page says why in the browser's console (attach()).
	 */

	/** The field the content search groups by: one group a post type. */
	const GROUPED_BY = 'post_type';

	/**
	 * Whether the grouped dropdown is switched on: the wp-config.php constant GORILLA_SEARCH_GROUPED when it is true or
	 * false, otherwise the Settings switch "Group the drop-down by type" (suggest_grouped).
	 *
	 * @return bool
	 */
	public static function grouped() {
		$fixed = self::grouped_constant();
		return null !== $fixed ? $fixed : (bool) Settings::get( 'suggest_grouped' );
	}

	/**
	 * The wp-config.php constant GORILLA_SEARCH_GROUPED when it decides (true or false), null when the Settings switch
	 * does (not defined, or any other value). The Settings tab then shows the switch in its state, disabled.
	 *
	 * @return bool|null
	 */
	public static function grouped_constant() {
		if ( ! defined( self::GROUPED_SWITCH ) ) {
			return null;
		}
		$value = constant( self::GROUPED_SWITCH );
		return is_bool( $value ) ? $value : null;
	}

	/**
	 * Why the grouped dropdown does not apply although it is switched on ('' when it applies or is off), for
	 * developers only (attach() prints it to the console with WP_DEBUG on).
	 *
	 * @param array $config config().
	 * @return string
	 */
	private static function grouped_note( array $config ) {
		if ( ! self::grouped() || isset( $config['grouped'] ) ) {
			return '';
		}
		$on = null !== self::grouped_constant() ? 'GORILLA_SEARCH_GROUPED is on' : 'the setting Group the drop-down by type is on';
		return 'Gorilla Search: ' . $on . ', but this page has no search of posts or pages to group (no post type besides products is searched, a plugin hides posts from search, or the chosen post types are no longer registered), so the suggestions are the flat list.';
	}

	/**
	 * The grouped dropdown's part of the config: the searches of the one request (products as the flat dropdown's,
	 * then the content search grouped by post type), the groups in the order they are drawn (each with its search,
	 * its post types and its size), the site's language and time zone for dates, its words; empty when there is no
	 * post type to group.
	 *
	 * @param array $rules       ScopedKey::embedded_for().
	 * @param array $settings    Settings::get().
	 * @param array $collections The flat dropdown's collections (name, key, fields), already made.
	 * @param bool  $capped      Whether "nothing found" could be untrue: the products key searches only the most used
	 *                           of more attribute fields, or the content index lies past a plan's items cap.
	 * @return array
	 */
	private static function grouped_config( array $rules, array $settings, array $collections, $capped ) {
		$excerpt = (bool) $settings['suggest_excerpt'];
		$schema  = self::content_schema_fields();
		$wanted  = self::GROUPED_CONTENT_FIELDS;
		$content = self::grouped_content_groups( (array) $settings['post_types'] );
		if ( self::indexes_topics( $schema ) ) {
			$wanted    = array_merge( $wanted, self::GROUPED_TOPIC_FIELDS );
			$content[] = array(
				'group' => 'topic',
				'label' => __( 'Topics', 'gorilla-search' ),
				'types' => array( self::TOPIC_TYPE ),
				'limit' => self::GROUPED_LIMITS['topic'],
			);
		}
		if ( array() === $content ) {
			return array();
		}
		if ( $excerpt ) {
			$wanted[] = 'excerpt';
		}
		$searches = array();
		$groups   = array();
		if ( isset( $collections['products'] ) ) {
			// The flat dropdown's products search as it is: the same key, so nothing about products changes.
			$searches[] = array(
				'collection' => $collections['products']['name'],
				'key'        => $collections['products']['key'],
				'fields'     => $collections['products']['fields'],
				'limit'      => self::PER_PAGE['products'],
			);
			$groups[]   = array(
				'group'  => 'products',
				'label'  => __( 'Products', 'gorilla-search' ),
				'search' => 0,
				'types'  => array(),
				'limit'  => self::GROUPED_LIMITS['products'],
			);
		}
		$types  = array();
		$limits = array();
		foreach ( $content as $group ) {
			$types    = array_merge( $types, $group['types'] );
			$limits[] = (int) $group['limit'];
		}
		$quoted = array();
		foreach ( $types as $type ) {
			$quoted[] = '`' . $type . '`';
		}
		// The content key's filter (listed, in stock), narrowed to the grouped post types; highlights only of
		// what the key returns: the excerpt's matched words only when the excerpt itself comes back.
		$base                     = $rules;
		$base['filter_by']        = $rules['filter_by'] . ' && post_type:=[' . implode( ',', $quoted ) . ']';
		$base['highlight_fields'] = $excerpt ? 'title,excerpt' : 'title';
		$over                     = array(
			'group_by'    => self::GROUPED_BY,
			'group_limit' => max( $limits ),
			'per_page'    => count( $types ),
		);
		$index                    = count( $searches );
		$searches[]               = array(
			'collection' => $collections['content']['name'],
			'key'        => self::key( $base, Search::content_rules(), 'content', $excerpt ? array() : array( 'excerpt' ), $over ),
			'fields'     => implode( ',', array_values( array_unique( array_intersect( $wanted, $schema ) ) ) ),
			'limit'      => count( $types ),
		);
		foreach ( $content as $group ) {
			$groups[] = array(
				'group'  => $group['group'],
				'label'  => $group['label'],
				'search' => $index,
				'types'  => $group['types'],
				'limit'  => (int) $group['limit'],
			);
		}
		return array(
			'searches' => $searches,
			'groups'   => $groups,
			// The post type of a topic's document: its group is drawn as topics.
			'topic'    => self::TOPIC_TYPE,
			// The site's language (not a signed-in visitor's own) and time zone, for a post's date.
			'locale'   => str_replace( '_', '-', (string) get_locale() ),
			'timeZone' => (string) wp_timezone_string(),
			'text'     => self::grouped_text( $capped ),
		);
	}

	/**
	 * The groups of posts and pages: one a chosen post type, in the Search tab's order, at most
	 * GROUPED_CONTENT_GROUPS; the types past the last share it, named "More results", up to GROUPED_TYPES_MOST types in
	 * all. Products are not among them,
	 * nor a post type the site no longer has (its plugin switched off: no name to show for it).
	 *
	 * @param string[] $chosen The Search tab's post types.
	 * @return array<int,array{group:string,label:string,types:string[],limit:int}>
	 */
	private static function grouped_content_groups( array $chosen ) {
		$types  = array();
		$labels = array();
		foreach ( $chosen as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' === $type || 'product' === $type || self::TOPIC_TYPE === $type || in_array( $type, $types, true ) ) {
				continue;
			}
			$label = self::grouped_type_label( $type );
			if ( '' !== $label ) {
				$types[]  = $type;
				$labels[] = $label;
			}
		}
		// The first GROUPED_TYPES_MOST only: the rest are found on the results page.
		$types  = array_slice( $types, 0, self::GROUPED_TYPES_MOST );
		$labels = array_slice( $labels, 0, self::GROUPED_TYPES_MOST );
		$groups = array();
		$own    = count( $types ) > self::GROUPED_CONTENT_GROUPS ? self::GROUPED_CONTENT_GROUPS - 1 : count( $types );
		for ( $i = 0; $i < $own; $i++ ) {
			$groups[] = array(
				'group' => $types[ $i ],
				'label' => $labels[ $i ],
				'types' => array( $types[ $i ] ),
				'limit' => isset( self::GROUPED_LIMITS[ $types[ $i ] ] ) ? self::GROUPED_LIMITS[ $types[ $i ] ] : self::GROUPED_LIMIT_OTHER,
			);
		}
		if ( count( $types ) > $own ) {
			// The fourth group and every type past it share one group.
			$groups[] = array(
				'group' => 'more',
				'label' => __( 'More results', 'gorilla-search' ),
				'types' => array_slice( $types, $own ),
				'limit' => self::GROUPED_LIMIT_OTHER,
			);
		}
		return $groups;
	}

	/**
	 * A group's heading: the dropdown's own words for posts and pages, the post type's plural name otherwise (as the
	 * site names it, plain text); '' for a post type the site does not have or that has no name.
	 *
	 * @param string $type A post type.
	 * @return string
	 */
	private static function grouped_type_label( $type ) {
		if ( 'post' === $type ) {
			return __( 'Blog posts', 'gorilla-search' );
		}
		if ( 'page' === $type ) {
			return __( 'Pages', 'gorilla-search' );
		}
		$object = get_post_type_object( $type );
		$name   = $object && isset( $object->labels->name ) ? wp_strip_all_tags( (string) $object->labels->name ) : '';
		return trim( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The fields the content collection's schema has (Index\Content::schema(), the code's, no request): the grouped
	 * dropdown asks only for these, so a field the index does not hold yet is left out, never an error.
	 *
	 * @return string[]
	 */
	private static function content_schema_fields() {
		$names = array( 'id' );
		foreach ( ( new Content() )->schema() as $field ) {
			if ( isset( $field['name'] ) ) {
				$names[] = (string) $field['name'];
			}
		}
		return $names;
	}

	/**
	 * Whether the content index holds topics (categories as their own documents): its schema has their post count.
	 * Until it does, no topic search is made.
	 *
	 * @param string[] $schema content_schema_fields().
	 * @return bool
	 */
	private static function indexes_topics( array $schema ) {
		return in_array( 'count', $schema, true );
	}

	/**
	 * The grouped dropdown's words, in one place, so they change together.
	 *
	 * @param bool $capped Whether the products key searches only the most used of more attribute fields, or the
	 *                     content index lies past a plan's items cap: then "nothing found" could be untrue, and the
	 *                     words say there are no suggestions.
	 * @return array
	 */
	private static function grouped_text( $capped ) {
		return array(
			// The groups hold posts and pages beside products: the words say results. The link's number is what its page lists.
			/* translators: %s: how many the results page lists, as a number. */
			'seeAll'  => __( 'See all results (%s)', 'gorilla-search' ),
			/* translators: %s: how many were found in every group together, as a number. */
			'found'   => __( 'Results found: %s', 'gorilla-search' ),
			/* translators: %s: what the visitor typed. */
			'none'    => $capped ? __( 'No suggestions for "%s"', 'gorilla-search' ) : __( 'Nothing found for "%s"', 'gorilla-search' ),
			// Under the groups when one of the two searches failed and the other answered.
			'failed'  => __( 'Some results could not be loaded.', 'gorilla-search' ),
			/* translators: %s: the word the search corrected the typed word to, shown in bold. */
			'showing' => __( 'Showing results for %s', 'gorilla-search' ),
			/* translators: %s: what the visitor typed. */
			'typed'   => __( 'You typed "%s"', 'gorilla-search' ),
			'hint'    => __( 'Check the spelling or try fewer words.', 'gorilla-search' ),
			/* translators: 1: how many were found in a group, as a number, 2: the group's name, such as Pages. */
			'group'   => __( '%1$s in %2$s', 'gorilla-search' ),
			/* translators: %s: how many published posts a topic has, as a number. */
			'posts'   => __( 'Posts: %s', 'gorilla-search' ),
			// The key hints at the foot (shown to the eye only): the keys as printed on a keyboard, then what they do.
			'keys'    => array(
				array( "\u{2191} \u{2193}", __( 'Move', 'gorilla-search' ) ),
				array(
					/* translators: the Page Up and Page Down keys as printed on a keyboard, shortened. */
					_x( 'PgUp PgDn', 'keyboard keys', 'gorilla-search' ),
					__( 'Jump between groups', 'gorilla-search' ),
				),
				/* translators: the Enter key as printed on a keyboard. */
				array( _x( 'Enter', 'keyboard key', 'gorilla-search' ), __( 'Open', 'gorilla-search' ) ),
				/* translators: the Escape key as printed on a keyboard, shortened. */
				array( _x( 'Esc', 'keyboard key', 'gorilla-search' ), __( 'Close', 'gorilla-search' ) ),
			),
		);
	}

	/**
	 * WooCommerce's own words around a price, in the store's language: the range's
	 * pattern and what a screen reader hears for a range and a sale, taken from wc_format_price_range() and
	 * wc_format_sale_price() with markers in place of the prices (%1$s, %2$s; %s).
	 *
	 * @return array<string,string>
	 */
	private static function price_words() {
		$words = array(
			'range'   => '%1$s – %2$s',
			/* translators: 1: the lowest price, 2: the highest price. */
			'rangeSr' => __( 'Price range: %1$s through %2$s', 'gorilla-search' ),
			/* translators: %s: the regular price. */
			'was'     => __( 'Original price was: %s.', 'gorilla-search' ),
			/* translators: %s: the sale price. */
			'now'     => __( 'Current price is: %s.', 'gorilla-search' ),
		);
		if ( function_exists( 'wc_format_price_range' ) ) {
			$html = (string) wc_format_price_range( '%1$s', '%2$s' );
			$sr   = preg_match( '#<span class="screen-reader-text">(.*?)</span>#s', $html, $m ) ? $m[1] : '';
			$seen = trim( html_entity_decode( wp_strip_all_tags( '' !== $sr ? str_replace( $m[0], '', $html ) : $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( false !== strpos( $seen, '%1$s' ) && false !== strpos( $seen, '%2$s' ) ) {
				$words['range'] = $seen;
			}
			if ( false !== strpos( $sr, '%1$s' ) ) {
				$words['rangeSr'] = html_entity_decode( wp_strip_all_tags( $sr ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		if ( function_exists( 'wc_format_sale_price' ) && preg_match_all( '#<span class="screen-reader-text">(.*?)</span>#s', (string) wc_format_sale_price( '%s', '%s' ), $m ) && 2 === count( $m[1] ) ) {
			$words['was'] = html_entity_decode( wp_strip_all_tags( $m[1][0] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$words['now'] = html_entity_decode( wp_strip_all_tags( $m[1][1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $words;
	}

	/**
	 * A browser key: the store's rules, the collection's searched fields and typo rules, the cost limits, the
	 * collection's page size and its order of equal matches (SORT_BY), with more fields excluded when given.
	 *
	 * @param array    $rules      ScopedKey::embedded_for() (its filter_by possibly narrowed).
	 * @param array    $collection The collection's rules (query_by, weights, typo rules).
	 * @param string   $name       products or content.
	 * @param string[] $exclude    Fields the key never returns besides the internal ones.
	 * @param array    $over       The grouped dropdown's content search: its grouping (group_by, group_limit) and its
	 *                             groups a page (per_page); nothing else is taken, so limit_multi_searches stays 2.
	 * @return string
	 */
	private static function key( array $rules, array $collection, $name, array $exclude, array $over = array() ) {
		// The collection's rules are only what Search::rules() makes, scalars only; the store's rules and the limits
		// come last, so no collection rule loosens the filter, the excluded fields or a limit.
		$collection = array_filter( array_intersect_key( $collection, Search::rules( array() ) ), 'is_scalar' );
		$over       = array_intersect_key( $over, array_flip( array( 'group_by', 'group_limit', 'per_page' ) ) );
		foreach ( $over as $param => $value ) {
			$over[ $param ] = 'group_by' === $param ? sanitize_key( (string) $value ) : max( 1, (int) $value );
		}
		$embedded = array_merge(
			$collection,
			$rules,
			self::LIMITS,
			array(
				'per_page' => self::PER_PAGE[ $name ],
				'sort_by'  => self::SORT_BY[ $name ],
			),
			$over
		);
		if ( array() !== $exclude ) {
			$embedded['exclude_fields'] = $rules['exclude_fields'] . ',' . implode( ',', $exclude );
		}
		return ScopedKey::make( self::$front['search_key'], $embedded );
	}

	/**
	 * Whether the shop shows prices as the index holds them: taxes off, or prices displayed as they are
	 * entered (WooCommerce's woocommerce_tax_display_shop matching woocommerce_prices_include_tax), and no known
	 * currency switcher or B2B price plugin active. Otherwise the suggestions show no price.
	 *
	 * @return bool
	 */
	private static function prices_as_indexed() {
		if ( ! function_exists( 'get_woocommerce_currency_symbol' ) || ! function_exists( 'wc_get_price_decimals' ) ) {
			return false;
		}
		$as_indexed = true;
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) {
			$entered    = function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() ? 'incl' : 'excl';
			$as_indexed = get_option( 'woocommerce_tax_display_shop', 'excl' ) === $entered;
		}
		if ( array() !== array_filter( self::PRICE_PLUGINS, array( __CLASS__, 'is_loaded' ) ) ) {
			$as_indexed = false;
		}
		if ( self::says_yes( Identifiers::CURRENCIES_FUNCTION ) ) {
			$as_indexed = false;
		}
		if ( count( (array) get_option( Identifiers::CURRENCIES_OPTION, array() ) ) > 1 ) {
			// A second currency is enabled.
			$as_indexed = false;
		}
		/**
		 * Whether the suggestions show prices as the index holds them (false: no price in the suggestions).
		 *
		 * @param bool $as_indexed Whether the shop shows prices as the index holds them.
		 */
		return (bool) apply_filters( 'gorilla_search_suggest_prices', $as_indexed );
	}

	/**
	 * Whether a plugin's function exists and answers true.
	 *
	 * @param string $name The function's name (Identifiers).
	 * @return bool
	 */
	private static function says_yes( $name ) {
		return function_exists( $name ) && (bool) call_user_func( $name );
	}

	/**
	 * Whether a plugin's class or constant is defined (no autoloading).
	 *
	 * @param string $name Class or constant name.
	 * @return bool
	 */
	private static function is_loaded( $name ) {
		return defined( $name ) || class_exists( $name, false );
	}

	/**
	 * The hosts a suggestion's image may come from: the store's, its uploads', its attachments' (read at the key's
	 * refresh) and the filter's.
	 *
	 * @return string[]
	 */
	private static function image_hosts() {
		$kept  = explode( ' ', (string) get_option( self::MEDIA_HOST, '' ) );
		$hosts = self::own_hosts();
		// The thumbnails' host, kept second.
		$hosts[] = isset( $kept[1] ) ? $kept[1] : '';
		// An image service's host whose addresses may carry a query is a host images come from, too.
		$hosts = array_merge( $hosts, self::image_query_hosts() );
		/**
		 * The hosts the suggestions show images from (by default the store's, its uploads', the one its
		 * attachments are served from (a CDN or offloaded media), the thumbnails', and the hosts of
		 * gorilla_search_image_query_hosts).
		 *
		 * @param string[] $hosts Host names.
		 */
		$hosts = (array) apply_filters( 'gorilla_search_image_hosts', $hosts );
		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) ) );
	}

	/**
	 * The hosts the site's own images come from: the store's, its uploads' and its attachments' (the first host kept
	 * at the key's refresh). One list for image_hosts() and image_query_hosts(), so a host WordPress answers is never
	 * given a query.
	 *
	 * @return string[]
	 */
	private static function own_hosts() {
		$kept  = explode( ' ', (string) get_option( self::MEDIA_HOST, '' ) );
		$hosts = array( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ), (string) $kept[0] );
		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();
			$hosts[] = (string) wp_parse_url( isset( $uploads['baseurl'] ) ? (string) $uploads['baseurl'] : '', PHP_URL_HOST );
		}
		return $hosts;
	}

	/**
	 * The hosts whose suggestion images may carry a query string: only those the site names with the
	 * filter (an image service that sizes images through the address). None by default: whether a host forwards a
	 * request to WordPress (a pull CDN does) cannot be told from here, and a planted address with a query would then
	 * reach the store's pages from every shopper's browser.
	 *
	 * @return string[]
	 */
	private static function image_query_hosts() {
		/**
		 * The hosts whose suggestion images may carry a query string: an image service that sizes images through the
		 * address. Never a host that forwards requests to WordPress (your domain, its www name, a pull CDN of it).
		 *
		 * @param string[] $hosts Host names (none by default).
		 */
		$hosts = (array) apply_filters( 'gorilla_search_image_query_hosts', array() );
		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) ) );
	}

	/**
	 * A separator as text: HTML entities (&nbsp;, &#44;) decoded, as the script puts it in with textContent.
	 *
	 * @param mixed $value The separator as stored.
	 * @return string
	 */
	private static function decoded( $value ) {
		return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * The words the dropdown shows.
	 *
	 * @return array<string,string>
	 */
	private static function text() {
		global $wp_locale;
		$store = self::searches_products();
		// A shop whose plain searches are WordPress's (the free edition on a shop) suggests pages and posts only, while the
		// results page also lists products: its words never say nothing was found.
		$shop = ! $store && Search::shop_without_products();
		// Wording without a noun that depends on the number, words chosen by what is searched (a site that
		// searches posts and pages never reads "products").
		$text = array(
			'content'    => __( 'Pages and posts', 'gorilla-search' ),
			/* translators: %s: how many were found, as a number. */
			'seeAll'     => $store ? __( 'See all products (%s)', 'gorilla-search' ) : __( 'See all results (%s)', 'gorilla-search' ),
			// Shown and announced while the search server's answer is late.
			'loading'    => __( 'Searching...', 'gorilla-search' ),
			/* translators: %s: how many were found, as a number. */
			'found'      => $store ? __( 'Products found: %s', 'gorilla-search' ) : ( $shop ? __( 'Pages and posts found: %s', 'gorilla-search' ) : __( 'Results found: %s', 'gorilla-search' ) ),
			/* translators: %s: what the shopper typed. */
			'none'       => $store ? __( 'No products found for "%s"', 'gorilla-search' ) : ( $shop ? __( 'No pages or posts found for "%s"', 'gorilla-search' ) : __( 'Nothing found for "%s"', 'gorilla-search' ) ),
			/* translators: %s: what the shopper typed. */
			'searchAll'  => $store || $shop ? __( 'Search the shop for "%s"', 'gorilla-search' ) : __( 'Search the site for "%s"', 'gorilla-search' ),
			'outOfStock' => __( 'Out of stock', 'gorilla-search' ),
			'list'       => __( 'Search suggestions', 'gorilla-search' ),
			// The count in the site's number format.
			'thousand'   => self::decoded( $store && function_exists( 'wc_get_price_thousand_separator' ) ? wc_get_price_thousand_separator() : ( isset( $wp_locale->number_format['thousands_sep'] ) ? $wp_locale->number_format['thousands_sep'] : ',' ) ),
		);
		if ( $store ) {
			$text['products'] = __( 'Products', 'gorilla-search' );
		}
		if ( $store || $shop ) {
			// No product found (or none searched) but pages or posts, on a shop whose plain search does not list them
			// alone: the count, its words and See all are theirs, and the link asks for them (Search::IN).
			/* translators: %s: how many were found, as a number. */
			$text['foundContent'] = __( 'Pages and posts found: %s', 'gorilla-search' );
			/* translators: %s: how many were found, as a number. */
			$text['seeAllContent'] = __( 'See all pages and posts (%s)', 'gorilla-search' );
		}
		return $text;
	}


	/**
	 * The timing line's words, only while it is switched on: how many were found and in how many seconds (two
	 * decimals, the site's decimal sign), such as "13 results in 0.04 s".
	 *
	 * @return array<string,string>
	 */
	private static function time_text() {
		global $wp_locale;
		return array(
			/* translators: 1: how many were found, as a number; 2: the seconds, such as 0.04. "s" is the sign for seconds. The script picks between this and the next form as English does (1, or any other number), so word it to fit every number but 1 in your language, or avoid a counted noun. */
			'time'    => __( '%1$s results in %2$s s', 'gorilla-search' ),
			/* translators: 1: the number 1; 2: the seconds, such as 0.04. "s" is the sign for seconds. Used only when exactly 1 was found. */
			'timeOne' => __( '%1$s result in %2$s s', 'gorilla-search' ),
			'decimal' => isset( $wp_locale->number_format['decimal_point'] ) && '' !== (string) $wp_locale->number_format['decimal_point'] ? self::decoded( (string) $wp_locale->number_format['decimal_point'] ) : '.',
		);
	}

	/**
	 * Reads the host the store's attachments are served from (one image's URL, as WordPress and a CDN or offloading
	 * plugin filter it) and keeps it for image_hosts(): the key's refresh, never a page view.
	 */
	public static function remember_media_host() {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'wp_get_attachment_url' ) ) {
			return;
		}
		$ids  = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'numberposts'    => 1,
				'fields'         => 'ids',
			)
		);
		$urls = array( $ids ? wp_get_attachment_url( (int) $ids[0] ) : '' );
		if ( $ids && function_exists( 'wp_get_attachment_image_url' ) ) {
			// The thumbnail's address, as the index keeps it: an image service may serve only resized images from its
			// own host.
			$urls[] = wp_get_attachment_image_url( (int) $ids[0], 'woocommerce_thumbnail' );
		}
		$found = array();
		foreach ( $urls as $url ) {
			$found[] = is_string( $url ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
		}
		// Kept in order: the attachments' host, then the thumbnails' (image_hosts() reads both).
		$host = implode( ' ', $found );
		if ( (string) get_option( self::MEDIA_HOST, '' ) !== $host ) {
			update_option( self::MEDIA_HOST, $host, true );
		}
	}

	/** The credit's name in Pro, shown in bold and never translated. */
	const CREDIT_NAME = 'Gorilla Search Pro';

	/** The credit's name in the free edition. */
	const CREDIT_NAME_FREE = 'Gorilla Search';

	/**
	 * The credit's name for this edition: Gorilla Search Pro in Pro, Gorilla Search in the free edition.
	 *
	 * @return string
	 */
	public static function credit_name() {
		return Plugin::pro() ? self::CREDIT_NAME : self::CREDIT_NAME_FREE;
	}

	/**
	 * A translated sentence with the plugin's name for this edition (credit_name()) in its place (split_name()).
	 *
	 * @param string $format The translated sentence.
	 * @return string
	 */
	public static function with_name( $format ) {
		return self::credit_filled( $format, self::credit_name() );
	}

	/**
	 * A translated pattern with its one placeholder filled (split_name()): the first %s or %1$s takes $name, any
	 * further placeholder is dropped, and a pattern without one gets the name after its words.
	 *
	 * @param string $pattern The translated pattern.
	 * @param string $name    What stands for the name.
	 * @return string
	 */
	private static function credit_filled( $pattern, $name ) {
		list( $before, $after ) = self::split_name( $pattern );
		return $before . $name . $after;
	}

	/**
	 * A translated sentence's words before and after its one %s or %1$s (a written %%s is not one), never through
	 * sprintf(), which throws on a translation with a second placeholder: a translation without the placeholder
	 * puts the name after its words, one with more drops the rest's placeholders.
	 *
	 * @param string $format The translated sentence.
	 * @return array{0:string,1:string}
	 */
	private static function split_name( $format ) {
		$parts = (array) preg_split( '/(?<!%)%(?:1\$)?s/', (string) $format );
		if ( count( $parts ) < 2 ) {
			return array( (string) $parts[0] . ' ', '' );
		}
		return array( (string) $parts[0], implode( '', array_slice( $parts, 1 ) ) );
	}

	/**
	 * The credit as plain text ("Powered by Gorilla Search Pro"), for the admin's words.
	 *
	 * @return string
	 */
	public static function credit_words() {
		/* translators: %s: the plugin's name, Gorilla Search Pro (never translated), shown in bold. Keep exactly one %s. */
		$pattern = __( 'Powered by %s', 'gorilla-search' );
		return self::credit_filled( $pattern, self::credit_name() );
	}

	/**
	 * The credit as the dropdown draws it, for the admin's preview: the translated words escaped, the name in bold
	 * where the translation places it. Safe HTML whose only element is strong.
	 *
	 * @return string
	 */
	public static function credit_html() {
		/* translators: %s: the plugin's name, Gorilla Search Pro (never translated), shown in bold. Keep exactly one %s. */
		$pattern = esc_html__( 'Powered by %s', 'gorilla-search' );
		return self::credit_filled( $pattern, '<strong>' . esc_html( self::credit_name() ) . '</strong>' );
	}

	/**
	 * Whether the store's boxes search products: WooCommerce is active and the Search tab includes products.
	 *
	 * @return bool
	 */
	public static function searches_products() {
		return Plugin::products() && in_array( 'product', (array) Settings::get( 'post_types' ), true );
	}

	/**
	 * The longest placeholder kept (the Advanced setting's).
	 *
	 * @return int
	 */
	private static function placeholder_max() {
		$schema = Settings::schema();
		return (int) $schema['placeholder']['max'];
	}
}
