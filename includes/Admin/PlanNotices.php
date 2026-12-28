<?php
/**
 * File: includes/Admin/PlanNotices.php
 * Version: 0.1.24
 * Description: The free plan's notices and the plan's connect and size words: words() is the one table of their
 *              words, so they change in one place. What it shows:
 *                - near_line(): near the plan's items cap (from NEAR_FROM percent of it up to the cap), one line above
 *                  the tabs in the upgrade line's style, hidden for good on this site by its Hide (handle_dismiss(),
 *                  admin-post gorilla_search_dismiss_cap_line, the page's capability and its nonce);
 *                - past_line(): past the cap, one line inside Overview's live card where "plan ends soon" goes, as long
 *                  as it is true (no Hide): what is in search and how many of the oldest items the cap leaves out;
 *                - licence_notice(): the service's size notices index_near_full and index_full, full
 *                  with how long it has lasted, nearly full without a percent when the answer gave none;
 *                - products_left: Status's problem line when the products collection a paid plan left on the server
 *                  could not be deleted after a change to the free plan (Index\Indexer::drop_products());
 *                - products_line(): on Settings, where the products choice is, that product search needs a paid plan
 *                  (Pro with WooCommerce on the free plan, whose service has no products collection); the filter
 *                  gorilla_search_products_line lets Pro on the free plan's key print its own line in its place (the
 *                  license key), and the near line's link passes through gorilla_search_limit_link, as the red card's;
 *                - connect_notice(): a connect the free plan's gate refused (not_open, with the date the service
 *                  named, else no date, and always the plans), the service's busy wait (too_many_requests), a second
 *                  free key on one site (ControlPlane::FREE_KEY_TAKEN: replace it while the site is still connected,
 *                  else support) and its replacement's outcomes (a result not known, or with Connect::STOPPED a
 *                  replacement whose new search key could do more, so search is stopped until the site connects
 *                  again), and the connect and rebuild errors written in the
 *                  approved pattern (busy, service_unreachable, save_failed, bad_answer, rebuild_not_now): each a bold
 *                  line that says what happened, then a plain line why and what to do (the notice's fifth item, the
 *                  lead, which the message starts with; Page::print_notice() prints it bold);
 *                - free_key_notice(): that second free key's alert, with "Replace the old key with mine" for an
 *                  administrator while the site is still connected (Connect::replace_offer());
 *                - a 429 on connect worded by the service's reason (ControlPlane::REASONS; none or another: neutral
 *                  words), each with the real wait, in seconds under a minute (wait_words()), never "taking many new
 *                  connections"; a free key pasted on a paid plan (paid_plan_active);
 *                - the service's refusal codes and reasons, with_support_code()'s reference line and the service's
 *                  limits (the class's docblock says how).
 *              The counts are Status::numbers()' (no request to the search server; the count of everything published
 *              is kept until the next build or daily check). The near and past words name the free plan only on it
 *              (Cap::free_plan()); a paid plan with an items cap reads "your plan" (near_plan, past_plan).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;
use GorillaSearch\Core\ControlPlane;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Request;
use GorillaSearch\Plugin;

/**
 * The plan's notices and their words.
 *
 * For the service's refusals: a 503 on connect is worded by its reason
 * (ControlPlane::UNAVAILABLE_REASONS), never as a bad key or "busy"; the 429 reasons licence_budget and
 * site_stores_in_use have their own words; 403 site_not_allowed is worded by its reason (active_elsewhere,
 * token_store_in_use, each naming the site); an answer this version does not know is "refused"; the 7 days' notices
 * site_removed, licence_unknown and licence_elsewhere and the stops after them (site_gone, licence_gone,
 * site_not_allowed) are in licence_notice(); every wait is said as given, in seconds under a minute (wait_words(),
 * the refusal's own wait first). with_support_code(): a refusal where support may be needed (SUPPORT_REFERENCE, the
 * one list) gets the small line "Support reference: GS-..." (the notice's sixth item); a self-explaining one shows
 * only its message; Copy for support always carries the code (Status::failed_connect_lines()). Every string added or
 * changed for it says what happened and what the site's owner can do next.
 *
 * The control plane's security fixes: the 429 reasons licence_checks, unlisted_budget, refused_budget ("could not
 * check right now") and free_pace; a 400 bad_request with the reason site_address (the refused notice by its reason,
 * accents and other alphabets included); key_pace's new numbers; local_sites_full's new meaning; the store_unknown
 * notice with the reason not_built (a free index released because it was never built); just_changed(), the wait of a
 * repeated licence_ended, no_search_plan, site_has_free_key or site_not_allowed refusal after their usual words; and
 * press_words(): the waits of PRESS_AGAIN and just_changed() tell the person to press Connect again, since the
 * plugin never presses again by itself.
 */
final class PlanNotices {

	/** The admin-post action and nonce action of Hide on the near-the-cap line. */
	const HIDE_NEAR = 'gorilla_search_dismiss_cap_line';

	/** Set once the near-the-cap line is hidden: a site option, as the upgrade line's. */
	const NEAR_HIDDEN = 'gorilla_search_cap_line_hidden';

	/** The near-the-cap line shows from this percent of the cap (900 items of 1,000). */
	const NEAR_FROM = 90;

	/** The reasons whose wait says "Press Connect again in ..." (press_words()): 429s, and the 403 local_sites_full. */
	const PRESS_AGAIN = array( 'free_pace', 'refused_budget', 'network_budget', 'licence_budget', 'licence_checks', 'unlisted_budget', 'key_pace', 'local_sites_full' );

	/**
	 * The rule on support codes (proposed, not yet decided): the refusals where support may be needed show
	 * the line "Support reference: GS-..."; every other refusal (wrong key, in use elsewhere, expired: it explains
	 * itself) shows only its message. An entry is a notice code (whatever the reason) or "code:reason" (that reason
	 * only; "code:" for none or a reason this version does not know). The one list: change it here only.
	 */
	const SUPPORT_REFERENCE = array(
		// The service down or at fault, a setting of ours, no room: support may be needed.
		'unavailable:',
		'unavailable:licence_server_down',
		'unavailable:no_room',
		'unavailable:misconfigured',
		'unavailable:service_fault',
		// A wait the plugin cannot explain, and one only support can end.
		'too_many_requests:',
		'too_many_requests:site_stores_in_use',
		// A licence's new sites past any rollout's pace: support can start its count again.
		'too_many_requests:licence_pace',
		// One key's checks over all its sites past any rollout's pace: support may help a real rollout.
		'too_many_requests:licence_checks',
		// Blocked: support is the way out.
		'blocked',
		'blocked_key',
		// Another free key on this site: support, with the code that tells it what happened.
		ControlPlane::FREE_KEY_TAKEN,
		// Unexpected.
		'refused',
		'replace_refused',
	);

