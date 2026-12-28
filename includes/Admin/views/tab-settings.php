<?php
/**
 * File: includes/Admin/views/tab-settings.php
 * Version: 0.2.33
 * Description: The Settings tab: every setting a person (the footer line under it comes from Page::footer())
 *              changes, on one page, in one form "settings" posting to options.php, so the one sanitizer saves all of
 *              them together (a missing toggle is an unchecked one; nothing else in the option changes). Three cards,
 *              an h2 each: What to search (the search-box switch, "Search box on page not found"
 *              under it), the content types, searching inside the text of
 *              posts and pages, which says what switching it on makes readable and, after switching it off, that the
 *              text is still in the index until the rebuild is done; an administrator's switch, a plain line for
 *              anyone else; out-of-stock products; on the free plan, under the content types, that product search
 *              needs a paid plan, PlanNotices::products_line()),
 *              Drop-down (the list under a search box is called the drop-down wherever a
 *              person reads it, its colors follow the site with no option; the keys stay suggest_*; grouped by type, first, shown in its state and disabled, with the line
 *              "Set in your site's wp-config.php file.", while the constant GORILLA_SEARCH_GROUPED decides, the stored
 *              choice then kept by the sanitizer; then price, image, short description, how fast search answered,
 *              placeholder) and Powered by
 *              Gorilla Search Pro (the credit switch, off by default; a static preview of the dropdown drawn light and dark
 *              side by side, whose credit row js/admin.js shows and hides with the switch; without JavaScript it shows the saved state).
 *              One Save button. Under Delete all data, while Action Scheduler is installed as a plugin of its own, that it stays.
 *              The connection lives on the Connection tab. Variables: $gs_settings, $gs_notice.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings, passed in by Page::render().
 *
 * @var array<string,mixed> $gs_settings
 * @var string               $gs_notice
 */

use GorillaSearch\Admin\Helper;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\PlanNotices;
use GorillaSearch\Admin\Texts;
use GorillaSearch\Core\Index\Content;
use GorillaSearch\Core\SearchBox;
use GorillaSearch\Core\Settings;

$gorilla_search_store = Page::is_store();

/*
 * One switch row, drawn here: the house toggle's markup with the house tooltip beside the bold name (in the label's cell, never
 * inside the label, so a tap on the "?" does not flip the switch), its "?" linking to the row's section of the guide ($docs).
 * A missing toggle is an unchecked one.
 */
$gorilla_search_toggle = static function ( $key, $label, $help, $tip, $docs, $lock = null ) use ( $gs_settings ) {
	$id = 'gorilla-search-' . str_replace( '_', '-', $key );
	?>
	<div class="gd-opt">
		<label class="gd-switch">
			<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( is_bool( $lock ) ? $lock : ! empty( $gs_settings[ $key ] ) ); ?><?php disabled( is_bool( $lock ) ); ?><?php echo '' !== $help ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : ''; ?> />
			<span class="gd-slider" aria-hidden="true"></span>
		</label>
		<div class="gd-opt-text">
			<span class="gd-opt-name"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label><?php Page::print_tooltip( $tip, $label, $docs ); ?></span>
			<?php if ( '' !== $help ) : ?>
				<p class="description" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<?php
};
?>
<?php if ( ! Page::is_connected() ) : ?>
	<?php // Settings stays open before connecting (the setup screen links it): one line says so, with the way to connect. ?>
	<p class="gd-settings-connect">
		<?php echo esc_html( $gorilla_search_store ? __( 'Gorilla Search is not connected yet, so your shop uses WordPress search; these settings apply once it is.', 'gorilla-search' ) : __( 'Gorilla Search is not connected yet, so your site uses WordPress search; these settings apply once it is.', 'gorilla-search' ) ); ?>
		<a href="<?php echo esc_url( Page::url() ); ?>"><?php esc_html_e( 'Connect', 'gorilla-search' ); ?></a>
	</p>
