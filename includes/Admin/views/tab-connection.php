<?php
/**
 * File: includes/Admin/views/tab-connection.php
 * Version: 0.1.26
 * Description: The Connection tab: everything about how search is connected. "How search runs": on a Gorilla Search
 *              plan a card in two columns (its heading, "?" and one line on who looks after the server at the left,
 *              the rows at the right); on Typesense Cloud or an own server the card at the left of two columns (7 to
 *              5) with the offer "Let us run your search" at the right ("Switch to a Gorilla Search plan" and "Not
 *              now"; Setup::offers_switch(), administrators, until Not now). Either way the rows (Runs on, the server
 *              or service ID, the name prefix, the license or key, the daily check) are a label, its "?" in a cell
 *              of its own and the value, then the actions in one row: Manage plan on a plan, Change server details on
 *              Typesense Cloud or an own server, Disconnect as a quiet button (the same form, nonce and handler; the
 *              handler asks first with the confirm card here, &gs_confirm=disconnect), and on a plan Connect again or
 *              change the license key (a button in the row; its form opens under the row, so the row's buttons stay put,
 *              with Connect again and Cancel on one line; Cancel and Escape close it again, no page load). The key
 *              row shows the key masked to its last four characters, in bold. On a plan there is no way to "use my own server" from here (it drives clients
 *              away); to change the connection, Disconnect, and the setup screen offers every way again.
 *              Variables: $gs_settings, $gs_can_connect, $gs_notice.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the user may connect and disconnect, passed in by Page::render().
 *
 * @var bool $gs_can_connect
 */

/**
 * The current notice code, or '', passed in by Page::render() (Connect again's field is marked by it).
 *
 * @var string $gs_notice
 */

use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Status;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Index\Cap;
use GorillaSearch\Core\LicenceKeys;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Request;
use GorillaSearch\Plugin;

