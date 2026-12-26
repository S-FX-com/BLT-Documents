<?php
/**
 * Trashed documents. Included by documents.php.
 *
 * @package Blt_Documents
 *
 * @var array<int,object> $trashed Trashed documents, most recent first.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blt_documents_folders = BLT_Documents_Folders::map();
?>
<div class="blt-card">
	<div class="blt-doc-folder-head">
		<div>
			<h2><?php esc_html_e( 'Trash', 'blt-documents' ); ?></h2>
			<p class="blt-text-muted"><?php esc_html_e( 'Nobody can open these documents. A restored document comes back as a draft, with all its versions, so you can check it before publishing it again.', 'blt-documents' ); ?></p>
		</div>
	</div>

	<?php if ( ! $trashed ) : ?>
		<div class="blt-empty">
			<span class="blt-empty-title"><?php esc_html_e( 'The trash is empty', 'blt-documents' ); ?></span>
		</div>
	<?php else : ?>
		<table class="widefat blt-doc-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Document', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Was in', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Moved to trash', 'blt-documents' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'blt-documents' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $trashed as $blt_documents_file ) :
					$blt_documents_parent = (int) $blt_documents_file->folder_id;

					if ( ! $blt_documents_parent ) {
						$blt_documents_origin = __( 'No folder', 'blt-documents' );
					} elseif ( isset( $blt_documents_folders[ $blt_documents_parent ] ) ) {
						$blt_documents_origin = $blt_documents_folders[ $blt_documents_parent ]->name;
					} else {
						$blt_documents_origin = __( 'A folder that was deleted', 'blt-documents' );
					}
					?>
					<tr>
						<td class="blt-doc-cell-title"><strong class="blt-doc-title"><?php echo esc_html( $blt_documents_file->title ); ?></strong></td>
						<td data-label="<?php esc_attr_e( 'Was in', 'blt-documents' ); ?>"><?php echo esc_html( $blt_documents_origin ); ?></td>
						<td data-label="<?php esc_attr_e( 'Moved to trash', 'blt-documents' ); ?>"><?php echo esc_html( blt_documents_date( $blt_documents_file->updated_at ) ); ?></td>
						<td class="blt-doc-cell-action">
							<form method="post" action="<?php echo esc_url( BLT_Documents_Admin::url() ); ?>">
								<?php blt_documents_form_fields( 'restore_file', array( 'file_id' => (int) $blt_documents_file->id ) ); ?>
								<button type="submit" class="button"><?php esc_html_e( 'Restore as draft', 'blt-documents' ); ?><span class="screen-reader-text"> – <?php echo esc_html( $blt_documents_file->title ); ?></span></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
