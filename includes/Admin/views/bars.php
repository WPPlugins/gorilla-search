<?php
/**
 * File: includes/Admin/views/bars.php
 * Version: 0.1.2
 * Description: The searches as a chart, plain HTML and CSS (no script), in two shapes, each bar of one fixed width
 *              with a small gap, never stretched to fill the card.
 *              The week (Overview's "Search this week"): the searches, then, for administrators, a legend in words
 *              (Found results and Found nothing, each with its number and share, its colored dot hidden from screen
 *              readers) and one stacked bar of the two shares; then one bar per day, its number above it and its day
 *              under it, green for the searches that found results and red on top for those that found nothing.
 *              Pointing at a day shows its date and numbers (the title; found nothing only when some did), the same
 *              words screen readers read; the drawing itself is hidden from them. Anyone else sees the searches alone,
 *              in green, with no found-nothing figure.
 *              The period (Pro's Statistics tab, when $gorilla_search_chart_bars is given): for administrators the
 *              legend (Found results and Found nothing with their numbers); three faint lines with their numbers (0,
 *              half and the top, a round number above the highest bar); one bar per day, or per month for 12 months,
 *              green with found nothing in red on top, its height to the top line, wider the fewer the bars; a date
 *              under every few bars; each bar's dates and numbers on hover (title) and for screen readers. With
 *              $gorilla_search_chart_example the bars are an example, pale and hidden from screen readers, under the
 *              period's own dates (the first look, before there are figures).
 *              Variables (the week): $gorilla_search_days (Overview::days(), oldest first), $gorilla_search_chart_nothing
 *              (whether the found-nothing figures are shown), $gorilla_search_chart_label (the figure's words, one
 *              %s for the number) and $gorilla_search_chart_tall (taller bars).
 *              Variables (the period): $gorilla_search_chart_bars (Statistics::report()'s bars, oldest first),
 *              $gorilla_search_chart_nothing, $gorilla_search_chart_period (a key of Statistics::PERIODS) and
 *              $gorilla_search_chart_example (optional).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The days, passed in by the including view (the week).
 *
 * @var array<int,array{time:int,count:int,nothing?:int}> $gorilla_search_days
 */

/**
 * Whether the found-nothing figures are shown (administrators only), passed in by the including view.
 *
 * @var bool $gorilla_search_chart_nothing
 */

/**
 * The figure's words with one %s for the number, translated by the including view (the week).
 *
 * @var string $gorilla_search_chart_label
 */

/**
 * Whether the bars are the taller ones of the Statistics tab, passed in by the including view (the week).
 *
 * @var bool $gorilla_search_chart_tall
 */

