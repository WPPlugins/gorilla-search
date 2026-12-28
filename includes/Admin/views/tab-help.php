<?php
/**
 * File: includes/Admin/views/tab-help.php
 * Version: 0.2.31
 * Description: The Help tab: the guide on docs.gorillaplugins.com (with its quick start; the free edition has no
 *              setup help offer), support on gorillaplugins.com, how to report a
 *              security issue (the security page; never an e-mail address, 2026-11-07) and Copy for support (the text
 *              in a read-only box and its Copy button; on Help for every site, no longer on Tools).
 *              The license section's name is the edition's (Texts).
 *              "Search box shortcode" after Documentation: [gorilla_search] and
 *              [gorilla_search value="from-address"], each in a read-only field with a Copy button (js/admin.js
 *              data-gd-copy) and a "?" to its section of the guide, and how the second fills the box on a
 *              page-not-found page, with the guide's page. The free edition shows no cards of our other plugins
 *              and no affiliate card: the page footer, "Made by Gorilla DevOps - More plugins", is its one credit
 *              line.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Connect;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Setup;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\LicenceKeys;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Request;
use GorillaSearch\Core\Settings;
use GorillaSearch\Plugin;

$gorilla_search_can_forget = current_user_can( Connect::CAPABILITY ) && LicenceKeys::kept_in_use();
$gorilla_search_confirm    = $gorilla_search_can_forget && 'forget_licence' === Request::query_choice( 'gs_confirm', array( 'forget_licence' ) );
?>
<?php if ( $gorilla_search_confirm ) : ?>
	<div class="gd-section gd-card gd-card-warning">
		<?php // Focus on the question, never on the button that forgets. ?>
		<h2 tabindex="-1" autofocus><?php echo esc_html( Texts::get( 'forget_title' ) ); ?></h2>
		<p><?php echo esc_html( Texts::get( 'forget_text' ) ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="gorilla_search_forget_licence" />
			<input type="hidden" name="confirm" value="1" />
			<?php wp_nonce_field( 'gorilla_search_forget_licence' ); ?>
			<button type="submit" class="button gd-button-warning"><?php echo esc_html( Texts::get( 'forget_button' ) ); ?></button>
			<a class="button" href="<?php echo esc_url( Page::url( 'help' ) ); ?>"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a>
		</form>
	</div>
<?php endif; ?>
<div class="gd-section gd-card gd-settings-card">
	<h2 class="screen-reader-text"><?php esc_html_e( 'Help', 'gorilla-search' ); ?></h2>
	<section class="gd-set">
		<div class="gd-set-head"><h3><?php echo esc_html( Texts::get( 'help_licence' ) ); ?></h3></div>
		<div class="gd-set-opts">
			<p><?php Page::print_masked_key_text( Page::licence_line( true ) ); ?></p>
			<?php if ( $gorilla_search_can_forget && ! $gorilla_search_confirm ) : ?>
				<p class="description" id="gorilla-search-forget-licence-help"><?php echo esc_html( Plugin::pro() && '' !== LicenceKeys::licence_without_connection() ? __( 'A license key from an earlier connection is also kept on this site; updates use the other key shown here. Forget the kept key before you hand the site to someone else.', 'gorilla-search' ) : Texts::get( 'forget_help' ) ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="gorilla_search_forget_licence" />
					<?php wp_nonce_field( 'gorilla_search_forget_licence' ); ?>
					<p><button type="submit" class="button gd-button-warning" aria-describedby="gorilla-search-forget-licence-help"><?php echo esc_html( Texts::get( 'forget_button' ) ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
	</section>
	<?php if ( Setup::can_switch() ) : ?>
		<?php // The switch to a plan is always reachable here, also after "Not now" on the Connection tab. ?>
		<section class="gd-set">
			<div class="gd-set-head"><h3><?php esc_html_e( 'Gorilla Search plan', 'gorilla-search' ); ?></h3></div>
			<div class="gd-set-opts"><p><a href="<?php echo esc_url( Page::url( 'switch' ) ); ?>"><?php esc_html_e( 'Switch to a Gorilla Search plan', 'gorilla-search' ); ?></a></p></div>
		</section>
	<?php endif; ?>
	<section class="gd-set">
		<div class="gd-set-head"><h3><?php esc_html_e( 'Documentation', 'gorilla-search' ); ?></h3></div>
		<div class="gd-set-opts gd-link-list">
			<p><?php Page::print_link( gorilla_search_docs_url(), __( 'The Gorilla Search guide', 'gorilla-search' ) ); ?></p>
			<p><?php Page::print_link( gorilla_search_docs_url( 'faq' ), __( 'The FAQ, in the guide', 'gorilla-search' ) ); ?></p>
			<p><?php Page::print_link( gorilla_search_docs_url( 'quick-start' ), __( 'Quick start: live in 5 minutes', 'gorilla-search' ) ); ?></p>
		</div>
	</section>
	<section class="gd-set" id="gorilla-search-shortcode">
		<div class="gd-set-head">
			<h3><?php esc_html_e( 'Search box shortcode', 'gorilla-search' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Put a search box in any page, post or widget.', 'gorilla-search' ); ?></p>
		</div>
		<div class="gd-set-opts">
			<?php
			// Each shortcode in a read-only field, so the Copy button copies exactly it (js/admin.js data-gd-copy).
			$gorilla_search_codes = array(
				'gorilla-search-shortcode-plain'   => array(
					'[gorilla_search]',
					__( 'The search box shortcode', 'gorilla-search' ),
					__( 'Paste it into a page, a post or a widget: it shows a search box that opens the drop-down while people type.', 'gorilla-search' ),
					gorilla_search_docs_url( 'search', 'shortcode' ),
				),
				'gorilla-search-shortcode-address' => array(
					'[gorilla_search value="from-address"]',
					__( 'The search box shortcode for a page-not-found page', 'gorilla-search' ),
					__( 'For a page-not-found page you build yourself: on a page not found it fills the box with the words of the missing address and opens the drop-down when there is room under it.', 'gorilla-search' ),
					gorilla_search_docs_url( 'search', 'from-address' ),
				),
			);
			?>
			<?php foreach ( $gorilla_search_codes as $gorilla_search_code_id => $gorilla_search_code ) : ?>
				<p class="gd-shortcode">
					<label for="<?php echo esc_attr( $gorilla_search_code_id ); ?>" class="screen-reader-text"><?php echo esc_html( $gorilla_search_code[1] ); ?></label>
					<input type="text" id="<?php echo esc_attr( $gorilla_search_code_id ); ?>" class="code" value="<?php echo esc_attr( $gorilla_search_code[0] ); ?>" size="<?php echo esc_attr( (string) strlen( $gorilla_search_code[0] ) ); ?>" readonly="readonly" />
					<button type="button" class="button" data-gd-copy="<?php echo esc_attr( $gorilla_search_code_id ); ?>" data-gd-copied="<?php esc_attr_e( 'Copied.', 'gorilla-search' ); ?>" data-gd-copy-failed="<?php esc_attr_e( 'The text is selected: press Ctrl+C (Cmd+C on a Mac).', 'gorilla-search' ); ?>"><?php esc_html_e( 'Copy', 'gorilla-search' ); ?><span class="screen-reader-text"> <?php echo esc_html( $gorilla_search_code[0] ); ?></span></button>
					<?php Page::print_tooltip( $gorilla_search_code[2], $gorilla_search_code[1], $gorilla_search_code[3] ); ?>
					<span class="gd-copy-message" role="status" aria-live="polite"></span>
				</p>
			<?php endforeach; ?>
			<p class="description">
				<?php echo esc_html__( 'The second one is for a page-not-found page you build yourself: on a page not found it fills the box with the words of the missing address and opens the drop-down when there is room under it; on any other page its box stays empty.', 'gorilla-search' ) . ' '; ?>
				<?php Page::print_link( gorilla_search_docs_url( 'search', 'shortcode' ), __( 'How, in the guide', 'gorilla-search' ) ); ?>
			</p>
		</div>
	</section>
	<section class="gd-set">
		<div class="gd-set-head"><h3><?php esc_html_e( 'Support', 'gorilla-search' ); ?></h3></div>
		<div class="gd-set-opts gd-link-list"><p><?php Page::print_link( Links::SUPPORT, __( 'Contact support', 'gorilla-search' ) ); ?></p></div>
	</section>
	<section class="gd-set">
		<div class="gd-set-head"><h3><?php esc_html_e( 'Report a security issue', 'gorilla-search' ); ?></h3></div>
		<div class="gd-set-opts">
			<p><?php esc_html_e( 'Please tell us privately, never in a public forum or a review. Our security page says how.', 'gorilla-search' ); ?></p>
			<p><?php Page::print_link( Links::SECURITY, __( 'How to report a security issue', 'gorilla-search' ) ); ?></p>
		</div>
	</section>
	<?php // Copy for support, always here (it was on Tools): the text in a read-only box and the Copy button (data-gd-copy). ?>
	<section class="gd-set">
		<div class="gd-set-head">
			<h3><?php esc_html_e( 'Copy for support', 'gorilla-search' ); ?></h3>
			<p class="description" id="gorilla-search-system-info-help"><?php esc_html_e( 'Press Copy for support to copy the text below, then paste it into a message to support. It holds no keys and no personal data.', 'gorilla-search' ); ?></p>
		</div>
		<div class="gd-set-opts">
			<label for="gorilla-search-system-info" class="screen-reader-text"><?php esc_html_e( 'Copy for support', 'gorilla-search' ); ?></label>
			<?php $gorilla_search_info = Page::system_info(); ?>
			<?php // One row per line, at most 20, then the box scrolls. ?>
			<textarea id="gorilla-search-system-info" class="large-text code" wrap="off" rows="<?php echo esc_attr( (string) min( 20, substr_count( $gorilla_search_info, "\n" ) + 1 ) ); ?>" readonly="readonly" aria-describedby="gorilla-search-system-info-help"><?php echo esc_textarea( $gorilla_search_info ); ?></textarea>
			<p>
				<button type="button" class="button" data-gd-copy="gorilla-search-system-info" data-gd-copied="<?php esc_attr_e( 'Copied. Paste it into your message to support.', 'gorilla-search' ); ?>" data-gd-copy-failed="<?php esc_attr_e( 'The text is selected: press Ctrl+C (Cmd+C on a Mac).', 'gorilla-search' ); ?>"><?php esc_html_e( 'Copy for support', 'gorilla-search' ); ?></button>
				<span class="gd-copy-message" role="status" aria-live="polite"></span>
			</p>
		</div>
	</section>
</div>
