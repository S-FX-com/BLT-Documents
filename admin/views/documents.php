<?php
/**
 * Documents screen: folder tree, then the selected folder's documents (or the
 * documents in no folder, or the trash).
 *
 * @package Blt_Documents
 *
 * @var array<int,array{folder:object,children:array}> $tree Nested folders.
 * @var array<int,int>    $counts      Documents per folder id.
 * @var int               $loose_count Documents in no folder.
 * @var array<int,object> $trashed     Trashed documents.
 * @var bool              $trash       Whether the trash is shown.
 * @var int               $folder_id   Selected folder id (0 = no folder).
 * @var object|null       $folder      Selected folder.
 * @var array<int,object> $files       Documents in the selection.
 * @var bool              $configured  Whether the Worker is configured.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap blt-ui blt-ui-wide blt-documents-wrap">
	<?php blt_documents_page_header( __( 'Documents', 'blt-documents' ) ); ?>

	<?php
	if ( ! $configured ) {
		blt_documents_not_configured_callout();
	}
	?>

	<div class="blt-doc-layout">
		<nav class="blt-card blt-doc-sidebar" aria-label="<?php esc_attr_e( 'Folders', 'blt-documents' ); ?>">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Folders', 'blt-documents' ); ?></h2>
				<a class="button button-small" href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'action' => 'add-folder' ) ) ); ?>"><?php esc_html_e( 'New folder', 'blt-documents' ); ?></a>
			</div>
			<div class="blt-card-body">
				<?php if ( $tree ) : ?>
					<?php blt_documents_folder_tree( $tree, $counts, $trash ? 0 : $folder_id ); ?>
				<?php else : ?>
					<p class="blt-text-muted"><?php esc_html_e( 'No folders yet.', 'blt-documents' ); ?></p>
				<?php endif; ?>
				<ul class="blt-doc-tree blt-doc-tree-extra">
					<li><?php blt_documents_tree_link( array( 'folder' => 0 ), __( 'Not in a folder', 'blt-documents' ), $loose_count, ! $trash && ! $folder_id ); ?></li>
					<li><?php blt_documents_tree_link( array( 'view' => 'trash' ), __( 'Trash', 'blt-documents' ), count( $trashed ), $trash ); ?></li>
				</ul>
			</div>
		</nav>

		<div class="blt-doc-main">
			<?php
			if ( $trash ) {
				require BLT_DOCUMENTS_DIR . 'admin/views/trash.php';
			} elseif ( ! $tree && ! $files && ! $folder ) {
				?>
				<div class="blt-card">
					<div class="blt-card-body">
						<div class="blt-empty">
							<span class="blt-empty-title"><?php esc_html_e( 'Start with a folder', 'blt-documents' ); ?></span>
							<span><?php esc_html_e( 'Folders keep documents together and decide who can open them, for example “Bylaws” or “Meeting minutes”.', 'blt-documents' ); ?></span>
							<a class="button button-primary" href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'action' => 'add-folder' ) ) ); ?>"><?php esc_html_e( 'Create your first folder', 'blt-documents' ); ?></a>
						</div>
					</div>
				</div>
				<?php
			} else {
				require BLT_DOCUMENTS_DIR . 'admin/views/folder.php';
			}
			?>
		</div>
	</div>
</div>
