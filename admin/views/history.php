<?php
/**
 * Version history of a document.
 *
 * @package Blt_Documents
 *
 * @var object            $file          File row.
 * @var array<int,object> $versions      Version rows, newest first.
 * @var string            $history_nonce wp_rest nonce for the downloads.
 * @var string            $back_url      URL back to the folder.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blt_documents_edit = BLT_Documents_Admin::url(
	array(
		'action' => 'edit-file',
		'file'   => (int) $file->id,
	)
);
?>
<div class="wrap blt-ui blt-ui-wide blt-documents-wrap">
	<?php blt_documents_page_header( __( 'Version history', 'blt-documents' ), $file->title, $back_url ); ?>

	<div class="blt-card">
		<div class="blt-doc-folder-head">
			<div>
				<h2><?php esc_html_e( 'All versions', 'blt-documents' ); ?></h2>
				<p class="blt-text-muted"><?php esc_html_e( 'Visitors always get the version marked “Current”. You can go back to any other version at any time; nothing is ever deleted.', 'blt-documents' ); ?></p>
			</div>
			<div class="blt-doc-folder-actions">
				<a class="button button-primary" href="<?php echo esc_url( $blt_documents_edit . '#blt-new-version' ); ?>"><?php esc_html_e( 'Upload new version', 'blt-documents' ); ?></a>
			</div>
		</div>

		<?php if ( ! $versions ) : ?>
			<div class="blt-empty">
				<span class="blt-empty-title"><?php esc_html_e( 'No versions yet', 'blt-documents' ); ?></span>
				<span><?php esc_html_e( 'Upload a file to create version 1.', 'blt-documents' ); ?></span>
			</div>
		<?php else : ?>
			<table class="widefat blt-doc-table blt-doc-history-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Version', 'blt-documents' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File', 'blt-documents' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Uploaded', 'blt-documents' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Note', 'blt-documents' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'blt-documents' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $versions as $blt_documents_version ) :
						$blt_documents_number   = absint( $blt_documents_version->version_number );
						$blt_documents_current  = (int) $blt_documents_version->id === (int) $file->current_version_id;
						$blt_documents_user     = $blt_documents_version->uploaded_by ? get_userdata( (int) $blt_documents_version->uploaded_by ) : false;
						$blt_documents_download = add_query_arg(
							array(
								'id'       => absint( $file->id ),
								'version'  => absint( $blt_documents_version->id ),
								'_wpnonce' => $history_nonce,
							),
							rest_url( BLT_DOCUMENTS_REST_NS . '/download' )
						);
						/* translators: %d: version number. */
						$blt_documents_sr = sprintf( __( 'version %d', 'blt-documents' ), $blt_documents_number );
						?>
						<tr<?php echo $blt_documents_current ? ' class="is-current"' : ''; ?>>
							<td class="blt-doc-cell-title">
								<strong class="blt-doc-title">
									<?php
									/* translators: %d: version number. */
									echo esc_html( sprintf( __( 'Version %d', 'blt-documents' ), $blt_documents_number ) );
									?>
								</strong>
								<?php if ( $blt_documents_current ) : ?>
									<span class="blt-badge blt-badge-on"><?php esc_html_e( 'Current', 'blt-documents' ); ?></span>
								<?php endif; ?>
							</td>
							<td data-label="<?php esc_attr_e( 'File', 'blt-documents' ); ?>">
								<span>
									<span class="blt-doc-filename"><?php echo esc_html( $blt_documents_version->original_filename ); ?></span>
									<span class="blt-doc-inherited">
										<?php echo esc_html( $blt_documents_version->file_size ? size_format( (int) $blt_documents_version->file_size ) : '—' ); ?>
										<?php if ( $blt_documents_version->sha256 ) : ?>
											&middot; <span title="<?php echo esc_attr( 'SHA-256: ' . $blt_documents_version->sha256 ); ?>">
												<?php
												/* translators: %s: first characters of the SHA-256 checksum. */
												echo esc_html( sprintf( __( 'Fingerprint (SHA-256) %s', 'blt-documents' ), substr( $blt_documents_version->sha256, 0, 12 ) ) );
												?>
											</span>
										<?php endif; ?>
									</span>
								</span>
							</td>
							<td data-label="<?php esc_attr_e( 'Uploaded', 'blt-documents' ); ?>">
								<span>
									<?php echo esc_html( blt_documents_date( $blt_documents_version->created_at, true ) ); ?>
									<span class="blt-doc-inherited">
										<?php
										/* translators: %s: name of the person who uploaded the file. */
										echo esc_html( sprintf( __( 'by %s', 'blt-documents' ), $blt_documents_user ? $blt_documents_user->display_name : __( 'unknown', 'blt-documents' ) ) );
										?>
									</span>
								</span>
							</td>
							<td data-label="<?php esc_attr_e( 'Note', 'blt-documents' ); ?>"><?php echo esc_html( '' !== (string) $blt_documents_version->notes ? $blt_documents_version->notes : '—' ); ?></td>
							<td class="blt-doc-cell-action">
								<div class="blt-doc-version-actions">
									<a class="button" rel="nofollow" href="<?php echo esc_url( $blt_documents_download ); ?>"><?php esc_html_e( 'Download', 'blt-documents' ); ?><span class="screen-reader-text"> <?php echo esc_html( $blt_documents_sr ); ?></span></a>
									<?php if ( ! $blt_documents_current ) : ?>
										<?php /* translators: %d: version number. */ ?>
										<form method="post" action="<?php echo esc_url( BLT_Documents_Admin::url() ); ?>" data-confirm="<?php echo esc_attr( sprintf( __( 'Make version %d the current version? Visitors and shared links will get it from now on. No version is deleted, so you can switch back at any time.', 'blt-documents' ), $blt_documents_number ) ); ?>">
											<?php
											blt_documents_form_fields(
												'make_current',
												array(
													'file_id' => (int) $file->id,
													'version_id' => (int) $blt_documents_version->id,
												)
											);
											?>
											<button type="submit" class="button"><?php esc_html_e( 'Make this the current version', 'blt-documents' ); ?><span class="screen-reader-text"> – <?php echo esc_html( $blt_documents_sr ); ?></span></button>
										</form>
									<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
</div>
