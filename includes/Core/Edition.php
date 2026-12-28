<?php
/**
 * File: includes/Core/Edition.php
 * Version: 0.1.1
 * Description: The edition's identity, read in one place: the name stored for the edition and its switch, the
 *              plugin's real name (the support text's first line), its name as the page shows it (translated), and the
 *              other edition's main file. Both editions' values are data here; which one runs is asked in one place,
 *              Upgrade::edition(), which also names the edition the upgrade step stores. The texts that differ per
 *              edition are not identity: they are in Admin\Texts (the free edition's) and Pro's module (Pro's). The
 *              address of "Get one" below the welcome screen's key field is chosen here, never by a filter: the plans in
 *              Pro, the free key page in the free edition.
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The edition's identity.
 */
final class Edition {

	/**
	 * Each edition's identity, by the name stored for it (Upgrade::EDITION_OPTION): its real name, never translated,
	 * its main file and where to get its key.
	 */
	const DATA = array(
		'pro'  => array(
			'name'    => 'Gorilla Search Pro',
			'main'    => 'gorilla-search-pro.php',
			'key_url' => Links::PLANS,
		),
		'free' => array(
			'name'    => 'Gorilla Search',
			'main'    => 'gorilla-search.php',
			'key_url' => Links::FREE_KEY,
		),
	);

	/**
	 * The name stored for the edition that runs (Upgrade::EDITION_OPTION): pro or free.
	 *
	 * @return string
	 */
	public static function slug() {
		return Upgrade::edition();
	}

	/**
	 * The plugin's real name, never translated: Gorilla Search Pro or Gorilla Search.
	 *
	 * @return string
	 */
	public static function name() {
		return self::DATA[ self::slug() ]['name'];
	}

	/**
	 * The plugin's name where a screen shows it, translated.
	 *
	 * @return string
	 */
	public static function title() {
		return 'pro' === self::slug() ? __( 'Gorilla Search Pro', 'gorilla-search' ) : __( 'Gorilla Search', 'gorilla-search' );
	}

	/**
	 * Where to get a key, below the welcome screen's key field: the plans on gorillaplugins.com in Pro, the free key page
	 * in the free edition. Code chooses it; the texts' filter carries words only.
	 *
	 * @return string
	 */
	public static function key_url() {
		return self::DATA[ self::slug() ]['key_url'];
	}

	/**
	 * The other edition's main file: gorilla-search.php in Pro, gorilla-search-pro.php in the free edition.
	 *
	 * @return string
	 */
	public static function other_main() {
		return self::DATA[ 'pro' === self::slug() ? 'free' : 'pro' ]['main'];
	}
}
