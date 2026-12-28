<?php
/**
 * File: includes/Core/NotFound.php
 * Version: 0.1.5
 * Description: The setting "Search box on page not found". On a 404
 *              page, while search is live, not paused, the search box switch and this switch on and
 *              the box has something to suggest (SearchBox::suggests()), the theme's own search box in the page's
 *              content is filled with the words of the missing address and opens its suggestions on load; when the
 *              content has no search box, one small block ("Looking for something?", the store's own search form,
 *              filled) is added under the theme's message. The theme's page is kept, never replaced.
 *
 *              Which box is the content's: on a classic theme, a box printed after the theme's own header template
 *              finished loading (wp_after_load_template for header.php or header-<name>.php, the name get_header
 *              asked for, in the theme's folder itself, so a theme's header rows in subfolders do not end it) and
 *              before the footer starts (get_footer, at priority 0, before a plugin that prints its own footer
 *              there), outside a widget area (dynamic_sidebar_before / _after); a box in the header (printed before
 *              the header template finished, or through the theme's navigation search filter) never counts. On a
 *              block theme, a search block inside the template's main group (render_block_data counts groups in,
 *              render_block_core/group out); a template without a main group counts what is outside its header and
 *              footer template parts. Any search box in the content counts: one this plugin may not take over (the
 *              free edition's product search form) is only filled.
 *
 *              A box the theme writes out itself (not through WordPress's search form): a classic theme's is left
 *              as printed; the block is printed held at the footer (footer()) and js/search-404.js removes it when
 *              the page shows a box of its own, or moves it out of any horizontal row or grid and shows it (hidden
 *              without JavaScript). On a block theme the first form of the main group that searches this site is
 *              taken over (SearchBox::take_first_form()); the block goes at the end of the main group, after it for a
 *              horizontal row or a grid, or before the footer part without a main group. Its form is named by its title.
 *
 *              The words (words_from()): WordPress's parsed path of the request ($wp->request: no query string), its
 *              last part that gives words, split at anything but letters, marks and digits (so at - _ + . and spaces),
 *              lower case; lone numbers and words shorter than three characters dropped (a word of Chinese,
 *              Japanese or Korean characters is kept at any length); dropped too: a word longer than 25 characters,
 *              one of letters and digits longer than 12 (a token), one with more than four marks in a row, one of
 *              filler characters only; a part holding @ (an e-mail address) gives none; at most six words; nothing
 *              when the last part is a file address (.jpg, .php and other file endings) or is not valid UTF-8. They reach
 *              only the box's value attribute (escaped by SearchBox::set_attributes()) and, from the browser, the
 *              search request; never a log, an option or the config. The suggestions that open by themselves go from
 *              the browser to the search server and are never counted as a visitor's search (Search\SearchCount
 *              counts only results pages); a visitor who then presses Enter makes a search of their own, which counts.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The search box on a page not found.
 */
final class NotFound {

	/** The most words taken from the address. */
	const MOST_WORDS = 6;

	/** The fewest characters of a word taken from the address (Chinese, Japanese and Korean words excepted). */
	const SHORTEST = 3;

	/** The longest word taken from the address, in characters: a longer one is dropped, never cut. */
	const LONGEST = 25;

	/** The longest word of letters and digits mixed taken from the address (a longer one reads as a token). */
	const LONGEST_MIXED = 12;

	/** The value of [gorilla_search value="..."] that takes the words of the address. */
	const FROM_ADDRESS = 'from-address';

	/** File endings: an address whose last part ends in one is a file's, and gives no words. */
	const FILE_TYPES = array( 'php', 'phtml', 'php5', 'asp', 'aspx', 'jsp', 'cgi', 'pl', 'py', 'rb', 'sh', 'exe', 'dll', 'html', 'htm', 'shtml', 'xhtml', 'xml', 'json', 'txt', 'csv', 'md', 'js', 'mjs', 'css', 'map', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'heic', 'mp3', 'mp4', 'm4a', 'm4v', 'mov', 'avi', 'webm', 'ogg', 'ogv', 'wav', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'zip', 'gz', 'tgz', 'rar', '7z', 'tar', 'bz2', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'env', 'ini', 'log', 'bak', 'sql', 'old', 'orig', 'swp', 'yml', 'yaml', 'conf', 'config', 'lock', 'git', 'well-known' );

