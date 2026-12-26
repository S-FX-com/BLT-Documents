<?php
/**
 * Edit a document: details and sharing, new version, shortcodes.
 *
 * @package Blt_Documents
 *
 * @var object              $file       File row as stored.
 * @var array<string,mixed> $values     Field values (stored, or refused input).
 * @var array<int,string>   $file_types Configured type labels.
 * @var object|null         $current    Current version row.
 * @var bool                $configured Whether the Worker is configured.
 * @var string              $back_url   URL back to the folder.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blt_documents_id      = (int) $file->id;
$blt_documents_default = BLT_Documents_Access::HISTORY_VIEWERS === BLT_Documents_Settings::get( 'history_access_default' )
	? __( 'anyone who can open the document', 'blt-documents' )
	: __( 'only people with permission to see history', 'blt-documents' );
$blt_documents_sample  = clone $file;

// A stand-in the script swaps for whatever is typed.
$blt_documents_sample->slug = '--slug--';
?>
<div class="wrap blt-ui blt-ui-wide blt-documents-wrap blt-doc-edit">
	<?php blt_documents_page_header( __( 'Edit document', 'blt-documents' ), $file->title, $back_url ); ?>

	<div class="blt-doc-columns">
		<form method="post" class="blt-doc-guard">
			<?php blt_documents_form_fields( 'edit_file', array( 'file_id' => $blt_documents_id ) ); ?>

			<div class="blt-card">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Details', 'blt-documents' ); ?></h2>
				</div>
				<div class="blt-card-body">
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-title"><?php esc_html_e( 'Title', 'blt-documents' ); ?></label></div>
						<div><input type="text" id="blt-edit-title" name="title" class="regular-text" maxlength="255" value="<?php echo esc_attr( $values['title'] ); ?>" required /></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-status"><?php esc_html_e( 'Status', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_status_select( 'blt-edit-status', $values['status'] ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-folder"><?php esc_html_e( 'Folder', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_folder_select( 'blt-edit-folder', 'folder_id', (int) $values['folder_id'], __( 'No folder', 'blt-documents' ) ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-type"><?php esc_html_e( 'Type', 'blt-documents' ); ?></label></div>
						<div><?php blt_documents_file_type_select( 'blt-edit-type', $values['file_type'], $file_types ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-description"><?php esc_html_e( 'Description', 'blt-documents' ); ?></label></div>
						<div><textarea id="blt-edit-description" name="description" rows="3" class="large-text"><?php echo esc_textarea( $values['description'] ); ?></textarea></div>
					</div>
				</div>
			</div>

			<div class="blt-card">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Sharing', 'blt-documents' ); ?></h2>
				</div>
				<div class="blt-card-body">
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-doc-link"><?php esc_html_e( 'Share link', 'blt-documents' ); ?></label></div>
						<div>
							<?php blt_documents_copy_field( 'blt-doc-link', BLT_Documents_Links::url( $file ), __( 'Share link', 'blt-documents' ) ); ?>
							<p class="blt-field-desc"><?php esc_html_e( 'Always opens the current version, so you never need to send a new link.', 'blt-documents' ); ?></p>
							<?php if ( 'draft' === $file->status ) : ?>
								<p class="blt-field-desc"><strong><?php esc_html_e( 'This document is a draft: the link will not work for visitors until you publish it.', 'blt-documents' ); ?></strong></p>
							<?php endif; ?>
						</div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><label for="blt-edit-slug"><?php esc_html_e( 'Link name', 'blt-documents' ); ?></label></div>
						<div>
							<input type="text" id="blt-edit-slug" name="slug" class="regular-text" maxlength="191" value="<?php echo esc_attr( rawurldecode( $values['slug'] ) ); ?>" data-saved="<?php echo esc_attr( rawurldecode( $file->slug ) ); ?>" data-link="<?php echo esc_attr( BLT_Documents_Links::url( $blt_documents_sample ) ); ?>" aria-describedby="blt-edit-slug-desc" />
							<p class="blt-field-desc" id="blt-edit-slug-desc"><?php esc_html_e( 'The last part of the share link. Careful: changing it breaks every link, and every shortcode for this one document, that you have already shared.', 'blt-documents' ); ?></p>
							<p class="blt-doc-slug-warning" id="blt-slug-warning" role="status"><span hidden><?php esc_html_e( 'The new link starts working when you save. The old one stops working at the same moment.', 'blt-documents' ); ?></span></p>
						</div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Who can open this', 'blt-documents' ); ?></div>
						<div><?php blt_documents_access_field( $values['access'], $values['access_roles'], __( 'Same as its folder', 'blt-documents' ), (int) $values['folder_id'] ); ?></div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Who can see previous versions', 'blt-documents' ); ?></div>
						<fieldset class="blt-doc-choices">
							<legend class="screen-reader-text"><?php esc_html_e( 'Who can see previous versions', 'blt-documents' ); ?></legend>
							<?php
							blt_documents_choice(
								'history_access',
								BLT_Documents_Access::HISTORY_DEFAULT,
								__( 'Use the site’s setting', 'blt-documents' ),
								sprintf(
									/* translators: %s: who can see previous versions. */
									esc_html__( 'Currently: %s', 'blt-documents' ),
									'<strong>' . esc_html( $blt_documents_default ) . '</strong>'
								),
								$values['history_access']
							);
							blt_documents_choice( 'history_access', BLT_Documents_Access::HISTORY_RESTRICTED, __( 'Only people with permission to see history', 'blt-documents' ), esc_html__( 'Administrators and Board Members, unless your site changed this.', 'blt-documents' ), $values['history_access'] );
							blt_documents_choice( 'history_access', BLT_Documents_Access::HISTORY_VIEWERS, __( 'Anyone who can open the document', 'blt-documents' ), esc_html__( 'Useful when readers need to compare with an earlier edition.', 'blt-documents' ), $values['history_access'] );
							?>
						</fieldset>
					</div>
				</div>
			</div>

			<div class="blt-settings-footer">
				<button type="submit" class="button button-primary blt-save-button"><?php esc_html_e( 'Save changes', 'blt-documents' ); ?></button>
			</div>
		</form>

		<div class="blt-doc-aside">
			<div class="blt-card" id="blt-new-version">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Upload a new version', 'blt-documents' ); ?></h2>
					<p>
						<?php
						if ( $current ) {
							printf(
								/* translators: 1: version number, 2: filename, 3: date. */
								esc_html__( 'Now showing version %1$d (%2$s, %3$s).', 'blt-documents' ),
								absint( $current->version_number ),
								esc_html( $current->original_filename ),
								esc_html( blt_documents_date( $current->created_at ) )
							);
						} else {
							esc_html_e( 'This document has no file yet.', 'blt-documents' );
						}
						?>
					</p>
				</div>
				<div class="blt-card-body">
					<?php if ( ! $configured ) : ?>
						<?php blt_documents_not_configured_callout(); ?>
					<?php else : ?>
						<form method="post" enctype="multipart/form-data" class="blt-doc-upload-form">
							<?php blt_documents_form_fields( 'replace_file', array( 'file_id' => $blt_documents_id ) ); ?>
							<div class="blt-field">
								<div class="blt-field-label"><label for="blt-replace-upload"><?php esc_html_e( 'File', 'blt-documents' ); ?></label></div>
								<div><?php blt_documents_upload_field( 'blt-replace-upload' ); ?></div>
							</div>
							<div class="blt-field">
								<div class="blt-field-label"><label for="blt-replace-notes"><?php esc_html_e( 'What changed?', 'blt-documents' ); ?></label></div>
								<div><input type="text" id="blt-replace-notes" name="notes" class="regular-text" placeholder="<?php esc_attr_e( 'Optional, e.g. Article IV updated', 'blt-documents' ); ?>" /></div>
							</div>
							<p class="blt-field-desc"><?php esc_html_e( 'The new file replaces the current one for visitors. The old one is kept in the history.', 'blt-documents' ); ?></p>
							<p>
								<button type="submit" class="button"><?php esc_html_e( 'Upload new version', 'blt-documents' ); ?></button>
								<span class="blt-doc-upload-status" role="status"></span>
							</p>
						</form>
					<?php endif; ?>
					<?php if ( $current && BLT_Documents_Admin::can_see_history( $file ) ) : ?>
						<p><a href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'action' => 'history', 'file' => $blt_documents_id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Inline link. ?>"><?php esc_html_e( 'See all versions', 'blt-documents' ); ?></a></p>
					<?php endif; ?>
				</div>
			</div>

			<div class="blt-card">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Show it on a page', 'blt-documents' ); ?></h2>
					<p><?php esc_html_e( 'Copy one of these and paste it into any page or post.', 'blt-documents' ); ?></p>
				</div>
				<div class="blt-card-body blt-doc-embeds">
					<?php
					$blt_documents_views = array(
						'button' => __( 'Button', 'blt-documents' ),
						'link'   => __( 'Text link', 'blt-documents' ),
						'card'   => __( 'Card with description', 'blt-documents' ),
						'row'    => __( 'One-line row', 'blt-documents' ),
					);
					foreach ( $blt_documents_views as $blt_documents_view => $blt_documents_label ) :
						?>
						<div>
							<div class="blt-doc-embed-label"><?php echo esc_html( $blt_documents_label ); ?></div>
							<?php
							blt_documents_copy_field(
								'blt-embed-' . $blt_documents_view,
								'[blt_document slug="' . $file->slug . '" view="' . $blt_documents_view . '"]',
								/* translators: %s: layout name. */
								sprintf( __( 'Shortcode: %s', 'blt-documents' ), $blt_documents_label ),
								true
							);
							?>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
	</div>
</div>
