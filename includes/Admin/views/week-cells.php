<?php
/**
 * File: includes/Admin/views/week-cells.php
 * Version: 0.1.4
 * Description: The week's two figures as cells of a figure strip, with their notes: "Searches this week" (not counted
 *              now and why, counted since when, or about how many a day; that a busy hour is sampled without a
 *              persistent object cache, once one was) and, for administrators, "Found nothing" (its share of the searches: a link to the
 *              Statistics tab where Pro's statistics draw it, else text). Used by Overview's four cells
 *              (views/tab-overview.php).
 *              Variables: $gorilla_search_figures (Overview::week_figures()) and $gorilla_search_stats_tab
 *              (Page::statistics_tab()).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The week's figures, from the including view.
 *
 * @var array{days:array<int,array{time:int,count:int,nothing:int}>,week:int,nothing:array{count:int,phrases:array<string,int>}|null,since:int,counting:bool,paused:bool} $gorilla_search_figures
 */

/**
 * Whether Pro's statistics draw the Statistics tab, from the including view.
 *
 * @var bool $gorilla_search_stats_tab
 */

use GorillaSearch\Admin\Overview;
use GorillaSearch\Admin\Page;
use GorillaSearch\Core\Search\SearchCount;

$gorilla_search_week    = $gorilla_search_figures['week'];
$gorilla_search_nothing = $gorilla_search_figures['nothing'];
?>
		<li class="gd-strip-cell">
			<span class="gd-strip-label"><?php esc_html_e( 'Searches this week', 'gorilla-search' ); ?></span>
			<span class="gd-strip-figure"><?php echo esc_html( number_format_i18n( $gorilla_search_week ) ); ?></span>
			<?php if ( ! $gorilla_search_figures['counting'] ) : ?>
				<?php // Said in the cell with its reason, so a falling figure is not read as less traffic; amber unless the site owner chose it by pausing. ?>
				<span class="gd-strip-sub<?php echo $gorilla_search_figures['paused'] ? '' : ' gd-strip-sub-warn'; ?>"><?php echo esc_html( $gorilla_search_figures['paused'] ? __( 'Not counted while paused', 'gorilla-search' ) : __( 'Not counted while WordPress searches', 'gorilla-search' ) ); ?></span>
			<?php elseif ( $gorilla_search_figures['since'] > 0 ) : ?>
				<?php // Only in the first week after the update: the figure covers fewer than 7 days. ?>
				<?php /* translators: %s: a date in the site's format. */ ?>
				<span class="gd-strip-sub gd-strip-sub-quiet"><?php echo esc_html( sprintf( __( 'Counted since %s', 'gorilla-search' ), Overview::date( $gorilla_search_figures['since'] ) ) ); ?></span>
			<?php elseif ( $gorilla_search_week > 0 ) : ?>
				<?php $gorilla_search_daily = (int) round( $gorilla_search_week / 7 ); ?>
				<?php /* translators: %s: the average number of searches a day. */ ?>
				<span class="gd-strip-sub gd-strip-sub-quiet"><?php echo esc_html( $gorilla_search_daily > 0 ? sprintf( _n( 'About %s a day', 'About %s a day', $gorilla_search_daily, 'gorilla-search' ), number_format_i18n( $gorilla_search_daily ) ) : __( 'Fewer than one a day', 'gorilla-search' ) ); ?></span>
			<?php endif; ?>
			<?php if ( $gorilla_search_figures['counting'] && SearchCount::sampled() ) : ?>
				<?php // Without a persistent object cache a busy hour is sampled, so the figure is below the real traffic. ?>
				<span class="gd-strip-note"><?php esc_html_e( 'Approximate in busy hours: without a persistent object cache, searches are then counted at most once a minute', 'gorilla-search' ); ?></span>
			<?php endif; ?>
		</li>
		<?php if ( null !== $gorilla_search_nothing ) : ?>
			<li class="gd-strip-cell">
				<span class="gd-strip-label"><?php esc_html_e( 'Found nothing', 'gorilla-search' ); ?></span>
				<span class="gd-strip-figure"><?php echo esc_html( number_format_i18n( $gorilla_search_nothing['count'] ) ); ?></span>
				<?php if ( $gorilla_search_nothing['count'] > 0 ) : ?>
					<?php // The found-nothing count is for administrators only; the phrases are on Statistics. ?>
					<?php $gorilla_search_share = $gorilla_search_week > 0 ? (int) round( 100 * $gorilla_search_nothing['count'] / max( $gorilla_search_week, $gorilla_search_nothing['count'] ) ) : 0; ?>
					<?php if ( $gorilla_search_stats_tab ) : ?>
						<?php /* translators: %s: the share of the week's searches, in percent. */ ?>
						<a class="gd-strip-sub" href="<?php echo esc_url( Page::url( 'statistics' ) . '#gorilla-search-found-nothing' ); ?>"><?php echo esc_html( $gorilla_search_share > 0 ? sprintf( __( '%s%% of searches: see them in Statistics', 'gorilla-search' ), number_format_i18n( $gorilla_search_share ) ) : __( 'See them in Statistics', 'gorilla-search' ) ); ?></a>
					<?php elseif ( $gorilla_search_share > 0 ) : ?>
						<?php /* translators: %s: the share of the week's searches, in percent. */ ?>
						<span class="gd-strip-sub"><?php echo esc_html( sprintf( __( '%s%% of searches', 'gorilla-search' ), number_format_i18n( $gorilla_search_share ) ) ); ?></span>
					<?php endif; ?>
				<?php elseif ( $gorilla_search_week > 0 ) : ?>
					<?php // Not while no search was counted: there is nothing to say it of. ?>
					<span class="gd-strip-sub gd-strip-sub-good"><?php esc_html_e( 'Every search found something', 'gorilla-search' ); ?></span>
				<?php endif; ?>
			</li>
		<?php endif; ?>
