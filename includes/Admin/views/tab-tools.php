<?php
/**
 * File: includes/Admin/views/tab-tools.php
 * Version: 0.1.25
 * Description: The Tools tab: for when something looks wrong
 *              or support asks. In Pro tools only (the searches that found nothing and the problems are on its
 *              Statistics tab); Copy for support is on Help; the list of the items over the free plan's limit is on
 *              Pro's Statistics tab, and on Overview in the free edition (Overview::not_in_search()). Top to bottom:
 *              - Rebuild the search index: a compact label and value table (What it sends, How long, Meanwhile) and the
 *                button (the same form, nonce and handler, Status::handle_rebuild(); its confirm card here at
 *                &gs_confirm=rebuild, no JavaScript confirm); "An index is being built now." while one is, and inside
 *                the hour "You can start another rebuild at <time>." instead of the button. Under that line, and under
 *                a build that stopped moving (Status::stalled()), "Rebuild anyway": the same form with
 *                force=1, through the same confirm card (&gs_force=1), whose question says what it goes past; within
 *                10 minutes of the last start "You can rebuild anyway at <time>." instead (Status::next_forced()). The
 *                rebuild's confirm card puts the focus on its question;
 *              - where Pro's Statistics tab is not (the free edition, Page::statistics_tab()): Problems (its heading's id
 *                for Overview's link), the last 7 days, newest first, and "Show the last 50 problems", which opens the
 *                whole kept list in place (a details element; &gs_problems=all opens it, the old link);
 *              - for administrators, Settings backup (views/settings-backup.php, Admin\SettingsBackup): Export
 *                settings, and Import with its preview before anything is saved;
 *              - the line to the Help tab, where Copy for support is, in a card of its own (it sat outside the
 *                cards, on the page's gray).
 *              Variables: $gs_settings.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings, passed in by Page::render().
 *
 * @var array<string,mixed> $gs_settings
 */

use GorillaSearch\Admin\Page;
use GorillaSearch\Admin\SettingsBackup;
use GorillaSearch\Admin\Status;
use GorillaSearch\Core\Connection;
use GorillaSearch\Core\Request;

// Page::current_view() sends a site with no connection to the setup screen: nothing to draw here.
if ( ! Page::is_connected() ) {
	return;
}
// One view, one read of what is building and of the index state.
Status::forget();
$gorilla_search_stopped = null === Connection::get();
$gorilla_search_confirm = Request::query_choice( 'gs_confirm', array( 'rebuild' ) );
// Rebuild anyway's confirm card: the flag passes only the hour and a stalled build (Status::rebuild_refusal()).
$gorilla_search_force = '1' === Request::query_choice( 'gs_force', array( '1' ) );
if ( 'rebuild' === $gorilla_search_confirm && '' !== Status::rebuild_refusal( $gorilla_search_force ) ) {
	// A stale confirm link for a rebuild that would be refused shows the tab as it is.
	$gorilla_search_confirm = '';
}
// What the press goes past now ('' when nothing: the ordinary question, the flag changes nothing).
$gorilla_search_anyway = 'rebuild' === $gorilla_search_confirm && $gorilla_search_force ? Status::anyway() : '';
?>
<?php if ( 'rebuild' === $gorilla_search_confirm ) : ?>
	<div class="gd-section gd-card gd-card-warning">
		<?php // Focus on the question, never on the button that starts the rebuild. ?>
		<?php if ( 'stalled' === $gorilla_search_anyway ) : ?>
			<?php /* translators: %d: minutes. */ ?>
			<h2 tabindex="-1" autofocus><?php echo esc_html( sprintf( _n( 'The index being built has not moved for more than %d minute. Rebuild the search index anyway?', 'The index being built has not moved for more than %d minutes. Rebuild the search index anyway?', Status::stalled_minutes(), 'gorilla-search' ), Status::stalled_minutes() ) ); ?></h2>
		<?php elseif ( 'hour' === $gorilla_search_anyway ) : ?>
			<h2 tabindex="-1" autofocus><?php esc_html_e( 'A build of the search index began less than an hour ago. Rebuild it anyway?', 'gorilla-search' ); ?></h2>
		<?php else : ?>
			<h2 tabindex="-1" autofocus><?php esc_html_e( 'Rebuild the search index?', 'gorilla-search' ); ?></h2>
		<?php endif; ?>
		<p>
			<?php
			// One sentence true whatever answers now (live, paused, not live yet, the breaker open), so the
			// confirm card never promises what the current state cannot keep.
			echo esc_html( Page::rebuild_words() );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Status::REBUILD ); ?>" />
			<input type="hidden" name="confirm" value="1" />
			<?php if ( '' !== $gorilla_search_anyway ) : ?>
				<input type="hidden" name="force" value="1" />
			<?php endif; ?>
			<?php wp_nonce_field( Status::REBUILD ); ?>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Rebuild the search index', 'gorilla-search' ); ?></button>
			<a class="button" href="<?php echo esc_url( Page::url( 'tools' ) ); ?>"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></a>
		</form>
	</div>
