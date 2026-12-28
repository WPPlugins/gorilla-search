<?php
/**
 * File: includes/Admin/views/welcome.php
 * Version: 0.3.42
 * Description: The setup wizard: one card, no tabs, three steps with two done
 *              (activated, the site scanned with its item count). The Gorilla Search plan, its plugin license
 *              included, is the large option with the license key field and the only filled button; in Pro "No
 *              license yet? Get one", right under the button, opens the website's prices in a new tab; the free edition
 *              has two numbered steps, "Get your free key" (its tooltip says what the key is and who pays, then its free key page) and "Paste your key" (with a key kept,
 *              the field and the line under the button, as in Pro). Typesense Cloud and the own server are two small two-line cards of one width and height, whose
 *              second line says what it costs in the free edition (one short line) and in Pro that a plugin license is
 *              needed too. No prices. Without a copy of Action Scheduler, the
 *              button reads Connect and install for someone who may install plugins, and the connect stores the
 *              connection, then installs and activates it (Helper) and queues the background work it needs; a failed
 *              install leaves the connection stored. Only an administrator connects; a shop manager is told so.
 *              Variables: $gs_can_connect, $gs_notice, $gs_view. The form is sent once (data-gd-once, js/admin.js).
 *              Also the view `reconnect`: the key form alone while a stopped store is still connected. The texts that
 *              differ per edition come from Texts. No box offering a plan or Pro: the free key's tip keeps "or
 *              with an upgrade"; the helper's line names Action Scheduler from WordPress.org, and the working line says it can take a
 *              few minutes while it installs. Before the
 *              first connection the footer links only to the guide (Overview and Help come back after a disconnect).
 *              Across the foot of the plan's card one quiet line says what connecting sends to our service (Setup::sends()), with the terms
 *              and the privacy policy; the own-server cards have none, since their content goes to a server of the site's own.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Passed in by Page::render().
 *
 * @var bool   $gs_can_connect Whether the user may connect and disconnect.
 * @var string $gs_notice      The current notice code, or ''.
 * @var string $gs_view        welcome or reconnect.
 */

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\Helper;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Edition;
use GorillaSearch\Core\Links;
use GorillaSearch\Plugin;

// After a disconnect the licence is kept, and a copy of the site has its copied licence:
// connecting again needs nothing pasted. The handler's own rule.
// The copied connection's licence is always a plan's: no hint about a Licence for your own Typesense then. Read once.
$gorilla_search_empty = Connect::empty_field();
$gorilla_search_copy  = $gorilla_search_empty['copy'];
$gorilla_search_kept  = $gorilla_search_empty['licence'];
$gorilla_search_store = Page::is_store();
$gorilla_search_again = 'reconnect' === $gs_view;
// A site on its own Typesense never gets the key form here: that would switch it without the switch's words.
$gorilla_search_own        = $gorilla_search_again && Setup::is_own();
$gorilla_search_hero_title = $gorilla_search_again ? __( 'Connect again', 'gorilla-search' ) : __( 'One step left: connect your search', 'gorilla-search' );
$gorilla_search_hero_text  = $gorilla_search_own
	? __( 'This site runs on its own Typesense server.', 'gorilla-search' )
	: ( $gorilla_search_again
	? Texts::get( Page::sells_products() ? 'again_shop' : 'again_site' )
	: ( $gorilla_search_store
		? __( 'Choose how search runs. With a plan, your shop has fast search that forgives typos within minutes.', 'gorilla-search' )
		: __( 'Choose how search runs. With a plan, your site has fast search that forgives typos within minutes.', 'gorilla-search' ) ) );
