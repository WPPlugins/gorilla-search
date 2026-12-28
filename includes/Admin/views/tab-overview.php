<?php
/**
 * File: includes/Admin/views/tab-overview.php
 * Version: 0.4.51
 * Description: The Overview tab: whether search works and on what, and nothing else. A site not connected
 *              never reaches it (Page::current_view() shows the setup screen). The state card: its heading and tone
 *              (Status::first_line(), Status::tone_and_icon()), a "Runs on" line (Status::runs_on()) linking to the
 *              Connection tab, a plan that ends soon said once inside it, then a paid plan's items cap passed
 *              (PlanNotices::past_line(); past the free plan's limit, the red card above it, Overview::limit_card()),
 *              the build's progress (progress.php) while
 *              an index is built, Pause or Resume (form "overview", through the one sanitizer), and on a problem
 *              What to do with links to Statistics (Tools while items are missing, and in the free edition, whose
 *              problems are on Tools), support and the guide's troubleshooting page (Action Scheduler missing: the
 *              heading only, and "Waiting for Action Scheduler" in How search is doing, since the notice above the page
 *              says what to do, with its button). A store the service
 *              stopped (or that needs a reconnect) says so in words, with no "live" and no Pause or Resume. The card
 *              also says when background work has not run for two days (Page::background_message()) and why a
 *              source's index could not start (one translated line each from Page::not_started_lines(); the stored
 *              words are never shown). While search is live the card
 *              ends with what to do next (Overview::next_steps(), until Hide or 7 days), while the first index is built
 *              with the quick start to read meanwhile (Overview::while_you_wait()). Then exactly four cells, one height (In search
 *              with what it holds, Searches this week, Found nothing linking to Statistics (in the free edition its share as text), or the daily check for anyone
 *              who is not an administrator, Last change synced) in a grid of 4, 2 by 2 or 1 (the two in the middle
 *              from views/week-cells.php); then two cards:
 *              "Search this week" (the chart of bars.php: the searches, for administrators the legend of found results
 *              and found nothing and its stacked bar, one bar per day; the three phrases that found nothing most often;
 *              "See all statistics" to the Statistics tab in Pro, in the free edition one quiet line that full
 *              statistics and export are in Gorilla Search Pro) and "How search is doing" (the index, the daily check, background work, problems, the
 *              plan's limit). A count that could not be read says what happened and when it is counted again.
 *              The free edition: under the bars "N automated searches filtered
 *              this week, not in these figures." (Automated::week_total(), when above 0), then "When shoppers search"
 *              (views/hours.php: the week's searches by hour of the day); the right card ends with "Searches that
 *              found nothing this week" (administrators: the five phrases most found nothing, each with a bar); no
 *              upgrade card.
 *              Found nothing counts the chart's 7 calendar days (Overview::found_nothing(), its phrases too). In the free edition
 *              on the free plan, In search says "312 of 1,000 posts and pages" (Overview::cap_words()); no card about
 *              the paid plans. The free edition has no Statistics tab: past the free plan's limit, the
 *              list of the items left out opens here, under the red card, when its link asks for it
 *              (Overview::left_open(), Overview::not_in_search()).
 *              Variables: $gs_settings, $gs_can_connect, $gs_notice.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings, passed in by Page::render().
 *
 * @var array<string,mixed> $gs_settings
 */

/**
 * Whether the user may connect and disconnect, passed in by Page::render().
 *
 * @var bool $gs_can_connect
 */

