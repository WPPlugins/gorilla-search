<?php
/**
 * File: includes/Admin/Texts.php
 * Version: 0.1.17
 * Description: The texts of the plugin's screens that differ per edition, one table per edition: the
 *              free edition's table is here, in the shared code; Pro's module fills the filter gorilla_search_texts with
 *              its own, so the free zip holds none of Pro's words and the views no longer ask
 *              which edition runs for each text. Pro gives only keys of this table, each a string; an empty string
 *              means the view prints nothing for it in that edition (Pro's "Paid" mark, the free edition's third
 *              thing to have ready). Every text stays a literal inside a translation call, so translation tools find
 *              it. The lines that only the free edition shows (the upgrade lines) are not here: they show while no Pro
 *              module is loaded. The free card never names Pro (the paid plans include it), and the notices and help
 *              that name the key say the edition's word for it: the free edition's "key", Pro's "license key" (each a
 *              whole sentence, a %s where the sentence takes one).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Index\Cap;

/**
 * The texts that differ per edition.
 */
final class Texts {

	/**
	 * The texts of this request, per locale (a user's language can differ from the site's).
	 *
	 * @var array<string,array<string,string>>
	 */
	private static $texts = array();

	/**
	 * The text of a key in the edition that runs; '' for a key this table does not have.
	 *
	 * @param string $key The text's key.
	 * @return string
	 */
	public static function get( $key ) {
		$texts = self::all();
		return isset( $texts[ $key ] ) ? $texts[ $key ] : '';
	}

	/**
	 * Every text of the edition that runs: this table, with the edition's own text in place of each key it gives as a
	 * string (the filter gorilla_search_texts). Keys this table does not have, and values that are not strings, are
	 * left out.
	 *
	 * @return array<string,string>
	 */
	public static function all() {
		$locale = determine_locale();
		if ( isset( self::$texts[ $locale ] ) ) {
			return self::$texts[ $locale ];
		}
		$texts   = self::free();
		$edition = apply_filters( 'gorilla_search_texts', $texts );
		if ( is_array( $edition ) ) {
			foreach ( array_keys( $texts ) as $key ) {
				if ( isset( $edition[ $key ] ) && is_string( $edition[ $key ] ) ) {
					$texts[ $key ] = $edition[ $key ];
				}
			}
		}
		// Kept for the request only once the plugin has started (gorilla_search_boot), when an edition's module has
		// hooked its table in: a text read earlier never fixes the free table for the rest of the request.
		if ( did_action( 'gorilla_search_boot' ) ) {
			self::$texts[ $locale ] = $texts;
		}
		return $texts;
	}