$gorilla_search_hero_steps = $gorilla_search_again ? array() : Setup::steps( __( 'Connect', 'gorilla-search' ) );
?>
<div class="gd-setup">
	<?php require __DIR__ . '/card-hero.php'; ?>
	<div class="gd-setup-body">
	<?php if ( $gorilla_search_own && $gs_can_connect ) : ?>
		<p><?php esc_html_e( 'This site is connected to its own Typesense server, so there is nothing to connect again here.', 'gorilla-search' ); ?></p>
		<p><a href="<?php echo esc_url( Page::url( 'switch' ) ); ?>"><?php esc_html_e( 'Switch to a Gorilla Search plan', 'gorilla-search' ); ?></a></p>
	<?php elseif ( $gorilla_search_again && ! $gs_can_connect ) : ?>
		<?php // A shop manager on a connected site: never the words of a site not connected yet. ?>
		<p><?php esc_html_e( 'An administrator of this site manages the connection.', 'gorilla-search' ); ?></p>
	<?php elseif ( ! $gs_can_connect ) : ?>
		<p><?php echo esc_html( $gorilla_search_store ? __( 'An administrator of this site connects Gorilla Search. Until then your shop keeps its own search.', 'gorilla-search' ) : __( 'An administrator of this site connects Gorilla Search. Until then your site keeps its own search.', 'gorilla-search' ) ); ?></p>
	<?php else : ?>
		<?php
		// The free edition's two numbered steps, get a key and paste it, for someone who has none yet; a kept key needs no
		// step.
		$gorilla_search_two_steps = ! $gorilla_search_again && ! Plugin::pro() && '' === $gorilla_search_kept;
		?>
		<div class="gd-setup-offer<?php echo $gorilla_search_again ? ' gd-setup-offer-single' : ''; ?>">
			<?php // Connect again is a plain key form: the sales points are for a site choosing, not one already on a plan. ?>
			<?php if ( ! $gorilla_search_again ) : ?>
			<div class="gd-setup-offer-what">
					<span class="gd-setup-badge"><?php esc_html_e( 'Recommended', 'gorilla-search' ); ?></span>
				<h3><?php echo esc_html( Texts::get( 'plan_title' ) ); ?></h3>
				<p><?php echo esc_html( Texts::get( 'plan_text' ) ); ?></p>
				<ul class="gd-setup-ticks">
					<li><?php echo esc_html( Texts::get( 'plan_included' ) ); ?></li>
					<li><?php esc_html_e( 'Ready within minutes, with one key', 'gorilla-search' ); ?></li>
					<li><?php echo esc_html( Texts::get( 'plan_monitoring' ) ); ?></li>
				</ul>
			</div>
			<?php endif; ?>
			<?php // No copy of Action Scheduler: once the connection is stored, the connect installs and activates it, and the button says so. ?>
			<?php $gorilla_search_helper = ! $gorilla_search_again && Helper::offered(); ?>
			<?php // The install may take minutes: the form stays sent that long (Helper::FORM_WAIT), not the usual 90 seconds. ?>
			<form class="gd-setup-offer-act" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once<?php echo $gorilla_search_helper ? '="' . esc_attr( (string) Helper::FORM_WAIT ) . '"' : ''; ?>>
				<input type="hidden" name="action" value="gorilla_search_connect" />
				<?php if ( $gorilla_search_again ) : ?>
					<input type="hidden" name="view" value="reconnect" />
				<?php endif; ?>
				<?php wp_nonce_field( 'gorilla_search_connect' ); ?>
				<?php if ( $gorilla_search_two_steps ) : ?>
					<?php // A list, so a screen reader says the order; the numbers are for the eye, drawn so they sit in the middle of their circle in every font (the 1 stands half a pixel right: its flag weighs on the left). ?>
				<ol class="gd-setup-do" role="list">
					<li>
						<svg class="gd-setup-do-mark" width="28" height="28" viewBox="0 0 28 28" aria-hidden="true" focusable="false"><circle cx="14" cy="14" r="13" /><path d="M12 11 14.5 9v10M12 19h5" /></svg>
						<div class="gd-setup-do-part">
							<p class="gd-setup-do-title"><span><?php esc_html_e( 'Get your free key', 'gorilla-search' ); ?></span><?php Page::print_tooltip( __( 'A free key connects this site to our search server: up to 1,000 posts, pages and custom posts, no payment and no card. We pay for the server. You help us keep it free with a review, by telling others, with the Powered by line, or with an upgrade.', 'gorilla-search' ), __( 'Get your free key', 'gorilla-search' ), gorilla_search_docs_url( 'connect', 'free-key' ) ); ?></p>
							<p class="description"><?php esc_html_e( 'You only need your email address.', 'gorilla-search' ); ?></p>
							<p><?php Page::print_link( Edition::key_url(), Texts::get( 'no_key_link' ), array( 'class' => 'button' ) ); ?></p>
						</div>
					</li>
					<li>
						<svg class="gd-setup-do-mark" width="28" height="28" viewBox="0 0 28 28" aria-hidden="true" focusable="false"><circle cx="14" cy="14" r="13" /><path d="M11.2 11.8a2.8 2.8 0 0 1 5.6 0c0 1.1-.5 1.8-1.3 2.7L11.2 19h5.6" /></svg>
						<div class="gd-setup-do-part">
				<?php endif; ?>
				<?php // The field's help as the house tooltip beside its name. The free edition asks for a key, Pro for its license. ?>
				<span class="gd-setup-label"><label for="gorilla-search-key"><?php echo esc_html( $gorilla_search_two_steps ? __( 'Paste your key', 'gorilla-search' ) : Texts::get( '' !== $gorilla_search_kept ? 'key_label_kept' : 'key_label' ) ); ?></label><?php Page::print_tooltip( Texts::get( 'key_tooltip' ), Texts::get( 'key_label' ), gorilla_search_docs_url( 'connect', 'licence-key' ) ); ?></span>
				<?php
				$gorilla_search_key_required = '' === $gorilla_search_kept;
				// Pro's hint that a kept key may be a license for an own Typesense; the free edition's table has none.
				$gorilla_search_own_hint = Texts::get( 'kept_own_hint' );
				$gorilla_search_own_hint = '' !== $gorilla_search_kept && ! $gorilla_search_again && ! $gorilla_search_copy ? $gorilla_search_own_hint : '';
				$gorilla_search_key_help = '' !== $gorilla_search_own_hint ? 'gorilla-search-key-help gorilla-search-key-own' : 'gorilla-search-key-help';
				$gorilla_search_key_wide = false;
				require __DIR__ . '/key-field.php';
				?>
				<?php if ( '' !== $gorilla_search_kept ) : ?>
					<p class="description" id="gorilla-search-key-help"><?php Page::print_masked_key_text( $gorilla_search_empty['words'] ); ?></p>
					<?php if ( '' !== $gorilla_search_own_hint ) : ?>
						<?php // The kept licence may be a Licence for your own Typesense, which the plan's form cannot use (Pro only). ?>
						<p class="description" id="gorilla-search-key-own"><?php echo esc_html( $gorilla_search_own_hint ); ?></p>
					<?php endif; ?>
				<?php else : ?>
					<p class="description" id="gorilla-search-key-help"><?php esc_html_e( 'It is in your welcome email and in your account.', 'gorilla-search' ); ?></p>
				<?php endif; ?>
				<?php if ( $gorilla_search_helper ) : ?>
					<input type="hidden" name="<?php echo esc_attr( Helper::FIELD ); ?>" value="1" />
				<?php endif; ?>
				<p class="gd-setup-go">
					<button type="submit" class="button button-primary button-hero"<?php echo $gorilla_search_helper ? ' aria-describedby="gorilla-search-helper-line"' : ''; ?>><?php echo esc_html( $gorilla_search_again ? __( 'Connect again', 'gorilla-search' ) : ( $gorilla_search_helper ? __( 'Connect and install', 'gorilla-search' ) : __( 'Connect and start', 'gorilla-search' ) ) ); ?></button>
					<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php echo esc_attr( $gorilla_search_helper ? __( 'Connecting and installing. This can take a few minutes.', 'gorilla-search' ) : __( 'Connecting. This can take up to a minute.', 'gorilla-search' ) ); ?>"></span>
				</p>
				<?php if ( ! $gorilla_search_again && ! $gorilla_search_two_steps ) : ?>
					<?php // Right under the button: the website's prices (Pro) or the free key page, never a screen of plans in the plugin; "Get" over "Buy". ?>
					<p class="description gd-setup-no-key"><?php Page::print_link_sentence( Texts::get( 'no_key' ), Page::external_link( Edition::key_url(), Texts::get( 'no_key_link' ) ) ); ?></p>
				<?php endif; ?>
				<?php if ( $gorilla_search_helper ) : ?>
					<p class="description" id="gorilla-search-helper-line"><?php esc_html_e( 'Connecting also installs the free Action Scheduler plugin from WordPress.org: it runs indexing in the background.', 'gorilla-search' ); ?></p>
				<?php endif; ?>
				<?php
				// On a copy, the move is its own button: the plain Connect above makes an index of this site's own.
				$gorilla_search_moved_from = $gorilla_search_copy ? Connection::copied_from() : '';
				require __DIR__ . '/move-button.php';
				?>
				<?php if ( $gorilla_search_two_steps ) : ?>
						</div>
					</li>
				</ol>
				<?php endif; ?>
			</form>
			<?php if ( ! $gorilla_search_again ) : ?>
				<?php // What the connect sends, in the card of the button it belongs to, across its full width. ?>
			<p class="description gd-setup-sends"><?php echo esc_html( Setup::sends() ); ?> <?php Page::print_link( Links::TERMS, __( 'Terms', 'gorilla-search' ) ); ?> | <?php Page::print_link( Links::PRIVACY, __( 'Privacy policy', 'gorilla-search' ) ); ?></p>
			<?php endif; ?>
		</div>

		<?php // Only for someone who may connect an own Typesense: on a network's sub-site, the network administrator. ?>
		<?php if ( ! $gorilla_search_again && Connect::can_connect_own() ) : ?>
			<h3 class="gd-setup-or"><?php esc_html_e( 'Or use your own Typesense', 'gorilla-search' ); ?></h3>
			<?php // Pro on your own Typesense still needs its plugin license, said in the second line; the free edition's says what it costs. ?>
			<div class="gd-setup-alts">
				<a class="gd-setup-alt" href="<?php echo esc_url( Page::url( 'cloud' ) ); ?>">
					<span><strong><?php esc_html_e( 'I use Typesense Cloud', 'gorilla-search' ); ?></strong>
					<span class="gd-setup-alt-line"><span class="description"><?php echo esc_html( Texts::get( 'cloud_line' ) ); ?></span></span></span>
					<span class="button" aria-hidden="true"><?php esc_html_e( 'Set up', 'gorilla-search' ); ?></span>
				</a>
				<a class="gd-setup-alt" href="<?php echo esc_url( Page::url( 'own' ) ); ?>">
					<span><strong><?php esc_html_e( 'I run my own server', 'gorilla-search' ); ?></strong>
					<span class="gd-setup-alt-line"><span class="description"><?php echo esc_html( Texts::get( 'own_line' ) ); ?></span></span></span>
					<span class="button" aria-hidden="true"><?php esc_html_e( 'Set up', 'gorilla-search' ); ?></span>
				</a>
			</div>
		<?php endif; ?>
	<?php endif; ?>
	</div>
	<div class="gd-setup-fine">
		<?php if ( ! $gorilla_search_own ) : ?>
			<span><?php echo esc_html( $gorilla_search_store ? __( 'Your shop keeps its own search until its search index is complete.', 'gorilla-search' ) : __( 'Your site keeps its own search until its search index is complete.', 'gorilla-search' ) ); ?></span>
		<?php endif; ?>
		<span>
		<?php // Before the first connection Settings and Help have nothing to show yet: the guide's link alone. ?>
		<?php if ( $gorilla_search_again ) : ?>
			<a href="<?php echo esc_url( Page::url( 'overview' ) ); ?>"><?php esc_html_e( 'Overview', 'gorilla-search' ); ?></a> &middot;
			<a href="<?php echo esc_url( Page::url( 'help' ) ); ?>"><?php esc_html_e( 'Help', 'gorilla-search' ); ?></a> &middot;
		<?php endif; ?>
		<?php
		if ( $gorilla_search_again ) {
			Page::print_link( gorilla_search_docs_url( 'connect', 'connect-again' ), __( 'Connecting again, in the guide', 'gorilla-search' ) );
		} else {
			Page::print_link( gorilla_search_docs_url( 'connect' ), __( 'Connecting and its messages, in the guide', 'gorilla-search' ) );
		}
		?>
		</span>
	</div>
</div>