if ( isset( $gorilla_search_chart_bars ) && is_array( $gorilla_search_chart_bars ) ) :
	$gorilla_search_pc_example = ! empty( $gorilla_search_chart_example );
	$gorilla_search_pc_months  = isset( $gorilla_search_chart_period ) && '12m' === $gorilla_search_chart_period;
	$gorilla_search_pc_count   = count( $gorilla_search_chart_bars );
	$gorilla_search_pc_most    = $gorilla_search_chart_bars ? max( array_column( $gorilla_search_chart_bars, 's' ) ) : 0;
	// The top line: twice a round half above the busiest bar, so the middle line's number is whole.
	$gorilla_search_pc_half = (int) ceil( max( 1, $gorilla_search_pc_most ) / 2 );
	if ( $gorilla_search_pc_half > 10 ) {
		$gorilla_search_pc_power = (int) pow( 10, (int) floor( log10( $gorilla_search_pc_half ) ) );
		foreach ( array( 1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10 ) as $gorilla_search_pc_step ) {
			if ( $gorilla_search_pc_step * $gorilla_search_pc_power >= $gorilla_search_pc_half ) {
				$gorilla_search_pc_half = (int) ceil( $gorilla_search_pc_step * $gorilla_search_pc_power );
				break;
			}
		}
	}
	$gorilla_search_pc_top = 2 * $gorilla_search_pc_half;
	// A date under every few bars: each day of a week and each month, every 5th of 30 days, every 15th of 90.
	$gorilla_search_pc_every = $gorilla_search_pc_count <= 12 ? 1 : ( $gorilla_search_pc_count <= 31 ? 5 : 15 );
	// The bars' width: wide for up to 12, thin for a month, narrow for more.
	$gorilla_search_pc_width = $gorilla_search_pc_count <= 12 ? 'gd-pc-wide' : ( $gorilla_search_pc_count <= 31 ? 'gd-pc-mid' : 'gd-pc-narrow' );
	$gorilla_search_pc_zone  = wp_timezone();
	$gorilla_search_pc_found = (int) array_sum( array_column( $gorilla_search_chart_bars, 's' ) ) - (int) array_sum( array_column( $gorilla_search_chart_bars, 'n' ) );
	?>
	<?php if ( $gorilla_search_chart_nothing && ! $gorilla_search_pc_example ) : ?>
		<p class="gd-chart-legend gd-pc-legend">
			<span class="gd-chart-key"><span class="gd-chart-dot gd-chart-found" aria-hidden="true"></span>
			<?php
			/* translators: %s: how many searches found results in the period. */
			printf( esc_html__( 'Found results %s', 'gorilla-search' ), '<strong>' . esc_html( number_format_i18n( $gorilla_search_pc_found ) ) . '</strong>' );
			?>
			</span>
			<span class="gd-chart-key"><span class="gd-chart-dot gd-chart-nothing" aria-hidden="true"></span>
			<?php
			/* translators: %s: how many searches found nothing in the period. */
			printf( esc_html__( 'Found nothing %s', 'gorilla-search' ), '<strong>' . esc_html( number_format_i18n( (int) array_sum( array_column( $gorilla_search_chart_bars, 'n' ) ) ) ) . '</strong>' );
			?>
			</span>
		</p>
	<?php endif; ?>
	<div class="gd-pc <?php echo esc_attr( $gorilla_search_pc_width ); ?><?php echo $gorilla_search_pc_example ? ' gd-pc-example' : ''; ?>"<?php echo $gorilla_search_pc_example ? ' aria-hidden="true"' : ''; ?>>
		<div class="gd-pc-grid" aria-hidden="true">
			<?php foreach ( array( $gorilla_search_pc_top, $gorilla_search_pc_half, 0 ) as $gorilla_search_pc_line ) : ?>
				<span class="gd-pc-line" style="bottom:<?php echo esc_attr( sprintf( '%.2F', 100 * $gorilla_search_pc_line / $gorilla_search_pc_top ) ); ?>%"><span class="gd-pc-num"><?php echo esc_html( number_format_i18n( $gorilla_search_pc_line ) ); ?></span></span>
			<?php endforeach; ?>
		</div>
		<ol class="gd-pc-bars" role="list">
			<?php foreach ( $gorilla_search_chart_bars as $gorilla_search_pc_i => $gorilla_search_pc_bar ) : ?>
				<?php
				$gorilla_search_pc_s     = max( 0, (int) $gorilla_search_pc_bar['s'] );
				$gorilla_search_pc_n     = $gorilla_search_chart_nothing ? min( $gorilla_search_pc_s, max( 0, (int) $gorilla_search_pc_bar['n'] ) ) : 0;
				$gorilla_search_pc_start = ( new DateTimeImmutable( (string) $gorilla_search_pc_bar['from'], $gorilla_search_pc_zone ) )->getTimestamp();
				$gorilla_search_pc_end   = ( new DateTimeImmutable( (string) $gorilla_search_pc_bar['to'], $gorilla_search_pc_zone ) )->getTimestamp();
				if ( $gorilla_search_pc_bar['from'] === $gorilla_search_pc_bar['to'] ) {
					$gorilla_search_pc_when = wp_date( 'l, F j', $gorilla_search_pc_start );
				} elseif ( $gorilla_search_pc_months ) {
					$gorilla_search_pc_when = wp_date( 'F Y', $gorilla_search_pc_start );
				} else {
					/* translators: 1: a first day, such as "December 1", 2: a last day, such as "December 7". */
					$gorilla_search_pc_when = sprintf( __( '%1$s to %2$s', 'gorilla-search' ), wp_date( 'F j', $gorilla_search_pc_start ), wp_date( 'F j', $gorilla_search_pc_end ) );
				}
				if ( $gorilla_search_pc_n > 0 ) {
					/* translators: 1: a day or days, such as "Tuesday, December 8", 2: how many searches were counted, 3: how many of them found nothing. */
					$gorilla_search_pc_says = sprintf( _n( '%1$s: %2$s search, %3$s found nothing', '%1$s: %2$s searches, %3$s found nothing', $gorilla_search_pc_s, 'gorilla-search' ), $gorilla_search_pc_when, number_format_i18n( $gorilla_search_pc_s ), number_format_i18n( $gorilla_search_pc_n ) );
				} else {
					/* translators: 1: a day or days, such as "Tuesday, December 8", 2: how many searches were counted. */
					$gorilla_search_pc_says = sprintf( _n( '%1$s: %2$s search', '%1$s: %2$s searches', $gorilla_search_pc_s, 'gorilla-search' ), $gorilla_search_pc_when, number_format_i18n( $gorilla_search_pc_s ) );
				}
				$gorilla_search_pc_label = 0 === $gorilla_search_pc_i % $gorilla_search_pc_every ? wp_date( $gorilla_search_pc_months ? 'M' : ( 1 === $gorilla_search_pc_every ? 'D j' : 'M j' ), $gorilla_search_pc_start ) : '';
				?>
				<li class="gd-pc-bar"<?php echo $gorilla_search_pc_example ? '' : ' title="' . esc_attr( $gorilla_search_pc_says ) . '"'; ?>>
					<span class="gd-pc-col" aria-hidden="true" style="height:<?php echo esc_attr( sprintf( '%.2F', 100 * $gorilla_search_pc_s / $gorilla_search_pc_top ) ); ?>%">
						<?php if ( $gorilla_search_pc_n > 0 ) : ?>
							<span class="gd-pc-nothing" style="height:<?php echo esc_attr( sprintf( '%.2F', 100 * $gorilla_search_pc_n / max( 1, $gorilla_search_pc_s ) ) ); ?>%"></span>
						<?php endif; ?>
						<?php if ( $gorilla_search_pc_s > $gorilla_search_pc_n ) : ?>
							<span class="gd-pc-found"></span>
						<?php endif; ?>
					</span>
					<?php if ( '' !== $gorilla_search_pc_label ) : ?>
						<span class="gd-pc-label" aria-hidden="true"><?php echo esc_html( $gorilla_search_pc_label ); ?></span>
					<?php endif; ?>
					<?php if ( ! $gorilla_search_pc_example ) : ?>
						<span class="screen-reader-text"><?php echo esc_html( $gorilla_search_pc_says ); ?></span>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ol>
	</div>
	<?php
	return;
