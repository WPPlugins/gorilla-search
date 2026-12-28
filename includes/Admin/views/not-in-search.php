<?php
/**
 * File: includes/Admin/views/not-in-search.php
 * Version: 0.1.4
 * Description: "Not in search: over the free plan's limit" (a figure about search, not a tool), drawn by
 *              Overview::not_in_search() on Overview under the red card once its link asks for it
 *              (Overview::left_open()). Only while Overview::past_free()
 *              holds (the free plan, more published items than its cap, a store not stopped);
 *              nothing otherwise. Overview's red card links here (Overview::LEFT_ID): the items left out, oldest
 *              first, 20 a page (views/left-list.php), then "Upgrade to search all N".
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Overview;
use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Links;

// Past the free plan's limit: the items left out, oldest first, as the cap's own query reads them. Read-only: the page
// number is in the address. Never on a stopped store (past_free() says null there).
$gorilla_search_past = Overview::past_free();
if ( null === $gorilla_search_past ) {
	return;
}
$gorilla_search_left   = Overview::left_out( $gorilla_search_past, Overview::left_page() );
$gorilla_search_oldest = Overview::oldest_kept( $gorilla_search_past['cap'], $gorilla_search_past['count'] );
$gorilla_search_dated  = $gorilla_search_oldest > 0;
?>
<div class="gd-section gd-card gd-tools-left" id="<?php echo esc_attr( Overview::LEFT_ID ); ?>" tabindex="-1">
	<h2><?php echo esc_html( Overview::words( 'list_heading' ) ); ?></h2>
	<?php require __DIR__ . '/left-list.php'; ?>
	<?php
	// What is wrong, and the plan that fixes it.
	$gorilla_search_upgrade = Page::external_link( Links::PLANS, Overview::words( 'upgrade', $gorilla_search_past['count'] ), array( 'class' => 'button button-primary' ) );
	?>
	<p><?php echo wp_kses( $gorilla_search_upgrade, Page::allowed_html() ); ?></p>
</div>
