<?php
/**
 * File: includes/Admin/views/columns.php
 * Version: 0.1.1
 * Description: A column chart drawn on the server (no chart library): the bars close together (a fifth of a slot
 *              between them), green for searches that found results with red on top for those that found nothing
 *              (when the reader may see them), optionally the period before as a dashed line and the last bar pale
 *              (today, still counting). The bars are one inline SVG stretched to the plot; the lines, their numbers and
 *              the dates under the bars are HTML, so text never stretches. Every bar has its sentence as a title (the
 *              browser shows it on hover without a script) and its lines for the hover card (data-gd-tip, written by
 *              the server; Pro's Statistics script shows them, and moves along the bars with the arrow keys once the
 *              plot has the focus). A hidden table holds every bar's figures for screen readers. Used by Pro's
 *              Statistics tab and the free Overview's "When shoppers search".
 *              Variables: $gorilla_search_cols (the bars, oldest first: say, the bar's name such as "Tuesday, December
 *              8"; s, its searches; n, found nothing; prev, the same slot of the period before or null; prev_say,
 *              the hover card's line for it, or ''),
 *              $gorilla_search_cols_x (bar index => its date under the bar, a line break as \n),
 *              $gorilla_search_cols_caption (the chart's name), $gorilla_search_cols_nothing (whether found nothing
 *              is shown), $gorilla_search_cols_today (the pale bar's index, or null), $gorilla_search_cols_class
 *              (extra classes: gd-col-hours, gd-col-low) and $gorilla_search_cols_width (most pixels a bar, 0 for
 *              none).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * The bars, from the including view.
 *
 * @var array<int,array{say:string,s:int,n:int,prev:int|null,prev_say:string}> $gorilla_search_cols
 */

/**
 * The dates under the bars, from the including view.
 *
 * @var array<int,string> $gorilla_search_cols_x
 */

/**
 * The chart's name, from the including view.
 *
 * @var string $gorilla_search_cols_caption
 */

/**
 * Whether found nothing is shown (administrators only), from the including view.
 *
 * @var bool $gorilla_search_cols_nothing
 */

/**
 * The pale bar's index or null, from the including view.
 *
 * @var int|null $gorilla_search_cols_today
 */

/**
 * Extra classes, from the including view.
 *
 * @var string $gorilla_search_cols_class
 */

/**
 * Most pixels a bar (0: as wide as the card allows), from the including view.
 *
 * @var int $gorilla_search_cols_width
 */