<?php endif; ?>
<p class="description gd-tools-intro"><?php esc_html_e( 'For when something looks wrong, or support asks. Day to day, you need nothing here.', 'gorilla-search' ); ?></p>
<?php if ( ! $gorilla_search_stopped ) : ?>
	<?php
	$gorilla_search_next_rebuild = Status::next_rebuild();
	?>
<div class="gd-section gd-card gd-tools-rebuild">
	<?php // The poll's ending words replace the heading's words (data-gd-progress-heading), as on Overview. ?>
	<h2><span data-gd-progress-heading><?php esc_html_e( 'Rebuild the search index', 'gorilla-search' ); ?></span></h2>
	<p class="description"><?php esc_html_e( 'When items are missing from search, or support asks.', 'gorilla-search' ); ?></p>
	<?php
	// The drawn words: the counts per source; the longest of the sources' own last builds, when known.
	$gorilla_search_sends   = Status::rebuild_sends();
	$gorilla_search_minutes = Status::rebuild_minutes();
	?>
	<?php // As drawn: three columns side by side, then the button and its line. ?>
	<table class="gd-rebuild-table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'What it sends', 'gorilla-search' ); ?></th>
				<th scope="col"><?php esc_html_e( 'How long', 'gorilla-search' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Meanwhile', 'gorilla-search' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<tr>
				<td data-gd-label="<?php esc_attr_e( 'What it sends', 'gorilla-search' ); ?>"><?php echo esc_html( '' !== $gorilla_search_sends ? $gorilla_search_sends : __( 'Everything you chose to search', 'gorilla-search' ) ); ?></td>
				<td data-gd-label="<?php esc_attr_e( 'How long', 'gorilla-search' ); ?>">
					<?php echo esc_html( Status::rebuild_how_long( $gorilla_search_minutes ) ); ?>
				</td>
				<td data-gd-label="<?php esc_attr_e( 'Meanwhile', 'gorilla-search' ); ?>"><?php esc_html_e( 'Search works as now', 'gorilla-search' ); ?></td>
			</tr>
		</tbody>
	</table>
	<?php
	// While an index is built, its progress instead of the button, kept current by the same poll as Overview's
	// (js/admin.js, Page::progress()); Overview's poll runs when both would be on one page, so only one box polls.
	$gorilla_search_progress = Status::building() ? Page::progress( true, Status::starts(), Status::index_state(), Status::chosen() ) : null;
	?>
	<?php
	// The progress box while something is indexing (the poll fills its line) or when it has a line to show: the sum,
	// or a source's own line (never an empty block); otherwise the plain words below.
	$gorilla_search_says = null !== $gorilla_search_progress && ( $gorilla_search_progress['indexing'] || '' !== $gorilla_search_progress['summary'] || array() !== array_filter( array_column( $gorilla_search_progress['sources'], 'shown' ) ) );
	?>
	<?php if ( $gorilla_search_says ) : ?>
		<?php
		// One summary line and one big bar, as drawn: the same partial as Overview's.
		$gorilla_search_progress_tab   = 'tools';
		$gorilla_search_progress_steps = array();
		require __DIR__ . '/progress.php';
		?>
	<?php elseif ( Status::building() ) : ?>
		<p><?php esc_html_e( 'An index is being built now.', 'gorilla-search' ); ?></p>
	<?php elseif ( $gorilla_search_next_rebuild > 0 ) : ?>
		<?php /* translators: %s: a time of day in the site's zone. */ ?>
		<p><?php echo esc_html( sprintf( __( 'You can start another rebuild at %s.', 'gorilla-search' ), Status::clock( $gorilla_search_next_rebuild ) ) ); ?></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gd-tools-act">
			<input type="hidden" name="action" value="<?php echo esc_attr( Status::REBUILD ); ?>" />
			<?php wp_nonce_field( Status::REBUILD ); ?>
			<button type="submit" class="button button-primary" aria-describedby="gorilla-search-rebuild-help"><?php esc_html_e( 'Rebuild the search index', 'gorilla-search' ); ?></button>
			<span class="description" id="gorilla-search-rebuild-help"><?php esc_html_e( 'At most once an hour.', 'gorilla-search' ); ?></span>
		</form>
	<?php endif; ?>
	<?php
	// a way past the hour, and past a build that stopped moving, for when the background work did not
	// keep the index current. The same handler, nonce and confirm card; force=1 passes nothing else.
	$gorilla_search_anyway = Status::anyway();
	?>
	<?php
	// Inside the floor after the last start (not while a build runs: its end, not a time, brings the button back).
	$gorilla_search_next_forced = '' === $gorilla_search_anyway && ! Status::building() ? Status::next_forced() : 0;
	?>
	<?php if ( $gorilla_search_next_forced > 0 ) : ?>
		<?php /* translators: %s: a time of day in the site's zone. */ ?>
		<p><?php echo esc_html( sprintf( __( 'You can rebuild anyway at %s.', 'gorilla-search' ), Status::clock( $gorilla_search_next_forced ) ) ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $gorilla_search_anyway ) : ?>
		<?php if ( 'stalled' === $gorilla_search_anyway ) : ?>
			<?php /* translators: %d: minutes. */ ?>
			<p id="gorilla-search-rebuild-stalled"><?php echo esc_html( sprintf( _n( 'The index being built has not moved for more than %d minute.', 'The index being built has not moved for more than %d minutes.', Status::stalled_minutes(), 'gorilla-search' ), Status::stalled_minutes() ) ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gd-tools-act">
			<input type="hidden" name="action" value="<?php echo esc_attr( Status::REBUILD ); ?>" />
			<input type="hidden" name="force" value="1" />
			<?php wp_nonce_field( Status::REBUILD ); ?>
			<button type="submit" class="button"<?php echo 'stalled' === $gorilla_search_anyway ? ' aria-describedby="gorilla-search-rebuild-stalled"' : ''; ?>><?php esc_html_e( 'Rebuild anyway', 'gorilla-search' ); ?></button>
		</form>
	<?php endif; ?>
</div>
<?php endif; ?>
<?php if ( ! Page::statistics_tab() ) : ?>
	<?php
	$gorilla_search_problems = Status::values( Status::first_line( $gs_settings )[2] )['problems'];
	$gorilla_search_week_ago = time() - 7 * DAY_IN_SECONDS;
	$gorilla_search_recent   = array_filter(
		$gorilla_search_problems,
		function ( $problem ) use ( $gorilla_search_week_ago ) {
			return $problem['time'] >= $gorilla_search_week_ago;
		}
	);
	?>
<div class="gd-section gd-card gd-tools-problems">
	<h2 id="gorilla-search-problems"><?php esc_html_e( 'Problems', 'gorilla-search' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Last 7 days, newest first.', 'gorilla-search' ); ?></p>
	<?php if ( ! $gorilla_search_recent ) : ?>
		<p><?php esc_html_e( 'No problems in the last 7 days.', 'gorilla-search' ); ?></p>
	<?php else : ?>
		<ul class="gd-problems">
			<?php foreach ( $gorilla_search_recent as $gorilla_search_problem ) : ?>
				<li><strong><?php echo esc_html( $gorilla_search_problem['when'] ); ?></strong><br /><?php echo esc_html( $gorilla_search_problem['line'] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( $gorilla_search_problems ) : ?>
		<?php // Opens in place, on this page, so the site owner never leaves Tools: every problem kept, the last 50, newest first. ?>
		<details class="gd-group gd-more gd-tools-more"<?php echo 'all' === Request::query_choice( 'gs_problems', array( 'all' ) ) ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Show the last 50 problems', 'gorilla-search' ); ?> <span class="description gd-tools-more-hint"><?php esc_html_e( 'The list opens below, on this page.', 'gorilla-search' ); ?></span></summary>
			<ul class="gd-problems">
				<?php foreach ( $gorilla_search_problems as $gorilla_search_problem ) : ?>
					<li><strong><?php echo esc_html( $gorilla_search_problem['when'] ); ?></strong><br /><?php echo esc_html( $gorilla_search_problem['line'] ); ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
<?php endif; ?>
<?php if ( SettingsBackup::shown() ) : ?>
	<?php require __DIR__ . '/settings-backup.php'; ?>
<?php endif; ?>
<div class="gd-section gd-card gd-tools-help">
	<p class="description">
		<?php
		echo wp_kses(
			sprintf(
				/* translators: %s: a link to the Help tab, with the words "Help tab". */
				__( 'Need help from us? Copy for support is on the %s.', 'gorilla-search' ),
				'<a href="' . esc_url( Page::url( 'help' ) ) . '">' . esc_html__( 'Help tab', 'gorilla-search' ) . '</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		);
		?>
	</p>
</div>
