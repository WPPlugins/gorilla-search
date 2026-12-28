<?php
/**
 * File: includes/Admin/views/move-button.php
 * Version: 0.1.3
 * Description: On a copy of a site connected to a plan, the second choice beside Connect:
 *              "This site replaces <old address>: move the search index here" sends the copied
 *              connection's store token, so the service moves the search index to this address; one line says what
 *              the old address loses. The plain Connect sends no copied token and gives this site its own index.
 *              Shown inside the connect form, only when the empty field connects with the copied licence.
 *
 * @package gorilla-search
 *
 * @var string $gorilla_search_moved_from The old address (Connection::copied_from()).
 */

defined( 'ABSPATH' ) || exit;

if ( '' === $gorilla_search_moved_from ) {
	return;
}
?>
<p class="description gd-setup-move-words" id="gorilla-search-move-words">
	<?php
	/* translators: %1$s (used three times): the address this site was copied from, such as shop.example.com. */
	echo esc_html( sprintf( __( 'Connect gives this site a search index of its own. If this site takes the place of %1$s (a staging site made live, a move), press "This site replaces %1$s" instead: the search index moves here, and %1$s no longer has Gorilla Search and falls back to WordPress search. The move uses the license key this site was connected with.', 'gorilla-search' ), $gorilla_search_moved_from ) );
	?>
</p>
<p class="gd-setup-move">
	<button type="submit" class="button" name="gorilla_search_move" value="1" aria-describedby="gorilla-search-move-words">
		<?php
		/* translators: %s: the address this site was copied from, such as shop.example.com. */
		echo esc_html( sprintf( __( 'This site replaces %s: move the search index here', 'gorilla-search' ), $gorilla_search_moved_from ) );
		?>
	</button>
</p>