$gorilla_search_cols_n    = count( $gorilla_search_cols );
$gorilla_search_cols_most = 0;
foreach ( $gorilla_search_cols as $gorilla_search_col ) {
	$gorilla_search_cols_most = max( $gorilla_search_cols_most, (int) $gorilla_search_col['s'], null === $gorilla_search_col['prev'] ? 0 : (int) $gorilla_search_col['prev'] );
}
// Four steps of a round size (1, 2, 2.5 or 5 times a power of ten, at least 1) up to just above the highest value.
$gorilla_search_cols_target = max( 4, $gorilla_search_cols_most * 1.05 ) / 4;
$gorilla_search_cols_power  = pow( 10, floor( log10( $gorilla_search_cols_target ) ) );
$gorilla_search_cols_step   = 10 * $gorilla_search_cols_power;
foreach ( array( 1, 2, 2.5, 5, 10 ) as $gorilla_search_cols_m ) {
	if ( $gorilla_search_cols_m * $gorilla_search_cols_power >= $gorilla_search_cols_target ) {
		$gorilla_search_cols_step = $gorilla_search_cols_m * $gorilla_search_cols_power;
		break;
	}
}
$gorilla_search_cols_step = max( 1, (int) ceil( $gorilla_search_cols_step ) );
$gorilla_search_cols_top  = $gorilla_search_cols_step * max( 1, (int) ceil( max( 1, $gorilla_search_cols_most ) / $gorilla_search_cols_step ) );
$gorilla_search_cols_y    = static function ( $value ) use ( $gorilla_search_cols_top ) {
	return 1000 - 1000 * $value / $gorilla_search_cols_top;
};
$gorilla_search_cols_line = array();
// Every rect closes with </rect>, never "/>": the bars pass through wp_kses() without their svg element, and from
// WordPress 7.2 on it drops the slash of an element it reads outside an svg, so each bar would hold the next.
$gorilla_search_cols_svg = '';
foreach ( $gorilla_search_cols as $gorilla_search_cols_i => $gorilla_search_col ) {
	$gorilla_search_cols_s   = max( 0, (int) $gorilla_search_col['s'] );
	$gorilla_search_cols_r   = $gorilla_search_cols_nothing ? min( $gorilla_search_cols_s, max( 0, (int) $gorilla_search_col['n'] ) ) : 0;
	$gorilla_search_cols_f   = $gorilla_search_cols_s - $gorilla_search_cols_r;
	$gorilla_search_cols_x0  = $gorilla_search_cols_i * 100 + 10;
	$gorilla_search_cols_tip = array( $gorilla_search_col['say'] );
	if ( $gorilla_search_cols_nothing ) {
		/* translators: %s: how many searches found results. */
		$gorilla_search_cols_tip[] = sprintf( __( 'Found results %s', 'gorilla-search' ), number_format_i18n( $gorilla_search_cols_f ) );
		/* translators: %s: how many searches found nothing. */
		$gorilla_search_cols_tip[] = sprintf( __( 'Found nothing %s', 'gorilla-search' ), number_format_i18n( $gorilla_search_cols_r ) );
		/* translators: 1: a day or days, such as "Tuesday, December 8", 2: how many searches were counted, 3: how many of them found nothing. */
		$gorilla_search_cols_says = sprintf( _n( '%1$s: %2$s search, %3$s found nothing', '%1$s: %2$s searches, %3$s found nothing', $gorilla_search_cols_s, 'gorilla-search' ), $gorilla_search_col['say'], number_format_i18n( $gorilla_search_cols_s ), number_format_i18n( $gorilla_search_cols_r ) );
	} else {
		/* translators: %s: how many searches were counted. */
		$gorilla_search_cols_tip[] = sprintf( _n( '%s search', '%s searches', $gorilla_search_cols_s, 'gorilla-search' ), number_format_i18n( $gorilla_search_cols_s ) );
		/* translators: 1: a day, days or an hour, such as "Tuesday, December 8", 2: how many searches were counted. */
		$gorilla_search_cols_says = sprintf( _n( '%1$s: %2$s search', '%1$s: %2$s searches', $gorilla_search_cols_s, 'gorilla-search' ), $gorilla_search_col['say'], number_format_i18n( $gorilla_search_cols_s ) );
	}
	if ( null !== $gorilla_search_col['prev'] ) {
		if ( '' !== $gorilla_search_col['prev_say'] ) {
			$gorilla_search_cols_tip[] = $gorilla_search_col['prev_say'];
		}
		$gorilla_search_cols_line[] = sprintf( '%d,%.1F', $gorilla_search_cols_i * 100 + 50, $gorilla_search_cols_y( (int) $gorilla_search_col['prev'] ) );
	}
	$gorilla_search_cols_svg .= '<g class="gd-col-bar' . ( $gorilla_search_cols_i === $gorilla_search_cols_today ? ' gd-col-today' : '' ) . '" data-gd-tip="' . esc_attr( (string) wp_json_encode( $gorilla_search_cols_tip ) ) . '"><title>' . esc_html( $gorilla_search_cols_says ) . '</title>';
	// A slot the pointer can rest on, also over a short bar: the whole height, behind the bar, shaded only while the
	// hover card shows it.
	$gorilla_search_cols_svg .= sprintf( '<rect class="gd-col-hit" x="%d" y="0" width="100" height="1000"></rect>', $gorilla_search_cols_i * 100 );
	if ( $gorilla_search_cols_f > 0 ) {
		$gorilla_search_cols_svg .= sprintf( '<rect class="gd-col-found" x="%d" y="%.1F" width="80" height="%.1F"></rect>', $gorilla_search_cols_x0, $gorilla_search_cols_y( $gorilla_search_cols_s ) + ( 1000 - $gorilla_search_cols_y( $gorilla_search_cols_r ) ), 1000 - $gorilla_search_cols_y( $gorilla_search_cols_f ) );
	}
	if ( $gorilla_search_cols_r > 0 ) {
		$gorilla_search_cols_svg .= sprintf( '<rect class="gd-col-none" x="%d" y="%.1F" width="80" height="%.1F"></rect>', $gorilla_search_cols_x0, $gorilla_search_cols_y( $gorilla_search_cols_s ), 1000 - $gorilla_search_cols_y( $gorilla_search_cols_r ) );
	}
	$gorilla_search_cols_svg .= '</g>';
}
$gorilla_search_cols_style = $gorilla_search_cols_width > 0 ? 'max-width:' . ( $gorilla_search_cols_n * $gorilla_search_cols_width + 52 ) . 'px' : '';
// The hint's id, one per chart on the page.
$gorilla_search_cols_hint = 'gorilla-search-chart-' . substr( md5( $gorilla_search_cols_caption . '|' . $gorilla_search_cols_n . '|' . $gorilla_search_cols_class ), 0, 10 );
?>
<figure class="gd-col <?php echo esc_attr( $gorilla_search_cols_class ); ?>"<?php echo '' !== $gorilla_search_cols_style ? ' style="' . esc_attr( $gorilla_search_cols_style ) . '"' : ''; ?>>
	<?php // A named group; the script makes it take the focus and shows the hint (its arrow keys move along the bars). ?>
	<div class="gd-col-plot" data-gd-chart role="group" aria-label="<?php echo esc_attr( $gorilla_search_cols_caption ); ?>" aria-describedby="<?php echo esc_attr( $gorilla_search_cols_hint ); ?>">
		<span class="screen-reader-text" id="<?php echo esc_attr( $gorilla_search_cols_hint ); ?>" data-gd-hint hidden><?php esc_html_e( 'Use the left and right arrow keys to move between the bars.', 'gorilla-search' ); ?></span>
		<?php for ( $gorilla_search_cols_v = 0; $gorilla_search_cols_v <= $gorilla_search_cols_top; $gorilla_search_cols_v += $gorilla_search_cols_step ) : ?>
			<span class="gd-col-grid" aria-hidden="true" style="bottom:<?php echo esc_attr( sprintf( '%.2F', 100 * $gorilla_search_cols_v / $gorilla_search_cols_top ) ); ?>%"><span><?php echo esc_html( number_format_i18n( $gorilla_search_cols_v ) ); ?></span></span>
		<?php endfor; ?>
		<svg viewBox="0 0 <?php echo esc_attr( (string) max( 1, $gorilla_search_cols_n * 100 ) ); ?> 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">
			<?php
			echo wp_kses(
				$gorilla_search_cols_svg,
				array(
					'g'     => array(
						'class'       => true,
						'data-gd-tip' => true,
					),
					'title' => array(),
					'rect'  => array(
						'class'  => true,
						'x'      => true,
						'y'      => true,
						'width'  => true,
						'height' => true,
					),
				)
			);
			?>
			<?php if ( count( $gorilla_search_cols_line ) > 1 ) : ?>
				<polyline class="gd-col-prev" points="<?php echo esc_attr( implode( ' ', $gorilla_search_cols_line ) ); ?>" vector-effect="non-scaling-stroke"/>
			<?php endif; ?>
		</svg>
	</div>
	<div class="gd-col-xs" aria-hidden="true">
		<?php foreach ( $gorilla_search_cols_x as $gorilla_search_cols_i => $gorilla_search_cols_label ) : ?>
			<span class="gd-col-x" style="left:<?php echo esc_attr( sprintf( '%.3F', 100 * ( (int) $gorilla_search_cols_i + 0.5 ) / max( 1, $gorilla_search_cols_n ) ) ); ?>%"><?php echo wp_kses( implode( '<br />', array_map( 'esc_html', explode( "\n", (string) $gorilla_search_cols_label ) ) ), array( 'br' => array() ) ); ?></span>
		<?php endforeach; ?>
	</div>
	<?php // A table ignores the hidden class's height of 1 px, so the class sits on a box around it. ?>
	<div class="screen-reader-text">
		<table>
			<caption><?php echo esc_html( $gorilla_search_cols_caption ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'When', 'gorilla-search' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Searches', 'gorilla-search' ); ?></th>
					<?php if ( $gorilla_search_cols_nothing ) : ?>
						<th scope="col"><?php esc_html_e( 'Found nothing', 'gorilla-search' ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $gorilla_search_cols as $gorilla_search_col ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $gorilla_search_col['say'] ); ?></th>
						<td><?php echo esc_html( number_format_i18n( (int) $gorilla_search_col['s'] ) ); ?></td>
						<?php if ( $gorilla_search_cols_nothing ) : ?>
							<td><?php echo esc_html( number_format_i18n( min( (int) $gorilla_search_col['s'], (int) $gorilla_search_col['n'] ) ) ); ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</figure>
<?php
unset( $gorilla_search_cols_svg, $gorilla_search_cols_line, $gorilla_search_col );
