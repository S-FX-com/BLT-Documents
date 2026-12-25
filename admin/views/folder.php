<?php
/**
 * The selected folder: its documents, then the shortcode builder.
 * Included by documents.php.
 *
 * @package Blt_Documents
 *
 * @var int               $folder_id  Selected folder id (0 = no folder).
 * @var object|null       $folder     Selected folder.
 * @var array<int,object> $files      Documents in it.
 * @var bool              $configured Whether the Worker is configured.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blt_documents_add_url = BLT_Documents_Admin::url(
	array(
		'action' => 'add-file',
		'folder' => $folder_id,
	)
);
$blt_documents_access  = BLT_Documents_Access::effective_for_folder( $folder_id );
$blt_documents_open    = BLT_Documents_Access::OPEN === $blt_documents_access['level'];
?>
<div class="blt-card">
	<div class="blt-doc-folder-head">
		<div>
			<?php if ( $folder && $folder->parent_id ) : ?>
				<nav class="blt-doc-breadcrumb" aria-label="<?php esc_attr_e( 'Folder path', 'blt-documents' ); ?>">
					<?php foreach ( BLT_Documents_Folders::ancestors( $folder_id ) as $blt_documents_parent ) : ?>
						<a href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'folder' => (int) $blt_documents_parent->id ) ) ); ?>"><?php echo esc_html( $blt_documents_parent->name ); ?></a>
						<span aria-hidden="true">/</span>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>
			<h2><?php echo esc_html( $folder ? $folder->name : __( 'Not in a folder', 'blt-documents' ) ); ?></h2>
			<?php if ( $folder ) : ?>
				<p class="blt-doc-folder-access">
					<?php esc_html_e( 'Who can open these documents:', 'blt-documents' ); ?>
					<span class="blt-badge <?php echo $blt_documents_open ? 'blt-badge-on' : 'blt-badge-type-online'; ?>"><?php echo esc_html( BLT_Documents_Access::describe( $blt_documents_access ) ); ?></span>
				</p>
			<?php else : ?>
				<p class="blt-text-muted"><?php esc_html_e( 'Edit a document to put it in a folder.', 'blt-documents' ); ?></p>
			<?php endif; ?>
		</div>
		<div class="blt-doc-folder-actions">
			<?php if ( $folder ) : ?>
				<a class="button" href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'action' => 'edit-folder', 'folder' => $folder_id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Inline link. ?>"><?php esc_html_e( 'Folder settings', 'blt-documents' ); ?></a>
				<a class="button" href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'action' => 'add-folder', 'folder' => $folder_id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Inline link. ?>"><?php esc_html_e( 'Add subfolder', 'blt-documents' ); ?></a>
			<?php endif; ?>
			<?php if ( $configured ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( $blt_documents_add_url ); ?>"><?php esc_html_e( 'Add a document', 'blt-documents' ); ?></a>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( ! $files ) : ?>
		<div class="blt-empty">
			<span class="blt-empty-title"><?php esc_html_e( 'No documents here yet', 'blt-documents' ); ?></span>
			<?php if ( $configured ) : ?>
				<span><?php esc_html_e( 'Add a document and you will get a link that always opens its latest version.', 'blt-documents' ); ?></span>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<table class="widefat blt-doc-table blt-doc-files-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Document', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Type', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Version', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Updated', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Who can open it', 'blt-documents' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'blt-documents' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $files as $blt_documents_file ) :
					$blt_documents_id        = (int) $blt_documents_file->id;
					$blt_documents_version   = $blt_documents_file->current_version_id ? BLT_Documents_Versions::get( $blt_documents_file->current_version_id ) : null;
					$blt_documents_effective = BLT_Documents_Access::effective( $blt_documents_file );
					$blt_documents_edit      = BLT_Documents_Admin::url(
						array(
							'action' => 'edit-file',
							'file'   => $blt_documents_id,
						)
					);
					$blt_documents_history   = BLT_Documents_Admin::url(
						array(
							'action' => 'history',
							'file'   => $blt_documents_id,
						)
					);
					$blt_documents_sr        = '<span class="screen-reader-text"> – ' . esc_html( $blt_documents_file->title ) . '</span>';
					?>
					<tr>
						<td class="blt-doc-cell-title">
							<a class="blt-doc-title" href="<?php echo esc_url( $blt_documents_edit ); ?>"><?php echo esc_html( $blt_documents_file->title ); ?></a>
							<div class="blt-doc-row-actions">
								<button type="button" class="button button-small blt-doc-copy" data-copy="<?php echo esc_attr( BLT_Documents_Links::url( $blt_documents_file ) ); ?>"><?php echo wp_kses_post( esc_html__( 'Copy link', 'blt-documents' ) . $blt_documents_sr ); ?></button>
								<a href="<?php echo esc_url( $blt_documents_edit . '#blt-new-version' ); ?>"><?php echo wp_kses_post( esc_html__( 'Upload new version', 'blt-documents' ) . $blt_documents_sr ); ?></a>
								<a href="<?php echo esc_url( $blt_documents_edit ); ?>"><?php echo wp_kses_post( esc_html__( 'Edit', 'blt-documents' ) . $blt_documents_sr ); ?></a>
								<?php if ( BLT_Documents_Admin::can_see_history( $blt_documents_file ) ) : ?>
									<a href="<?php echo esc_url( $blt_documents_history ); ?>"><?php echo wp_kses_post( esc_html__( 'History', 'blt-documents' ) . $blt_documents_sr ); ?></a>
								<?php endif; ?>
								<form method="post" action="<?php echo esc_url( BLT_Documents_Admin::url() ); ?>">
									<?php blt_documents_form_fields( 'trash_file', array( 'file_id' => $blt_documents_id ) ); ?>
									<button type="submit" class="button-link button-link-delete"><?php echo wp_kses_post( esc_html__( 'Move to trash', 'blt-documents' ) . $blt_documents_sr ); ?></button>
								</form>
							</div>
						</td>
						<td data-label="<?php esc_attr_e( 'Type', 'blt-documents' ); ?>"><?php echo esc_html( '' !== (string) $blt_documents_file->file_type ? $blt_documents_file->file_type : '—' ); ?></td>
						<td data-label="<?php esc_attr_e( 'Version', 'blt-documents' ); ?>"><?php echo $blt_documents_version ? absint( $blt_documents_version->version_number ) : esc_html__( 'No file yet', 'blt-documents' ); ?></td>
						<td data-label="<?php esc_attr_e( 'Updated', 'blt-documents' ); ?>"><?php echo esc_html( blt_documents_date( $blt_documents_file->updated_at ) ); ?></td>
						<td data-label="<?php esc_attr_e( 'Who can open it', 'blt-documents' ); ?>">
							<span>
								<?php blt_documents_access_text( $blt_documents_effective ); ?>
								<?php if ( 'file' !== $blt_documents_effective['source'] && $folder ) : ?>
									<span class="blt-doc-inherited"><?php esc_html_e( 'inherited', 'blt-documents' ); ?></span>
								<?php endif; ?>
							</span>
						</td>
						<td data-label="<?php esc_attr_e( 'Status', 'blt-documents' ); ?>">
							<?php if ( 'published' === $blt_documents_file->status ) : ?>
								<span class="blt-badge blt-badge-on"><?php esc_html_e( 'Published', 'blt-documents' ); ?></span>
							<?php else : ?>
								<span class="blt-badge blt-badge-off"><?php esc_html_e( 'Draft', 'blt-documents' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>

<?php if ( $folder ) : ?>
	<?php $blt_documents_path = BLT_Documents_Folders::path( $folder_id ); ?>
	<div class="blt-card">
		<div class="blt-card-header">
			<h2><?php esc_html_e( 'Show this folder on a page', 'blt-documents' ); ?></h2>
			<p><?php esc_html_e( 'Copy this shortcode and paste it into any page or post. The page updates itself whenever the documents change.', 'blt-documents' ); ?></p>
		</div>
		<div class="blt-card-body" id="blt-doc-builder" data-folder="<?php echo esc_attr( $blt_documents_path ); ?>">
			<?php blt_documents_copy_field( 'blt-doc-shortcode', '[blt_documents folder="' . $blt_documents_path . '" view="table"]', __( 'Shortcode', 'blt-documents' ), true ); ?>

			<div class="blt-doc-builder-options">
				<div class="blt-field">
					<div class="blt-field-label" id="blt-builder-view-label"><?php esc_html_e( 'Layout', 'blt-documents' ); ?></div>
					<div class="blt-select-cards" role="radiogroup" aria-labelledby="blt-builder-view-label">
						<?php
						$blt_documents_layouts = array(
							'table' => array( __( 'Table', 'blt-documents' ), __( 'Rows with type and date.', 'blt-documents' ) ),
							'list'  => array( __( 'List', 'blt-documents' ), __( 'A compact list of links.', 'blt-documents' ) ),
							'cards' => array( __( 'Cards', 'blt-documents' ), __( 'Boxes with descriptions.', 'blt-documents' ) ),
							'tree'  => array( __( 'Folder tree', 'blt-documents' ), __( 'Folders that open and close.', 'blt-documents' ) ),
						);
						foreach ( $blt_documents_layouts as $blt_documents_view => $blt_documents_layout ) :
							?>
							<label class="blt-select-card<?php echo 'table' === $blt_documents_view ? ' is-selected' : ''; ?>">
								<input type="radio" name="blt-builder-view" value="<?php echo esc_attr( $blt_documents_view ); ?>" autocomplete="off" <?php checked( 'table', $blt_documents_view ); ?> />
								<span class="blt-select-card-check" aria-hidden="true"></span>
								<span class="blt-select-card-name"><?php echo esc_html( $blt_documents_layout[0] ); ?></span>
								<span class="blt-select-card-desc"><?php echo esc_html( $blt_documents_layout[1] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-builder-sort"><?php esc_html_e( 'Sort by', 'blt-documents' ); ?></label></div>
					<div>
						<select id="blt-builder-sort" autocomplete="off">
							<option value="updated_at DESC"><?php esc_html_e( 'Last updated, newest first', 'blt-documents' ); ?></option>
							<option value="updated_at ASC"><?php esc_html_e( 'Last updated, oldest first', 'blt-documents' ); ?></option>
							<option value="title ASC"><?php esc_html_e( 'Title, A to Z', 'blt-documents' ); ?></option>
							<option value="title DESC"><?php esc_html_e( 'Title, Z to A', 'blt-documents' ); ?></option>
							<option value="file_type ASC"><?php esc_html_e( 'Document type', 'blt-documents' ); ?></option>
						</select>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'Options', 'blt-documents' ); ?></div>
					<div class="blt-toggle-stack">
						<?php
						$blt_documents_toggles = array(
							'subfolders' => array( __( 'Include subfolders', 'blt-documents' ), __( 'Also show documents from folders inside this one. A folder tree always does.', 'blt-documents' ), false ),
							'versions'   => array( __( 'Show previous versions', 'blt-documents' ), __( 'Listed under each document, only for people allowed to see them.', 'blt-documents' ), true ),
							'locked'     => array( __( 'Show locked documents', 'blt-documents' ), __( 'Visitors see the title with a lock, but cannot open it. Off hides it completely.', 'blt-documents' ), false ),
							'search'     => array( __( 'Show a search box', 'blt-documents' ), __( 'Lets visitors filter the documents as they type.', 'blt-documents' ), false ),
						);
						foreach ( $blt_documents_toggles as $blt_documents_key => $blt_documents_toggle ) :
							?>
							<label class="blt-toggle">
								<input type="checkbox" id="blt-builder-<?php echo esc_attr( $blt_documents_key ); ?>" autocomplete="off" <?php checked( $blt_documents_toggle[2] ); ?> />
								<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
								<span class="blt-toggle-text">
									<span class="blt-toggle-label"><?php echo esc_html( $blt_documents_toggle[0] ); ?></span>
									<span class="blt-toggle-desc"><?php echo esc_html( $blt_documents_toggle[1] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
		</div>
	</div>
<?php endif; ?>
