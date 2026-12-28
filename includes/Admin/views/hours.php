<?php
/**
 * File: includes/Admin/views/hours.php
 * Version: 0.1.0
 * Description: "When shoppers search": the last 7 days' searches by hour of the day in the site's time zone
 *              (Overview::hours(), the counts kept by hour, numbers only), 24 close-set bars (columns.php) with the hour
 *              under every sixth and the last, then the two busiest hours in a row ("Busiest: 7 pm to 9 pm."), with the
 *              hint for a sale email or a banner on Pro's Statistics tab. Nothing when no search was counted.
 *              Variables: $gorilla_search_hours (Overview::hours()), $gorilla_search_hours_hint (whether the hint
 *              is said) and $gorilla_search_hours_low (the lower chart of the Overview card).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Overview;

/**
 * The searches by hour, from the including view.
 *
 * @var array<int,int> $gorilla_search_hours
 */

/**
 * Whether the hint is said, from the including view.
 *
 * @var bool $gorilla_search_hours_hint
 */

/**
 * Whether the chart is the lower one, from the including view.
 *
 * @var bool $gorilla_search_hours_low
 */

$gorilla_search_hours_best = Overview::busiest( $gorilla_search_hours );
if ( null === $gorilla_search_hours_best ) {
	return;
}
$gorilla_search_cols   = array();
$gorilla_search_cols_x = array();
foreach ( $gorilla_search_hours as $gorilla_search_hours_h => $gorilla_search_hours_count ) {
	$gorilla_search_cols[] = array(
		/* translators: 1: an hour, such as "7 pm", 2: the next hour, such as "8 pm". */
		'say'      => sprintf( __( '%1$s to %2$s', 'gorilla-search' ), Overview::hour_label( (int) $gorilla_search_hours_h ), Overview::hour_label( (int) $gorilla_search_hours_h + 1 ) ),
		's'        => (int) $gorilla_search_hours_count,
		'n'        => 0,
		'prev'     => null,
		'prev_say' => '',
	);
	if ( 0 === $gorilla_search_hours_h % 6 || 23 === $gorilla_search_hours_h ) {
		$gorilla_search_cols_x[ $gorilla_search_hours_h ] = Overview::hour_label( (int) $gorilla_search_hours_h );
	}
}
$gorilla_search_cols_caption = __( 'Searches by hour of the day, last 7 days', 'gorilla-search' );
$gorilla_search_cols_nothing = false;
$gorilla_search_cols_today   = null;
$gorilla_search_cols_class   = 'gd-col-hours' . ( $gorilla_search_hours_low ? ' gd-col-low' : '' );
$gorilla_search_cols_width   = 0;
require __DIR__ . '/columns.php';
?>
<p class="gd-hours-note">
	<?php
	/* translators: %s: two hours, such as "7 pm to 9 pm". */
	printf( esc_html__( 'Busiest: %s.', 'gorilla-search' ), '<strong>' . esc_html( Overview::hours_words( $gorilla_search_hours_best ) ) . '</strong>' );
	if ( $gorilla_search_hours_hint ) {
		echo ' ' . esc_html__( 'A good time for a sale email or a new banner.', 'gorilla-search' );
	}
	?>
</p>