	/**
	 * The one table of the plan notices' words. Each entry is one whole sentence or link text for translators.
	 *
	 * @param string $key   The entry.
	 * @param int    $count A count the entry says: the items published (near, past_lead, past), the percent
	 *                      (index_near_full), days (full_for).
	 * @param int    $cap   The plan's items cap (near, past_lead, past).
	 * @return string '' for an unknown entry.
	 */
	public static function words( $key, $count = 0, $cap = 0 ) {
		$count = max( 0, (int) $count );
		$cap   = max( 0, (int) $cap );
		$left  = max( 0, $count - $cap );
		switch ( (string) $key ) {
			case 'near':
				/* translators: 1: how many items the site has published, 2: the free plan's limit of items. */
				return sprintf( __( 'Your site has %1$s published items; the free plan searches up to %2$s. Past that, the newest %2$s stay in search and search goes on.', 'gorilla-search' ), number_format_i18n( $count ), number_format_i18n( $cap ) );
			case 'near_plan':
				/* translators: 1: how many items the site has published, 2: the plan's limit of items. */
				return sprintf( __( 'Your site has %1$s published items; your plan searches up to %2$s. Past that, the newest %2$s stay in search and search goes on.', 'gorilla-search' ), number_format_i18n( $count ), number_format_i18n( $cap ) );
			case 'past_lead':
				/* translators: 1: how many items are in search (the plan's limit), 2: how many items the site has. */
				return sprintf( __( '%1$s of your %2$s items are in search.', 'gorilla-search' ), number_format_i18n( $cap ), number_format_i18n( $count ) );
			case 'past':
				/* translators: 1: the free plan's limit of items, 2: how many of the oldest items are left out of search. */
				return sprintf( _n( 'The free plan searches up to %1$s: the newest are kept, and the %2$s oldest is left out.', 'The free plan searches up to %1$s: the newest are kept, and the %2$s oldest are left out.', $left, 'gorilla-search' ), number_format_i18n( $cap ), number_format_i18n( $left ) );
			case 'past_plan':
				/* translators: 1: the plan's limit of items, 2: how many of the oldest items are left out of search. */
				return sprintf( _n( 'Your plan searches up to %1$s: the newest are kept, and the %2$s oldest is left out.', 'Your plan searches up to %1$s: the newest are kept, and the %2$s oldest are left out.', $left, 'gorilla-search' ), number_format_i18n( $cap ), number_format_i18n( $left ) );
			case 'see_plans':
				return __( 'See the plans', 'gorilla-search' );
			case 'hide':
				return __( 'Hide', 'gorilla-search' );
			case 'hide_near':
				return __( 'this line', 'gorilla-search' );
			case 'index_near_full':
				/* translators: %s: how full the search index is, in percent of the plan's size. */
				return sprintf( __( 'Your search index is %s%% full for your plan. When it is full, new and changed items wait until the daily check finds room again; search keeps working.', 'gorilla-search' ), number_format_i18n( $count ) );
			case 'index_near_full_unknown':
				return __( 'Your search index is nearly full for your plan. When it is full, new and changed items wait until the daily check finds room again; search keeps working.', 'gorilla-search' );
			case 'products_left':
				return __( 'Products: the product index from your paid plan is still on the search server, where nothing updates it any more. The daily check tries again to delete it.', 'gorilla-search' );
			case 'index_full':
				return __( 'Your search index is full for your plan, so new and changed items are not sent to search for now; deleted items still leave it. Search keeps working. Choose a larger plan, or search fewer content types.', 'gorilla-search' );
			case 'full_for':
				/* translators: %s: for how many days the search index has been full. */
				return sprintf( _n( 'It has been full for %s day.', 'It has been full for %s days.', $count, 'gorilla-search' ), number_format_i18n( $count ) );
			case 'products_paid':
				return __( 'Product search needs a paid plan. On the free plan, your shop\'s searches that include products use WordPress search.', 'gorilla-search' );
			case 'not_open_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: your plan does not take new sites yet.', 'gorilla-search' );
			case 'not_open':
				$words = __( 'The key you pasted is fine and nothing is wrong with your site: your site keeps using WordPress search.', 'gorilla-search' );
				return $words;
			case 'free_key_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this site already has another free key.', 'gorilla-search' );
			case 'free_key_support':
				return __( 'One site has one free key. Paste that one: it is in your welcome email. Cannot find it? Contact support.', 'gorilla-search' );
			case 'free_key_replace':
				return __( 'One site has one free key. Paste that one: it is in your welcome email. Or replace it with the key you pasted.', 'gorilla-search' );
			case 'free_key_button':
				return __( 'Replace the old key with mine', 'gorilla-search' );
			case 'replace_expired_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not replaced: the request is no longer valid.', 'gorilla-search' );
			case 'replace_expired':
				return __( 'The key you pasted is kept for ten minutes, and only while this site stays connected as it was. Nothing was changed. Paste the key again, then replace.', 'gorilla-search' );
			case 'replace_refused_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not replaced: our service did not accept the replacement.', 'gorilla-search' );
			case 'replace_refused':
				return __( 'Nothing was changed: this site keeps the old key and its search. Try again later; if it still fails, contact support.', 'gorilla-search' );
			case 'replace_wait_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not replaced yet: the Gorilla Search service is busy.', 'gorilla-search' );
			case 'replace_wait':
				return __( 'Nothing was changed, and the key you pasted is kept for a few more minutes. Try again in a minute with Replace and connect.', 'gorilla-search' );
			case 'replace_unknown_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Replace result unknown: the outcome at the Gorilla Search service could not be confirmed.', 'gorilla-search' );
			case 'replace_unknown':
				return __( 'The replacement may have gone through. Gorilla Search asks the service now, in the background: in a few minutes the Connection tab shows the key this site uses. Wait for that before you try again.', 'gorilla-search' );
			case 'replace_stopped_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Search stopped: the Gorilla Search service replaced the old key but sent a search key that can do more than search.', 'gorilla-search' );
			case 'replace_stopped':
				return __( 'Shoppers\' browsers receive that key, so it was not stored, and the old keys no longer work: your site uses WordPress search until it is connected again. Gorilla Search asks the service again now, in the background; you can also connect again with the key you pasted. If it keeps happening, contact support.', 'gorilla-search' );
			case 'replace_in_progress_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not replaced yet: a replacement is already in progress.', 'gorilla-search' );
			case 'replace_in_progress':
				return __( 'It was started a moment ago, from this page or another tab. Wait a minute, then open the Connection tab to see the result.', 'gorilla-search' );
			case 'replaced_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Done: the old free key was replaced.', 'gorilla-search' );
			case 'busy_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the Gorilla Search service did not answer in time.', 'gorilla-search' );
			case 'busy':
				return __( 'Nothing was changed, and your site keeps the search it had. Try again in a few minutes; if it still fails after an hour, contact support.', 'gorilla-search' );
			case 'service_unreachable_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: our service could not reach the search server it chose for this site.', 'gorilla-search' );
			case 'service_unreachable':
				return __( 'This is on our side, not yours, and nothing was changed on your site. Try again in a few minutes; if it still fails after an hour, contact support.', 'gorilla-search' );
			case 'save_failed_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: WordPress could not save the connection in its database.', 'gorilla-search' );
			case 'save_failed':
				return __( 'Nothing was changed, and your site keeps the search it had. Try again; if it fails again, ask your host to check the database\'s free space and write access, then contact support.', 'gorilla-search' );
			case 'bad_answer_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the Gorilla Search service sent an answer this version does not understand.', 'gorilla-search' );
			case 'bad_answer':
				return __( 'Nothing was changed on your site. Update the plugin on the Plugins screen, then try again; if no update is offered, contact support.', 'gorilla-search' );
			case 'rebuild_stopped_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not rebuilt: Gorilla Search is stopped, so nothing can be sent to the search server.', 'gorilla-search' );
			case 'rebuild_stopped':
				return __( 'The card on Overview says why and what to do. Once search runs again, rebuild from here.', 'gorilla-search' );
			case 'rebuild_unconnected_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not rebuilt: this site is not connected.', 'gorilla-search' );
			case 'rebuild_unconnected':
				return __( 'Connect it first, then rebuild.', 'gorilla-search' );
			case 'support':
				return __( 'Support', 'gorilla-search' );
			case 'paid_plan_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this site uses a paid Gorilla Search plan.', 'gorilla-search' );
			case 'paid_plan':
				return __( 'The key you pasted is a free key, and a free key never replaces a paid plan by itself. Nothing was changed: your paid plan, its key and its search stay as they are. To use the free key on this site instead, disconnect first on the Connection tab, then connect with the free key.', 'gorilla-search' );
			case 'connection_tab':
				return __( 'Connection', 'gorilla-search' );
			case 'support_reference':
				// The small line under a refusal that support may need to look into.
				/* translators: %s: the support code the Gorilla Search service gave this refusal, such as GS-K7Q2M9. */
				return __( 'Support reference: %s', 'gorilla-search' );
			case 'wait_retry_now_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service could not check the key at this very moment.', 'gorilla-search' );
			case 'wait_retry_now':
				return __( 'The key and your site are fine, and nothing was changed.', 'gorilla-search' );
			case 'wait_store_hourly_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this site has connected many times in the last hour.', 'gorilla-search' );
			case 'wait_store_hourly':
				return __( 'The key is fine, and a site that is connected keeps its search meanwhile.', 'gorilla-search' );
			case 'wait_site_daily_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the key has started a new search index for this site many times today.', 'gorilla-search' );
			case 'wait_site_daily':
				return __( 'This limit protects a key that got into the wrong hands. The key you used is fine.', 'gorilla-search' );
			case 'wait_licence_hourly_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: your plan has connected many new sites in the last hour.', 'gorilla-search' );
			case 'wait_licence_daily_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: your plan has connected many new sites today.', 'gorilla-search' );
			case 'wait_licence_hourly':
			case 'wait_licence_daily':
				return __( 'The sites already connected keep working.', 'gorilla-search' );
			case 'wait_bad_attempts_lead':
				// Counted per network and site, so a shared network's other tenants may cause it.
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: many keys that do not exist were sent for this site from its server\'s network in the last hour.', 'gorilla-search' );
			case 'wait_bad_attempts':
				return __( 'The network may be shared with other sites, so this need not be anything you did: new keys for this site are checked slowly for a while. A key bought or signed up for on gorillaplugins.com is never held up.', 'gorilla-search' );
			case 'wait_address_rate_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: this server sent many connection requests in the last minute.', 'gorilla-search' );
			case 'wait_address_rate':
				return __( 'The key is fine, and nothing was changed.', 'gorilla-search' );
			case 'wait_key_pace_lead':
				// The service's limits on new search indexes started by one key, in its own numbers.
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the key has started many new search indexes for this site in a short time (30 in 10 minutes or 120 in an hour).', 'gorilla-search' );
			case 'wait_key_pace':
				return __( 'The key is fine. A connect that keeps the site\'s search index is not counted.', 'gorilla-search' );
			// From here to the end of the table: the service's other refusals and the 7 days' notices, each lead saying what
			// happened and the line after it what to do.
			case 'wait_licence_budget_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service checked many keys from all sites in the last minute.', 'gorilla-search' );
			case 'wait_licence_budget':
				return __( 'This is a limit of the service itself, not of the key you pasted: the key is fine, and nothing was changed.', 'gorilla-search' );
			case 'wait_site_stores_in_use_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this key\'s search indexes for this site are all in use.', 'gorilla-search' );
			case 'wait_site_stores_in_use':
				return __( 'Copies of this site at the same address (a staging copy, a second install) still use them. Disconnect Gorilla Search on the copies you no longer need, then connect again; if there are none, contact support.', 'gorilla-search' );
			case 'unavailable_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the Gorilla Search service could not take a new connection just now.', 'gorilla-search' );
			case 'unavailable_licence_server_down_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: gorillaplugins.com, which checks keys, did not answer just now.', 'gorilla-search' );
			case 'unavailable_licence_server_down':
				return __( 'The key you pasted was not checked, so nothing is wrong with it, and nothing was changed: a site that is connected keeps its search.', 'gorilla-search' );
			case 'unavailable_licence_slots_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service was checking many keys at this very moment.', 'gorilla-search' );
			case 'unavailable_licence_slots':
				return __( 'The key and your site are fine, and nothing was changed.', 'gorilla-search' );
			case 'unavailable_no_room_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service has no room for a new search index just now.', 'gorilla-search' );
			case 'unavailable_no_room':
				return __( 'Our team has been told and is adding room. The key is fine, and nothing was changed.', 'gorilla-search' );
			case 'unavailable_misconfigured_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: a setting of the Gorilla Search service is wrong.', 'gorilla-search' );
			case 'unavailable_misconfigured':
				return __( 'This is on our side, not yours, and our team has been told. The key is fine, and nothing was changed.', 'gorilla-search' );
			case 'unavailable_keys_recent_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: this site\'s search keys were changed less than an hour ago.', 'gorilla-search' );
			case 'unavailable_keys_recent':
				return __( 'Your site keeps the keys it has, and its search keeps working.', 'gorilla-search' );
			case 'unavailable_service_fault_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service had a fault on its side.', 'gorilla-search' );
			case 'unavailable_service_fault':
				return __( 'This is on our side, not yours, and nothing was changed on your site. If it happens again after the wait, contact support.', 'gorilla-search' );
			case 'elsewhere':
				return __( 'Remove that site in your account (Manage sites), or disconnect Gorilla Search there, then connect here again: it works at once.', 'gorilla-search' );
			case 'elsewhere_unnamed':
				return __( 'Remove a site you no longer use in your account (Manage sites), or disconnect Gorilla Search there, then connect here again: it works at once.', 'gorilla-search' );
			case 'in_use_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. %s: the other site's address. */
				return __( 'Not connected: this site\'s search index is still in use at %s.', 'gorilla-search' );
			case 'in_use_unnamed_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this site\'s search index is still in use at another site.', 'gorilla-search' );
			case 'in_use':
				return __( 'Disconnect Gorilla Search there, or remove that site in your account (Manage sites), then connect here again. Otherwise the search index can move here once that site stops using it.', 'gorilla-search' );
			case 'refused_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: the Gorilla Search service refused the connection for a reason this version does not know.', 'gorilla-search' );
			case 'refused':
				return __( 'Nothing was changed on your site. Update the plugin on the Plugins screen, then try again; if it still fails, contact support.', 'gorilla-search' );
			case 'replace_asked_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not replaced yet: the Gorilla Search service asked this site to wait.', 'gorilla-search' );
			case 'replace_asked':
				return __( 'Nothing was changed, and the key you pasted is kept for a few more minutes.', 'gorilla-search' );
			case 'site_removed':
				/* translators: %s: the date this site's search stops, in the site's date format. */
				return __( 'This site was removed in your account (Manage sites), so its Gorilla Search stops on %s. To keep it, connect again: that adds the site back.', 'gorilla-search' );
			case 'site_removed_soon':
				return __( 'This site was removed in your account (Manage sites), so its Gorilla Search stops soon. To keep it, connect again: that adds the site back.', 'gorilla-search' );
			case 'licence_unknown':
				/* translators: %s: the date this site's search stops, in the site's date format. */
				return __( 'gorillaplugins.com no longer knows the key this site is connected with, so its Gorilla Search stops on %s. Connect again with a valid key from your account.', 'gorilla-search' );
			case 'licence_unknown_soon':
				return __( 'gorillaplugins.com no longer knows the key this site is connected with, so its Gorilla Search stops soon. Connect again with a valid key from your account.', 'gorilla-search' );
			case 'licence_elsewhere':
				/* translators: %s: the date this site's search stops, in the site's date format. */
				return __( 'Your plan is in use on as many other sites as it allows, so this site\'s Gorilla Search stops on %s. Remove a site you no longer use in your account (Manage sites), or choose a plan with more sites.', 'gorilla-search' );
			case 'licence_elsewhere_soon':
				return __( 'Your plan is in use on as many other sites as it allows, so this site\'s Gorilla Search stops soon. Remove a site you no longer use in your account (Manage sites), or choose a plan with more sites.', 'gorilla-search' );
			case 'site_gone':
				return __( 'This site was removed in your account (Manage sites), so Gorilla Search is off here and this site uses WordPress search. Connect again to add the site back.', 'gorilla-search' );
			case 'licence_gone':
				return __( 'gorillaplugins.com no longer knows the key this site was connected with, so Gorilla Search is off here and this site uses WordPress search. Connect again with a valid key from your account.', 'gorilla-search' );
			case 'site_not_allowed':
				return __( 'Your plan is in use on as many other sites as it allows, so Gorilla Search is off here and this site uses WordPress search. Remove a site you no longer use in your account (Manage sites), then connect again.', 'gorilla-search' );
			case 'connect_again':
				return __( 'Connect again', 'gorilla-search' );
			// The service's limits on how fast one key connects new sites, and on one network's connects.
			case 'wait_licence_pace_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this key connected new sites faster than any rollout (200 in 10 minutes or 500 in a day).', 'gorilla-search' );
			case 'wait_licence_pace':
				return __( 'The sites already connected keep working. If this is a real rollout, contact support.', 'gorilla-search' );
			case 'wait_network_budget_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: many new keys were checked from this server\'s network in this minute.', 'gorilla-search' );
			case 'wait_network_budget':
				return __( 'The key and your site are fine, and nothing was changed: the network may be shared with other sites.', 'gorilla-search' );
			case 'local_full_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. %s: the oldest development or staging site's address. */
				return __( 'Not connected: this key\'s development and staging sites are all in use (the one used longest ago: %s).', 'gorilla-search' );
			case 'local_full_unnamed_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this key\'s development and staging sites are all in use.', 'gorilla-search' );
			case 'local_full':
				// What to do when the development and staging sites are full; a copy that stopped contacting the service makes room by itself.
				return __( 'Disconnect Gorilla Search on one you no longer use, then connect here again. Or wait: a copy whose Gorilla Search has not contacted our service for 2 days makes room by itself.', 'gorilla-search' );
			case 'not_issued_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: this key is not in our list of issued keys yet.', 'gorilla-search' );
			case 'not_issued':
				return __( 'If you received it a moment ago, try again shortly; otherwise check the key in your account.', 'gorilla-search' );
			// The service's limits on key checks, unknown sites, refusals and free keys, and a refused site address.
			case 'wait_licence_checks_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: this key was checked with gorillaplugins.com many times in a short while, from all its sites together (30 in a minute or 300 in an hour).', 'gorilla-search' );
			case 'wait_licence_checks':
				return __( 'That is faster than any rollout needs, so the service waits before it checks the key again. The sites already connected keep working. If you are rolling out to many sites at once, contact support.', 'gorilla-search' );
			case 'wait_unlisted_budget_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service checked many new keys in this minute.', 'gorilla-search' );
			case 'wait_unlisted_budget':
				return __( 'This is a limit of the service for all sites together, not a verdict on the key you pasted, and nothing was changed.', 'gorilla-search' );
			case 'site_address_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected: this site\'s address has a character that gorillaplugins.com reads in more than one way.', 'gorilla-search' );
			case 'site_address':
				return __( 'It may be a space, +, %, : or similar after the domain, or a letter with an accent or from another alphabet, in the domain or after it. Nothing was changed. Use the site\'s address with plain letters as the Site Address in Settings > General (for an international domain, its xn-- form), then connect again; if the address must stay as it is, contact support.', 'gorilla-search' );
			case 'wait_refused_budget_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: gorillaplugins.com could not check this key right now.', 'gorilla-search' );
			case 'wait_refused_budget':
				return __( 'Nothing was changed on your site.', 'gorilla-search' );
			case 'wait_free_pace_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: this free key has been connected on many new sites in a short time (10 in an hour or 30 in a day).', 'gorilla-search' );
			case 'wait_free_pace':
				return __( 'A free key is for one site: its local and staging copies do not count, and connecting the same site again does not count either. Nothing was changed.', 'gorilla-search' );
			case 'store_not_built':
				return __( 'The Gorilla Search service released this site\'s free connection: it was made more than a day ago, but its search index was never built. Gorilla Search could not connect again by itself yet. Disconnect on the Connection tab, then connect again: the index is built right after.', 'gorilla-search' );
			case 'wait_other_lead':
				/* translators: the bold first sentence of a notice; the next sentences follow it in the same paragraph. */
				return __( 'Not connected yet: the Gorilla Search service asked this site to wait before it connects.', 'gorilla-search' );
			case 'wait_other':
				return __( 'Nothing was changed.', 'gorilla-search' );
		}
		return '';
	}

	/**
	 * The plan's items cap and the count of everything published (content), while a capped plan is connected and the
	 * count could be read; null otherwise.
	 *
	 * @return array{count:int,cap:int}|null
	 */
	public static function cap_state() {
		$cap = Cap::items();
		if ( $cap < 1 ) {
			return null;
		}
		$numbers = Status::numbers();
		if ( ! isset( $numbers['content']['shop'] ) || (int) $numbers['content']['shop'] < 0 ) {
			return null;
		}
		return array(
			'count' => (int) $numbers['content']['shop'],
			'cap'   => $cap,
		);
	}

	/**
	 * Whether the near-the-cap line applies now: from NEAR_FROM percent of the cap up to the cap itself.
	 *
	 * @param array{count:int,cap:int}|null $state cap_state().
	 * @return bool
	 */
	public static function is_near( $state ) {
		return is_array( $state ) && $state['count'] <= $state['cap'] && $state['count'] * 100 >= $state['cap'] * self::NEAR_FROM;
	}

	/**
	 * Whether the past-the-cap line applies now: more published than the cap keeps.
	 *
	 * @param array{count:int,cap:int}|null $state cap_state().
	 * @return bool
	 */
	public static function is_past( $state ) {
		return is_array( $state ) && $state['count'] > $state['cap'];
	}

	/**
	 * Whether near_line() prints on this view: a tab, the line not hidden, near the cap. Another line that would say
	 * the same above the tabs reads it (Pro's line on the free key).
	 *
	 * @param string $view The view shown.
	 * @return bool
	 */
	public static function near_shows( $view ) {
		return in_array( $view, Page::TABS, true ) && 'hidden' !== get_option( self::NEAR_HIDDEN, '' ) && self::is_near( self::cap_state() );
	}

	/**
	 * The near-the-cap line above the tabs, on the tabs only, until hidden for good on this site.
	 *
	 * @param string $view The view shown (Hide returns to it).
	 */
	public static function near_line( $view ) {
		if ( ! self::near_shows( $view ) ) {
			return;
		}
		$state = self::cap_state();
		if ( ! is_array( $state ) ) {
			return;
		}
		$hide = add_query_arg(
			array(
				'action' => self::HIDE_NEAR,
				'tab'    => $view,
			),
			admin_url( 'admin-post.php' )
		);
		// The plans, a new tab.
		$action = Page::new_tab_link( Links::PLANS, self::words( 'see_plans' ) );
		printf(
			'<p class="gd-upgrade-line">%1$s %2$s <a href="%3$s">%4$s<span class="screen-reader-text"> %5$s</span></a></p>',
			esc_html( self::words( Cap::free_plan() ? 'near' : 'near_plan', $state['count'], $state['cap'] ) ),
			wp_kses( $action, Page::allowed_html() ),
			esc_url( wp_nonce_url( $hide, self::HIDE_NEAR ) ),
			esc_html( self::words( 'hide' ) ),
			esc_html( self::words( 'hide_near' ) )
		);
	}

	/**
	 * The past-the-cap line inside Overview's live card, as long as it is true.
	 */
	public static function past_line() {
		$state = self::cap_state();
		if ( ! self::is_past( $state ) ) {
			return;
		}
		printf(
			'<p class="gd-plan-ends"><strong>%1$s</strong> %2$s ',
			esc_html( self::words( 'past_lead', $state['count'], $state['cap'] ) ),
			esc_html( self::words( Cap::free_plan() ? 'past' : 'past_plan', $state['count'], $state['cap'] ) )
		);
		Page::print_link( Links::PLANS, self::words( 'see_plans' ) );
		echo '</p>';
	}

	/**
	 * The service's size notice kept by the daily check, in the page's notice shape; null for any
	 * other notice.
	 *
	 * @param array $notice One of Core\Licence::notices(): a size notice, an ending notice of the 7 days or a stop
	 *                      after them.
	 * @return array{0:string,1:string,2:string,3:string}|null Kind, message, a link's address and text.
	 */
	public static function licence_notice( array $notice ) {
		$code = isset( $notice['code'] ) ? (string) $notice['code'] : '';
		$back = array( Page::url( 'reconnect' ), self::words( 'connect_again' ) );
		$mine = array( Links::ACCOUNT, Page::account_words() );
		if ( in_array( $code, array( 'site_removed', 'licence_unknown', 'licence_elsewhere' ), true ) ) {
			// The 7 days before the service disconnects the store, by cause: never that a plan ends. The
			// date while it is ahead; otherwise "soon" (search still works).
			$until = isset( $notice['until'] ) ? (int) $notice['until'] : 0;
			$words = $until > time() ? sprintf( self::words( $code ), wp_date( (string) get_option( 'date_format' ), $until ) ) : self::words( $code . '_soon' );
			$link  = 'licence_elsewhere' === $code ? $mine : $back;
			return array( 'warning', $words, $link[0], $link[1] );
		}
		if ( in_array( $code, array( 'site_gone', 'licence_gone', 'site_not_allowed' ), true ) ) {
			// The service ended the store after those 7 days: search is WordPress's until the way out is taken.
			$link = 'site_not_allowed' === $code ? $mine : $back;
			return array( 'error', self::words( $code ), $link[0], $link[1] );
		}
		if ( 'index_near_full' === $code ) {
			// -1: the service gave no percent (never "0% full").
			$percent = isset( $notice['percent'] ) ? (int) $notice['percent'] : -1;
			return array( 'warning', $percent < 0 ? self::words( 'index_near_full_unknown' ) : self::words( 'index_near_full', $percent ), Links::PLANS, self::words( 'see_plans' ) );
		}
		if ( 'store_unknown' === $code && isset( $notice['reason'] ) && 'not_built' === $notice['reason'] ) {
			// A free store released because its index was never built, and the fresh start could not connect again yet.
			return array( 'error', self::words( 'store_not_built' ), Page::url( 'connection' ), self::words( 'connection_tab' ) );
		}
		if ( 'index_full' === $code ) {
			$days = isset( $notice['since'] ) && (int) $notice['since'] > 0 ? (int) floor( max( 0, time() - (int) $notice['since'] ) / DAY_IN_SECONDS ) : 0;
			return array( 'warning', self::words( 'index_full' ) . ( $days > 0 ? ' ' . self::words( 'full_for', $days ) : '' ), Links::PLANS, self::words( 'see_plans' ) );
		}
		return null;
	}

	/**
	 * On Settings, where the products choice is: product search needs a paid plan. Shown where Pro searches products
	 * (its module and WooCommerce) and the connection is on the free plan, which has none (Plugin::products()).
	 */
	public static function products_line() {
		if ( ! Plugin::has_feature( 'products' ) || ! class_exists( 'WooCommerce', false ) || ! Cap::free_plan() ) {
			return;
		}
		printf( '<p class="description">%s</p>', esc_html( self::words( 'products_paid' ) ) );
	}

	/**
	 * The notices of a connect refused by the free plan's gate, the service's busy wait or the one-free-key rule, of
	 * that free key's replacement, and the connect and rebuild errors in the approved pattern, in the page's
	 * notice shape; null for any other code. A rewritten notice carries its lead (fifth item): the message starts with
	 * it, and the page prints it bold.
	 *
	 * @param string $code   The notice code: not_open, too_many_requests, unavailable, site_not_allowed, refused,
	 *                       ControlPlane::FREE_KEY_TAKEN, free_key_replaced, replace_expired, replace_refused,
	 *                       replace_wait, busy, service_unreachable, save_failed, bad_answer or rebuild_not_now.
	 * @param string $detail too_many_requests, unavailable: the seconds the service asked to wait (digits), or '';
	 *                       site_not_allowed: the other site; replace_wait: the seconds, or Connect::ASKED (the service
	 *                       asked to wait without saying how long), or '' (no answer); not_open: the date the plan opens
	 *                       (YYYY-MM-DD), or ''; free_key_replaced: the new key's last four characters; replace_unknown:
	 *                       Connect::STOPPED when search was stopped, or ''.
	 * @param array  $refusal The service's reason and wait (ControlPlane::refusal()): the reason chooses the words, its
	 *                        wait goes before the detail's.
	 * @return array{0:string,1:string,2?:string,3?:string,4?:string}|null Kind, message, a link's address and text, the lead.
	 */
	public static function connect_notice( $code, $detail = '', array $refusal = array() ) {
		switch ( (string) $code ) {
			case 'not_open':
				return self::told( 'info', self::words( 'not_open_lead' ), self::not_open_words( $detail ), Links::PLANS, self::words( 'see_plans' ) );
			case ControlPlane::FREE_KEY_TAKEN:
				// While the site is still connected the old key can be replaced from here; otherwise only support can.
				return self::just_changed(
					'' !== Connect::replace_offer()
						? self::told( 'error', self::words( 'free_key_lead' ), self::words( 'free_key_replace' ) )
						: self::told( 'error', self::words( 'free_key_lead' ), self::words( 'free_key_support' ), Links::SUPPORT, self::words( 'support' ) ),
					$refusal
				);
			case 'free_key_replaced':
				// The detail: the key's last four characters, then Connect::REBUILT when the index is rebuilt.
				$rebuilt = 1 === preg_match( '/^[0-9a-f]{4}' . preg_quote( Connect::REBUILT, '/' ) . '$/Di', (string) $detail );
				$last    = 1 === preg_match( '/^[0-9a-f]{4}/i', (string) $detail, $found ) && ( $rebuilt || 4 === strlen( (string) $detail ) ) ? $found[0] : '';
				$uses    = '' !== $last
					/* translators: %s: the key now used, masked to its last four characters, such as *****572b. */
					? sprintf( __( 'This site now uses the key you pasted, %s.', 'gorilla-search' ), Page::masked_key( $last ) )
					: __( 'This site now uses the key you pasted.', 'gorilla-search' );
				$index = $rebuilt
					? __( 'Search was stopped, so the search index is rebuilt from the start; your site uses WordPress search until it is complete. Your settings are kept.', 'gorilla-search' )
					: __( 'Your search index and settings stay as they were.', 'gorilla-search' );
				return self::told( 'success', self::words( 'replaced_lead' ), $uses . ' ' . $index );
			case 'replace_expired':
				return self::told( 'error', self::words( 'replace_expired_lead' ), self::words( 'replace_expired' ) );
			case 'replace_refused':
				return self::told( 'error', self::words( 'replace_refused_lead' ), self::words( 'replace_refused' ), Links::SUPPORT, self::words( 'support' ) );
			case 'replace_unknown':
				if ( Connect::STOPPED === (string) $detail ) {
					// The service replaced the key, and its new search key could do more: search is stopped.
					return self::told( 'error', self::words( 'replace_stopped_lead' ), self::words( 'replace_stopped' ), Links::SUPPORT, self::words( 'support' ) );
				}
				return self::told( 'warning', self::words( 'replace_unknown_lead' ), self::words( 'replace_unknown' ) );
			case 'replace_wait':
				if ( '' !== (string) $detail ) {
					// The service answered and asked to wait (503 or 429): never "busy".
					return self::told( 'warning', self::words( 'replace_asked_lead' ), self::words( 'replace_asked' ) . ' ' . self::wait_words( self::wait_of( Connect::ASKED === $detail ? '' : $detail, $refusal ) ) );
				}
				return self::told( 'warning', self::words( 'replace_wait_lead' ), self::words( 'replace_wait' ) );
			case 'replace_in_progress':
				return self::told( 'info', self::words( 'replace_in_progress_lead' ), self::words( 'replace_in_progress' ) );
			case 'busy':
			case 'service_unreachable':
			case 'save_failed':
				return self::told( 'error', self::words( $code . '_lead' ), self::words( $code ) );
			case 'bad_answer':
				return self::told( 'error', self::words( 'bad_answer_lead' ), self::words( 'bad_answer' ), Links::SUPPORT, self::words( 'support' ) );
			case 'rebuild_not_now':
				// One notice per cause: no connection stored at all, or one the service or the site stopped.
				return null === Connection::stored()
					? self::told( 'error', self::words( 'rebuild_unconnected_lead' ), self::words( 'rebuild_unconnected' ) )
					: self::told( 'error', self::words( 'rebuild_stopped_lead' ), self::words( 'rebuild_stopped' ) );
			case 'too_many_requests':
				// Worded by its reason, never one sentence for every cause; none or one this version does not know: neutral.
				$reason = self::reason( $refusal, ControlPlane::WAIT_REASONS );
				$reason = '' !== $reason ? $reason : 'other';
				$wait   = self::wait_of( $detail, $refusal );
				// The waits the service's notes give the person: press Connect again (nothing presses by itself).
				$wait = in_array( $reason, self::PRESS_AGAIN, true ) ? self::press_words( $wait ) : self::wait_words( $wait );
				return self::told( in_array( $reason, array( 'retry_now', 'address_rate', 'licence_budget', 'network_budget', 'bad_attempts', 'licence_checks', 'unlisted_budget', 'refused_budget', 'free_pace' ), true ) ? 'warning' : 'error', self::words( 'wait_' . $reason . '_lead' ), self::words( 'wait_' . $reason ) . ' ' . $wait );
			case 'unavailable':
				// A 503 by its reason: an outage, a full slot, no room, a setting, a fault; never a bad key, never "busy".
				$reason = self::reason( $refusal, ControlPlane::UNAVAILABLE_REASONS );
				$key    = '' !== $reason ? 'unavailable_' . $reason : 'unavailable';
				$wait   = self::wait_words( self::wait_of( $detail, $refusal ) );
				// None, or a reason this version does not know: the lead and the wait, as before.
				return self::told( in_array( $reason, array( 'licence_slots', 'keys_recent' ), true ) ? 'warning' : 'error', self::words( $key . '_lead' ), '' !== $reason ? self::words( $key ) . ' ' . $wait : $wait );
			case 'site_not_allowed':
				// The key in use elsewhere (or, with token_store_in_use, this store still in use at its own site), naming
				// the site when the service did; the way out is the account's Manage sites.
				$site  = (string) $detail;
				$named = '' !== $site ? '' : '_unnamed';
				$why   = self::reason( $refusal, ControlPlane::SITE_REASONS );
				if ( 'local_sites_full' === $why ) {
					// The licence's development and staging sites all in use: the oldest is named, the way out is to
					// disconnect one; the wait, when the service gave one, is until the first stops being in use.
					$lead = '' !== $site ? sprintf( self::words( 'local_full_lead' ), $site ) : self::words( 'local_full_unnamed_lead' );
					$wait = self::wait_of( '', $refusal );
					// One of PRESS_AGAIN: the person presses Connect again once one is free.
					$wait = '' === $wait ? '' : self::press_words( $wait );
					return self::told( 'error', $lead, self::words( 'local_full' ) . ( '' !== $wait ? ' ' . $wait : '' ) );
				}
				if ( 'token_store_in_use' === $why ) {
					$lead = '' !== $site ? sprintf( self::words( 'in_use_lead' ), $site ) : self::words( 'in_use_unnamed_lead' );
					return self::told( 'error', $lead, self::words( 'in_use' ) . ' ' . self::wait_words( self::wait_of( '', $refusal ) ), Links::ACCOUNT, Page::account_words() );
				}
				// The lead names the key in the edition's word (Texts).
				$lead = '' !== $site ? sprintf( Texts::get( 'site_not_allowed' ), $site ) : Texts::get( 'site_not_allowed_unnamed' );
				return self::just_changed( self::told( 'error', $lead, self::words( 'elsewhere' . $named ), Links::ACCOUNT, Page::account_words() ), $refusal );
			case 'refused':
				// A 400 bad_request on connect with the reason site_address has its own words; any other code
				// or reason this version does not know: the generic refusal.
				$key = 'site_address' === self::reason( $refusal, ControlPlane::REQUEST_REASONS ) ? 'site_address' : 'refused';
				return self::told( 'error', self::words( $key . '_lead' ), self::words( $key ), Links::SUPPORT, self::words( 'support' ) );
			case 'key_not_issued':
				// A 401 unknown_licence with the reason key_not_issued: the key may be a moment old, so never "not known".
				return self::told( 'warning', self::words( 'not_issued_lead' ), self::words( 'not_issued' ) . ' ' . self::wait_words( self::wait_of( '', $refusal ) ), Links::ACCOUNT, Page::account_words() );
			case 'paid_plan_active':
				return self::told( 'error', self::words( 'paid_plan_lead' ), self::words( 'paid_plan' ), Page::url( 'connection' ), self::words( 'connection_tab' ) );
		}
		return null;
	}

	/**
	 * A notice of the pattern "what happened" (the lead, printed bold) then why and what to do: the message holds both,
	 * so every reader of the message has the whole sentence.
	 *
	 * @param string $kind The kind.
	 * @param string $lead What happened.
	 * @param string $rest Why, and what to do.
	 * @param string $url  A link's address, or ''.
	 * @param string $link The link's text, or ''.
	 * @return array{0:string,1:string,2:string,3:string,4:string}
	 */
	public static function told( $kind, $lead, $rest, $url = '', $link = '' ) {
		return array( $kind, $lead . ' ' . $rest, $url, $link, $lead );
	}

	/**
	 * A refusal decided in the account (licence_ended, no_search_plan, site_has_free_key, site_not_allowed) that came
	 * with a wait (the service answers a repeat within 10 seconds of the last press from memory, with
	 * retry_after 10): its usual words, then when to press again after a change in the account, the wait as given.
	 * Without a wait, or with no notice, as it is.
	 *
	 * @param array|null $message The notice.
	 * @param array      $refusal ControlPlane::refusal()'s answer.
	 * @return array|null
	 */
	public static function just_changed( $message, array $refusal ) {
		$seconds = isset( $refusal['retry_after'] ) && is_int( $refusal['retry_after'] ) ? min( $refusal['retry_after'], ControlPlane::SHOWN_MAX ) : 0;
		if ( ! is_array( $message ) || $seconds < 1 ) {
			return $message;
		}
		if ( $seconds < 60 ) {
			/* translators: %d: a number of seconds, under a minute. */
			$words = sprintf( _n( 'If you have just changed this in your account, press Connect again in %d second.', 'If you have just changed this in your account, press Connect again in %d seconds.', $seconds, 'gorilla-search' ), $seconds );
		} else {
			$minutes = (int) ceil( $seconds / 60 );
			/* translators: %d: a number of minutes. */
			$words = sprintf( _n( 'If you have just changed this in your account, press Connect again in about %d minute.', 'If you have just changed this in your account, press Connect again in about %d minutes.', $minutes, 'gorilla-search' ), $minutes );
		}
		$message[1] .= ' ' . $words;
		return $message;
	}

	/**
	 * The refusal's reason when it is one of $known, else ''.
	 *
	 * @param array    $refusal ControlPlane::refusal()'s answer.
	 * @param string[] $known   The reasons of the code worded.
	 * @return string
	 */
	private static function reason( array $refusal, array $known ) {
		$reason = isset( $refusal['reason'] ) ? ControlPlane::reason_of( $refusal['reason'] ) : '';
		return in_array( $reason, $known, true ) ? $reason : '';
	}

	/**
	 * The wait to say: the refusal's own (as given, up to ControlPlane::SHOWN_MAX), else the notice's detail.
	 *
	 * @param string $detail  The seconds in the redirect's detail, or ''.
	 * @param array  $refusal ControlPlane::refusal()'s answer.
	 * @return string Digits, or ''.
	 */
	private static function wait_of( $detail, array $refusal ) {
		return isset( $refusal['retry_after'] ) && is_int( $refusal['retry_after'] ) && $refusal['retry_after'] > 0 ? (string) $refusal['retry_after'] : (string) $detail;
	}

	/**
	 * Whether a refused notice shows its support reference: its code, or its code with the refusal's reason ("code:"
	 * for none), is in SUPPORT_REFERENCE. A success never does.
	 *
	 * @param string $code    The notice code.
	 * @param array  $refusal ControlPlane::refusal()'s answer.
	 * @return bool
	 */
	public static function shows_reference( $code, array $refusal ) {
		$reason = isset( $refusal['reason'] ) ? ControlPlane::reason_of( $refusal['reason'] ) : '';
		return in_array( (string) $code, self::SUPPORT_REFERENCE, true ) || in_array( $code . ':' . $reason, self::SUPPORT_REFERENCE, true );
	}

	/**
	 * The words of not_open after its lead: with the date the plan opens when the service named a valid one that has not
	 * passed (ControlPlane::opens_date(), read again here), in the site's date format; otherwise no date at all. In Pro
	 * both end with the way on now, a paid plan (the link is the notice's); the free edition leaves that sentence out.
	 *
	 * @param string $detail The date, YYYY-MM-DD, or ''.
	 * @return string
	 */
	private static function not_open_words( $detail ) {
		$date = ControlPlane::opens_date( $detail );
		// A calendar date, not a moment: read and shown in UTC, so no time zone moves it to another day; one that has
		// passed in the site's own day says nothing about a date.
		$day = '' !== $date ? strtotime( $date . ' 00:00:00 UTC' ) : false;
		if ( false !== $day && $date >= wp_date( 'Y-m-d' ) ) {
			$utc   = new \DateTimeZone( 'UTC' );
			$words = sprintf(
				/* translators: %s: the date the plan opens to new sites, in the site's date format. */
				__( 'Free keys are expected to open on %s. The key you pasted is fine, and your site keeps using WordPress search until then.', 'gorilla-search' ),
				wp_date( (string) get_option( 'date_format' ), $day, $utc )
			);
			return $words;
		}
		return self::words( 'not_open' );
	}

	/**
	 * The alert of another free key on this site (the redirect's notice), with its button for an administrator while
	 * the site is still connected: "Replace the old key with mine" opens the confirm step (Page::url( 'replace' )),
	 * which changes nothing by itself.
	 *
	 * @param string $id      The element's id.
	 * @param array  $refusal The refused connect's reason and support code (ControlPlane::refusal()).
	 */
	public static function free_key_notice( $id, array $refusal = array() ) {
		$message = self::with_support_code( self::connect_notice( ControlPlane::FREE_KEY_TAKEN, '', $refusal ), $refusal, ControlPlane::FREE_KEY_TAKEN );
		if ( null === $message ) {
			return;
		}
		$offer = '' !== Connect::replace_offer();
		// A one-time message of the address's gs_notice: WordPress's own close button, except while it carries the only
		// way to the replace step (the button below), which stays until the page is left (Page::removable_query_args()).
		printf( '<div id="%1$s" class="notice notice-error%2$s" role="alert"><p><strong>%3$s</strong> %4$s', esc_attr( $id ), $offer ? '' : ' is-dismissible', esc_html( $message[4] ), esc_html( trim( substr( $message[1], strlen( $message[4] ) ) ) ) );
		if ( ! $offer && '' !== $message[2] ) {
			echo ' ';
			Page::print_link( $message[2], $message[3] );
		}
		echo '</p>';
		if ( $offer ) {
			printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( Page::url( 'replace' ) ), esc_html( self::words( 'free_key_button' ) ) );
		}
		self::print_reference( $message );
		echo '</div>';
	}

	/**
	 * A notice with the support code the service gave its refusal as its own small line (the sixth item, "Support
	 * reference: GS-..."), when the refusal is one where support may be needed (shows_reference()); a success, no
	 * notice, no code of the known shape or a self-explaining refusal, as it is. Copy for support carries the code
	 * either way.
	 *
	 * @param array|null $message The notice (Page::notice()'s shape), or null.
	 * @param array      $refusal ControlPlane::refusal()'s answer.
	 * @param string     $code    The notice code.
	 * @return array|null
	 */
	public static function with_support_code( $message, array $refusal, $code ) {
		$reference = isset( $refusal['support_code'] ) ? ControlPlane::support_code_of( $refusal['support_code'] ) : '';
		if ( ! is_array( $message ) || '' === $reference || 'success' === $message[0] || ! self::shows_reference( $code, $refusal ) ) {
			return $message;
		}
		$message   += array( '', '', '', '', '' );
		$message[5] = sprintf( self::words( 'support_reference' ), $reference );
		return $message;
	}

	/**
	 * Prints a notice's support reference line, when it has one (with_support_code()).
	 *
	 * @param array $message The notice.
	 */
	public static function print_reference( array $message ) {
		if ( isset( $message[5] ) && '' !== (string) $message[5] ) {
			printf( '<p class="gd-support-reference"><small>%s</small></p>', esc_html( (string) $message[5] ) );
		}
	}

	/**
	 * The wait a 429 or a 503 asked for, in words, each variant one whole sentence for translators: under a minute in
	 * seconds ("in 5 seconds"), up to 119 minutes "about N minutes", rounded up, and from 120 minutes "about N hours",
	 * rounded up (never less than asked); with none, fixed words.
	 *
	 * @param string $detail The seconds (digits, at most ControlPlane::SHOWN_MAX), or ''.
	 * @return string
	 */
	public static function wait_words( $detail ) {
		$seconds = 1 === preg_match( '/^[0-9]{1,6}$/D', (string) $detail ) ? min( (int) $detail, ControlPlane::SHOWN_MAX ) : 0;
		if ( $seconds < 1 ) {
			return __( 'Please try again in a few minutes.', 'gorilla-search' );
		}
		if ( $seconds < 60 ) {
			/* translators: %d: a number of seconds, under a minute. */
			return sprintf( _n( 'Please try again in %d second.', 'Please try again in %d seconds.', $seconds, 'gorilla-search' ), $seconds );
		}
		$minutes = (int) ceil( $seconds / 60 );
		if ( $minutes < 120 ) {
			/* translators: %d: a number of minutes. */
			return sprintf( _n( 'Please try again in about %d minute.', 'Please try again in about %d minutes.', $minutes, 'gorilla-search' ), $minutes );
		}
		$hours = (int) ceil( $seconds / HOUR_IN_SECONDS );
		/* translators: %d: a number of hours. */
		return sprintf( _n( 'Please try again in about %d hour.', 'Please try again in about %d hours.', $hours, 'gorilla-search' ), $hours );
	}

	/**
	 * The wait of a connect the person presses again (PRESS_AGAIN), in words, as wait_words() counts it: under a
	 * minute in seconds, up to 119 minutes "about N minutes", from 120 minutes "about N hours", each rounded up; with
	 * none, fixed words. The plugin never presses again by itself.
	 *
	 * @param string $detail The seconds (digits, at most ControlPlane::SHOWN_MAX), or ''.
	 * @return string
	 */
	public static function press_words( $detail ) {
		$seconds = 1 === preg_match( '/^[0-9]{1,6}$/D', (string) $detail ) ? min( (int) $detail, ControlPlane::SHOWN_MAX ) : 0;
		if ( $seconds < 1 ) {
			return __( 'Press Connect again in a few minutes.', 'gorilla-search' );
		}
		if ( $seconds < 60 ) {
			/* translators: %d: a number of seconds, under a minute. */
			return sprintf( _n( 'Press Connect again in %d second.', 'Press Connect again in %d seconds.', $seconds, 'gorilla-search' ), $seconds );
		}
		$minutes = (int) ceil( $seconds / 60 );
		if ( $minutes < 120 ) {
			/* translators: %d: a number of minutes. */
			return sprintf( _n( 'Press Connect again in about %d minute.', 'Press Connect again in about %d minutes.', $minutes, 'gorilla-search' ), $minutes );
		}
		$hours = (int) ceil( $seconds / HOUR_IN_SECONDS );
		/* translators: %d: a number of hours. */
		return sprintf( _n( 'Press Connect again in about %d hour.', 'Press Connect again in about %d hours.', $hours, 'gorilla-search' ), $hours );
	}

	/**
	 * Hides the near-the-cap line for good on this site (admin_post_gorilla_search_dismiss_cap_line): the page's
	 * capability, then the nonce, then back to the tab it was hidden on.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( Page::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE_NEAR );
		// Autoloaded, as the upgrade line's: the plugin's screens read it on every view, and it is one short word.
		update_option( self::NEAR_HIDDEN, 'hidden', true );
		wp_safe_redirect( Page::url( Request::query_choice( 'tab', Page::TABS ) ) );
		exit;
	}
}
