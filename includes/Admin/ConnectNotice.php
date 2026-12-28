<?php
/**
 * File: includes/Admin/ConnectNotice.php
 * Version: 0.1.5
 * Description: "Gorilla Search is not connected yet.": the free edition only, while no connection is stored, for
 *              administrators, on the Plugins screen only (never the Dashboard; never the plugin's own page, which
 *              says it already, nor any other screen or the front end).
 *              The two-paragraph pattern of Page::dashboard_plan_notice(): the bold sentence and what it means, then a
 *              Connect button to the setup screen and Hide. Hide (handle_hide(), admin-post
 *              gorilla_search_hide_connect_notice, the capability and the nonce) hides it for good for that person on
 *              this site. A person who hid it under the earlier rule (the time of a first Hide was kept) stays hidden.
 *              Gorilla Search Pro never shows it: Pro has no such notice or handler, and a free copy beside an active Pro
 *              stands aside without a hook (includes/editions.php).
 *
 * @package gorilla-search
 */

namespace GorillaSearch\Admin;

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Core\Connection;

/**
 * The free edition's notice that the site is not connected yet.
 */
final class ConnectNotice {

	/** The Hide action (admin-post.php?action=...) and its nonce's action. */
	const HIDE = 'gorilla_search_hide_connect_notice';

	/**
	 * A user option of this site (user meta with the site's prefix): DONE once this user hid the notice (a Unix time
	 * from an earlier version's first Hide counts as hidden too).
	 */
	const HIDDEN = 'gorilla_search_connect_notice_hidden';

	/** The value of HIDDEN once the notice is hidden. */
	const DONE = 'done';

	/**
	 * Prints the notice (admin_notices): the free edition, the Plugins screen of a site's own admin, an administrator,
	 * no connection stored and not hidden by this user.
	 */
	public static function show() {
		global $pagenow;
		if ( 'plugins.php' !== $pagenow || is_network_admin() || is_user_admin() || ! current_user_can( Connect::CAPABILITY ) ) {
			return;
		}
		// The stored row as it is (read, never decrypted): any connection, readable or not, means it was connected.
		$stored = get_option( Connection::OPTION, array() );
		if ( ! empty( $stored ) || self::hidden() ) {
			return;
		}
		$hide = wp_nonce_url( add_query_arg( 'action', self::HIDE, admin_url( 'admin-post.php' ) ), self::HIDE );
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s<span class="screen-reader-text"> %7$s</span></a></p></div>',
			esc_html__( 'Gorilla Search is not connected yet.', 'gorilla-search' ),
			esc_html( Page::is_store() ? __( 'Your shop uses WordPress search until you connect. The free key takes a minute.', 'gorilla-search' ) : __( 'Your site uses WordPress search until you connect. The free key takes a minute.', 'gorilla-search' ) ),
			esc_url( Page::url() ),
			esc_html__( 'Connect', 'gorilla-search' ),
			esc_url( $hide ),
			esc_html__( 'Hide', 'gorilla-search' ),
			esc_html(
				/* translators: Read only by screen readers, right after the link "Hide": what the link hides, and for whom. */
				__( 'this Gorilla Search notice, for you', 'gorilla-search' )
			)
		);
	}

	/**
	 * Whether the current user hid the notice: DONE, or the time an earlier version kept for a first Hide.
	 *
	 * @return bool
	 */
	public static function hidden() {
		$mark = get_user_option( self::HIDDEN );
		return self::DONE === $mark || ( is_numeric( $mark ) && (int) $mark > 0 );
	}

	/**
	 * Hide (admin_post_gorilla_search_hide_connect_notice): the capability, then the nonce; hides it for good for this
	 * user on this site. Back to the Plugins screen, nothing else read.
	 */
	public static function handle_hide() {
		if ( ! current_user_can( Connect::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'gorilla-search' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::HIDE );
		update_user_option( get_current_user_id(), self::HIDDEN, self::DONE );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}
}