use GorillaSearch\Admin\Overview;
use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\PlanNotices;
use GorillaSearch\Admin\Status;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Links;
use GorillaSearch\Core\Search\Automated;
use GorillaSearch\Core\Settings;
use GorillaSearch\Plugin;
?>
<?php
// One view, one read of what is building and of the index state.
Status::forget();
?>
<?php
// Page::current_view() sends a site with no connection to the setup screen: nothing to draw here.
if ( ! Page::is_connected() ) {
	return;
}
?>
	<?php
	$gorilla_search_stopped = null === Connection::get();
	$gorilla_search_store   = Page::is_store();
	list( $gorilla_search_state, $gorilla_search_icon, $gorilla_search_title ) = Status::first_line( $gs_settings );
	// Worked out once for the cards.
	$gorilla_search_values = Status::values( $gorilla_search_title );
	// Until search is first live, the progress says it all: no figures, sync lines or found-nothing count that say
	// nothing yet.
	$gorilla_search_first = Status::before_first_live();
	// The found-nothing count only for those who see the phrases on Statistics (administrators).
	$gorilla_search_sees_nothing = current_user_can( 'manage_options' ) && ! $gorilla_search_first;
	$gorilla_search_progress     = $gorilla_search_stopped ? null : Page::progress( true, Status::starts(), Status::index_state(), Status::chosen() );
	// The banner's colour from the state (every state that is not live keeps its words). The poll
	// colours its own words once it ends (Page::progress() names its outcome for Status::tone()).
	// One rule with the poll's ending (Status::tone_and_icon()): a live search whose plan ends soon is amber.
	list( $gorilla_search_tone, $gorilla_search_icon ) = Status::tone_and_icon( $gorilla_search_state, $gorilla_search_icon );
	// A problem (amber or red by the state itself, not the plan-ending amber): what to do, with the guide's page of
	// problems.
	$gorilla_search_problem = in_array( Status::tone( $gorilla_search_state, $gorilla_search_icon ), array( 'warn', 'stop' ), true );
	// What search runs on, in one line under the heading, while the connection works.
	$gorilla_search_runs = $gorilla_search_stopped ? '' : Status::runs_on();
	// A plan that ends soon: one notice, inside this card, amber while search is live (Page::render() leaves out the
	// notice above the tabs here). Red is kept for a stopped search.
	$gorilla_search_ends   = $gorilla_search_stopped ? 0 : Status::plan_ends();
	$gorilla_search_toggle = ! $gorilla_search_stopped && ! $gorilla_search_first;
	// Pause or Resume, worked out once: its mark for the poll's script, its button and its line.
	$gorilla_search_paused  = ! empty( $gs_settings['paused'] );
	$gorilla_search_control = $gorilla_search_paused ? 'gd-resume-control' : 'gd-pause-control';
	if ( $gorilla_search_paused ) {
		$gorilla_search_toggle_help = $gorilla_search_store ? __( 'Gorilla Search answers your shop\'s searches again.', 'gorilla-search' ) : __( 'Gorilla Search answers your site\'s searches again.', 'gorilla-search' );
	} else {
		$gorilla_search_toggle_help = $gorilla_search_store ? __( 'Pausing switches your shop to WordPress search until you resume; the index keeps updating.', 'gorilla-search' ) : __( 'Pausing switches your site to WordPress search until you resume; the index keeps updating.', 'gorilla-search' );
	}
	?>
