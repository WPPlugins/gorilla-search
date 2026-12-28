<?php
/**
 * File: includes/Admin/views/settings-backup.php
 * Version: 0.1.2
 * Description: The Tools tab's "Settings backup" card (Admin\SettingsBackup), for administrators: Export, then Import,
 *              one above the other, each the width of the card. Export settings posts its handler. Import posts a
 *              .json file; while this user's file waits, its preview takes the file field's place: how many settings
 *              it changes, the table "Setting / Now / In the file" (only what changes), then "Save these settings" and
 *              "Cancel" on one form. The handlers' words (gs_backup in the address, fixed codes only) show on the card.
 *              The upload form names its action in its address as well as in its fields, so a file PHP drops as too
 *              large (over post_max_size) still reaches the handler, which says so.
 *              A waiting file that changes nothing any more (the settings were changed to its values meanwhile) ends
 *              its wait here, and the card says so ("same") in place of an empty preview.
 *
 * @package gorilla-search
 */

defined( 'ABSPATH' ) || exit;

use GorillaSearch\Admin\SettingsBackup;

$gorilla_search_backup_code    = SettingsBackup::code();
$gorilla_search_backup_words   = SettingsBackup::message( $gorilla_search_backup_code );
$gorilla_search_backup_pending = SettingsBackup::pending();
$gorilla_search_backup_rows    = null === $gorilla_search_backup_pending ? array() : SettingsBackup::rows( $gorilla_search_backup_pending['values'] );
if ( null !== $gorilla_search_backup_pending && array() === $gorilla_search_backup_rows ) {
	SettingsBackup::forget_pending();
	$gorilla_search_backup_pending = null;
	$gorilla_search_backup_code    = 'same';
	$gorilla_search_backup_words   = SettingsBackup::message( 'same' );
}
$gorilla_search_backup_kind = in_array( $gorilla_search_backup_code, array( 'saved', 'cancelled', 'same' ), true ) ? ( 'saved' === $gorilla_search_backup_code ? 'success' : 'info' ) : 'error';
?>
<div class="gd-section gd-card gd-backup" id="<?php echo esc_attr( SettingsBackup::ANCHOR ); ?>" tabindex="-1">
	<h2><?php esc_html_e( 'Settings backup', 'gorilla-search' ); ?></h2>
	<?php if ( '' !== $gorilla_search_backup_words ) : ?>
		<div class="notice inline notice-<?php echo esc_attr( $gorilla_search_backup_kind ); ?> gd-backup-message" role="<?php echo esc_attr( 'error' === $gorilla_search_backup_kind ? 'alert' : 'status' ); ?>">
			<p><?php echo esc_html( $gorilla_search_backup_words ); ?></p>
		</div>
	<?php endif; ?>
	<div class="gd-backup-part">
		<h3><?php esc_html_e( 'Export', 'gorilla-search' ); ?></h3>
		<p><?php esc_html_e( 'Save your settings in a file, to keep or to use on another site. It holds no keys and no connection.', 'gorilla-search' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gd-backup-act">
			<input type="hidden" name="action" value="<?php echo esc_attr( SettingsBackup::EXPORT ); ?>" />
			<?php wp_nonce_field( SettingsBackup::EXPORT ); ?>
			<button type="submit" class="button"><?php esc_html_e( 'Export settings', 'gorilla-search' ); ?></button>
		</form>
	</div>
	<div class="gd-backup-part">
		<h3><?php esc_html_e( 'Import', 'gorilla-search' ); ?></h3>
		<p><?php esc_html_e( 'Choose a settings file. You see what changes before anything is saved.', 'gorilla-search' ); ?></p>
		<?php if ( $gorilla_search_backup_rows ) : ?>
			<div class="gd-backup-preview">
				<p>
					<strong>
						<?php
						/* translators: %s: how many settings the file changes. */
						echo esc_html( sprintf( _n( 'This file changes %s setting.', 'This file changes %s settings.', count( $gorilla_search_backup_rows ), 'gorilla-search' ), number_format_i18n( count( $gorilla_search_backup_rows ) ) ) );
						?>
					</strong>
					<?php esc_html_e( 'Everything else stays as it is.', 'gorilla-search' ); ?>
				</p>
				<?php if ( '' !== $gorilla_search_backup_pending['name'] ) : ?>
					<p class="description"><code><?php echo esc_html( $gorilla_search_backup_pending['name'] ); ?></code></p>
				<?php endif; ?>
				<table class="gd-backup-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Setting', 'gorilla-search' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Now', 'gorilla-search' ); ?></th>
							<th scope="col"><?php esc_html_e( 'In the file', 'gorilla-search' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $gorilla_search_backup_rows as $gorilla_search_backup_row ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $gorilla_search_backup_row['label'] ); ?></th>
								<td><?php echo esc_html( $gorilla_search_backup_row['now'] ); ?></td>
								<td><strong><?php echo esc_html( $gorilla_search_backup_row['file'] ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gd-backup-act">
					<input type="hidden" name="action" value="<?php echo esc_attr( SettingsBackup::IMPORT ); ?>" />
					<?php wp_nonce_field( SettingsBackup::IMPORT ); ?>
					<button type="submit" name="step" value="save" class="button button-primary"><?php esc_html_e( 'Save these settings', 'gorilla-search' ); ?></button>
					<button type="submit" name="step" value="cancel" class="button"><?php esc_html_e( 'Cancel', 'gorilla-search' ); ?></button>
				</form>
			</div>
		<?php else : ?>
			<?php // The action in the address too: a file larger than PHP's post_max_size empties the post, and the handler then says "too large". ?>
			<form method="post" action="<?php echo esc_url( add_query_arg( 'action', SettingsBackup::IMPORT, admin_url( 'admin-post.php' ) ) ); ?>" enctype="multipart/form-data" class="gd-backup-act gd-backup-upload">
				<input type="hidden" name="action" value="<?php echo esc_attr( SettingsBackup::IMPORT ); ?>" />
				<input type="hidden" name="step" value="upload" />
				<?php wp_nonce_field( SettingsBackup::IMPORT ); ?>
				<label for="gorilla-search-settings-file" class="screen-reader-text"><?php esc_html_e( 'Settings file', 'gorilla-search' ); ?></label>
				<input type="file" id="gorilla-search-settings-file" name="<?php echo esc_attr( SettingsBackup::FIELD ); ?>" accept=".json,application/json" required />
				<button type="submit" class="button"><?php esc_html_e( 'Show the changes', 'gorilla-search' ); ?></button>
			</form>
		<?php endif; ?>
	</div>
</div>
