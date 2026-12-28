<?php
/**
 * File: includes/Admin/views/indexing.php
 * Version: 0.1.2
 * Description: Overview's indexing screen in its second layout, drawn by
 *              progress.php in its place once Admin\Indexing::redesign() is on: on the first index the three steps in
 *              one row, then the percentage, the summary line and the time left in one line, the bar from the first
 *              second (out of 100), a line for each source that stopped, the one "you can close this page" line, and
 *              "Show the new status" with the status region for the poll's end. No Refresh link. The poll
 *              (data-gd-progress, js/admin.js) keeps every part current from Indexing::poll_fields(), never lowering the
 *              percentage while the build goes on, and sets 100% (data-gd-percent-live) once search is live. The steps'
 *              numbers are in the language's digits (data-gd-step-mark); the current step has no hidden word (its
 *              label says "(now)" and it carries aria-current). Its words come from Admin\Indexing and
 *              Page::progress() only.
 *              Variables: as progress.php ($gorilla_search_progress, $gorilla_search_progress_tab,
 *              $gorilla_search_progress_steps).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Indexing;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\Status;

/**
 * Passed in through progress.php.
 *
 * @var array                               $gorilla_search_progress       Page::progress().
 * @var string                              $gorilla_search_progress_tab   overview.
 * @var array<int,array{0:string,1:string}> $gorilla_search_progress_steps The steps, or array().
 */

$gorilla_search_model  = Indexing::model( $gorilla_search_progress, Status::index_state() );
$gorilla_search_words  = Indexing::words();
$gorilla_search_said   = array(
	'done'    => $gorilla_search_words['step_done'],
	'current' => '',
	'next'    => $gorilla_search_words['step_next'],
);
$gorilla_search_number = 0;
?>
<div class="gd-progress gd-progress-one gd-indexing" data-gd-indexing data-gd-percent-live="<?php echo esc_attr( Indexing::percent_words( 100 ) ); ?>"<?php echo $gorilla_search_progress['indexing'] ? ' data-gd-progress="' . esc_url( Page::progress_url() ) . '"' : ''; ?>>
	<?php if ( $gorilla_search_progress_steps ) : ?>
		<?php // The words of each state for screen readers, for the poll to set as the steps change. ?>
		<ol class="gd-setup-steps gd-indexing-steps" data-gd-step-done="<?php echo esc_attr( $gorilla_search_said['done'] ); ?>" data-gd-step-current="<?php echo esc_attr( $gorilla_search_said['current'] ); ?>" data-gd-step-next="<?php echo esc_attr( $gorilla_search_said['next'] ); ?>">
			<?php
			foreach ( $gorilla_search_progress_steps as $gorilla_search_index => $gorilla_search_step ) :
				++$gorilla_search_number;
				$gorilla_search_state = isset( $gorilla_search_model['steps'][ $gorilla_search_index ] ) ? $gorilla_search_model['steps'][ $gorilla_search_index ] : (string) $gorilla_search_step[1];
				$gorilla_search_state = isset( $gorilla_search_said[ $gorilla_search_state ] ) ? $gorilla_search_state : 'next';
				?>
				<li class="gd-setup-step-<?php echo esc_attr( $gorilla_search_state ); ?>" data-gd-step="<?php echo esc_attr( (string) $gorilla_search_number ); ?>" data-gd-step-mark="<?php echo esc_attr( number_format_i18n( $gorilla_search_number ) ); ?>"<?php echo 'current' === $gorilla_search_state ? ' aria-current="step"' : ''; ?>>
					<span class="gd-setup-step-mark" aria-hidden="true"><?php echo 'done' === $gorilla_search_state ? '' : esc_html( number_format_i18n( $gorilla_search_number ) ); ?></span>
					<span class="screen-reader-text" data-gd-step-said><?php echo esc_html( $gorilla_search_said[ $gorilla_search_state ] ); ?></span>
					<?php echo esc_html( $gorilla_search_step[0] ); ?>
				</li>
			<?php endforeach; ?>
		</ol>
	<?php endif; ?>
	<p class="gd-progress-summary"><strong data-gd-progress-percent><?php echo esc_html( Indexing::percent_words( $gorilla_search_model['percent'] ) ); ?></strong> <span data-gd-progress-summary><?php echo esc_html( $gorilla_search_progress['summary'] ); ?></span> <span data-gd-progress-eta><?php echo esc_html( Indexing::eta_words( $gorilla_search_model['eta'] ) ); ?></span></p>
	<?php // From the first second, out of 100; the words above say the same, so the bar is hidden from screen readers. ?>
	<progress class="gd-progress-total" data-gd-progress-total max="100" value="<?php echo esc_attr( (string) $gorilla_search_model['percent'] ); ?>" aria-hidden="true"></progress>
	<?php // Every source's own line, hidden unless it shows (a stop, or getting ready beside a running source); the poll keeps them current. ?>
	<?php foreach ( $gorilla_search_progress['sources'] as $gorilla_search_name => $gorilla_search_source ) : ?>
		<p data-gd-progress-line="<?php echo esc_attr( $gorilla_search_name ); ?>"<?php echo empty( $gorilla_search_source['shown'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $gorilla_search_source['line'] ); ?></p>
	<?php endforeach; ?>
	<?php if ( $gorilla_search_progress['indexing'] ) : ?>
		<p class="description" data-gd-progress-leave><?php echo esc_html( Indexing::close_line( Status::before_first_live(), Page::is_store() ) ); ?></p>
	<?php endif; ?>
	<p data-gd-progress-new hidden><a href="<?php echo esc_url( Page::url( $gorilla_search_progress_tab ) ); ?>"><?php echo esc_html( $gorilla_search_words['new_status'] ); ?></a></p>
	<?php // Read out, not shown: the heading shows the same words. ?>
	<p class="screen-reader-text" role="status" aria-live="polite" data-gd-progress-said></p>
</div>