<?php endif; ?>
<form method="post" action="options.php">
	<?php Page::form_fields( 'settings' ); ?>
	<div class="gd-section gd-card gd-settings-card">
		<section class="gd-set" id="gorilla-search-what">
			<div class="gd-set-head">
				<div class="gd-set-title">
					<h2><?php esc_html_e( 'What to search', 'gorilla-search' ); ?></h2>
					<?php
					$gorilla_search_what_tip = Page::sells_products() ? __( 'Every content type of your site that shoppers can search: products, posts, pages and your own types. A newly chosen type is searchable once its index is built.', 'gorilla-search' ) : __( 'Every content type of your site that people can search: posts, pages and your own types. A newly chosen type is searchable once its index is built.', 'gorilla-search' );
					Page::print_tooltip( $gorilla_search_what_tip, __( 'What to search', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'what-to-search-card' ) );
					?>
				</div>
				<p class="description"><?php echo esc_html( $gorilla_search_store ? __( 'What shoppers find when they search.', 'gorilla-search' ) : __( 'What visitors find when they search.', 'gorilla-search' ) ); ?></p>
			</div>
			<div class="gd-set-opts">
				<fieldset class="gd-chips">
					<legend class="screen-reader-text"><?php esc_html_e( 'Search in', 'gorilla-search' ); ?></legend>
					<?php foreach ( Page::post_type_choices() as $gorilla_search_type => $gorilla_search_label ) : ?>
						<label class="gd-chip">
							<input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $gorilla_search_type ); ?>" <?php checked( in_array( $gorilla_search_type, (array) $gs_settings['post_types'], true ) ); ?> />
							<span><?php echo esc_html( $gorilla_search_label ); ?></span>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<?php
				// Pro on the free plan: one line under the content types (its service has no products collection): Pro's key
				// gives the grayed Products' reason.
				PlanNotices::products_line();
				$gorilla_search_toggle(
					'search_box',
					$gorilla_search_store ? __( "Use Gorilla Search for my shop's search box", 'gorilla-search' ) : __( "Use Gorilla Search for my site's search box", 'gorilla-search' ),
					SearchBox::searches_products() ? __( "Off: your theme's search boxes stay as your theme made them, with no drop-down, and their searches use WordPress search.", 'gorilla-search' ) : __( "Off: your theme's search boxes stay as your theme made them, with no drop-down.", 'gorilla-search' ),
					__( "On: your theme's search boxes open the drop-down while people type, and their searches use Gorilla Search. Off leaves them as your theme made them.", 'gorilla-search' ),
					gorilla_search_docs_url( 'settings', 'search-box-switch' )
				);
				$gorilla_search_toggle(
					'not_found_box',
					__( 'Search box on page not found', 'gorilla-search' ),
					__( 'On: a visitor who lands on a missing page gets a search already filled in, from the words of the address.', 'gorilla-search' ),
					__( "On: when a visitor opens an address that does not exist, your theme's page-not-found search box is filled with the words of that address and opens the drop-down when there is room under it. If that page has no search box, a small one is added under your theme's message. It works while the search box is on and your site is connected. Off: the page stays as your theme made it.", 'gorilla-search' ),
					gorilla_search_docs_url( 'settings', 'not-found-box' )
				);
				// While the text is switched off and the index that serves searches still holds it, the row says so.
				$gorilla_search_text_off = __( 'Off: posts and pages are found by their title and their excerpt, and their text is not in the search index.', 'gorilla-search' );
				if ( Content::text_leaving() > 0 ) {
					$gorilla_search_text_off = Content::text_rebuild_blocked()
						? __( 'Off: posts and pages are found by their title and their excerpt. The text is still in the search index, and no rebuild can take it out now; it goes with the next rebuild once search is connected and running and posts or pages are searched.', 'gorilla-search' )
						: __( 'Off: posts and pages are found by their title and their excerpt. The text is still in the search index until the rebuild is done.', 'gorilla-search' );
				}
				$gorilla_search_text_on = __( 'On: their text is searched too, and anyone can then read the text of every published post and page through the search key in your pages, also where a membership plugin hides it on the page.', 'gorilla-search' );
				if ( Settings::can_delete_data() ) {
					$gorilla_search_toggle(
						'body_text',
						__( 'Search inside the text of posts and pages', 'gorilla-search' ),
						$gorilla_search_text_off . ' ' . $gorilla_search_text_on,
						__( 'Leave it off when your site has text that only members or customers may read. A change builds the index of your posts and pages again by itself; search goes on as before until that is done.', 'gorilla-search' ),
						gorilla_search_docs_url( 'settings', 'body-text' )
					);
					// Only a form that shows this row changes the switch (Settings::TEXT_ROW).
					?>
					<input type="hidden" name="<?php echo esc_attr( Settings::OPTION . '[' . Settings::TEXT_ROW . ']' ); ?>" value="1" />
					<?php
				} else {
					?>
					<p class="description" id="gorilla-search-body-text"><?php echo esc_html( ( ! empty( $gs_settings['body_text'] ) ? __( 'Search inside the text of posts and pages is on. Only an administrator can change this.', 'gorilla-search' ) . ' ' . $gorilla_search_text_on : __( 'Search inside the text of posts and pages is off. Only an administrator can change this.', 'gorilla-search' ) . ' ' . $gorilla_search_text_off ) ); ?></p>
					<?php
				}
				if ( Page::sells_products() ) {
					$gorilla_search_toggle( 'show_out_of_stock', __( 'Show out-of-stock products', 'gorilla-search' ), '', __( 'On: products that are out of stock are found too. Off: shoppers find only products they can buy now.', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'out-of-stock' ) );
				} else {
					// Only where products are searched; otherwise the form carries the stored value, so a save keeps it.
					Page::kept_toggle( 'show_out_of_stock', $gs_settings );
				}
				?>
			</div>
		</section>
		<section class="gd-set" id="gorilla-search-suggestions">
			<div class="gd-set-head">
				<div class="gd-set-title">
					<h2><?php esc_html_e( 'Drop-down', 'gorilla-search' ); ?></h2>
					<?php Page::print_tooltip( $gorilla_search_store ? __( 'What each result in the drop-down shows while a shopper types: its price, its image and its short description. Fewer details make a shorter list.', 'gorilla-search' ) : __( 'What each result in the drop-down shows while a visitor types: its image and its short description. Fewer details make a shorter list.', 'gorilla-search' ), __( 'Drop-down', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'suggestions-card' ) ); ?>
				</div>
				<p class="description"><?php esc_html_e( 'The list that opens under a search box while people type.', 'gorilla-search' ); ?></p>
				<?php // Its colors come from the site around each box (js/search.js, css/search.css): said once, no option. ?>
				<p class="description"><?php esc_html_e( 'Its colors follow your site, on a light or a dark theme.', 'gorilla-search' ); ?></p>
			</div>
			<div class="gd-set-opts">
				<?php
				// While wp-config.php's GORILLA_SEARCH_GROUPED is true or false, it decides: the switch shows its state.
				$gorilla_search_grouped_lock = SearchBox::grouped_constant();
				$gorilla_search_toggle(
					'suggest_grouped',
					__( 'Group the drop-down by type', 'gorilla-search' ),
					null !== $gorilla_search_grouped_lock ? __( "Set in your site's wp-config.php file.", 'gorilla-search' ) : ( Page::sells_products() ? __( 'On: products, posts, pages and your own types each get their own heading. Off: one short list.', 'gorilla-search' ) : __( 'On: posts, pages and your own types each get their own heading. Off: one short list.', 'gorilla-search' ) ),
					Page::sells_products() ? __( 'On: the list that opens while people type shows products, posts, pages and your own types each under its own heading, side by side on a wide screen. Off: one short list. Nothing changes until you press Save settings.', 'gorilla-search' ) : __( 'On: the list that opens while people type shows posts, pages and your own types each under its own heading, side by side on a wide screen. Off: one short list. Nothing changes until you press Save settings.', 'gorilla-search' ),
					gorilla_search_docs_url( 'settings', 'grouped' ),
					$gorilla_search_grouped_lock
				);
				if ( Page::sells_products() ) {
					$gorilla_search_toggle( 'suggest_price', __( 'Show price', 'gorilla-search' ), '', __( "Shows each product's price in the drop-down.", 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'show-price' ) );
				} else {
					Page::kept_toggle( 'suggest_price', $gs_settings );
				}
				$gorilla_search_toggle( 'suggest_image', __( 'Show image', 'gorilla-search' ), '', __( 'Shows a small image beside each result in the drop-down. Without images the list is shorter.', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'show-image' ) );
				$gorilla_search_toggle( 'suggest_excerpt', __( 'Show short description', 'gorilla-search' ), '', __( 'Shows a line of the short description under each result in the drop-down. It makes the list longer.', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'show-short-description' ) );
				$gorilla_search_toggle(
					'suggest_time',
					__( 'Show how fast search answered', 'gorilla-search' ),
					__( 'Adds a line such as "13 results in 0.04 s" at the foot of the drop-down.', 'gorilla-search' ),
					__( 'The time from sending the search to showing the list, as each visitor\'s browser measured it: a slow connection shows a slower time.', 'gorilla-search' ),
					gorilla_search_docs_url( 'settings', 'timing-line' )
				);
				?>
				<div class="gd-opt gd-opt-field">
					<span class="gd-opt-name"><label for="gorilla-search-placeholder"><?php esc_html_e( 'Placeholder text', 'gorilla-search' ); ?></label><?php Page::print_tooltip( __( 'The gray text in an empty search box, such as "What are you looking for?" Nothing changes until you press Save settings.', 'gorilla-search' ), __( 'Placeholder text', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'placeholder-text' ) ); ?></span>
					<div>
						<input type="text" id="gorilla-search-placeholder" class="regular-text" maxlength="80" name="<?php echo esc_attr( Settings::OPTION ); ?>[placeholder]" value="<?php echo esc_attr( $gs_settings['placeholder'] ); ?>" aria-describedby="gorilla-search-placeholder-help" />
						<p class="description" id="gorilla-search-placeholder-help"><?php esc_html_e( "Leave empty to keep your theme's. It applies only where Gorilla Search shows its drop-down.", 'gorilla-search' ); ?></p>
					</div>
				</div>
			</div>
		</section>
		<section class="gd-set" id="gorilla-search-credit">
			<div class="gd-set-head">
				<div class="gd-set-title">
					<h2><?php echo esc_html( SearchBox::credit_words() ); ?></h2>
					<?php Page::print_tooltip( $gorilla_search_store ? __( 'A small line under the drop-down that links to gorillaplugins.com. It helps other shop owners find fast search. The link carries nothing about your shop.', 'gorilla-search' ) : __( 'A small line under the drop-down that links to gorillaplugins.com. It helps other site owners find fast search. The link carries nothing about your site.', 'gorilla-search' ), SearchBox::credit_words(), gorilla_search_docs_url( 'settings', 'powered-by' ) ); ?>
				</div>
				<p class="description"><?php esc_html_e( 'Off unless you turn it on. Search engines are told not to count the link.', 'gorilla-search' ); ?></p>
			</div>
			<div class="gd-set-opts">
				<?php
				$gorilla_search_toggle(
					'credit_link',
					/* translators: %s: the credit's words, "Powered by Gorilla Search Pro". */
					sprintf( __( 'Show "%s" under the drop-down', 'gorilla-search' ), SearchBox::credit_words() ),
					$gorilla_search_store ? __( 'Thank you: it helps other shop owners find fast search. It takes the colors of the drop-down, on a light or a dark theme.', 'gorilla-search' ) : __( 'Thank you: it helps other site owners find fast search. It takes the colors of the drop-down, on a light or a dark theme.', 'gorilla-search' ),
					$gorilla_search_store ? __( 'A small line under the drop-down that links to gorillaplugins.com. The link carries nothing about your shop.', 'gorilla-search' ) : __( 'A small line under the drop-down that links to gorillaplugins.com. The link carries nothing about your site.', 'gorilla-search' ),
					gorilla_search_docs_url( 'settings', 'credit-link' )
				);
				?>
				<?php // A picture of the dropdown, not a control: light and dark in one frame, the credit line always in it. ?>
				<div class="gd-preview-frame">
					<span class="gd-preview-frame-label" aria-hidden="true"><?php esc_html_e( 'Preview', 'gorilla-search' ); ?></span>
					<div class="gd-preview-pair" aria-hidden="true">
						<?php foreach ( array( 'light', 'dark' ) as $gorilla_search_theme ) : ?>
							<div class="gd-preview gd-preview-<?php echo esc_attr( $gorilla_search_theme ); ?>" data-gd-preview="<?php echo esc_attr( $gorilla_search_theme ); ?>">
								<span class="gd-preview-label"><?php echo esc_html( 'light' === $gorilla_search_theme ? __( 'On a light theme', 'gorilla-search' ) : __( 'On a dark theme', 'gorilla-search' ) ); ?></span>
								<span class="gd-preview-item"><?php echo esc_html( Page::sells_products() ? __( 'Solar panel kit 400 W', 'gorilla-search' ) : __( 'How to choose a solar panel', 'gorilla-search' ) ); ?></span>
								<span class="gd-preview-all"><?php esc_html_e( 'See all results', 'gorilla-search' ); ?></span>
								<?php // The credit as the dropdown draws it: the name in bold where the translation places it. ?>
								<span class="gs-suggest-credit"><?php echo wp_kses( SearchBox::credit_html(), array( 'strong' => array() ) ); ?></span>
							</div>
						<?php endforeach; ?>
					</div>
					<?php // The caption as drawn: one plain sentence, the same whatever the switch says. ?>
					<p class="description gd-preview-caption" data-gd-preview-caption><?php echo esc_html( $gorilla_search_store ? __( 'Shoppers see the line only when the switch is on and saved.', 'gorilla-search' ) : __( 'Visitors see the line only when the switch is on and saved.', 'gorilla-search' ) ); ?></p>
				</div>
			</div>
		</section>
	</div>
	<div class="gd-section gd-card gd-settings-card" id="gorilla-search-delete-card">
		<section class="gd-set">
			<div class="gd-set-head">
				<div class="gd-set-title">
					<h2><?php esc_html_e( 'When you delete the plugin', 'gorilla-search' ); ?></h2>
					<?php Page::print_tooltip( __( 'What happens to the plugin\'s data when you delete it on the Plugins screen.', 'gorilla-search' ), __( 'When you delete the plugin', 'gorilla-search' ), gorilla_search_docs_url( 'settings', 'delete-data-card' ) ); ?>
				</div>
				<p class="description"><?php echo esc_html( Texts::get( 'deactivate_keeps' ) ); ?></p>
			</div>
			<div class="gd-set-opts">
				<?php if ( Settings::can_delete_data() ) : ?>
					<?php
					$gorilla_search_toggle(
						'delete_data',
						__( 'Delete all data', 'gorilla-search' ),
						Texts::get( 'delete_off_tip' ) . ' ' . __( 'On: deleting the plugin removes them all and gives the connection back.', 'gorilla-search' ),
						__( 'Turn it on only when you remove the plugin for good: a reinstall then starts from the beginning, with a new connect.', 'gorilla-search' ),
						gorilla_search_docs_url( 'settings', 'delete-data' )
					);
					?>
				<?php else : ?>
					<p class="description"><?php echo esc_html( ! empty( $gs_settings['delete_data'] ) ? Texts::get( 'delete_on_line' ) : Texts::get( 'delete_off_line' ) ); ?></p>
				<?php endif; ?>
				<?php if ( Helper::installed() ) : ?>
					<?php // Installed as a plugin of its own: deleting this plugin never deletes it, since others may run on it. ?>
					<p class="description gd-scheduler-stays"><?php esc_html_e( 'Action Scheduler stays installed, because other plugins may use it. If you no longer need it, you can delete it on the Plugins screen.', 'gorilla-search' ); ?></p>
				<?php endif; ?>
			</div>
		</section>
		<div class="gd-save">
			<button type="submit" name="submit" id="submit" class="button button-primary" aria-describedby="gorilla-search-save-help"><?php esc_html_e( 'Save settings', 'gorilla-search' ); ?></button>
			<span class="description" id="gorilla-search-save-help"><?php esc_html_e( 'Saved settings apply at once; a newly chosen content type once its index is built.', 'gorilla-search' ); ?></span>
		</div>
	</div>
</form>
