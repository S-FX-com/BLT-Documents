<?php
/**
 * New folder / folder settings.
 *
 * @package Blt_Documents
 *
 * @var object|null         $folder   Folder being edited, or null for a new one.
 * @var array<string,mixed> $values   Field values.
 * @var array<int,int>      $exclude  Folders it cannot be moved into.
 * @var string              $back_url URL back to the documents screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap blt-ui blt-documents-wrap">
	<?php blt_documents_page_header( $folder ? __( 'Folder settings', 'blt-documents' ) : __( 'New folder', 'blt-documents' ), $folder ? $folder->name : '', $back_url ); ?>

	<form method="post">
		<?php blt_documents_form_fields( $folder ? 'edit_folder' : 'add_folder', $folder ? array( 'folder_id' => (int) $folder->id ) : array() ); ?>
		<div class="blt-card">
			<div class="blt-card-body">
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-folder-name"><?php esc_html_e( 'Name', 'blt-documents' ); ?></label></div>
					<div><input type="text" id="blt-folder-name" name="folder_name" class="regular-text" maxlength="191" value="<?php echo esc_attr( $values['folder_name'] ); ?>" required <?php echo $folder ? '' : 'autofocus'; ?> /></div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-folder-parent"><?php esc_html_e( 'Inside', 'blt-documents' ); ?></label></div>
					<div>
						<?php blt_documents_folder_select( 'blt-folder-parent', 'parent_id', (int) $values['parent_id'], __( 'Top level (not inside another folder)', 'blt-documents' ), $exclude ); ?>
						<?php if ( $folder ) : ?>
							<p class="blt-field-desc"><?php esc_html_e( 'Choose another folder to move this one, with everything in it.', 'blt-documents' ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'Who can open this', 'blt-documents' ); ?></div>
					<div>
						<?php blt_documents_access_field( $values['access'], $values['access_roles'], __( 'Same as the folder it is inside', 'blt-documents' ), (int) $values['parent_id'] ); ?>
						<p class="blt-field-desc"><?php esc_html_e( 'Applies to every document and subfolder in here that does not have its own setting.', 'blt-documents' ); ?></p>
					</div>
				</div>
			</div>
		</div>
		<div class="blt-settings-footer">
			<a class="button" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Cancel', 'blt-documents' ); ?></a>
			<button type="submit" class="button button-primary blt-save-button"><?php echo esc_html( $folder ? __( 'Save folder', 'blt-documents' ) : __( 'Create folder', 'blt-documents' ) ); ?></button>
		</div>
	</form>

	<?php if ( $folder ) : ?>
		<div class="blt-card">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Delete this folder', 'blt-documents' ); ?></h2>
				<p><?php esc_html_e( 'Only an empty folder can be deleted: move or trash its documents and subfolders first.', 'blt-documents' ); ?></p>
				<?php /* translators: %s: folder name. */ ?>
				<form method="post" data-confirm="<?php echo esc_attr( sprintf( __( 'Delete the folder “%s”?', 'blt-documents' ), $folder->name ) ); ?>">
					<?php blt_documents_form_fields( 'delete_folder', array( 'folder_id' => (int) $folder->id ) ); ?>
					<button type="submit" class="button blt-doc-danger"><?php esc_html_e( 'Delete folder', 'blt-documents' ); ?></button>
				</form>
			</div>
		</div>
	<?php endif; ?>
</div>
