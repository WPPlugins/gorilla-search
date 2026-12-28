<?php
/**
 * File: includes/Admin/views/left-list.php
 * Version: 0.1.0
 * Description: The items the free plan's limit leaves out, oldest first, as the cap's own query reads them: what the
 *              list is, 20 a page (title, type, date, Edit), the page links (the page number gs_left in the address,
 *              read-only, no nonce) and WordPress's own lists, oldest first. The body of views/not-in-search.php,
 *              which draws its heading or its closed line around it.
 *              Variables: $gorilla_search_past (Overview::past_free()), $gorilla_search_left (Overview::left_out()),
 *              $gorilla_search_oldest (Overview::oldest_kept()) and $gorilla_search_dated (whether the date from which
 *              everything is in search is said).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The limit passed, from the including view.
 *
 * @var array{count:int,cap:int} $gorilla_search_past
 */

/**
 * The page of the list, from the including view.
 *
 * @var array{page:int,pages:int,left:int,rows:array<int,array{id:int,title:string,type:string,time:int,edit:string}>,read:bool} $gorilla_search_left
 */

/**
 * The oldest kept item's time, or 0, from the including view.
 *
 * @var int $gorilla_search_oldest
 */

/**
 * Whether the date from which everything is in search is said, from the including view.
 *
 * @var bool $gorilla_search_dated
 */

use GorillaSearch\Admin\Overview;
?>
<p><?php echo esc_html( $gorilla_search_dated ? Overview::words( 'list_dated', $gorilla_search_past['count'], $gorilla_search_past['cap'], Overview::date( $gorilla_search_oldest ) ) : Overview::words( 'list', $gorilla_search_past['count'], $gorilla_search_past['cap'] ) ); ?></p>
<?php if ( ! $gorilla_search_left['read'] ) : ?>
	<p><?php esc_html_e( 'The list could not be read just now: the database did not answer. Open this tab again in a minute.', 'gorilla-search' ); ?></p>
<?php elseif ( ! $gorilla_search_left['rows'] ) : ?>
	<?php // Posts changed between the count and the list: say so; the page links below still lead on. ?>
	<p><?php esc_html_e( 'No item to show on this page just now: posts were published or removed a moment ago. Open this tab again.', 'gorilla-search' ); ?></p>
<?php else : ?>
	<table class="gd-tools-phrases gd-left-table">
		<thead class="screen-reader-text">
			<tr>
				<th scope="col"><?php esc_html_e( 'Title', 'gorilla-search' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Type', 'gorilla-search' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Published', 'gorilla-search' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Edit', 'gorilla-search' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $gorilla_search_left['rows'] as $gorilla_search_row ) : ?>
				<tr>
					<td><?php echo esc_html( $gorilla_search_row['title'] ); ?></td>
					<td><?php echo esc_html( $gorilla_search_row['type'] ); ?></td>
					<td><?php echo esc_html( $gorilla_search_row['time'] > 0 ? Overview::date( $gorilla_search_row['time'] ) : '' ); ?></td>
					<td>
						<?php if ( '' !== $gorilla_search_row['edit'] ) : ?>
							<a href="<?php echo esc_url( $gorilla_search_row['edit'] ); ?>"><?php esc_html_e( 'Edit', 'gorilla-search' ); ?><span class="screen-reader-text"> <?php echo esc_html( $gorilla_search_row['title'] ); ?></span></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
<?php if ( $gorilla_search_left['read'] && $gorilla_search_left['pages'] > 1 ) : ?>
	<?php
	$gorilla_search_first_n = ( $gorilla_search_left['page'] - 1 ) * Overview::PER_PAGE + 1;
	$gorilla_search_last_n  = min( $gorilla_search_left['left'], $gorilla_search_left['page'] * Overview::PER_PAGE );
	$gorilla_search_newer_n = min( Overview::PER_PAGE, $gorilla_search_left['left'] - $gorilla_search_last_n );
	?>
	<nav class="gd-left-pages" aria-label="<?php esc_attr_e( 'Pages of the items left out', 'gorilla-search' ); ?>">
		<?php /* translators: 1: the first item shown, 2: the last item shown, 3: how many are left out. */ ?>
		<span><?php echo esc_html( sprintf( __( '%1$s to %2$s of %3$s, oldest first', 'gorilla-search' ), number_format_i18n( $gorilla_search_first_n ), number_format_i18n( $gorilla_search_last_n ), number_format_i18n( $gorilla_search_left['left'] ) ) ); ?></span>
		<?php if ( $gorilla_search_left['page'] > 1 ) : ?>
			<?php /* translators: %s: how many items the previous page shows. */ ?>
			<a class="button" href="<?php echo esc_url( Overview::left_url( $gorilla_search_left['page'] - 1 ) ); ?>"><?php echo esc_html( sprintf( __( 'Previous %s (older)', 'gorilla-search' ), number_format_i18n( Overview::PER_PAGE ) ) ); ?></a>
		<?php endif; ?>
		<?php if ( $gorilla_search_newer_n > 0 ) : ?>
			<?php /* translators: %s: how many items the next page shows. */ ?>
			<a class="button" href="<?php echo esc_url( Overview::left_url( $gorilla_search_left['page'] + 1 ) ); ?>"><?php echo esc_html( sprintf( __( 'Next %s (newer)', 'gorilla-search' ), number_format_i18n( $gorilla_search_newer_n ) ) ); ?></a>
		<?php endif; ?>
	</nav>
<?php endif; ?>
<?php $gorilla_search_lists = Overview::oldest_first_links(); ?>
<?php if ( $gorilla_search_lists ) : ?>
	<p class="description">
		<?php foreach ( $gorilla_search_lists as $gorilla_search_i => $gorilla_search_list ) : ?>
			<?php echo $gorilla_search_i > 0 ? ' &middot; ' : ''; ?><a href="<?php echo esc_url( $gorilla_search_list[0] ); ?>"><?php echo esc_html( $gorilla_search_list[1] ); ?></a>
		<?php endforeach; ?>
	</p>
<?php endif; ?>
