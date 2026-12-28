<?php
/**
 * File: includes/Admin/views/connect-own.php
 * Version: 0.3.23
 * Description: "Use my own server": server address, admin key and, in Pro, the license (the free edition uses none
 *              there, so it shows no field for one), with the search-only key and the name
 *              prefix folded under More options. Keys are never shown back. After an error the address and prefix
 *              typed are kept (never a key); when changing a connection, its address and prefix are filled in. The
 *              earlier version's address is never offered: it read as a placeholder and was nearly saved;
 *              its advice to make a new admin key stays, since that version put its key in the shop's pages.
 *              Variables: $gs_can_connect, $gs_notice. The form is sent once (data-gd-once, js/admin.js). The texts
 *              that differ per edition come from Texts, Pro's license field from Pro's module in the form's slot (the
 *              action gorilla_search_own_fields).
 *              The promo links the guide's page on starting a cluster or running a server; above Connect and start,
 *              a line on the free plan with "Use the free plan", which goes where Back goes (not while changing a
 *              connection).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Passed in by Page::render().
 *
 * @var bool   $gs_can_connect Whether the user may connect.
 * @var string $gs_notice      The current notice code, or ''.
 * @var string $gs_view        own or cloud.
 */

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\Links;

$gorilla_search_current = Connection::public_view();
$gorilla_search_earlier = Connect::had_earlier_version();
$gorilla_search_kept    = get_transient( 'gorilla_search_form_' . get_current_user_id() );
// Only this form's own values: a refused own-server attempt never fills the Typesense Cloud form.
// Values kept before this version name no form: they were the own-server form's.
$gorilla_search_kept   = is_array( $gorilla_search_kept ) && ( 'cloud' === $gs_view ? 'cloud' : 'own' ) === ( isset( $gorilla_search_kept['view'] ) ? $gorilla_search_kept['view'] : 'own' ) ? $gorilla_search_kept : array();
$gorilla_search_url    = isset( $gorilla_search_kept['server_url'] ) ? (string) $gorilla_search_kept['server_url'] : '';
$gorilla_search_prefix = isset( $gorilla_search_kept['prefix'] ) ? (string) $gorilla_search_kept['prefix'] : '';
if ( '' === $gorilla_search_url && Setup::is_own() ) {
	$gorilla_search_url    = $gorilla_search_current['address'];
	$gorilla_search_prefix = $gorilla_search_current['prefix'];
}
$gorilla_search_open = '' !== $gorilla_search_prefix || in_array( $gs_notice, array( 'search_key_needed', 'search_key_refused', 'search_key_too_strong', 'prefix_refused' ), true );

$gorilla_search_cloud      = 'cloud' === $gs_view;
$gorilla_search_hero_title = $gorilla_search_cloud ? __( 'Connect your Typesense Cloud cluster', 'gorilla-search' ) : __( 'Connect your own Typesense server', 'gorilla-search' );
$gorilla_search_hero_text  = $gorilla_search_cloud
	? __( 'Copy two things from your cluster\'s page at cloud.typesense.org: its address and an admin key.', 'gorilla-search' )
	: __( 'Your server\'s address and an admin key. Both are tested before anything is saved.', 'gorilla-search' );
