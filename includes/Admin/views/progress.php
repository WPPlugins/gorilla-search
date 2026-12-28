<?php
/**
 * File: includes/Admin/views/progress.php
 * Version: 0.1.8
 * Description: A build's progress: one summary
 *              line ("512 of 1,248 products sent.") with the time left beside it once js/admin.js has seen two answers
 *              of the poll, one big bar (not shown while every source is still getting ready, so old counts never
 *              draw a full bar), a line for each source that stopped, on the first index the three steps, then the
 *              leave line, Refresh, "Show the new status" for the poll's end and the status region. Used by Overview's
 *              state card and by Tools' Rebuild card; the poll (data-gd-progress, Page::progress_url()) is the same.
 *              Variables: $gorilla_search_progress (Page::progress()), $gorilla_search_progress_tab (overview or
 *              tools), $gorilla_search_progress_steps (the first index's steps, array( label, done|current|next ), or
 *              array()). Overview draws the redesigned screen (indexing.php) instead once Admin\Indexing::redesign() is on.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Indexing;
use GorillaSearch\Admin\Page;

/**
 * Passed in by the view that requires this file.
 *
 * @var array                               $gorilla_search_progress       Page::progress().
 * @var string                              $gorilla_search_progress_tab   overview or tools.
 * @var array<int,array{0:string,1:string}> $gorilla_search_progress_steps The steps, or array().
 */

if ( 'overview' === $gorilla_search_progress_tab && Indexing::redesign() ) {
	// The redesigned indexing screen; Tools' Rebuild card keeps this one.
	require __DIR__ . '/indexing.php';
	return;
}

$gorilla_search_progress_number = 0;
?>
<div class="gd-progress gd-progress-one"<?php echo $gorilla_search_progress['indexing'] ? ' data-gd-progress="' . esc_url( Page::progress_url() ) . '"' : ''; ?> data-gd-eta-one="<?php esc_attr_e( 'About 1 minute left.', 'gorilla-search' ); ?>" data-gd-eta-many="<?php /* translators: %s: a number of minutes, more than one. */ esc_attr_e( 'About %s minutes left.', 'gorilla-search' ); ?>">
	<?php // Always printed, hidden while empty, so the poll can fill them. ?>
	<p class="gd-progress-summary"<?php echo '' === $gorilla_search_progress['summary'] ? ' hidden' : ''; ?>><strong data-gd-progress-summary><?php echo esc_html( $gorilla_search_progress['summary'] ); ?></strong> <span data-gd-progress-eta></span></p>
	<progress class="gd-progress-total" data-gd-progress-total max="<?php echo esc_attr( (string) max( 1, $gorilla_search_progress['total'] ) ); ?>" value="<?php echo esc_attr( (string) min( $gorilla_search_progress['sent'], max( 1, $gorilla_search_progress['total'] ) ) ); ?>" aria-hidden="true"<?php echo $gorilla_search_progress['ready'] ? ' hidden' : ''; ?>></progress>
	<?php // Every source's own line, hidden unless it shows (a stop, or getting ready beside a running source); the poll keeps them current. ?>
	<?php foreach ( $gorilla_search_progress['sources'] as $gorilla_search_name => $gorilla_search_source ) : ?>
		<p data-gd-progress-line="<?php echo esc_attr( $gorilla_search_name ); ?>"<?php echo empty( $gorilla_search_source['shown'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $gorilla_search_source['line'] ); ?></p>
	<?php endforeach; ?>
	<?php if ( $gorilla_search_progress_steps ) : ?>
		<ol class="gd-setup-steps gd-progress-steps">
			<?php
			foreach ( $gorilla_search_progress_steps as $gorilla_search_step ) :
				++$gorilla_search_progress_number;
				?>
				<li class="gd-setup-step-<?php echo esc_attr( $gorilla_search_step[1] ); ?>"<?php echo 'current' === $gorilla_search_step[1] ? ' aria-current="step"' : ''; ?>>
					<span class="gd-setup-step-mark" aria-hidden="true"><?php echo 'done' === $gorilla_search_step[1] ? '' : esc_html( number_format_i18n( $gorilla_search_progress_number ) ); ?></span>
					<?php if ( 'done' === $gorilla_search_step[1] ) : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Done:', 'gorilla-search' ); ?></span>
					<?php elseif ( 'current' === $gorilla_search_step[1] ) : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Now:', 'gorilla-search' ); ?></span>
					<?php else : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Next:', 'gorilla-search' ); ?></span>
					<?php endif; ?>
					<?php echo esc_html( $gorilla_search_step[0] ); ?>
				</li>
			<?php endforeach; ?>
		</ol>
	<?php endif; ?>
	<?php // The leave line and Refresh, hidden together by the poll's end: "Show the new status" then says the same. ?>
	<p class="description" data-gd-progress-refresh>
		<?php if ( $gorilla_search_progress['indexing'] ) : ?>
			<span data-gd-progress-leave><?php esc_html_e( 'You can leave this page: indexing goes on in the background.', 'gorilla-search' ); ?></span>
		<?php endif; ?>
		<a href="<?php echo esc_url( Page::url( $gorilla_search_progress_tab ) ); ?>"><?php esc_html_e( 'Refresh', 'gorilla-search' ); ?></a>
	</p>
	<p data-gd-progress-new hidden><a href="<?php echo esc_url( Page::url( $gorilla_search_progress_tab ) ); ?>"><?php esc_html_e( 'Show the new status', 'gorilla-search' ); ?></a></p>
	<?php // Read out, not shown: the heading shows the same words. ?>
	<p class="screen-reader-text" role="status" aria-live="polite" data-gd-progress-said></p>
</div>
