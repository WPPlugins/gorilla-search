<?php
/**
 * File: includes/Admin/views/replace-key.php
 * Version: 0.1.2
 * Description: The confirm step of an old free key's replacement (the service replaces it for a site still
 *              connected), in place of the setup card: what happens (the old key stops working, the pasted one takes over,
 *              and whether the index is rebuilt: only when the connection was stopped), then "Replace and connect", a form
 *              to Connect::handle_replace_free_key() (administrators only, its nonce), and Cancel. Shown only while an
 *              administrator's refused key is kept and the site is still connected to its store
 *              (Connect::replace_offer()); otherwise one line saying there is nothing to replace now. The key itself is
 *              never printed: only its last four characters (Page::masked_key_of()). The form is sent once
 *              (data-gd-once, js/admin.js).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Licence;

$gorilla_search_last = Connect::replace_offer();
$gorilla_search_back = Page::url( Page::is_connected() ? 'connection' : 'reconnect' );
$gorilla_search_host = (string) wp_parse_url( Connection::home(), PHP_URL_HOST );
// A connection the service stopped starts a new index when it is replaced (Licence::keeps_index()).
$gorilla_search_stopped = '' !== Licence::stop_reason();
?>
<?php if ( '' === $gorilla_search_last ) : ?>
	<div class="gd-section gd-card">
		<p><?php echo esc_html( current_user_can( Connect::CAPABILITY ) ? __( 'There is nothing to replace now. A key refused because this site has another free key is kept for ten minutes, and only while this site stays connected.', 'gorilla-search' ) : __( 'An administrator of this site manages the connection.', 'gorilla-search' ) ); ?></p>
		<p><a href="<?php echo esc_url( $gorilla_search_back ); ?>"><?php esc_html_e( 'Back', 'gorilla-search' ); ?></a></p>
	</div>
<?php else : ?>
	<div class="gd-section gd-card gd-banner gd-banner-warn">
		<div class="gd-banner-head"><div class="gd-banner-text">
			<?php // Focus on the question, never on the button. ?>
			<h2 tabindex="-1" autofocus><span class="gd-banner-icon dashicons dashicons-update" aria-hidden="true"></span> <span>
			<?php
			/* translators: %s: this site's address, such as example.com. */
			echo esc_html( sprintf( __( 'Replace the old free key on %s?', 'gorilla-search' ), $gorilla_search_host ) );
			?>
			</span></h2>
		</div></div>
		<ul class="gd-what-to-do-list">
			<li><?php esc_html_e( 'The old free key stops working on this site.', 'gorilla-search' ); ?></li>
			<li>
			<?php
			// The masked key in bold (Page::print_masked_key_text()).
			Page::print_masked_key_text(
				$gorilla_search_stopped
					/* translators: %s: the key that takes the old one's place, masked to its last four characters, such as *****572b. */
					? sprintf( __( 'The key you pasted, %s, takes over. Search is stopped now, so the search index is rebuilt from the start: your site uses WordPress search until it is complete. Your settings are kept.', 'gorilla-search' ), $gorilla_search_last )
					/* translators: %s: the key that takes the old one's place, masked to its last four characters, such as *****572b. */
					: sprintf( __( 'The key you pasted, %s, takes over. Nothing is rebuilt: your search index and settings stay as they are.', 'gorilla-search' ), $gorilla_search_last )
			);
			?>
			</li>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once>
			<input type="hidden" name="action" value="<?php echo esc_attr( Connect::REPLACE_ACTION ); ?>" />
			<?php wp_nonce_field( Connect::REPLACE_ACTION ); ?>
			<p class="gd-banner-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Replace and connect', 'gorilla-search' ); ?></button>
				<a class="button" href="<?php echo esc_url( $gorilla_search_back ); ?>"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a>
				<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span>
			</p>
		</form>
		<p class="description"><?php esc_html_e( 'Only an administrator of this site can do this.', 'gorilla-search' ); ?></p>
	</div>
<?php endif; ?>
