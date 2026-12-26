<?php
/**
 * Add a document.
 *
 * @package Blt_Documents
 *
 * @var array<string,mixed> $values     Field values.
 * @var array<int,string>   $file_types Configured type labels.
 * @var bool                $configured Whether the Worker is configured.
 * @var string              $back_url   URL back to the folder.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap blt-ui blt-documents-wrap">
	<?php blt_documents_page_header( __( 'Add a document', 'blt-documents' ), '', $back_url ); ?>

	<?php if ( ! $configured ) : ?>
		<?php blt_documents_not_configured_callout(); ?>
	<?php else : ?>
		<form method="post" enctype="multipart/form-data" class="blt-doc-upload-form">
			<?php blt_documents_form_fields( 'add_file' ); ?>
			<div class="blt-card">
				<div class="blt-card-body">
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-title"><?php esc_html_e( 'Title', 'blt-documents' ); ?></label></div>
						<div>
							<input type="text" id="blt-file-title" name="title" class="regular-text" maxlength="255" value="<?php echo esc_attr( $values['title'] ); ?>" required autofocus />
							<p class="blt-field-desc"><?php esc_html_e( 'What visitors see. Leave out dates and version numbers: the title stays the same when you upload a new version.', 'blt-documents' ); ?></p>
						</div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-upload"><?php esc_html_e( 'File', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_upload_field( 'blt-file-upload' ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-folder"><?php esc_html_e( 'Folder', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_folder_select( 'blt-file-folder', 'folder_id', (int) $values['folder_id'], __( 'No folder', 'blt-documents' ) ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-type"><?php esc_html_e( 'Type', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_file_type_select( 'blt-file-type', $values['file_type'], $file_types ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-description"><?php esc_html_e( 'Description', 'blt-documents' ); ?></label></div>
						<div><textarea id="blt-file-description" name="description" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Optional', 'blt-documents' ); ?>"><?php echo esc_textarea( $values['description'] ); ?></textarea></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Who can open this', 'blt-documents' ); ?></div>
						<div><?php blt_documents_access_field( $values['access'], $values['access_roles'], __( 'Same as its folder', 'blt-documents' ), (int) $values['folder_id'] ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-status"><?php esc_html_e( 'Status', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_status_select( 'blt-file-status', $values['status'] ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-file-notes"><?php esc_html_e( 'Version note', 'blt-documents' ); ?></label></div>
						<div>
							<input type="text" id="blt-file-notes" name="notes" class="regular-text" value="<?php echo esc_attr( $values['notes'] ); ?>" placeholder="<?php esc_attr_e( 'Optional, e.g. Adopted 5 March', 'blt-documents' ); ?>" />
							<p class="blt-field-desc"><?php esc_html_e( 'Shown next to this version in the document’s history.', 'blt-documents' ); ?></p>
						</div>
					</div>
				</div>
			</div>
			<div class="blt-settings-footer">
				<span class="blt-doc-upload-status" role="status"></span>
				<a class="button" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Cancel', 'blt-documents' ); ?></a>
				<button type="submit" class="button button-primary blt-save-button"><?php esc_html_e( 'Add document', 'blt-documents' ); ?></button>
			</div>
		</form>
	<?php endif; ?>
</div>
