<?php
/**
 * File: includes/Admin/views/notice-action-scheduler.php
 * Version: 0.1.10
 * Description: The notice that Action Scheduler is needed: the plugin carries no copy of its own, so a site without
 *              WooCommerce (which carries one) installs the Action Scheduler plugin from WordPress.org. Someone who may
 *              install and activate plugins gets the button "Install and activate Action Scheduler", a form to the plugin's
 *              own handler that does both and returns to the plugin's page, sent once (data-gd-once, js/admin.js); after that failed, a
 *              sentence that it could not be installed for you and an Install button to WordPress's own installer step; an Activate button when the plugin is installed but not active; anyone else is asked to
 *              tell an administrator, with no button and no address. The sentence names the edition that runs (SearchBox::with_name()). Plain markup: no script, no inline
 *              style, every value escaped. Plugin::action_scheduler_notice() decides who sees it and passes the addresses.
 *              Only once a connection is stored; before that the setup screen's button installs the library.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Helper;
use GorillaSearch\Core\SearchBox;

// Passed in by Plugin::action_scheduler_notice(), each '' when there is none to offer: $gorilla_search_install_url,
// WordPress's installer address for the plugin directory slug action-scheduler, with its nonce; and
// $gorilla_search_activate_url, the address that activates the installed Action Scheduler plugin, with its nonce;
// $gorilla_search_finish, true to offer the button that installs and activates it; $gorilla_search_failed, true when
// the one-click install failed for this user (who may install plugins) and its mark still lasts.
$gorilla_search_finish       = ! empty( $gorilla_search_finish );
$gorilla_search_failed       = ! empty( $gorilla_search_failed );
$gorilla_search_install_url  = isset( $gorilla_search_install_url ) ? (string) $gorilla_search_install_url : '';
$gorilla_search_activate_url = isset( $gorilla_search_activate_url ) ? (string) $gorilla_search_activate_url : '';
?>
<div class="notice notice-warning">
	<p>
	<?php
	echo esc_html(
		SearchBox::with_name(
			/* translators: %s: the plugin's name, Gorilla Search or Gorilla Search Pro. Keep exactly one %s. */
			__( '%s needs the Action Scheduler plugin to update your search index in the background. Until it is installed and active, nothing is indexed.', 'gorilla-search' )
		)
	);
	?>
	</p>
	<?php if ( '' !== $gorilla_search_activate_url ) : ?>
		<p><a class="button button-primary" href="<?php echo esc_attr( esc_url( $gorilla_search_activate_url ) ); ?>"><?php esc_html_e( 'Activate Action Scheduler', 'gorilla-search' ); ?></a></p>
	<?php elseif ( $gorilla_search_finish ) : ?>
		<?php // The install may take minutes: the form stays sent that long (Helper::FORM_WAIT). ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once="<?php echo esc_attr( (string) Helper::FORM_WAIT ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Helper::FINISH_ACTION ); ?>" />
			<?php wp_nonce_field( Helper::FINISH_ACTION ); ?>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Install and activate Action Scheduler', 'gorilla-search' ); ?></button></p>
		</form>
	<?php elseif ( '' !== $gorilla_search_install_url ) : ?>
		<?php if ( $gorilla_search_failed ) : ?>
			<p>
			<?php
			echo esc_html(
				SearchBox::with_name(
					/* translators: %s: the plugin's name, Gorilla Search or Gorilla Search Pro. Keep exactly one %s. */
					__( '%s could not install it for you. Install it with WordPress\'s own screen instead.', 'gorilla-search' )
				)
			);
			?>
			</p>
		<?php endif; ?>
		<p><a class="button button-primary" href="<?php echo esc_attr( esc_url( $gorilla_search_install_url ) ); ?>"><?php esc_html_e( 'Install Action Scheduler', 'gorilla-search' ); ?></a></p>
	<?php else : ?>
		<p><?php esc_html_e( 'Ask an administrator to install and activate the Action Scheduler plugin.', 'gorilla-search' ); ?></p>
	<?php endif; ?>
</div>
