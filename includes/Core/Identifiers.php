<?php
/**
 * File: includes/Core/Identifiers.php
 * Version: 0.1.5
 * Description: Every name that belongs to other code than WordPress, WooCommerce and this plugin, which this plugin
 *              must write exactly as that code defines it to work beside it: functions and actions that empty a page
 *              cache, filters that keep a stylesheet on the page, the marks of another search's query and boxes, the constants, classes, options and keys by
 *              which code that changes prices or hides posts is recognized, a theme's filter, and the hooks, names and
 *              form of a page-builder theme that prints its search forms itself. Data only: named
 *              constants, no method and no property. No other shipped file writes such a name; each reads it here.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Other code's names, as data.
 */
final class Identifiers {

	/** Functions that empty this site's cached pages, each called without an argument when it exists. */
	const PAGE_CACHE_FUNCTIONS = array( 'rocket_clean_domain', 'w3tc_pgcache_flush' );

	/** A function that empties one site's cached pages, called with the site's ID when it exists. */
	const PAGE_CACHE_SITE_FUNCTION = 'wp_cache_clear_cache';

	/** An action a page cache listens to, to empty its cached pages. */
	const PAGE_CACHE_ACTION = 'litespeed_purge_all';

	/**
	 * Filters through which code that removes unused CSS asks which stylesheet links stay: each passes a list of texts
	 * looked for in the link's tag.
	 */
	const KEPT_STYLESHEET_FILTERS = array( 'perfmatters_rucss_excluded_stylesheets', 'rocket_rucss_external_exclusions' );

	/**
	 * Address parameters of product filters that narrow the shop's list only inside WordPress's SQL: no query var shows
	 * them, so a search that carries one is WordPress's.
	 */
	const SQL_FILTERS = array( 'price_ranges', 'woof_author' );

	/** The query var by which a search that replaces the results page marks its own query. */
	const SEARCH_QUERY_MARK = 'dgwt_wcas';

	/** The class or attribute a search box carries when another search renders it: such a box is left alone. */
	const SEARCH_BOX_MARKS = array( 'dgwt-wcas', 'aws-search', 'yith-ajaxsearch', 'data-swplive', 'data-rlvlive' );

	/** The filter through which a theme prints its header search instead of get_search_form. */
	const THEME_SEARCH_FILTER = 'generate_navigation_search_output';

	/**
	 * A page-builder theme that prints its header search form and its Search module itself, without
	 * get_search_form(): its name (the parent theme's folder, or its Name header), the action it fires inside its
	 * header search form before the form's end tag, and that form as it prints it (its start tag and search field;
	 * the take-over filter sees it, %s the site's home).
	 */
	const BUILDER_THEME         = 'Divi';
	const BUILDER_HEADER_ACTION = 'et_search_form_fields';
	const BUILDER_HEADER_FORM   = '<form role="search" method="get" class="et-search-form" action="%s"><input type="search" class="et-search-field" name="s" /></form>';

	/**
	 * The same theme's Search module: the filter its version 4 modules (and version 5's older content) pass their
	 * markup through with the module's slug, the module's slug, and its version 5 block.
	 */
	const BUILDER_MODULE_FILTER = 'et_module_shortcode_output';
	const BUILDER_MODULE        = 'et_pb_search';
	const BUILDER_BLOCK         = 'divi/search';

	/**
	 * The hidden field by which the Search module's searches are narrowed to posts and pages (the theme then replaces
	 * the post type a form sends), and the function that says its visual builder is open on the page.
	 */
	const BUILDER_NARROWING_FIELD  = 'et_pb_searchform_submit';
	const BUILDER_EDITING_FUNCTION = 'et_core_is_fb_enabled';

	/**
	 * The Search module's fields that say what its author chose: it searches posts and pages only while both include
	 * fields are printed and no categories are excluded (a module without them was narrowed by its author).
	 */
	const BUILDER_INCLUDE_FIELDS = array( 'et_pb_include_posts', 'et_pb_include_pages' );
	const BUILDER_EXCLUDED_FIELD = 'et_pb_search_cat';

	/**
	 * Another search plugin whose own integration for this theme replaces the theme's header search form on window
	 * load: its constant, its settings option, and the key in it that switches the integration on ('on').
	 */
	const BUILDER_REPLACER_CONSTANT = 'DGWT_WCAS_FILE';
	const BUILDER_REPLACER_OPTION   = 'dgwt_wcas_settings';
	const BUILDER_REPLACER_KEY      = 'divi_replace_search';

	/** The constant defined while posts are shown per language, and the reason key recorded for it. */
	const LANGUAGE_CONSTANT = 'ICL_SITEPRESS_VERSION';
	const LANGUAGE_KEY      = 'wpml';

	/**
	 * Code that changes the price a shopper sees from the one the index holds (currencies, prices by country,
	 * business prices): a class or constant each defines.
	 */
	const PRICE_CHANGERS = array( 'WOOCS', 'WC_Aelia_CurrencySwitcher', 'WOOMULTI_CURRENCY_VERSION', 'WOOMULTI_CURRENCY_F_VERSION', 'YITH_WCMCS_VERSION', 'WCPBC_PLUGIN_FILE', 'B2bking', 'WooCommerceWholeSalePrices' );

	/** A function that says whether several currencies are on. */
	const CURRENCIES_FUNCTION = 'wcml_is_multi_currency_on';

	/** An option holding the enabled currencies: more than one changes the prices shown. */
	const CURRENCIES_OPTION = 'wcpay_multi_currency_enabled_currencies';

	/**
	 * Members-only content hidden inside WordPress's own query, first kind: its constant, the callback it adds to
	 * posts_where, the global and the option holding its settings, the setting that hides, and its reason key.
	 */
	const MEMBERS_CONSTANT = 'RCP_PLUGIN_VERSION';
	const MEMBERS_FILTER   = 'rcp_filter_premium_posts_where';
	const MEMBERS_GLOBAL   = 'rcp_options';
	const MEMBERS_OPTION   = 'rcp_settings';
	const MEMBERS_HIDES    = 'hide_premium';
	const MEMBERS_KEY      = 'restrict_content';

	/**
	 * The same kind's restrictions: post meta keys, each with the value that means "restricted" (the first) or "not
	 * restricted" (the others), and the term meta key with the text of a term that restricts nothing.
	 */
	const MEMBERS_PAID_META = array( '_is_paid', '1' );
	const MEMBERS_OPEN_META = array(
		'rcp_subscription_level' => '',
		'rcp_user_level'         => 'All',
		'rcp_access_level'       => 'None',
	);
	const MEMBERS_TERM_META = 'rcp_restricted_meta';
	const MEMBERS_TERM_OPEN = 's:13:"access_level";s:4:"None"';

	/**
	 * Members-only content, second kind: its class and function, the option holding its mode, and its reason key.
	 * Only its mode "hide" takes restricted posts out of the query.
	 */
	const MEMBERSHIPS_CLASS    = 'WC_Memberships_Loader';
	const MEMBERSHIPS_FUNCTION = 'wc_memberships';
	const MEMBERSHIPS_OPTION   = 'wc_memberships_restriction_mode';
	const MEMBERSHIPS_KEY      = 'woocommerce_memberships';
}
