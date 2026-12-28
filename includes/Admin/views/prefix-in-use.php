<?php
/**
 * File: includes/Admin/views/prefix-in-use.php
 * Version: 0.1.4
 * Description: "This prefix is already in use" (1.0.1, as the owner approved it): the own-server connect
 *              found another site's index under its prefix and waits, with nothing changed yet. In the setup card: the
 *              heading and the prefix, what happens if the same prefix is used, then two choices, each a form to
 *              Connect::handle_prefix_choice() (administrators only, its nonce): another prefix (advised; the field holds
 *              the suggestion, which can be changed) or replacing the other site's index (for an old copy or a site no
 *              longer in use), and the way back to the form. The other site cannot be named: the server holds only a
 *              hash of its address. Shown only while this administrator's connect waits (PrefixInUse::waiting());
 *              otherwise one line and the way back. No key is printed; each form posts the waiting connect's id, so a
 *              choice made on this page never acts on a connect another tab made since. Each form is sent once (data-gd-once,
 *              js/admin.js); the focus starts on the heading, never on a button.
 *              The field shows its label "Name prefix", and its help says which characters a
 *              prefix takes and that an underscore is added at the end (Connect::prefix()); the Replace button is
 *              read with its warning (aria-describedby).
 *              When no prefix could be suggested (PrefixInUse::suggest()), the field is empty and one line says to
 *              type one.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\PrefixInUse;

$gorilla_search_waiting = Connect::can_connect_own() ? PrefixInUse::waiting() : null;
$gorilla_search_cloud   = null !== $gorilla_search_waiting && 'cloud' === $gorilla_search_waiting['view'];
$gorilla_search_back    = Page::url( $gorilla_search_cloud ? 'cloud' : 'own' );
// One nonce field per form, without the id wp_nonce_field() repeats.
$gorilla_search_nonce = wp_create_nonce( PrefixInUse::ACTION );
$gorilla_search_post  = admin_url( 'admin-post.php' );
?>
<?php if ( null === $gorilla_search_waiting ) : ?>
	<div class="gd-section gd-card">
		<p><?php echo esc_html( Connect::can_connect_own() ? __( 'There is no choice to make now. A connect waits ten minutes for the administrator who sent it.', 'gorilla-search' ) : __( 'An administrator of this site connects Gorilla Search.', 'gorilla-search' ) ); ?></p>
		<p><a href="<?php echo esc_url( $gorilla_search_back ); ?>"><?php esc_html_e( 'Back to the form', 'gorilla-search' ); ?></a></p>
	</div>
<?php else : ?>
	<div class="gd-setup">
		<div class="gd-setup-hero">
			<?php Page::mark( 64 ); ?>
			<div>
				<?php // Focus on the question, never on a button. ?>
				<h2 tabindex="-1" autofocus><?php esc_html_e( 'This prefix is already in use', 'gorilla-search' ); ?></h2>
				<p>
				<?php
				echo wp_kses(
					sprintf(
						$gorilla_search_cloud
							/* translators: %s: the name prefix typed, such as myshop_. */
							? esc_html__( 'Your cluster already holds the search index of another site under the prefix %s.', 'gorilla-search' )
							/* translators: %s: the name prefix typed, such as myshop_. */
							: esc_html__( 'Your server already holds the search index of another site under the prefix %s.', 'gorilla-search' ),
						'<code>' . esc_html( $gorilla_search_waiting['prefix'] ) . '</code>'
					),
					array( 'code' => array() )
				);
				?>
				</p>
			</div>
		</div>
		<div class="gd-setup-body">
			<div class="gd-setup-form gd-prefix-ask">
				<p><?php esc_html_e( 'Nothing has been changed yet. If you connect this site with the same prefix, the other site\'s index is replaced, and if that site is still connected, it then uses this site\'s index. Please choose:', 'gorilla-search' ); ?></p>
				<div class="gd-section gd-card gd-prefix-choice">
					<h3><?php esc_html_e( 'Use another prefix', 'gorilla-search' ); ?> <span class="gd-text-muted">(<?php esc_html_e( 'recommended', 'gorilla-search' ); ?>)</span></h3>
					<p class="description" id="gorilla-search-new-prefix-help"><?php esc_html_e( 'The other site is not touched. You can change the suggestion: letters, digits and underscores, at most 23 characters. Letters become lowercase, any other character an underscore, and one underscore is added at the end.', 'gorilla-search' ); ?></p>
					<?php if ( '' === $gorilla_search_waiting['suggestion'] ) : ?>
						<p><?php esc_html_e( 'No prefix could be suggested. Type a new one. If your admin key is limited to this prefix, go back to the form with a key for the new prefix.', 'gorilla-search' ); ?></p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( $gorilla_search_post ); ?>" data-gd-once>
						<input type="hidden" name="action" value="<?php echo esc_attr( PrefixInUse::ACTION ); ?>" />
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $gorilla_search_nonce ); ?>" />
						<input type="hidden" name="choice" value="prefix" />
						<input type="hidden" name="connect_id" value="<?php echo esc_attr( $gorilla_search_waiting['id'] ); ?>" />
						<label class="gd-prefix-label" for="gorilla-search-new-prefix"><?php esc_html_e( 'Name prefix', 'gorilla-search' ); ?></label>
						<p class="gd-prefix-choice-act">
							<input type="text" id="gorilla-search-new-prefix" name="prefix" class="regular-text code" maxlength="24" required autocomplete="off" spellcheck="false" value="<?php echo esc_attr( $gorilla_search_waiting['suggestion'] ); ?>" aria-describedby="gorilla-search-new-prefix-help" />
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Use this prefix and connect', 'gorilla-search' ); ?></button>
							<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span>
						</p>
					</form>
				</div>
				<div class="gd-section gd-card gd-prefix-choice">
					<h3><?php esc_html_e( 'Replace the other site\'s index', 'gorilla-search' ); ?></h3>
					<p class="description" id="gorilla-search-replace-help"><?php esc_html_e( 'Choose this only if the other site is an old copy or is no longer in use. If it is still connected, disconnect it there.', 'gorilla-search' ); ?></p>
					<form method="post" action="<?php echo esc_url( $gorilla_search_post ); ?>" data-gd-once>
						<input type="hidden" name="action" value="<?php echo esc_attr( PrefixInUse::ACTION ); ?>" />
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $gorilla_search_nonce ); ?>" />
						<input type="hidden" name="choice" value="replace" />
						<input type="hidden" name="connect_id" value="<?php echo esc_attr( $gorilla_search_waiting['id'] ); ?>" />
						<p class="gd-prefix-choice-act">
							<button type="submit" class="button" aria-describedby="gorilla-search-replace-help"><?php esc_html_e( 'Replace that index and connect', 'gorilla-search' ); ?></button>
							<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span>
						</p>
					</form>
				</div>
				<p><a href="<?php echo esc_url( $gorilla_search_back ); ?>"><?php esc_html_e( 'Back to the form', 'gorilla-search' ); ?></a></p>
			</div>
		</div>
	</div>
<?php endif; ?>