	/** Parts of an address that say nothing of what was meant (paging, feeds). */
	const SKIP_PARTS = array( 'page', 'feed', 'amp', 'embed', 'trackback', 'comments', 'rss', 'rss2', 'atom', 'index' );

	/**
	 * Whether this page view is a page not found that gets the box (boot()).
	 *
	 * @var bool
	 */
	private static $on = false;

	/**
	 * The words of the address, once read.
	 *
	 * @var string|null
	 */
	private static $words = null;

	/**
	 * Whether this is a block theme (read at boot()).
	 *
	 * @var bool
	 */
	private static $blocks = false;

	/**
	 * Classic themes: whether the header template finished loading.
	 *
	 * @var bool
	 */
	private static $header = false;

	/**
	 * Whether the page's content has ended (the footer started, or the block template's main group ended).
	 *
	 * @var bool
	 */
	private static $closed = false;

	/**
	 * How deep the page is in widget areas.
	 *
	 * @var int
	 */
	private static $widgets = 0;

	/**
	 * Block templates: one entry per template part being rendered, true for a header's or a footer's.
	 *
	 * @var bool[]
	 */
	private static $parts = array();

	/**
	 * Whether the content printed a search box (filled or not): then no block is added.
	 *
	 * @var bool
	 */
	private static $seen = false;

	/**
	 * Classic themes: whether the footer is printing the block's own form now (footer()): that box is the
	 * content's, and it opens only once js/search-404.js shows the block.
	 *
	 * @var bool
	 */
	private static $printing = false;

	/**
	 * Classic themes: the name get_header() was asked for ('' for header.php).
	 *
	 * @var string
	 */
	private static $header_name = '';

	/**
	 * Block templates: one entry per group being rendered, true for a main group.
	 *
	 * @var bool[]
	 */
	private static $groups = array();

	/**
	 * Block templates: whether the template has a main group (read once, when a box is printed).
	 *
	 * @var bool|null
	 */
	private static $has_main = null;

	/**
	 * Registers the page's hooks on a page not found that gets the box (template_redirect, front end only; hooked by
	 * SearchBox::boot() only while search is live, not paused and the search box switch is on).
	 */
	public static function boot() {
		if ( self::$on || is_admin() || ! function_exists( 'is_404' ) || ! is_404() || ! Settings::get( 'not_found_box' ) || ! SearchBox::suggests() ) {
			return;
		}
		self::$on     = true;
		self::$blocks = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		add_action( 'get_header', array( __CLASS__, 'header_asked' ), 10, 1 );
		add_action( 'wp_after_load_template', array( __CLASS__, 'template_loaded' ), 10, 1 );
		// Before a plugin that prints its own footer and closes the page on get_footer (priority 10).
		add_action( 'get_footer', array( __CLASS__, 'footer' ), 0, 0 );
		add_action( 'dynamic_sidebar_before', array( __CLASS__, 'widgets_start' ), 10, 0 );
		add_action( 'dynamic_sidebar_after', array( __CLASS__, 'widgets_end' ), 10, 0 );
		add_filter( 'render_block_data', array( __CLASS__, 'block_start' ), 10, 1 );
		add_filter( 'render_block_core/template-part', array( __CLASS__, 'part_end' ), 10, 2 );
		add_filter( 'render_block_core/group', array( __CLASS__, 'group_end' ), 10, 2 );
		if ( ! has_filter( 'get_product_search_form', array( SearchBox::class, 'filter_form' ) ) ) {
			// Where products are not searched (the free edition), the search box leaves the product search form to
			// WordPress; on a page not found it still reads it, so the content's box gets the words (not marked).
			add_filter( 'get_product_search_form', array( SearchBox::class, 'filter_form' ), 20 );
		}
	}

	/**
	 * Whether this page view is a page not found that gets the box.
	 *
	 * @return bool
	 */
	public static function on() {
		return self::$on;
	}

	/**
	 * Whether a search form being printed now (SearchBox::filter_form()) is the first box of the page's content,
	 * which gets the words of the address (SearchBox notes it with taken()).
	 *
	 * @param string $hook The filter the form is printed through.
	 * @return bool
	 */
	public static function content_box( $hook ) {
		return self::$on && ! self::$seen && self::in_content( $hook );
	}

	/**
	 * Notes that the content has its search box (taken over, or filled where it is left to WordPress): no block.
	 */
	public static function taken() {
		if ( self::$on ) {
			self::$seen = true;
		}
	}