endif;

$gorilla_search_most    = max( array_column( $gorilla_search_days, 'count' ) );
$gorilla_search_all     = GorillaSearch\Admin\Overview::week( $gorilla_search_days );
$gorilla_search_none    = $gorilla_search_chart_nothing ? min( $gorilla_search_all, GorillaSearch\Admin\Overview::week_nothing( $gorilla_search_days ) ) : 0;
$gorilla_search_found   = $gorilla_search_all - $gorilla_search_none;
$gorilla_search_share   = static function ( $part ) use ( $gorilla_search_all ) {
	$percent = $gorilla_search_all > 0 ? (int) round( 100 * $part / $gorilla_search_all ) : 0;
	/* translators: %s: a share of the searches in percent, such as 97. */
	return sprintf( __( '%s%%', 'gorilla-search' ), number_format_i18n( $percent ) );
};
$gorilla_search_percent = static function ( $part, $whole ) {
	return $whole > 0 ? sprintf( '%.2F', 100 * $part / $whole ) : '0';
};
?>
<p class="gd-chart-figures"><?php printf( esc_html( $gorilla_search_chart_label ), '<strong>' . esc_html( number_format_i18n( $gorilla_search_all ) ) . '</strong>' ); ?></p>
<?php if ( $gorilla_search_chart_nothing && $gorilla_search_all > 0 ) : ?>
	<p class="gd-chart-legend">
		<span class="gd-chart-key"><span class="gd-chart-dot gd-chart-found" aria-hidden="true"></span>
		<?php
		/* translators: 1: how many searches found results, 2: their share of the searches, such as "97%". */
		printf( esc_html__( 'Found results %1$s %2$s', 'gorilla-search' ), '<strong>' . esc_html( number_format_i18n( $gorilla_search_found ) ) . '</strong>', '<span class="gd-chart-pct">' . esc_html( $gorilla_search_share( $gorilla_search_found ) ) . '</span>' );
		?>
		</span>
		<span class="gd-chart-key"><span class="gd-chart-dot gd-chart-nothing" aria-hidden="true"></span>
		<?php
		/* translators: 1: how many searches found nothing, 2: their share of the searches, such as "3%". */
		printf( esc_html__( 'Found nothing %1$s %2$s', 'gorilla-search' ), '<strong>' . esc_html( number_format_i18n( $gorilla_search_none ) ) . '</strong>', '<span class="gd-chart-pct">' . esc_html( $gorilla_search_share( $gorilla_search_none ) ) . '</span>' );
		?>
		</span>
	</p>
	<?php // The legend's two shares as one bar; the legend says them in words. ?>
	<div class="gd-chart-stack" aria-hidden="true"><span class="gd-chart-found" style="width:<?php echo esc_attr( $gorilla_search_percent( $gorilla_search_found, $gorilla_search_all ) ); ?>%"></span><span class="gd-chart-nothing" style="width:<?php echo esc_attr( $gorilla_search_percent( $gorilla_search_none, $gorilla_search_all ) ); ?>%"></span></div>
