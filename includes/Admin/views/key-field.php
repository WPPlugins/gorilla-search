<?php
/**
 * File: includes/Admin/views/key-field.php
 * Version: 0.1.3
 * Description: The licence key input, one partial for every form that takes a plan's licence key: the setup
 *              wizard, the switch to a plan and Overview's Connect again. The
 *              same id, name and browser hints everywhere; the view writes its own label and help around it, and a
 *              notice about the key marks it (Page::field_state()). Never a value: a key is never printed back.
 *              Variables: $gs_notice (the notice code, or ''); $gorilla_search_key_required (bool);
 *              $gorilla_search_key_help (the ids of the help that describes it, or ''); $gorilla_search_key_wide
 *              (bool: the regular-text width, for a field on its own line).
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\Page;

/**
 * Passed in by the view that includes this partial.
 *
 * @var string $gs_notice
 * @var bool   $gorilla_search_key_required
 * @var string $gorilla_search_key_help
 * @var bool   $gorilla_search_key_wide
 */
?>
<input type="text" id="gorilla-search-key" name="gorilla_search_key" class="<?php echo esc_attr( $gorilla_search_key_wide ? 'regular-text code' : 'code' ); ?>"<?php echo $gorilla_search_key_required ? ' required' : ''; ?> autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true"<?php Page::field_state( 'gorilla-search-key', $gs_notice, $gorilla_search_key_help ); ?> />