$gorilla_search_connected = Page::is_connected();
$gorilla_search_store     = Page::is_store();
$gorilla_search_confirm   = $gorilla_search_connected && $gs_can_connect ? Request::query_choice( 'gs_confirm', array( 'disconnect' ) ) : '';
?>
<?php if ( 'disconnect' === $gorilla_search_confirm ) : ?>
	<div class="gd-section gd-card gd-card-warning">
		<?php // Focus on the question, never on Disconnect. ?>
		<h2 tabindex="-1" autofocus><?php esc_html_e( 'Disconnect Gorilla Search?', 'gorilla-search' ); ?></h2>
		<?php if ( 'hosted' === Connection::source() ) : ?>
			<?php // Connecting again builds a new index on the service, also where the store itself comes back. ?>
			<p><?php echo esc_html( $gorilla_search_store ? __( 'Your shop uses WordPress search until you connect again and the search index is built again.', 'gorilla-search' ) : __( 'Your site uses WordPress search until you connect again and the search index is built again.', 'gorilla-search' ) ); ?></p>
		<?php else : ?>
			<p><?php echo esc_html( $gorilla_search_store ? __( 'Your shop uses WordPress search until you connect again. The search index on the server is kept.', 'gorilla-search' ) : __( 'Your site uses WordPress search until you connect again. The search index on the server is kept.', 'gorilla-search' ) ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== Connection::licence_key() ) : ?>
			<?php if ( Plugin::pro() && '' === LicenceKeys::licence_without_connection() ) : ?>
				<p><?php esc_html_e( 'Plugin updates stop until you connect again.', 'gorilla-search' ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( Texts::get( 'key_kept_note' ) ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="gorilla_search_disconnect" />
			<input type="hidden" name="confirm" value="1" />
			<?php wp_nonce_field( 'gorilla_search_disconnect' ); ?>
			<button type="submit" class="button gd-button-warning"><?php esc_html_e( 'Disconnect', 'gorilla-search' ); ?></button>
			<a class="button" href="<?php echo esc_url( Page::url( 'connection' ) ); ?>"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a>
		</form>
	</div>
<?php endif; ?>
<?php
// Page::current_view() sends a site with no connection to the setup screen: nothing to draw here.
if ( ! $gorilla_search_connected ) {
	return;
}
?>
	<?php
	Status::forget();
	$gorilla_search_stopped = null === Connection::get();
	$gorilla_search_conn    = Connection::public_view();
	$gorilla_search_hosted  = 'hosted' === $gorilla_search_conn['source'];
	$gorilla_search_kind    = Status::runs_on();
	$gorilla_search_offer   = Setup::offers_switch();
	if ( $gorilla_search_hosted ) {
		// A known plan by its name, as drawn ("Gorilla Search Medium plan"); a plan id
		// this version does not know by its id alone: nothing is claimed about a plan the plugin cannot name.
		$gorilla_search_plan = Setup::plan_name( $gorilla_search_conn['plan'] );
		if ( Setup::is_own_server( $gorilla_search_conn['plan'] ) ) {
			/* translators: %s: the plan's name, such as "Own server, 2 CPU". */
			$gorilla_search_runs = sprintf( __( 'Gorilla Search: %s', 'gorilla-search' ), $gorilla_search_plan );
		} elseif ( '' !== $gorilla_search_plan ) {
			/* translators: %s: the plan's name, such as Free. */
			$gorilla_search_runs = sprintf( __( 'Gorilla Search %s plan', 'gorilla-search' ), $gorilla_search_plan );
		} else {
			$gorilla_search_runs = '' !== $gorilla_search_conn['plan'] ? $gorilla_search_conn['plan'] : __( 'Gorilla Search service', 'gorilla-search' );
		}
		// The free plan brings no updates (WordPress.org does) and no support: the setup screen's words for it.
		$gorilla_search_who = Cap::FREE_PLAN === $gorilla_search_conn['plan']
			? __( 'Our search server, with monitoring and a daily self-check. We look after it.', 'gorilla-search' )
			: __( 'Our search server, with updates and support. We look after it.', 'gorilla-search' );
	} elseif ( 'cloud' === $gorilla_search_kind ) {
		$gorilla_search_runs = __( 'Typesense Cloud', 'gorilla-search' );
		$gorilla_search_who  = __( 'Your cluster. Typesense looks after it, in your account there.', 'gorilla-search' );
	} else {
		$gorilla_search_runs = __( 'Your own server', 'gorilla-search' );
		$gorilla_search_who  = __( 'A Typesense server you manage. You look after it.', 'gorilla-search' );
	}
	?>
<?php
// Each row: its label, its "?" in a narrow cell of its own (linking to the row's section of the guide), then the value
// (its markup through wp_kses with Page::allowed_html(), or the elements a row passes: the Key row's strong only).
$gorilla_search_row = function ( $label, $tip, $value_html, $docs, $allowed = null ) {
	?>
	<tr>
		<th scope="row"><?php echo esc_html( $label ); ?></th>
		<th class="gd-facts-help" role="cell"><?php Page::print_tooltip( $tip, $label, $docs ); ?></th>
		<td><?php echo wp_kses( $value_html, is_array( $allowed ) ? $allowed : Page::allowed_html() ); ?></td>
	</tr>
	<?php
};
?>
<?php if ( $gorilla_search_hosted ) : ?>
	<?php // On a Gorilla Search plan: the card in two columns, heading at the left, the rows at the right. ?>
<div class="gd-section gd-card gd-settings-card gd-connection">
	<section class="gd-set">
		<div class="gd-set-head">
			<div class="gd-set-title">
				<h2><?php esc_html_e( 'How search runs', 'gorilla-search' ); ?></h2>
				<?php Page::print_tooltip( $gorilla_search_store ? __( 'Where your shop\'s search runs, and the daily check that keeps the search index complete.', 'gorilla-search' ) : __( 'Where your site\'s search runs, and the daily check that keeps the search index complete.', 'gorilla-search' ), __( 'How search runs', 'gorilla-search' ), gorilla_search_docs_url( 'connection', 'how-search-runs' ) ); ?>
			</div>
			<?php if ( $gorilla_search_stopped ) : ?>
				<p class="description"><?php echo esc_html( $gorilla_search_store ? __( 'The connection to the Gorilla Search service is stopped: nothing is sent to it, and your shop uses WordPress search.', 'gorilla-search' ) : __( 'The connection to the Gorilla Search service is stopped: nothing is sent to it, and your site uses WordPress search.', 'gorilla-search' ) ); ?></p>
			<?php else : ?>
				<p class="description"><?php echo esc_html( $gorilla_search_who ); ?></p>
			<?php endif; ?>
		</div>
		<div class="gd-set-opts">
<?php else : ?>
	<?php // Two columns: the card at the left, the offer at the right on Typesense Cloud or an own server. ?>
<div class="gd-row2">
<div class="gd-section gd-card gd-connection">
	<h2><?php esc_html_e( 'How search runs', 'gorilla-search' ); ?></h2>
	<?php if ( $gorilla_search_stopped ) : ?>
		<p><?php echo esc_html( $gorilla_search_store ? __( 'The connection to the Gorilla Search service is stopped: nothing is sent to it, and your shop uses WordPress search.', 'gorilla-search' ) : __( 'The connection to the Gorilla Search service is stopped: nothing is sent to it, and your site uses WordPress search.', 'gorilla-search' ) ); ?></p>
	<?php else : ?>
		<p class="description"><?php echo esc_html( $gorilla_search_who ); ?></p>
	<?php endif; ?>
<?php endif; ?>
	<table class="gd-facts gd-facts-rows">
		<tbody>
			<?php
			$gorilla_search_row( __( 'Runs on', 'gorilla-search' ), __( 'The search server that answers your searches.', 'gorilla-search' ), '<strong>' . esc_html( $gorilla_search_runs ) . '</strong>', gorilla_search_docs_url( 'connection', 'how-search-runs' ) );
			if ( $gorilla_search_hosted ) {
				if ( '' !== (string) $gorilla_search_conn['store_id'] ) {
					$gorilla_search_row( __( 'Service ID', 'gorilla-search' ), __( 'This site\'s number at the Gorilla Search service. Support may ask for it.', 'gorilla-search' ), esc_html( (string) $gorilla_search_conn['store_id'] ), gorilla_search_docs_url( 'connection', 'how-search-runs' ) );
				}
			} else {
				$gorilla_search_row( __( 'Server address', 'gorilla-search' ), __( 'The address of the Typesense server this site sends its search index to.', 'gorilla-search' ), esc_html( $gorilla_search_conn['address'] ), gorilla_search_docs_url( 'own-server', 'server-address' ) );
				$gorilla_search_row( __( 'Name prefix', 'gorilla-search' ), __( 'The start of this site\'s collection names on the server, so several sites can share one server.', 'gorilla-search' ), esc_html( $gorilla_search_conn['prefix'] ), gorilla_search_docs_url( 'own-server', 'name-prefix' ) );
			}
			// The key masked to its last four characters, in bold ("The key *****572b").
			$gorilla_search_row( Texts::get( 'key_row' ), Texts::get( 'key_row_tip' ), Page::masked_key_html( Page::licence_line( false, true ) ), gorilla_search_docs_url( 'connection', 'how-search-runs' ), Page::masked_key_allowed_html() );
			if ( ! $gorilla_search_stopped && ! Status::before_first_live() ) {
				list( $gorilla_search_check_label, $gorilla_search_check_value, $gorilla_search_check_tone ) = Status::daily_check_parts();
				$gorilla_search_row(
					$gorilla_search_check_label,
					__( 'Once a day the plugin compares your content with the search index and sends what is missing or out of date.', 'gorilla-search' ),
					( '' !== $gorilla_search_check_tone ? '<span class="gd-dot gd-dot-' . esc_attr( $gorilla_search_check_tone ) . '" aria-hidden="true"></span> ' : '' ) . esc_html( $gorilla_search_check_value ),
					gorilla_search_docs_url( 'how-it-works', 'daily-check' )
				);
			}
			?>
		</tbody>
	</table>
	<?php if ( ! $gorilla_search_stopped && ! Plugin::pro() && Page::includes_pro( $gorilla_search_conn ) ) : ?>
		<?php // A paid plan's key in the free edition: one line, once. ?>
		<p><?php esc_html_e( 'Your plan includes Gorilla Search Pro: download it from your account.', 'gorilla-search' ); ?> <?php Page::print_link( Links::ACCOUNT, Page::account_words() ); ?></p>
	<?php endif; ?>
	<?php $gorilla_search_activation = Status::activation_line(); ?>
	<?php if ( '' !== $gorilla_search_activation ) : ?>
		<p><strong><?php echo esc_html( $gorilla_search_activation ); ?></strong></p>
	<?php endif; ?>
	<?php if ( $gs_can_connect ) : ?>
		<div class="gd-connection-actions">
			<?php if ( $gorilla_search_hosted && ! $gorilla_search_stopped ) : ?>
				<?php Page::print_link( Links::ACCOUNT, __( 'Manage plan', 'gorilla-search' ), array( 'class' => 'button' ) ); ?>
			<?php endif; ?>
			<?php if ( ! $gorilla_search_hosted ) : ?>
				<a class="button" href="<?php echo esc_url( Page::url( 'cloud' === $gorilla_search_kind ? 'cloud' : 'own' ) ); ?>"><?php esc_html_e( 'Change server details', 'gorilla-search' ); ?></a>
			<?php endif; ?>
			<?php
			// Change key opens the Connect again form under this row, so the row's buttons never move. A link to this
			// tab with the form open, so it works without JavaScript too; the script opens and closes it in place
			// (js/admin.js, data-gd-toggle). Open already when a notice points at its field.
			$gorilla_search_key_open = $gorilla_search_hosted && ( ( '' !== $gs_notice && 'gorilla-search-key' === Page::notice_field( $gs_notice ) ) || 'key' === Request::query_choice( 'gs_change', array( 'key' ) ) );
			?>
			<?php if ( $gorilla_search_hosted ) : ?>
				<a class="button gd-change-key" href="<?php echo esc_url( add_query_arg( 'gs_change', 'key', Page::url( 'connection' ) ) . '#gorilla-search-change-key' ); ?>" role="button" aria-expanded="<?php echo $gorilla_search_key_open ? 'true' : 'false'; ?>" aria-controls="gorilla-search-change-key" data-gd-toggle="gorilla-search-change-key"><?php echo esc_html( Texts::get( 'change_key' ) ); ?></a>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="gorilla_search_disconnect" />
				<?php wp_nonce_field( 'gorilla_search_disconnect' ); ?>
				<button type="submit" class="button gd-button-quiet gd-button-danger-text" aria-describedby="gorilla-search-disconnect-help"><?php esc_html_e( 'Disconnect', 'gorilla-search' ); ?></button>
			</form>
		</div>
		<?php if ( $gorilla_search_hosted ) : ?>
			<?php // Connect again: the same licence keeps the store with new keys; another starts a new one. ?>
			<div class="gd-connect-again" id="gorilla-search-change-key"<?php echo $gorilla_search_key_open ? '' : ' hidden'; ?>>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once>
					<input type="hidden" name="action" value="gorilla_search_connect" />
					<input type="hidden" name="view" value="connection" />
					<?php wp_nonce_field( 'gorilla_search_connect' ); ?>
					<p>
						<span class="gd-setup-label"><label for="gorilla-search-key"><?php echo esc_html( Texts::get( 'again_label' ) ); ?></label><?php Page::print_tooltip( Texts::get( 'again_tip' ), Texts::get( 'again_name' ), gorilla_search_docs_url( 'connection', 'connect-again' ) ); ?></span>
						<?php
						$gorilla_search_key_required = false;
						$gorilla_search_key_help     = 'gorilla-search-connect-again-help';
						$gorilla_search_key_wide     = true;
						require __DIR__ . '/key-field.php';
						?>
					</p>
					<p class="description" id="gorilla-search-connect-again-help"><?php echo esc_html( Texts::get( $gorilla_search_store ? 'again_help_shop' : 'again_help_site' ) ); ?></p>
					<?php // Cancel closes the form and empties it (js/admin.js, data-gd-close; without JavaScript it reloads the tab); Escape closes it and keeps what was typed. ?>
					<p class="gd-connect-again-go"><button type="submit" class="button"><?php esc_html_e( 'Connect again', 'gorilla-search' ); ?></button> <a class="button" href="<?php echo esc_url( Page::url( 'connection' ) ); ?>" role="button" data-gd-close="gorilla-search-change-key"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a> <span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span></p>
				</form>
			</div>
		<?php endif; ?>
		<p class="description" id="gorilla-search-disconnect-help"><?php echo esc_html( $gorilla_search_store ? __( 'Disconnect switches your shop to WordPress search; you confirm first.', 'gorilla-search' ) : __( 'Disconnect switches your site to WordPress search; you confirm first.', 'gorilla-search' ) ); ?></p>
	<?php endif; ?>
<?php if ( $gorilla_search_hosted ) : ?>
		</div>
	</section>
</div>
<?php else : ?>
</div>
	<?php if ( $gorilla_search_offer ) : ?>
<div class="gd-row2-side">
	<div class="gd-section gd-card gd-setup-promo gd-switch-offer">
		<h2><?php esc_html_e( 'Let us run your search', 'gorilla-search' ); ?></h2>
		<ul class="gd-setup-ticks">
			<li><?php echo esc_html( Texts::get( 'plan_includes' ) ); ?></li>
			<?php if ( 'cloud' === $gorilla_search_kind ) : ?>
				<li><?php esc_html_e( 'No cluster to pay for or look after: we watch, update and repair it', 'gorilla-search' ); ?></li>
				<li><?php esc_html_e( 'Your indexes on your cluster stay as they are', 'gorilla-search' ); ?></li>
			<?php else : ?>
				<li><?php esc_html_e( 'No server to pay for or look after: we watch, update and repair it', 'gorilla-search' ); ?></li>
				<li><?php esc_html_e( 'Your indexes on your server stay as they are', 'gorilla-search' ); ?></li>
			<?php endif; ?>
		</ul>
		<div class="gd-setup-go">
			<a class="button button-primary" href="<?php echo esc_url( Page::url( 'switch' ) ); ?>"><?php esc_html_e( 'Switch to a Gorilla Search plan', 'gorilla-search' ); ?></a>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once>
				<input type="hidden" name="action" value="<?php echo esc_attr( Setup::DISMISS_ACTION ); ?>" />
				<?php wp_nonce_field( Setup::DISMISS_ACTION ); ?>
				<button type="submit" class="button" aria-describedby="gorilla-search-switch-later"><?php esc_html_e( 'Not now', 'gorilla-search' ); ?></button>
			</form>
		</div>
		<p class="description" id="gorilla-search-switch-later"><?php esc_html_e( 'After Not now, you can still switch from the Help tab.', 'gorilla-search' ); ?></p>
	</div>
</div>
	<?php endif; ?>
</div>
<?php endif; ?>
