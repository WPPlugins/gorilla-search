<?php
/**
 * File: includes/Core/Links.php
 * Version: 0.1.15
 * Description: The plugin's addresses on gorillaplugins.com, one constant each, at their final addresses, and the
 *              company's site (the footer's "Made by Gorilla DevOps"). No campaign tag and nothing of the store or the
 *              license in any of them. Every address and anchor here is on the website's permanent list (the owner,
 *              2026-12-18; gp-gorillaplugins keeps them as long as a released version links to them): a new or changed
 *              one is sent to gp-gorillaplugins before the release that carries it.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The addresses.
 */
final class Links {

	/** The customer's account: license, its sites, renewal. */
	const ACCOUNT = 'https://gorillaplugins.com/account/';

	/** The plans and their prices (one address for all of them): the product page's plans section. */
	const PLANS = 'https://gorillaplugins.com/gorilla-search/#plans';


	/** The free plan's sign-up: the page that gives a free key. */
	const FREE_KEY = 'https://gorillaplugins.com/gorilla-search/free-key/';

	/** Gorilla Search Pro: the product page, which compares the free edition and Pro. */
	const PRO = 'https://gorillaplugins.com/gorilla-search/';


	/** Support and contact. */
	const SUPPORT = 'https://gorillaplugins.com/support/';

	/** The Gorilla Search service's terms. */
	const TERMS = 'https://gorillaplugins.com/terms/';

	/** The privacy policy. */
	const PRIVACY = 'https://gorillaplugins.com/privacy/';

	/** How to report a security issue. */
	const SECURITY = 'https://gorillaplugins.com/security/';

	/** All our plugins (Help's More from Gorilla Plugins). */
	const PLUGINS = 'https://gorillaplugins.com/plugins/';


	/** The company that makes the plugin (the footer's "Made by Gorilla DevOps"). */
	const COMPANY = 'https://gorilladevops.com/';

}