	/**
	 * The free edition's table.
	 *
	 * @return array<string,string>
	 */
	public static function free() {
		return array(
			// The welcome screen's plan offer: its name, its line and its first tick.
			'plan_title'               => __( 'Gorilla Search plan (free)', 'gorilla-search' ),
			/* translators: %s: the free plan's limit of items, such as 1,000. */
			'plan_text'                => sprintf( __( 'Fast search for your posts, pages and custom post types, free up to %s items. No server to look after.', 'gorilla-search' ), number_format_i18n( Cap::FREE_ITEMS ) ),
			/* translators: %s: the free plan's limit of items, such as 1,000. */
			'plan_included'            => sprintf( __( 'Up to %s posts, pages and custom posts', 'gorilla-search' ), number_format_i18n( Cap::FREE_ITEMS ) ),
			// The offer's third tick: WordPress.org updates the free edition, so its line names no updates.
			'plan_monitoring'          => __( 'Monitoring and a daily self-check', 'gorilla-search' ),
			// The welcome screen's key field: its name, its name with a key kept, and its tooltip.
			'key_label'                => __( 'Your key', 'gorilla-search' ),
			'key_label_kept'           => __( 'Your key (optional)', 'gorilla-search' ),
			'key_tooltip'              => __( 'The key of your Gorilla Search plan, from your welcome email or your account on gorillaplugins.com. New free keys are given out while there is room on our servers.', 'gorilla-search' ),
			// Below the key field: where to get one (a plain link, never a request). One sentence, so a
			// translation can place the link.
			/* translators: %s: the link "Get a free key", to the free key page on gorillaplugins.com. */
			'no_key'                   => __( 'No key yet? %s', 'gorilla-search' ),
			'no_key_link'              => __( 'Get a free key', 'gorilla-search' ),
			/* translators: The second line of the welcome screen's "I use Typesense Cloud" card. Keep it to about 40 characters at most, so it stays on one line beside the other card. */
			'cloud_line'               => __( 'Typesense Cloud bills you for the cluster.', 'gorilla-search' ),
			/* translators: The second line of the welcome screen's "I run my own server" card. Keep it to about 40 characters at most, so it stays on one line beside the other card. */
			'own_line'                 => __( 'A server you manage and pay for.', 'gorilla-search' ),
			// The own-server form's side panel: what to have ready (the free edition needs no license there), and the plan.
			'own_ready'                => __( 'Have these two ready', 'gorilla-search' ),
			'own_ready_licence'        => '',
			'own_promo_cloud'          => __( 'A Gorilla Search plan runs the search service for you: no server to pay for or look after.', 'gorilla-search' ),
			'own_promo_server'         => __( 'A Gorilla Search plan runs the search service for you: no server to pay for or look after.', 'gorilla-search' ),
			// The switch to a plan: what happens, for a site's content and for a shop's products (the free edition
			// searches content only).
			'switch_text'              => __( 'Paste your plan\'s key, and your content is added to our search service. The plan includes the search service; a paid plan also includes Gorilla Search Pro.', 'gorilla-search' ),
			'switch_text_products'     => __( 'Paste your plan\'s key, and your content is added to our search service. The plan includes the search service; a paid plan also includes Gorilla Search Pro.', 'gorilla-search' ),
			// Help's license section.
			'help_licence'             => __( 'License', 'gorilla-search' ),
			// The notice after Forget license on an own server.
			'licence_forgotten_own'    => __( 'This site no longer keeps your key.', 'gorilla-search' ),
			// The notices and help that name the key (Page::notice(), Page::licence_notice(), Connect::empty_field(),
			// the welcome screen's Connect again).
			'key_missing'              => __( 'Paste your key first.', 'gorilla-search' ),
			'licence_unknown'          => __( 'This key is not known. Check for a missing or wrong character.', 'gorilla-search' ),
			'not_a_key_plan'           => __( 'This is not a key: a key is 32 letters and digits, from your welcome email or your account (check for a missing or extra character). Paste the key of a Gorilla Search plan.', 'gorilla-search' ),
			'not_a_key'                => __( 'This is not a key: a key is 32 letters and digits, from your welcome email or your account (check for a missing or extra character). The admin key of a Typesense server you run yourself goes under I run my own server.', 'gorilla-search' ),
			// The bold lead of site_not_allowed's notice (PlanNotices): the key is in use on another site.
			/* translators: %s: the site the key is used on. */
			'site_not_allowed'         => __( 'Not connected: this key is in use on another site, %s.', 'gorilla-search' ),
			'site_not_allowed_unnamed' => __( 'Not connected: this key is in use on as many other sites as it allows.', 'gorilla-search' ),
			'blocked_key'              => __( 'This key is blocked, so it was not connected and nothing else was changed. Contact support about this key.', 'gorilla-search' ),
			'blocked_shop'             => __( 'This key is blocked, so Gorilla Search is off and your shop uses WordPress search. Contact support.', 'gorilla-search' ),
			'blocked_site'             => __( 'This key is blocked, so Gorilla Search is off and your site uses WordPress search. Contact support.', 'gorilla-search' ),
			'move_other_licence'       => __( 'The search index moves with the key this site was connected with. Leave the key field empty, or paste that key, then press the move button again. Nothing was changed.', 'gorilla-search' ),
			'licence_forgotten'        => __( 'This site no longer keeps your key. To connect again, paste it on the welcome screen.', 'gorilla-search' ),
			/* translators: %s: the key, masked to its last four characters, such as *****572b. */
			'empty_copy'               => __( 'Leave it empty to connect with the key %s, the one this site was connected with.', 'gorilla-search' ),
			/* translators: %s: the kept key, masked to its last four characters, such as *****572b. */
			'empty_kept'               => __( 'Leave it empty to connect again with your key %s, kept from the last connection.', 'gorilla-search' ),
			'again_shop'               => __( 'Paste your key to connect this shop again. Your products are indexed again; until then your shop uses WordPress search.', 'gorilla-search' ),
			'again_site'               => __( 'Paste your key to connect this site again. Your content is indexed again; until then your site uses WordPress search.', 'gorilla-search' ),
			'reconnect_shop'           => __( 'The Gorilla Search service gave this shop new keys that could not be used, and the old ones have stopped working, so your products are no longer sent to search and your shop uses WordPress search. Connect again with your key.', 'gorilla-search' ),
			'reconnect_site'           => __( 'The Gorilla Search service gave this site new keys that could not be used, and the old ones have stopped working, so your content is no longer sent to search and your site uses WordPress search. Connect again with your key.', 'gorilla-search' ),
			'store_unknown'            => __( 'This shop is no longer known to the Gorilla Search service. Disconnect on the Connection tab, then connect again with your key.', 'gorilla-search' ),
			// The Connection tab, Help, Overview, the switch and Status's "What to do" lines that name the key (the free
			// edition's "key"; Pro's "license key").
			'key_kept_note'            => __( 'Your key stays on this site, so connecting again needs nothing pasted; anyone who runs this site can then connect with it. Forget it on the Help tab before you hand the site to someone else.', 'gorilla-search' ),
			'change_key'               => __( 'Change key', 'gorilla-search' ),
			'again_label'              => __( 'Key (optional)', 'gorilla-search' ),
			'again_name'               => __( 'Key', 'gorilla-search' ),
			'again_tip'                => __( 'Empty: connect again with the key this site uses now. Another plan\'s key: this site moves to that plan.', 'gorilla-search' ),
			'again_help_shop'          => __( 'Leave it empty to connect again with the key this site uses now: the search index is kept, unless the service ended this shop\'s connection. Another key starts a new search index from the start: the shop\'s search uses WordPress search until it is built.', 'gorilla-search' ),
			'again_help_site'          => __( 'Leave it empty to connect again with the key this site uses now: the search index is kept, unless the service ended this site\'s connection. Another key starts a new search index from the start: the site\'s search uses WordPress search until it is built.', 'gorilla-search' ),
			'plan_includes'            => __( 'A plan includes the search service; a paid plan also includes Gorilla Search Pro', 'gorilla-search' ),
			'switch_label'             => __( 'Your plan\'s key', 'gorilla-search' ),
			'switch_tip'               => __( 'The key of your Gorilla Search plan: 32 letters and digits, in the plan\'s welcome email and in your account on gorillaplugins.com.', 'gorilla-search' ),
			/* translators: %s: the link "Get one", to the plans on gorillaplugins.com. One sentence, so a translation can place the link. */
			'switch_help'              => __( 'From your plan\'s welcome email. No plan yet? %s', 'gorilla-search' ),
			'connected_with'           => __( 'Connected with your key', 'gorilla-search' ),
			'forget_title'             => __( 'Forget the key?', 'gorilla-search' ),
			'forget_text'              => __( 'This site then no longer keeps your key: to use it here again, you paste it.', 'gorilla-search' ),
			'forget_button'            => __( 'Forget key', 'gorilla-search' ),
			'forget_help'              => __( 'Kept from the last connection, so connecting again needs nothing pasted. Forget it before you hand the site to someone else, so they cannot connect with your key.', 'gorilla-search' ),
			/* translators: %s: the kept key, masked to its last four characters, such as *****572b. */
			'kept_line'                => __( 'None while disconnected. Your key %s is kept, so connecting again needs nothing pasted.', 'gorilla-search' ),
			// The kept key may be a license for an own Typesense, which the plan's form cannot use: the free edition has
			// none, so it says nothing.
			'kept_own_hint'            => '',
			'todo_key_refused'         => __( 'On the Connection tab, press Change key, then Connect again with the field empty. Your search index is kept.', 'gorilla-search' ),
			'todo_blocked'             => __( 'This key is blocked. Contact support about it; nothing on this site can lift it.', 'gorilla-search' ),
			/* translators: %s: the item's name, such as Products. */
			'blocked_source'           => __( '%s: nothing is indexed because this key is blocked. Contact support.', 'gorilla-search' ),
			/* translators: %s: the link "Connect again". */
			'todo_reconnect_shop'      => __( 'Press %s and paste your key. Your shop uses WordPress search until then.', 'gorilla-search' ),
			/* translators: %s: the link "Connect again". */
			'todo_reconnect_site'      => __( 'Press %s and paste your key. Your site uses WordPress search until then.', 'gorilla-search' ),
			'todo_no_search_plan'      => __( 'Your key no longer includes the search service. Connect again with the key of a Gorilla Search plan, or connect your own Typesense server.', 'gorilla-search' ),
			'todo_store_unknown'       => __( 'Disconnect on the Connection tab, then connect again with your key.', 'gorilla-search' ),
			// The notices of a key without the search service, of a kept key forgotten, and of a connection made again.
			'no_plan_switch'           => __( 'This key does not include the search service, so it cannot move this site to a plan. Paste the key of a Gorilla Search plan.', 'gorilla-search' ),
			'no_plan_connect'          => __( 'This key does not include the search service, so it cannot connect this site to it. Paste the key of a Gorilla Search plan, or get a free key.', 'gorilla-search' ),
			'no_plan_stop_shop'        => __( 'Your key no longer includes the search service, so your products are no longer sent to search and your shop uses WordPress search. Get a Gorilla Search plan from gorillaplugins.com, or connect your own Typesense server.', 'gorilla-search' ),
			'no_plan_stop_site'        => __( 'Your key no longer includes the search service, so your content is no longer sent to search and your site uses WordPress search. Get a Gorilla Search plan from gorillaplugins.com, or connect your own Typesense server.', 'gorilla-search' ),
			'other_used'               => __( 'This site no longer keeps the key from its last connection.', 'gorilla-search' ),
			/* translators: %s: the date this site was connected again, in the site's date format. */
			'connected_again'          => __( 'Your key connected this site again on %s, from a reinstall or a copy of the site. Search here is not affected.', 'gorilla-search' ),
			// The disconnect notice when the service did not confirm the release, the Connection tab's key row, and
			// what deleting or deactivating the plugin keeps (Settings > When you delete the plugin).
			'held_note'                => __( 'gorillaplugins.com did not confirm that this site was given back, so it may still count under your key: free it in your account if you need the site elsewhere.', 'gorilla-search' ),
			'key_row'                  => __( 'Key', 'gorilla-search' ),
			'key_row_tip'              => __( 'The key this site connected with; only its last four characters show.', 'gorilla-search' ),
			'deactivate_keeps'         => __( 'Deactivating the plugin keeps your settings, connection and key.', 'gorilla-search' ),
			'delete_off_tip'           => __( 'Off: deleting the plugin keeps your settings, connection and key, and your site keeps its place in your plan.', 'gorilla-search' ),
			'delete_on_line'           => __( 'Delete all data is on: deleting the plugin removes its settings, connection and key. Only an administrator can change this.', 'gorilla-search' ),
			'delete_off_line'          => __( 'Delete all data is off: deleting the plugin keeps its settings, connection and key. Only an administrator can change this.', 'gorilla-search' ),
			// Help's and Connection's line for the key stored (Page::licence_line()).
			/* translators: %s: the key, masked to its last four characters, such as *****572b. */
			'licence_line'             => __( 'The key %s', 'gorilla-search' ),
			/* translators: 1: the key, masked to its last four characters, such as *****572b, 2: the plan's name, such as Large. */
			'licence_line_plan'        => __( 'The key %1$s (Gorilla Search %2$s plan)', 'gorilla-search' ),
			/* translators: 1: the key, masked to its last four characters, 2: the plan's name, such as "Own server, 2 CPU". */
			'licence_line_own'         => __( 'The key %1$s (Gorilla Search: %2$s)', 'gorilla-search' ),
			'licence_stored'           => __( 'A key is stored.', 'gorilla-search' ),
		);
	}
}