$gorilla_search_hero_steps = $gorilla_search_current ? array() : Setup::steps( __( 'Connect', 'gorilla-search' ) );
?>
<div class="gd-setup">
	<?php require __DIR__ . '/card-hero.php'; ?>
	<div class="gd-setup-body<?php echo $gorilla_search_current ? '' : ' gd-setup-split'; ?>">
	<div class="gd-setup-form">
	<?php if ( ! $gs_can_connect ) : ?>
		<p><?php esc_html_e( 'An administrator of this site connects Gorilla Search.', 'gorilla-search' ); ?></p>
	<?php elseif ( ! Connect::can_connect_own() ) : ?>
		<?php // On a network the address is the network's to choose: the form would only be refused. ?>
		<p><?php esc_html_e( 'On a network, only a network administrator can connect your own Typesense.', 'gorilla-search' ); ?></p>
	<?php else : ?>
		<?php if ( Setup::is_own() ) : ?>
			<p class="description"><?php esc_html_e( 'Enter the admin key again to change the connection. Until it works, the current connection stays.', 'gorilla-search' ); ?></p>
		<?php elseif ( $gorilla_search_current ) : ?>
			<p class="description"><?php echo esc_html( $gorilla_search_cloud ? __( 'Until your cluster works, your current connection stays as it is.', 'gorilla-search' ) : __( 'Until your server works, your current connection stays as it is.', 'gorilla-search' ) ); ?></p>
		<?php elseif ( $gorilla_search_earlier ) : ?>
			<p class="description"><?php echo esc_html( Page::is_store() ? __( 'The earlier version of Gorilla Search put its server key in your shop\'s pages, where anyone could read it. On your search server, make a new admin key and paste it here, and delete the old key.', 'gorilla-search' ) : __( 'The earlier version of Gorilla Search put its server key in your site\'s pages, where anyone could read it. On your search server, make a new admin key and paste it here, and delete the old key.', 'gorilla-search' ) ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once>
			<input type="hidden" name="action" value="gorilla_search_connect_own" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $gorilla_search_cloud ? 'cloud' : 'own' ); ?>" />
			<?php wp_nonce_field( 'gorilla_search_connect_own' ); ?>
			<?php // Stacked: the address and admin key, then the licence. ?>
			<div class="gd-setup-field">
				<span class="gd-setup-label"><label for="gorilla-search-server"><?php esc_html_e( 'Server address', 'gorilla-search' ); ?> <span class="gd-text-muted">(<?php esc_html_e( 'required', 'gorilla-search' ); ?>)</span></label><?php Page::print_tooltip( $gorilla_search_cloud ? __( 'Your cluster\'s address, on its page at cloud.typesense.org. It starts with https://.', 'gorilla-search' ) : __( 'Your Typesense server\'s address, as a browser would open it. It starts with https://.', 'gorilla-search' ), __( 'Server address', 'gorilla-search' ), gorilla_search_docs_url( 'own-server', 'server-address' ) ); ?></span>
				<input type="url" id="gorilla-search-server" name="server_url" class="regular-text code" required autocomplete="off" spellcheck="false" value="<?php echo esc_attr( $gorilla_search_url ); ?>"<?php Page::field_state( 'gorilla-search-server', $gs_notice, 'gorilla-search-server-help' ); ?> />
				<p class="description" id="gorilla-search-server-help"><?php echo esc_html( $gorilla_search_cloud ? __( 'From your cluster\'s page, for example https://xyz.a1.typesense.net', 'gorilla-search' ) : __( 'For example https://search.example.com', 'gorilla-search' ) ); ?></p>
			</div>
			<div class="gd-setup-field">
				<span class="gd-setup-label"><label for="gorilla-search-admin-key"><?php esc_html_e( 'Admin key', 'gorilla-search' ); ?> <span class="gd-text-muted">(<?php esc_html_e( 'required', 'gorilla-search' ); ?>)</span></label><?php Page::print_tooltip( $gorilla_search_cloud ? __( 'The Admin API key on your cluster\'s page. It is tested first, then stored encrypted and never shown again.', 'gorilla-search' ) : __( 'Your server\'s admin key, or a key with the rights named under More options. It is tested first, then stored encrypted and never shown again.', 'gorilla-search' ), __( 'Admin key', 'gorilla-search' ), gorilla_search_docs_url( 'own-server', 'admin-key' ) ); ?></span>
				<span class="gd-key-field">
					<input type="password" id="gorilla-search-admin-key" name="admin_key" class="regular-text code" required autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true"<?php Page::field_state( 'gorilla-search-admin-key', $gs_notice, '' ); ?> />
					<button type="button" class="button" data-gd-reveal="gorilla-search-admin-key" aria-label="<?php esc_attr_e( 'Show admin key', 'gorilla-search' ); ?>" data-gd-hide="<?php esc_attr_e( 'Hide', 'gorilla-search' ); ?>" data-gd-hide-label="<?php esc_attr_e( 'Hide admin key', 'gorilla-search' ); ?>"><?php esc_html_e( 'Show', 'gorilla-search' ); ?></button>
				</span>
			</div>
			<?php // The edition's own fields: Pro's license; the free edition runs on your own server without a license, so it asks for none. ?>
			<?php do_action( 'gorilla_search_own_fields', $gs_notice ); ?>

			<?php // A details element: More options opens without JavaScript. ?>
			<details id="gorilla-search-more" class="gd-group gd-more"<?php echo $gorilla_search_open ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'More options', 'gorilla-search' ); ?></summary>
				<?php // The admin key's rights, here rather than under the field: the field's help is its tooltip, as drawn. ?>
				<p class="description gd-setup-field"><?php esc_html_e( "Instead of the admin key, a key that can create, read and delete collections, create and delete aliases, and create keys also works: every new index switches an alias, searches read the prefix followed by products and content, and the shoppers' search-only key is made with it. Such a key may be limited to this site's prefix, for example myshop_.* for the prefix myshop_.", 'gorilla-search' ); ?></p>
				<div class="gd-setup-field">
					<span class="gd-setup-label"><label for="gorilla-search-search-key"><?php esc_html_e( 'Search-only key', 'gorilla-search' ); ?></label><?php Page::print_tooltip( __( 'The key shoppers\' browsers search with, so it must only search. Leave it empty and one is made for you.', 'gorilla-search' ), __( 'Search-only key', 'gorilla-search' ), gorilla_search_docs_url( 'own-server', 'search-only-key' ) ); ?></span>
					<span class="gd-key-field">
						<input type="password" id="gorilla-search-search-key" name="search_key" class="regular-text code" autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true"<?php Page::field_state( 'gorilla-search-search-key', $gs_notice, 'gorilla-search-search-key-help' ); ?> />
						<button type="button" class="button" data-gd-reveal="gorilla-search-search-key" aria-label="<?php esc_attr_e( 'Show search-only key', 'gorilla-search' ); ?>" data-gd-hide="<?php esc_attr_e( 'Hide', 'gorilla-search' ); ?>" data-gd-hide-label="<?php esc_attr_e( 'Hide search-only key', 'gorilla-search' ); ?>"><?php esc_html_e( 'Show', 'gorilla-search' ); ?></button>
					</span>
					<p class="description" id="gorilla-search-search-key-help"><?php esc_html_e( 'Leave empty: one is created if the admin key may. It goes to shoppers\' browsers, so it must be search-only.', 'gorilla-search' ); ?></p>
				</div>
				<div class="gd-setup-field">
					<span class="gd-setup-label"><label for="gorilla-search-prefix"><?php esc_html_e( 'Name prefix', 'gorilla-search' ); ?></label><?php Page::print_tooltip( $gorilla_search_cloud ? __( 'The start of this site\'s index names on the cluster. Leave it empty unless your keys were made for a prefix.', 'gorilla-search' ) : __( 'The start of this site\'s index names on the server. Leave it empty unless your keys were made for a prefix.', 'gorilla-search' ), __( 'Name prefix', 'gorilla-search' ), gorilla_search_docs_url( 'own-server', 'name-prefix' ) ); ?></span>
					<input type="text" id="gorilla-search-prefix" name="prefix" class="regular-text code" maxlength="24" value="<?php echo esc_attr( $gorilla_search_prefix ); ?>"<?php Page::field_state( 'gorilla-search-prefix', $gs_notice, 'gorilla-search-prefix-help' ); ?> />
					<p class="description" id="gorilla-search-prefix-help">
						<?php
						/* translators: %s: the prefix used when the field is left empty. */
						echo esc_html( sprintf( Page::is_store() ? ( $gorilla_search_cloud ? __( 'The start of this shop\'s index names on the cluster. If your keys were made for a prefix, type it here. Otherwise leave it empty to use %s.', 'gorilla-search' ) : __( 'The start of this shop\'s index names on the server. If your keys were made for a prefix, type it here. Otherwise leave it empty to use %s.', 'gorilla-search' ) ) : ( $gorilla_search_cloud ? __( 'The start of this site\'s index names on the cluster. If your keys were made for a prefix, type it here. Otherwise leave it empty to use %s.', 'gorilla-search' ) : __( 'The start of this site\'s index names on the server. If your keys were made for a prefix, type it here. Otherwise leave it empty to use %s.', 'gorilla-search' ) ), Connect::prefix( '' ) ) );
						?>
					</p>
				</div>
			</details>
			<?php if ( ! $gorilla_search_current ) : ?>
				<?php // A way back to the free plan: its link goes where Back goes, the first setup screen. ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							$gorilla_search_cloud
								/* translators: %s: the free plan's limit of items, such as 1,000. */
								? __( 'Rather not run a cluster? The Gorilla Search plan is free up to %s items.', 'gorilla-search' )
								/* translators: %s: the free plan's limit of items, such as 1,000. */
								: __( 'Rather not run a server? The Gorilla Search plan is free up to %s items.', 'gorilla-search' ),
							number_format_i18n( Cap::FREE_ITEMS )
						)
					);
					?>
					<a href="<?php echo esc_url( Page::url( '' ) ); ?>"><?php esc_html_e( 'Use the free plan', 'gorilla-search' ); ?></a>
				</p>
			<?php endif; ?>
			<p class="gd-setup-go">
				<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Connect and start', 'gorilla-search' ); ?></button>
				<a href="<?php echo esc_url( Page::url( $gorilla_search_current ? 'connection' : '' ) ); ?>"><?php echo $gorilla_search_current ? esc_html__( 'Back to Connection', 'gorilla-search' ) : esc_html__( 'Back', 'gorilla-search' ); ?></a>
				<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span>
			</p>
		</form>
	<?php endif; ?>
	</div>
	<?php if ( ! $gorilla_search_current ) : ?>
		<aside class="gd-setup-promo" aria-labelledby="gorilla-search-ready">
			<h3 id="gorilla-search-ready"><?php echo esc_html( Texts::get( 'own_ready' ) ); ?></h3>
			<ul class="gd-setup-ticks" aria-labelledby="gorilla-search-ready">
				<li><?php echo esc_html( $gorilla_search_cloud ? __( 'Your cluster\'s address', 'gorilla-search' ) : __( 'Your server\'s address', 'gorilla-search' ) ); ?></li>
				<li><?php echo esc_html( $gorilla_search_cloud ? __( 'An admin key of the cluster', 'gorilla-search' ) : __( 'An admin key of the server', 'gorilla-search' ) ); ?></li>
				<?php if ( '' !== Texts::get( 'own_ready_licence' ) ) : ?>
					<li><?php echo esc_html( Texts::get( 'own_ready_licence' ) ); ?></li>
				<?php endif; ?>
			</ul>
			<?php // How to start one: the guide's Typesense Cloud page at its steps, or its own-server page at running a server. ?>
			<p><?php Page::print_link( $gorilla_search_cloud ? gorilla_search_docs_url( 'typesense-cloud', 'steps' ) : gorilla_search_docs_url( 'own-server', 'run-your-own' ), $gorilla_search_cloud ? __( 'How to start a Typesense Cloud cluster, in the guide', 'gorilla-search' ) : __( 'How to run your own Typesense server, in the guide', 'gorilla-search' ) ); ?></p>
			<?php // Where to find them, as drawn: the guide's own-server page at the address and admin key. ?>
			<p><?php Page::print_link( gorilla_search_docs_url( 'own-server', 'server-address' ), __( 'Where to find them, in the guide', 'gorilla-search' ) ); ?></p>
			<h3 id="gorilla-search-promo"><?php echo esc_html( $gorilla_search_cloud ? __( 'Rather not run a cluster?', 'gorilla-search' ) : __( 'Rather not run a server?', 'gorilla-search' ) ); ?></h3>
			<p><?php echo esc_html( Texts::get( $gorilla_search_cloud ? 'own_promo_cloud' : 'own_promo_server' ) ); ?></p>
			<?php // The website's prices in a new tab: no screen of plans in the plugin. ?>
			<p><?php Page::print_link( Links::PLANS, __( 'See plans on gorillaplugins.com', 'gorilla-search' ), array( 'class' => 'button' ) ); ?></p>
		</aside>
	<?php endif; ?>
	</div>
	<div class="gd-setup-fine">
		<span><?php esc_html_e( 'The address and keys are tested before anything is saved. Keys are stored encrypted and never shown again.', 'gorilla-search' ); ?></span>
		<span><?php Page::print_link( gorilla_search_docs_url( 'own-server' ), __( 'Using your own server, in the guide', 'gorilla-search' ) ); ?></span>
	</div>
</div>
