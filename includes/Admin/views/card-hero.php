<?php
/**
 * File: includes/Admin/views/card-hero.php
 * Version: 0.1.2
 * Description: The top of the setup wizard's card and the switch's: the mark, a heading,
 *              one sentence and the steps, done ones marked for screen readers, the current one aria-current="step".
 *              Variables: $gorilla_search_hero_title, $gorilla_search_hero_text, $gorilla_search_hero_steps (each array( label, done|current|todo ); none
 *              drawn when empty).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Defined by the including view.
 *
 * @var string                     $gorilla_search_hero_title The heading.
 * @var string                     $gorilla_search_hero_text  One sentence under it.
 * @var array<int,array{0:string,1:string}> $gorilla_search_hero_steps The steps.
 */

use GorillaSearch\Admin\Page;

$gorilla_search_number = 0;
?>
<div class="gd-setup-hero">
	<?php Page::mark( 64 ); ?>
	<div>
		<h2><?php echo esc_html( $gorilla_search_hero_title ); ?></h2>
		<p><?php echo esc_html( $gorilla_search_hero_text ); ?></p>
		<?php if ( $gorilla_search_hero_steps ) : ?>
		<ol class="gd-setup-steps">
			<?php
			foreach ( $gorilla_search_hero_steps as $gorilla_search_step ) :
				++$gorilla_search_number;
				$gorilla_search_state = $gorilla_search_step[1];
				?>
				<li class="gd-setup-step-<?php echo esc_attr( $gorilla_search_state ); ?>"<?php echo 'current' === $gorilla_search_state ? ' aria-current="step"' : ''; ?>>
					<span class="gd-setup-step-mark" aria-hidden="true"><?php echo 'done' === $gorilla_search_state ? '' : esc_html( number_format_i18n( $gorilla_search_number ) ); ?></span>
					<?php if ( 'done' === $gorilla_search_state ) : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Done:', 'gorilla-search' ); ?></span>
					<?php elseif ( 'current' === $gorilla_search_state ) : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Now:', 'gorilla-search' ); ?></span>
					<?php else : ?>
						<span class="screen-reader-text"><?php esc_html_e( 'Next:', 'gorilla-search' ); ?></span>
					<?php endif; ?>
					<?php echo esc_html( $gorilla_search_step[0] ); ?>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php endif; ?>
	</div>
</div>