	/**
	 * The words for [gorilla_search value="from-address"]: the address's words on a page not found only, '' on any
	 * other page; on a page not found its box is the page's box, so no block is added.
	 *
	 * @return string
	 */
	public static function shortcode_words() {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return '';
		}
		self::taken();
		return self::words();
	}

	/**
	 * Whether a box printed now is in the page's content.
	 *
	 * @param string $hook The filter the form is printed through.
	 * @return bool
	 */
	private static function in_content( $hook ) {
		if ( self::$printing ) {
			return true;
		}
		if ( self::$closed || self::$widgets > 0 || SearchBox::THEME_NAVIGATION_SEARCH === $hook ) {
			return false;
		}
		if ( self::$blocks ) {
			// Inside the main group; a template without one: outside its header and footer parts.
			return self::has_main() ? in_array( true, self::$groups, true ) : ! in_array( true, self::$parts, true );
		}
		// A classic theme's header is printed before its template finished: a box there is the header's.
		return self::$header;
	}

	/**
	 * Whether the block template being rendered has a main group (WordPress keeps its content in a global).
	 *
	 * @return bool
	 */
	private static function has_main() {
		if ( null === self::$has_main ) {
			$content        = isset( $GLOBALS['_wp_current_template_content'] ) && is_string( $GLOBALS['_wp_current_template_content'] ) ? $GLOBALS['_wp_current_template_content'] : '';
			self::$has_main = 1 === preg_match( '/"tagName"\s*:\s*"main"/', $content );
		}
		return self::$has_main;
	}

	/**
	 * Notes the header template's name (get_header).
	 *
	 * @param mixed $name The name passed to get_header(), or null.
	 */
	public static function header_asked( $name = null ) {
		self::$header_name = is_string( $name ) ? $name : '';
	}

	/**
	 * Notes that the theme's own header template finished loading (wp_after_load_template): header.php or
	 * header-<name>.php in the theme's folder itself (the child theme's or the parent's), never a part of the same
	 * name in a subfolder.
	 *
	 * @param mixed $file The template file that was loaded.
	 */
	public static function template_loaded( $file ) {
		if ( ! is_string( $file ) ) {
			return;
		}
		$names = array( 'header.php' );
		if ( '' !== self::$header_name ) {
			$names[] = 'header-' . self::$header_name . '.php';
		}
		if ( ! in_array( basename( $file ), $names, true ) ) {
			return;
		}
		$folder = untrailingslashit( wp_normalize_path( dirname( $file ) ) );
		foreach ( array( 'get_stylesheet_directory', 'get_template_directory' ) as $theme ) {
			if ( function_exists( $theme ) && untrailingslashit( wp_normalize_path( (string) $theme() ) ) === $folder ) {
				self::$header = true;
				return;
			}
		}
	}

	/**
	 * The footer starts (get_footer): the content ends. With no search box seen in it, the block is printed held
	 * (hidden, its box not opening): the theme's row around the footer's start is unknown here, and so is a box the
	 * theme wrote out itself. js/search-404.js, run before the search box's script, removes the block when the page
	 * has another search box outside its banner header, navigation, footer and sidebars, and otherwise moves it out of
	 * any horizontal row or grid it sits in, shows it and lets its box open once it is in view. Printed only when
	 * the store's form comes back marked (SearchBox::own_form_marked(), the same filters as the printed form): a form
	 * another plugin keeps would get no script to place the block and no stylesheet to keep it hidden.
	 */
	public static function footer() {
		if ( self::$closed ) {
			return;
		}
		if ( ! self::$seen ) {
			self::$printing = true;
			// Only a form that comes back marked: one another plugin keeps would leave a block no script places.
			$marked = SearchBox::own_form_marked();
			// That look went through the filter, which counts it as the content's box: it is not one.
			self::$seen = false;
			if ( $marked ) {
				echo '<div class="gs-not-found" hidden data-gorilla-search-held=""><h2 class="gs-not-found-title">' . esc_html( self::title() ) . '</h2>';
				SearchBox::print_own_form();
				echo '</div>';
			}
			self::$printing = false;
		}
		self::$closed = true;
	}

	/**
	 * Whether the footer is printing the held block's form now (SearchBox: no open mark, the script adds it).
	 *
	 * @return bool
	 */
	public static function holding() {
		return self::$printing;
	}

	/**
	 * Whether this page view may print the held block: a page not found on a classic theme (SearchBox loads
	 * js/search-404.js before its own script).
	 *
	 * @return bool
	 */
	public static function holds() {
		return self::$on && ! self::$blocks;
	}

	/** A widget area starts (dynamic_sidebar_before). */
	public static function widgets_start() {
		++self::$widgets;
	}

	/** A widget area ends (dynamic_sidebar_after). */
	public static function widgets_end() {
		self::$widgets = max( 0, self::$widgets - 1 );
	}

	/**
	 * A block starts (render_block_data): a template part is counted in, a header's or a footer's as such; a group
	 * too, a main group as such.
	 *
	 * @param mixed $parsed The parsed block.
	 * @return mixed
	 */
	public static function block_start( $parsed ) {
		if ( ! is_array( $parsed ) || ! isset( $parsed['blockName'] ) ) {
			return $parsed;
		}
		$attrs = isset( $parsed['attrs'] ) && is_array( $parsed['attrs'] ) ? $parsed['attrs'] : array();
		if ( 'core/template-part' === $parsed['blockName'] ) {
			self::$parts[] = self::is_chrome( $attrs );
		} elseif ( 'core/group' === $parsed['blockName'] ) {
			self::$groups[] = isset( $attrs['tagName'] ) && 'main' === $attrs['tagName'];
		}
		return $parsed;
	}

	/**
	 * A template part ended (render_block_core/template-part): counted out; before the footer's, the block when the
	 * template has no main group and its content printed no search box.
	 *
	 * @param mixed $html  The part's markup.
	 * @param mixed $block The parsed block.
	 * @return mixed
	 */
	public static function part_end( $html, $block = array() ) {
		array_pop( self::$parts );
		$attrs = is_array( $block ) && isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( ! is_string( $html ) || ! self::$blocks || self::$closed || array() !== self::$parts || ! self::is_footer( $attrs ) ) {
			return $html;
		}
		self::$closed = true;
		return self::$seen ? $html : self::block() . $html;
	}

	/**
	 * A group ended (render_block_core/group): the block theme's main group ends the content. A box written into it
	 * without a search block (custom HTML) is taken over; with no box at all, the block goes at its end, inside it
	 * (so it takes the group's width), or right after it when the group lays its children out in a row or a grid.
	 *
	 * @param mixed $html  The group's markup.
	 * @param mixed $block The parsed block.
	 * @return mixed
	 */
	public static function group_end( $html, $block = array() ) {
		array_pop( self::$groups );
		if ( ! is_string( $html ) || ! self::$blocks || self::$closed || in_array( true, self::$groups, true ) ) {
			return $html;
		}
		$attrs = is_array( $block ) && isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( ! isset( $attrs['tagName'] ) || 'main' !== $attrs['tagName'] ) {
			return $html;
		}
		self::$closed = true;
		$end          = strripos( $html, '</main>' );
		if ( self::$seen || false === $end ) {
			return $html;
		}
		$taken = SearchBox::take_first_form( $html, self::words() );
		if ( null !== $taken ) {
			self::$seen = true;
			return $taken;
		}
		// A horizontal flex (the editor's Row) or a grid would make the block a column; a vertical Stack would not.
		$layout = isset( $attrs['layout'] ) && is_array( $attrs['layout'] ) ? $attrs['layout'] : array();
		$type   = isset( $layout['type'] ) && is_string( $layout['type'] ) ? $layout['type'] : '';
		$across = 'grid' === $type || ( 'flex' === $type && ( ! isset( $layout['orientation'] ) || 'vertical' !== $layout['orientation'] ) );
		if ( $across ) {
			return $html . self::block();
		}
		return substr( $html, 0, $end ) . self::block() . substr( $html, $end );
	}

	/**
	 * Whether a template part is the page's header or footer (its area, tag or slug says so).
	 *
	 * @param array $attrs The part's attributes.
	 * @return bool
	 */
	private static function is_chrome( array $attrs ) {
		foreach ( array( 'area', 'tagName', 'slug' ) as $name ) {
			if ( isset( $attrs[ $name ] ) && is_string( $attrs[ $name ] ) && 1 === preg_match( '/(?:^|[-_])(?:header|footer)(?:$|[-_])/i', $attrs[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a template part is the page's footer.
	 *
	 * @param array $attrs The part's attributes.
	 * @return bool
	 */
	private static function is_footer( array $attrs ) {
		foreach ( array( 'area', 'tagName', 'slug' ) as $name ) {
			if ( isset( $attrs[ $name ] ) && is_string( $attrs[ $name ] ) && 1 === preg_match( '/(?:^|[-_])footer(?:$|[-_])/i', $attrs[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The small block: "Looking for something?" and the store's own search form, filled with the words of the
	 * address.
	 *
	 * @return string
	 */
	public static function block() {
		return '<div class="gs-not-found"><h2 class="gs-not-found-title">' . esc_html( self::title() ) . '</h2>'
			. SearchBox::form_with( self::words(), self::title() ) . '</div>';
	}

	/**
	 * The block's title, also its form's accessible name.
	 *
	 * @return string
	 */
	public static function title() {
		return __( 'Looking for something?', 'gorilla-search' );
	}

	/**
	 * The words of this request's address (words_from() of WordPress's parsed path).
	 *
	 * @return string
	 */
	public static function words() {
		if ( null === self::$words ) {
			global $wp;
			$path        = is_object( $wp ) && isset( $wp->request ) && is_string( $wp->request ) ? $wp->request : '';
			self::$words = self::words_from( $path );
		}
		return self::$words;
	}

	/**
	 * The words of an address's path: its last part that gives words, split at anything but letters, marks and
	 * digits, lower case, without lone numbers and short words, at most MOST_WORDS; '' for a file's address.
	 *
	 * @param string $path The path, without the query string.
	 * @return string Plain words separated by one space, or ''.
	 */
	public static function words_from( $path ) {
		$parts = array();
		foreach ( explode( '/', substr( (string) $path, 0, 2000 ) ) as $part ) {
			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}
		if ( array() === $parts || self::is_file( rawurldecode( (string) end( $parts ) ) ) ) {
			return '';
		}
		foreach ( array_reverse( $parts ) as $part ) {
			$part = rawurldecode( $part );
			// Not text, paging or a feed; a part holding an at sign (an e-mail address, in any form) gives none.
			if ( 1 !== preg_match( '//u', $part ) || in_array( strtolower( $part ), self::SKIP_PARTS, true ) || 1 === preg_match( '/[@\x{FF20}\x{FE6B}]/u', $part ) ) {
				continue;
			}
			// Without mbstring, only A to Z are lowered (as Search\FoundNothing does).
			$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $part, 'UTF-8' ) : strtolower( $part );
			$words = array();
			foreach ( (array) preg_split( '/[^\p{L}\p{M}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
				$word = (string) $word;
				if ( self::keeps( $word ) ) {
					$words[] = $word;
				}
				if ( count( $words ) >= self::MOST_WORDS ) {
					break;
				}
			}
			if ( array() !== $words ) {
				return implode( ' ', $words );
			}
		}
		return '';
	}

	/**
	 * Whether a word of the address is kept: not a lone number, not too short (a word of Chinese, Japanese or Korean
	 * characters excepted), not longer than LONGEST, not a token of letters and digits longer than LONGEST_MIXED, no
	 * run of more than four marks, not filler characters only.
	 *
	 * @param string $word A lower-case word, letters, marks and digits only.
	 * @return bool
	 */
	private static function keeps( $word ) {
		$length = (int) preg_match_all( '/./us', $word );
		if ( 1 === preg_match( '/^\p{N}+$/u', $word ) || $length > self::LONGEST || 1 === preg_match( '/\p{M}{5}/u', $word ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^[\x{115F}\x{1160}\x{3164}\x{FFA0}\p{M}]+$/u', $word ) ) {
			return false;
		}
		if ( $length > self::LONGEST_MIXED && 1 === preg_match( '/\p{L}/u', $word ) && 1 === preg_match( '/\p{N}/u', $word ) ) {
			return false;
		}
		return $length >= self::SHORTEST || 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $word );
	}

	/**
	 * Whether the last part of an address is a file's: a known file ending, or a name that starts with a dot.
	 *
	 * @param string $part The last part, decoded.
	 * @return bool
	 */
	private static function is_file( $part ) {
		if ( '.' === substr( $part, 0, 1 ) ) {
			return true;
		}
		$dot = strrpos( $part, '.' );
		return false !== $dot && in_array( strtolower( substr( $part, $dot + 1 ) ), self::FILE_TYPES, true );
	}
}