<?php
if ( ! $gorilla_search_stopped ) {
	// Past the free plan's limit: a red card of its own above the state card, as long as it is true (the one red that
	// is not a stopped search). Search itself stays green.
	Overview::limit_card();
	if ( ! Page::statistics_tab() && Overview::left_open() ) {
		// The free edition has no Statistics tab: the items left out, under the red card, once its link asks for them.
		Overview::not_in_search();
	}
}
?>
<div class="gd-section gd-card gd-banner gd-banner-<?php echo esc_attr( $gorilla_search_tone ); ?>">
	<div class="gd-banner-head">
		<div class="gd-banner-text">
			<?php // The icon stays the heading's first child: the progress script changes it and the words when the index is done. ?>
			<h2><span class="gd-banner-icon dashicons dashicons-<?php echo esc_attr( $gorilla_search_icon ); ?>" aria-hidden="true"></span> <span data-gd-progress-heading><?php echo esc_html( $gorilla_search_title ); ?></span></h2>
			<?php if ( '' !== $gorilla_search_runs ) : ?>
				<p class="gd-runs-on"><?php Status::print_runs_on( Page::url( 'connection' ), __( 'Connection', 'gorilla-search' ) ); ?></p>
			<?php endif; ?>
			<?php if ( $gorilla_search_toggle ) : ?>
				<?php // What the button does, the banner's one line under its heading. ?>
				<p class="description <?php echo esc_attr( $gorilla_search_control ); ?>" id="gorilla-search-pause-help"><?php echo esc_html( $gorilla_search_toggle_help ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $gorilla_search_toggle ) : ?>
		<form method="post" action="options.php" class="gd-banner-action <?php echo esc_attr( $gorilla_search_control ); ?>">
			<?php Page::form_fields( 'overview' ); ?>
			<?php if ( ! $gorilla_search_paused ) : ?>
				<input type="hidden" name="<?php echo esc_attr( Settings::OPTION ); ?>[paused]" value="1" />
				<button type="submit" class="button" aria-describedby="gorilla-search-pause-help"><?php esc_html_e( 'Pause search', 'gorilla-search' ); ?></button>
			<?php else : ?>
				<button type="submit" class="button button-primary" aria-describedby="gorilla-search-pause-help"><?php esc_html_e( 'Resume', 'gorilla-search' ); ?></button>
			<?php endif; ?>
		</form>
		<?php endif; ?>
	</div>
	<?php if ( $gorilla_search_ends > 0 ) : ?>
		<?php $gorilla_search_end_words = Status::plan_ends_words( $gorilla_search_ends ); ?>
		<p class="gd-plan-ends"><strong><?php echo esc_html( $gorilla_search_end_words[0] ); ?></strong> <?php echo esc_html( $gorilla_search_end_words[1] ); ?> <?php Page::print_link( Links::ACCOUNT, Page::account_words() ); ?></p>
	<?php endif; ?>
	<?php
	if ( ! $gorilla_search_stopped && null === Overview::past_free() ) {
		// A paid plan's items cap passed: what is in search and how many of the oldest are left out, as long as it is
		// true. On the free plan the red card above says it (Overview::limit_card()).
		PlanNotices::past_line();
	}
	?>
	<?php if ( 'plan_limit' === $gorilla_search_state ) : ?>
		<p><?php esc_html_e( 'The search server answered "too many requests" within the last hour, so those searches used WordPress search. If it happens often, contact support.', 'gorilla-search' ); ?></p>
	<?php elseif ( 'stalled' === $gorilla_search_state ) : ?>
		<?php $gorilla_search_parts = Status::background(); ?>
		<?php if ( '' !== $gorilla_search_parts[1] ) : ?>
			<p role="status"><?php echo esc_html( $gorilla_search_parts[1] ); ?></p>
		<?php endif; ?>
	<?php elseif ( 'missing' === $gorilla_search_state ) : ?>
		<?php /* 'missing' is a state only while nothing is building (Status::first_line()). */ ?>
		<?php $gorilla_search_wait = Status::next_rebuild(); ?>
		<?php if ( $gorilla_search_wait > 0 ) : ?>
			<?php /* translators: %s: a time of day in the site's zone. */ ?>
			<p><?php echo esc_html( sprintf( __( 'The daily check sends missing items again. To send everything now, you can rebuild the search index at %s.', 'gorilla-search' ), Status::clock( $gorilla_search_wait ) ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'The daily check sends missing items again. To send everything now, use Rebuild the search index on the Tools tab.', 'gorilla-search' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<?php
	$gorilla_search_idle = '';
	if ( ! in_array( $gorilla_search_state, array( 'stalled', 'stopped' ), true ) ) {
		$gorilla_search_parts = Status::background();
		$gorilla_search_idle  = Page::background_message( $gorilla_search_parts );
	}
	?>
	<?php if ( '' !== $gorilla_search_idle ) : ?>
		<p role="status"><strong><?php echo esc_html( $gorilla_search_idle ); ?></strong></p>
	<?php endif; ?>
	<?php foreach ( Page::not_started_lines() as $gorilla_search_why ) : ?>
		<p><?php echo esc_html( $gorilla_search_why ); ?></p>
	<?php endforeach; ?>
	<?php if ( null !== $gorilla_search_progress && ( $gorilla_search_progress['indexing'] || $gorilla_search_progress['stopped'] ) ) : ?>
		<?php
		// One summary line and one bar, and on the first index the three steps, as drawn.
		$gorilla_search_progress_tab   = 'overview';
		$gorilla_search_progress_steps = array();
		if ( $gorilla_search_first && $gorilla_search_progress['indexing'] ) {
			$gorilla_search_connected_words = array(
				'hosted' => \GorillaSearch\Admin\Texts::get( 'connected_with' ),
				'cloud'  => __( 'Connected to your Typesense Cloud cluster', 'gorilla-search' ),
				'own'    => __( 'Connected to your Typesense server', 'gorilla-search' ),
			);
			$gorilla_search_progress_steps  = array(
				array( isset( $gorilla_search_connected_words[ $gorilla_search_runs ] ) ? $gorilla_search_connected_words[ $gorilla_search_runs ] : __( 'Connected', 'gorilla-search' ), 'done' ),
				array( __( 'Building your search index (now)', 'gorilla-search' ), 'current' ),
				array( __( 'Search goes live by itself', 'gorilla-search' ), 'next' ),
			);
		}
		require __DIR__ . '/progress.php';
		?>
	<?php endif; ?>
	<?php if ( $gorilla_search_stopped ) : ?>
		<p><?php echo esc_html( Page::sells_products() ? __( 'Gorilla Search is stopped: products are not sent to search, and your shop uses WordPress search until the notice above is resolved.', 'gorilla-search' ) : __( 'Gorilla Search is stopped for this site: nothing is sent to search, and your site uses WordPress search until the notice above is resolved.', 'gorilla-search' ) ); ?></p>
	<?php elseif ( $gorilla_search_first && ! \GorillaSearch\Admin\Indexing::says_close( $gorilla_search_progress ) ) : ?>
		<?php // Shown and hidden by one rule, progress()'s takes_over, here and in the poll (js/admin.js); the redesign's close line says it. ?>
		<p data-gd-progress-before<?php echo empty( $gorilla_search_progress['takes_over'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $gorilla_search_store ? __( 'Your shop keeps its own search until its search index is complete; then Gorilla Search takes over by itself.', 'gorilla-search' ) : __( 'Your site keeps its own search until its search index is complete; then Gorilla Search takes over by itself.', 'gorilla-search' ) ); ?></p>
	<?php endif; ?>
	<?php if ( $gorilla_search_problem ) : ?>
		<?php $gorilla_search_todo = Status::what_to_do( $gorilla_search_state, $gorilla_search_title ); ?>
		<?php if ( $gorilla_search_todo ) : ?>
			<?php // What to do, as drawn, in the words of the guide's troubleshooting page. ?>
			<p class="gd-what-to-do"><strong><?php esc_html_e( 'What to do', 'gorilla-search' ); ?></strong></p>
			<ul class="gd-what-to-do-list">
				<?php foreach ( $gorilla_search_todo as $gorilla_search_line ) : ?>
					<?php if ( is_array( $gorilla_search_line ) ) : ?>
						<?php // A line with its link in place of %s, so a translation can place it: the words around it and the link printed apart, never a translated format. ?>
						<?php $gorilla_search_parts = preg_split( '/%(?:1\$)?s/', (string) $gorilla_search_line[0], 2 ); ?>
						<li><?php echo esc_html( $gorilla_search_parts[0] ); ?><a href="<?php echo esc_url( $gorilla_search_line[1] ); ?>"><?php echo esc_html( $gorilla_search_line[2] ); ?></a><?php echo esc_html( isset( $gorilla_search_parts[1] ) ? $gorilla_search_parts[1] : '' ); ?></li>
					<?php else : ?>
						<li><?php echo esc_html( $gorilla_search_line ); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php // Missing items, and the free edition (its problems are on Tools): Tools; otherwise Statistics' Problems card. Then support, the guide. ?>
		<?php // Action Scheduler missing: the notice above the page has the one button; the card keeps its heading only. ?>
		<?php if ( ! ( 'stalled' === $gorilla_search_state && ! Plugin::background() ) ) : ?>
		<p class="gd-banner-actions">
			<?php if ( 'missing' === $gorilla_search_state || ! Page::statistics_tab() ) : ?>
				<a class="button" href="<?php echo esc_url( Page::url( 'tools' ) ); ?>"><?php esc_html_e( 'See it in Tools', 'gorilla-search' ); ?></a>
			<?php else : ?>
				<a class="button" href="<?php echo esc_url( Page::url( 'statistics' ) . '#gorilla-search-problems' ); ?>"><?php esc_html_e( 'See it in Statistics', 'gorilla-search' ); ?></a>
			<?php endif; ?>
			<?php
			Page::print_link( Links::SUPPORT, __( 'Contact support', 'gorilla-search' ), array( 'class' => 'button' ) );
			Page::print_link( gorilla_search_docs_url( 'troubleshooting' ), __( 'Problems and what to do, in the guide', 'gorilla-search' ) );
			?>
		</p>
		<?php endif; ?>
	<?php endif; ?>
	<?php
	// On the first index, what to read meanwhile.
	if ( 'indexing' === $gorilla_search_state ) {
		Overview::while_you_wait();
	}
	?>
</div>
<?php
// What to do next once search is live, never under a problem (the problem is the next step, and the 7 days would run
// meanwhile).
if ( 'indexing' !== $gorilla_search_state && ! $gorilla_search_problem ) {
	Overview::next_steps();
}
?>
	<?php if ( $gorilla_search_toggle ) : ?>
		<?php
		// The week's figures (the cells below) and the days of the chart, read once.
		$gorilla_search_figures    = Overview::week_figures( $gs_settings, $gorilla_search_sees_nothing );
		$gorilla_search_days       = $gorilla_search_figures['days'];
		$gorilla_search_nothing    = $gorilla_search_figures['nothing'];
		$gorilla_search_synced     = $gorilla_search_values['synced'];
		$gorilla_search_waiting    = (int) $gorilla_search_values['waiting'];
		$gorilla_search_statistics = Page::url( 'statistics' );
		$gorilla_search_past       = Overview::past_free();
		$gorilla_search_numbers    = $gorilla_search_values['numbers'];
		if ( null !== $gorilla_search_past && isset( $gorilla_search_numbers['content'] ) ) {
			// Over the limit, what is published is counted now: the cell never shows an older count beside it.
			$gorilla_search_numbers['content']['shop'] = $gorilla_search_past['count'];
		}
		$gorilla_search_in = Overview::in_search( $gorilla_search_numbers );
		// The free edition has no Statistics tab (Page::statistics_tab() is false there): its problems stay on Tools,
		// and the found-nothing share is text.
		$gorilla_search_stats_tab = Page::statistics_tab();
		// The free edition on the free plan (the edition without Pro's Statistics tab): its limit beside what is in search.
		// Pro shows none.
		$gorilla_search_free_cap = $gorilla_search_stats_tab ? 0 : Overview::free_cap();
		// Administrators see the found-nothing count and phrases (as on Statistics); anyone else sees the daily check in
		// that cell, so the grid always holds four.
		$gorilla_search_check = Status::daily_check_parts();
		?>
<div class="gd-section gd-strip-card gd-strip-card-four">
	<h2 class="screen-reader-text"><?php esc_html_e( 'In figures', 'gorilla-search' ); ?></h2>
		<?php // Exactly four cells, one height: 4 across, 2 by 2 or 1 column by the card's width (never a hole). ?>
	<ul class="gd-strip gd-strip-low gd-strip-four" role="list">
		<li class="gd-strip-cell">
			<span class="gd-strip-label"><?php esc_html_e( 'In search', 'gorilla-search' ); ?></span>
			<?php if ( $gorilla_search_in['figure'] >= 0 ) : ?>
				<?php // Where the number comes from (the last daily check): its title on hover and, for screen readers, text after it. ?>
				<span class="gd-strip-figure" title="<?php esc_attr_e( 'In search at the last daily check', 'gorilla-search' ); ?>"><?php echo esc_html( number_format_i18n( $gorilla_search_in['figure'] ) ); ?><span class="screen-reader-text"> <?php esc_html_e( 'In search at the last daily check', 'gorilla-search' ); ?></span></span>
				<?php // The free edition on the free plan says its limit: "312 of 1,000 posts and pages" (content only on that plan); past it, the red line below says it instead. ?>
				<span class="gd-strip-sub"><?php echo esc_html( $gorilla_search_free_cap > 0 && null === $gorilla_search_past && 1 === count( $gorilla_search_in['parts'] ) ? Overview::cap_words( $gorilla_search_in['figure'], $gorilla_search_free_cap ) : implode( ', ', $gorilla_search_in['parts'] ) ); ?></span>
			<?php elseif ( $gorilla_search_in['published'] ) : ?>
				<?php /* translators: %s: what is published, such as "1,248 products, 37 posts and pages". */ ?>
				<span class="gd-strip-sub"><?php echo esc_html( sprintf( __( '%s published', 'gorilla-search' ), implode( ', ', $gorilla_search_in['published'] ) ) ); ?></span>
			<?php endif; ?>
			<?php if ( $gorilla_search_in['waiting'] ) : ?>
				<span class="gd-strip-sub gd-strip-sub-quiet"><?php esc_html_e( 'Counted in search at the next daily check', 'gorilla-search' ); ?></span>
			<?php endif; ?>
			<?php if ( $gorilla_search_in['unread'] ) : ?>
				<?php // What happened, why, and what comes next. ?>
				<span class="gd-strip-sub gd-strip-sub-warn"><?php esc_html_e( 'Not counted just now: the database did not answer. Counted again at the next daily check.', 'gorilla-search' ); ?></span>
			<?php endif; ?>
			<?php if ( null !== $gorilla_search_past ) : ?>
				<span class="gd-strip-sub gd-strip-sub-warn"><?php echo esc_html( Overview::words( 'cell', $gorilla_search_past['count'], $gorilla_search_past['cap'] ) ); ?></span>
			<?php endif; ?>
		</li>
		<?php // Searches this week and, for administrators, Found nothing. ?>
		<?php require __DIR__ . '/week-cells.php'; ?>
		<?php if ( null === $gorilla_search_nothing ) : ?>
			<li class="gd-strip-cell">
				<span class="gd-strip-label"><?php esc_html_e( 'Daily check', 'gorilla-search' ); ?></span>
				<span class="gd-strip-sub<?php echo 'good' === $gorilla_search_check[2] ? ' gd-strip-sub-good' : ( 'warn' === $gorilla_search_check[2] ? ' gd-strip-sub-warn' : '' ); ?>"><?php echo esc_html( $gorilla_search_check[1] ); ?></span>
			</li>
		<?php endif; ?>
		<li class="gd-strip-cell">
			<span class="gd-strip-label"><?php esc_html_e( 'Last change synced', 'gorilla-search' ); ?></span>
			<?php if ( $gorilla_search_synced > 0 ) : ?>
				<?php // How long ago; the date and time in the site's zone on hover, for screen readers and for machines. ?>
				<span class="gd-strip-figure"><time datetime="<?php echo esc_attr( gmdate( 'c', $gorilla_search_synced ) ); ?>" title="<?php echo esc_attr( Status::when( $gorilla_search_synced ) ); ?>"><?php /* translators: %s: how long ago, such as "5 mins". */ echo esc_html( sprintf( __( '%s ago', 'gorilla-search' ), human_time_diff( $gorilla_search_synced, time() ) ) ); ?></time><span class="screen-reader-text"> <?php echo esc_html( Status::when( $gorilla_search_synced ) ); ?></span></span>
			<?php else : ?>
				<span class="gd-strip-figure"><?php esc_html_e( 'None yet', 'gorilla-search' ); ?></span>
			<?php endif; ?>
			<?php /* translators: %s: how many changes wait to reach search. */ ?>
			<span class="gd-strip-sub<?php echo $gorilla_search_waiting > 0 ? '' : ' gd-strip-sub-good'; ?>"><?php echo esc_html( $gorilla_search_waiting > 0 ? sprintf( _n( '%s waiting', '%s waiting', $gorilla_search_waiting, 'gorilla-search' ), number_format_i18n( $gorilla_search_waiting ) ) : __( 'Nothing waiting', 'gorilla-search' ) ); ?></span>
		</li>
	</ul>
</div>
		<?php
		// The index's last full build: the newest finish among the chosen sources.
		$gorilla_search_built = 0;
		foreach ( Status::index_state() as $gorilla_search_name => $gorilla_search_source ) {
			if ( isset( $gorilla_search_values['numbers'][ $gorilla_search_name ], $gorilla_search_source['finished'] ) ) {
				$gorilla_search_built = max( $gorilla_search_built, (int) $gorilla_search_source['finished'] );
			}
		}
		$gorilla_search_index_parts = $gorilla_search_in['parts'] ? $gorilla_search_in['parts'] : $gorilla_search_in['published'];
		$gorilla_search_background  = Status::background();
		$gorilla_search_recent      = 0;
		foreach ( $gorilla_search_values['problems'] as $gorilla_search_entry ) {
			$gorilla_search_recent += (int) $gorilla_search_entry['time'] >= time() - 7 * DAY_IN_SECONDS ? 1 : 0;
		}
		$gorilla_search_limit_words = Overview::plan_limit_words();
		?>
<div class="gd-ov-two">
	<div class="gd-section gd-card gd-ov-card gd-ov-searches">
		<div class="gd-ov-cardhead">
			<div class="gd-stats-head">
				<h2><?php esc_html_e( 'Search this week', 'gorilla-search' ); ?></h2>
				<?php // How a day is counted, behind the heading's "?". ?>
				<?php Page::print_tooltip( null !== $gorilla_search_nothing ? __( 'By day in your site\'s time zone: today so far, the first day only partly. A day counts at least its searches that found nothing, since searches are sampled in busy hours without a persistent object cache.', 'gorilla-search' ) : __( 'By day in your site\'s time zone: today so far, the first day only partly.', 'gorilla-search' ), __( 'Search this week', 'gorilla-search' ), gorilla_search_docs_url( 'overview', 'search-this-week' ) ); ?>
			</div>
			<?php // Every day's figure, and for administrators the searches that found nothing, on the Statistics tab (Pro). ?>
			<?php if ( $gorilla_search_stats_tab ) : ?>
			<a href="<?php echo esc_url( $gorilla_search_statistics ); ?>"><?php esc_html_e( 'See all statistics', 'gorilla-search' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
		// The searches, for administrators the legend and the stacked bar, then one bar per day (bars.php, shared with
		// Statistics).
		$gorilla_search_chart_nothing = null !== $gorilla_search_nothing;
		/* translators: %s: how many searches were counted this week. */
		$gorilla_search_chart_label = __( 'Searches %s', 'gorilla-search' );
		$gorilla_search_chart_tall  = false;
		require __DIR__ . '/bars.php';
		?>
		<?php if ( ! $gorilla_search_stats_tab ) : ?>
			<?php $gorilla_search_automated = Automated::week_total(); ?>
			<?php if ( $gorilla_search_automated > 0 ) : ?>
				<?php // Kept out of every figure in the card; Pro says it on its Statistics tab. ?>
				<?php /* translators: %s: how many automated searches were filtered this week. */ ?>
				<p class="gd-ov-automated"><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php echo esc_html( sprintf( _n( '%s automated search filtered this week, not in these figures.', '%s automated searches filtered this week, not in these figures.', $gorilla_search_automated, 'gorilla-search' ), number_format_i18n( $gorilla_search_automated ) ) ); ?></p>
			<?php endif; ?>
			<?php
			// When the week's searches came, by hour of the day (the counts kept by hour, numbers only).
			$gorilla_search_hours = Overview::hours();
			if ( null !== Overview::busiest( $gorilla_search_hours ) ) {
				echo '<h3 class="gd-ov-h3">' . esc_html( $gorilla_search_store ? __( 'When shoppers search', 'gorilla-search' ) : __( 'When visitors search', 'gorilla-search' ) ) . '</h3>';
				$gorilla_search_hours_hint = false;
				$gorilla_search_hours_low  = true;
				require __DIR__ . '/hours.php';
			}
			?>
		<?php endif; ?>
		<?php if ( $gorilla_search_stats_tab && null !== $gorilla_search_nothing && $gorilla_search_nothing['phrases'] ) : ?>
			<p class="description"><?php esc_html_e( 'Found nothing most often:', 'gorilla-search' ); ?></p>
			<table class="gd-tools-phrases">
				<thead class="screen-reader-text">
					<tr>
						<th scope="col"><?php esc_html_e( 'What was searched', 'gorilla-search' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Times', 'gorilla-search' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( array_slice( $gorilla_search_nothing['phrases'], 0, Overview::PHRASES, true ) as $gorilla_search_phrase => $gorilla_search_times ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $gorilla_search_phrase ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) $gorilla_search_times ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<div class="gd-section gd-card gd-ov-card gd-ov-health">
		<h2><?php esc_html_e( 'How search is doing', 'gorilla-search' ); ?></h2>
		<table class="gd-facts">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Search index', 'gorilla-search' ); ?></th>
					<td>
						<?php
						$gorilla_search_index_words = implode( ', ', $gorilla_search_index_parts );
						if ( $gorilla_search_built > 0 ) {
							$gorilla_search_index_words = '' !== $gorilla_search_index_words
								/* translators: 1: what is in search, such as "1,248 products, 37 posts and pages", 2: a date. */
								? sprintf( __( '%1$s; last full build %2$s', 'gorilla-search' ), $gorilla_search_index_words, Overview::date( $gorilla_search_built ) )
								/* translators: %s: a date. */
								: sprintf( __( 'Last full build %s', 'gorilla-search' ), Overview::date( $gorilla_search_built ) );
						}
						echo esc_html( '' !== $gorilla_search_index_words ? $gorilla_search_index_words : __( 'Not counted yet', 'gorilla-search' ) );
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( $gorilla_search_check[0] ); ?></th>
					<td>
						<?php if ( '' !== $gorilla_search_check[2] ) : ?>
							<span class="gd-dot gd-dot-<?php echo esc_attr( $gorilla_search_check[2] ); ?>" aria-hidden="true"></span>
						<?php endif; ?>
						<?php echo esc_html( $gorilla_search_check[1] ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Background work', 'gorilla-search' ); ?></th>
					<td>
						<?php if ( '' !== $gorilla_search_background[0] && ! Plugin::background() ) : ?>
							<?php // One short line: the card above and the notice say the rest. ?>
							<span class="gd-dot gd-dot-warn" aria-hidden="true"></span><?php esc_html_e( 'Waiting for Action Scheduler', 'gorilla-search' ); ?>
						<?php elseif ( '' !== $gorilla_search_background[0] ) : ?>
							<span class="gd-dot gd-dot-warn" aria-hidden="true"></span><?php echo esc_html( $gorilla_search_background[0] ); ?>
						<?php else : ?>
							<span class="gd-dot gd-dot-good" aria-hidden="true"></span><?php esc_html_e( 'Running', 'gorilla-search' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Problems, last 7 days', 'gorilla-search' ); ?></th>
					<td>
						<?php if ( 0 === $gorilla_search_recent ) : ?>
							<?php esc_html_e( 'None', 'gorilla-search' ); ?>
						<?php else : ?>
							<span class="gd-dot gd-dot-warn" aria-hidden="true"></span>
							<?php if ( $gorilla_search_stats_tab ) : ?>
								<?php /* translators: %s: how many problems were noted in the last 7 days. */ ?>
								<a href="<?php echo esc_url( $gorilla_search_statistics . '#gorilla-search-problems' ); ?>"><?php echo esc_html( sprintf( _n( '%s problem: see it in Statistics', '%s problems: see them in Statistics', $gorilla_search_recent, 'gorilla-search' ), number_format_i18n( $gorilla_search_recent ) ) ); ?></a>
							<?php else : ?>
								<?php /* translators: %s: how many problems were noted in the last 7 days. */ ?>
								<a href="<?php echo esc_url( Page::url( 'tools' ) . '#gorilla-search-problems' ); ?>"><?php echo esc_html( sprintf( _n( '%s problem: see it in Tools', '%s problems: see them in Tools', $gorilla_search_recent, 'gorilla-search' ), number_format_i18n( $gorilla_search_recent ) ) ); ?></a>
							<?php endif; ?>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( '' !== $gorilla_search_limit_words ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Plan', 'gorilla-search' ); ?></th>
						<td><?php echo esc_html( $gorilla_search_limit_words ); ?></td>
					</tr>
				<?php endif; ?>
			</tbody>
		</table>
		<p><a href="<?php echo esc_url( Page::url( 'connection' ) ); ?>"><?php esc_html_e( 'Details on the Connection tab', 'gorilla-search' ); ?></a></p>
		<?php if ( ! $gorilla_search_stats_tab ) : ?>
			<?php if ( null !== $gorilla_search_nothing && $gorilla_search_nothing['phrases'] ) : ?>
				<?php
				// The free edition: this week's searches that found nothing, here (Pro lists them on Statistics).
				$gorilla_search_few  = array_slice( $gorilla_search_nothing['phrases'], 0, 5, true );
				$gorilla_search_most = max( 1, (int) max( $gorilla_search_few ) );
				?>
				<h3 class="gd-ov-h3"><?php esc_html_e( 'Searches that found nothing this week', 'gorilla-search' ); ?></h3>
				<p class="description"><?php echo esc_html( $gorilla_search_store ? __( 'Shoppers typed these and saw an empty page. A post or page that answers them, or the word added to one, fixes it.', 'gorilla-search' ) : __( 'Visitors typed these and saw an empty page. A post or page that answers them, or the word added to one, fixes it.', 'gorilla-search' ) ); ?></p>
				<table class="gd-ov-nf">
					<thead class="screen-reader-text">
						<tr>
							<th scope="col"><?php esc_html_e( 'What was searched', 'gorilla-search' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Times', 'gorilla-search' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $gorilla_search_few as $gorilla_search_phrase => $gorilla_search_times ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $gorilla_search_phrase ); ?></td>
								<td class="gd-ov-nf-times"><span class="gd-ov-nf-bar" aria-hidden="true"><span style="width:<?php echo esc_attr( sprintf( '%.2F', 100 * (int) $gorilla_search_times / $gorilla_search_most ) ); ?>%"></span></span><?php echo esc_html( number_format_i18n( (int) $gorilla_search_times ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</div>
	<?php endif; ?>