<?php endif; ?>
<ol class="gd-bars<?php echo $gorilla_search_chart_tall ? ' gd-bars-tall' : ''; ?>" role="list">
	<?php foreach ( $gorilla_search_days as $gorilla_search_day ) : ?>
		<?php
		$gorilla_search_red = $gorilla_search_chart_nothing && isset( $gorilla_search_day['nothing'] ) ? min( (int) $gorilla_search_day['nothing'], $gorilla_search_day['count'] ) : 0;
		if ( $gorilla_search_red > 0 ) {
			/* translators: 1: a day, such as "Sunday, December 6", 2: how many searches were counted that day, 3: how many of them found nothing. */
			$gorilla_search_says = sprintf( _n( '%1$s: %2$s search, %3$s found nothing', '%1$s: %2$s searches, %3$s found nothing', $gorilla_search_day['count'], 'gorilla-search' ), wp_date( 'l, F j', $gorilla_search_day['time'] ), number_format_i18n( $gorilla_search_day['count'] ), number_format_i18n( $gorilla_search_red ) );
		} else {
			/* translators: 1: a day, such as "Sunday, December 6", 2: how many searches were counted that day. */
			$gorilla_search_says = sprintf( _n( '%1$s: %2$s search', '%1$s: %2$s searches', $gorilla_search_day['count'], 'gorilla-search' ), wp_date( 'l, F j', $gorilla_search_day['time'] ), number_format_i18n( $gorilla_search_day['count'] ) );
		}
		?>
		<li class="gd-bar-day" title="<?php echo esc_attr( $gorilla_search_says ); ?>">
			<span class="gd-bar-figure" aria-hidden="true"><?php echo esc_html( number_format_i18n( $gorilla_search_day['count'] ) ); ?></span>
			<span class="gd-bar-track" aria-hidden="true">
				<?php if ( $gorilla_search_red > 0 ) : ?>
					<span class="gd-bar-nothing" style="height:<?php echo esc_attr( $gorilla_search_percent( $gorilla_search_red, $gorilla_search_most ) ); ?>%"></span>
				<?php endif; ?>
				<?php if ( $gorilla_search_day['count'] > $gorilla_search_red ) : ?>
					<span class="gd-bar" style="height:<?php echo esc_attr( $gorilla_search_percent( $gorilla_search_day['count'] - $gorilla_search_red, $gorilla_search_most ) ); ?>%"></span>
				<?php endif; ?>
			</span>
			<span class="gd-bar-label" aria-hidden="true"><?php echo esc_html( wp_date( 'D j', $gorilla_search_day['time'] ) ); ?></span>
			<span class="screen-reader-text"><?php echo esc_html( $gorilla_search_says ); ?></span>
		</li>
	<?php endforeach; ?>
</ol>
