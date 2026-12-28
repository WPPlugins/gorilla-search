<?php
/**
 * File: includes/Admin/views/switch.php
 * Version: 0.1.23
 * Description: Switching to a plan: for a site on Typesense Cloud or its own server, one
 *              licence key moves it to the Gorilla Search service. The hosted connect does it (view=switch, so a
 *              refusal comes back here); the old server's indexes stay as they are, and until the gap-free move
 *              (backlog item 7) the shop uses WordPress search for about two minutes. The key is required: an own
 *              licence would be refused. Any other state shows no form. Variables: $gs_notice. What the switch does
 *              is said in the edition's words (Texts).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Passed in by Page::render().
 *
 * @var string $gs_notice The current notice code, or ''.
 */

use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Links;

$gorilla_search_store      = Page::is_store();
$gorilla_search_can        = Setup::can_switch();
$gorilla_search_hero_title = __( 'Switch to a Gorilla Search plan', 'gorilla-search' );
$gorilla_search_hero_text  = ! $gorilla_search_can
	? __( 'A site on its own Typesense server can move to a plan here.', 'gorilla-search' )
	: Texts::get( Page::sells_products() ? 'switch_text_products' : 'switch_text' );
$gorilla_search_hero_steps = ! $gorilla_search_can ? array() : array(
	array( __( 'Confirm', 'gorilla-search' ), 'current' ),
	array( Page::sells_products() ? __( 'Products added, minutes for most shops', 'gorilla-search' ) : __( 'Content added, minutes for most sites', 'gorilla-search' ), 'todo' ),
	array( __( 'Search moves over by itself', 'gorilla-search' ), 'todo' ),
);
?>
<div class="gd-setup">
	<?php require __DIR__ . '/card-hero.php'; ?>
	<div class="gd-setup-body">
	<?php if ( ! $gorilla_search_can ) : ?>
		<?php if ( Setup::is_own() ) : ?>
			<p><?php esc_html_e( 'An administrator of this site switches it to a plan.', 'gorilla-search' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'This site is not connected to its own Typesense server, so there is nothing to switch.', 'gorilla-search' ); ?></p>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( Page::url() ); ?>"><?php esc_html_e( 'Back to Gorilla Search', 'gorilla-search' ); ?></a></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-gd-once>
			<input type="hidden" name="action" value="gorilla_search_connect" />
			<input type="hidden" name="view" value="switch" />
			<?php wp_nonce_field( 'gorilla_search_connect' ); ?>
			<p>
				<span class="gd-setup-label"><label for="gorilla-search-key"><strong><?php echo esc_html( Texts::get( 'switch_label' ) ); ?></strong></label><?php Page::print_tooltip( Texts::get( 'switch_tip' ), Texts::get( 'switch_label' ), gorilla_search_docs_url( 'connection', 'switch-plan' ) ); ?></span>
				<?php
				$gorilla_search_key_required = true;
				$gorilla_search_key_help     = 'gorilla-search-key-help';
				$gorilla_search_key_wide     = true;
				require __DIR__ . '/key-field.php';
				?>
			</p>
			<p class="description" id="gorilla-search-key-help">
				<?php Page::print_link_sentence( Texts::get( 'switch_help' ), Page::external_link( Links::PLANS, __( 'Get one', 'gorilla-search' ) ) ); ?>
			</p>
			<div class="gd-setup-callout">
				<p><?php echo esc_html( $gorilla_search_store ? __( 'For about 2 minutes (longer for a large catalog) your shop uses WordPress search, then Gorilla Search again on your plan. Your indexes on your current server stay as they are.', 'gorilla-search' ) : __( 'For about 2 minutes (longer for a large site) your site uses WordPress search, then Gorilla Search again on your plan. Your indexes on your current server stay as they are.', 'gorilla-search' ) ); ?></p>
				<?php // Which search-only key goes, and which stays and should be deleted there. ?>
				<?php $gorilla_search_now = Connection::public_view(); ?>
				<?php if ( ! empty( $gorilla_search_now['made_key'] ) ) : ?>
					<p><?php esc_html_e( 'The search-only key Gorilla Search made on that server is deleted. If that server cannot be reached then, delete the key there yourself, so the old index can no longer be searched.', 'gorilla-search' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'The search-only key you pasted keeps working on that server: delete it there, or delete the old indexes, so they can no longer be searched.', 'gorilla-search' ); ?></p>
				<?php endif; ?>
			</div>
			<p class="gd-setup-go">
				<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Switch now', 'gorilla-search' ); ?></button>
				<a href="<?php echo esc_url( Page::url( 'connection' ) ); ?>"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a>
				<span class="gd-working" role="status" aria-live="polite" data-gd-working="<?php esc_attr_e( 'Connecting. This can take up to a minute.', 'gorilla-search' ); ?>"></span>
			</p>
		</form>
	<?php endif; ?>
	</div>
	<div class="gd-setup-fine">
		<?php if ( $gorilla_search_can ) : ?>
			<span><?php esc_html_e( 'Changed your mind later? Disconnect on the Connection tab, then choose I run my own server or I use Typesense Cloud on the setup screen.', 'gorilla-search' ); ?></span>
		<?php endif; ?>
		<span><?php Page::print_link( gorilla_search_docs_url( 'connect' ), __( 'Connecting and its messages, in the guide', 'gorilla-search' ) ); ?></span>
	</div>
</div>
