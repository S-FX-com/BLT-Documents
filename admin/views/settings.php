<?php
/**
 * Settings screen: storage connection, sharing, uploads, document types.
 *
 * @package Blt_Documents
 *
 * @var array<string,mixed> $settings   Stored settings (raw; secret is encrypted).
 * @var bool                $has_secret Whether a Worker secret is stored.
 * @var bool                $strong     Whether a strong AEAD backend is available.
 * @var bool                $configured Whether the Worker connection is complete.
 * @var string              $base_conflict What the share-link word collides with ('' = nothing).
 * @var string              $update_url Nonced manual "Check for Updates" URL ('' if unavailable).
 * @var int                 $last_check Unix timestamp of the last update check (0 if never).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$blt_documents_types = is_array( $settings['file_types'] ) ? implode( "\n", $settings['file_types'] ) : '';

// Shown as an example; the script updates it while the base is edited.
$blt_documents_example = BLT_Documents_Links::url( (object) array( 'slug' => 'bylaws' ) );
$blt_documents_pretty  = '' !== (string) get_option( 'permalink_structure' );
?>
<div class="wrap blt-ui blt-documents-wrap blt-documents-settings">
	<?php blt_documents_page_header( __( 'Settings', 'blt-documents' ), __( 'BLT Documents', 'blt-documents' ) ); ?>

	<?php if ( ! $strong ) : ?>
		<div class="notice notice-warning inline">
			<p><?php esc_html_e( 'No strong encryption backend (libsodium or OpenSSL AES-GCM) was found on this server. The Worker secret will be stored with weak obfuscation only. Ask your host to enable the sodium or openssl PHP extension.', 'blt-documents' ); ?></p>
		</div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( BLT_Documents_Admin::url( array( 'page' => BLT_Documents_Admin::SETTINGS_SLUG ) ) ); ?>">
		<?php wp_nonce_field( 'blt_save_settings', 'blt_settings_nonce' ); ?>

		<div class="blt-card">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Private storage (Cloudflare)', 'blt-documents' ); ?></h2>
				<div class="blt-card-header-badges">
					<?php if ( $configured ) : ?>
						<span class="blt-badge blt-badge-on"><?php esc_html_e( 'Set up', 'blt-documents' ); ?></span>
					<?php else : ?>
						<span class="blt-badge blt-badge-off"><?php esc_html_e( 'Not set up', 'blt-documents' ); ?></span>
					<?php endif; ?>
				</div>
				<p><?php esc_html_e( 'Where the files are kept. Send the Site ID below to whoever runs your Cloudflare account; they send back a Worker URL and a Worker Secret for this site.', 'blt-documents' ); ?></p>
			</div>
			<div class="blt-card-body">
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-site-id"><?php esc_html_e( 'Site ID', 'blt-documents' ); ?></label></div>
					<div>
						<?php if ( '' !== (string) $settings['site_id'] ) : ?>
							<?php blt_documents_copy_field( 'blt-site-id', $settings['site_id'], __( 'Site ID', 'blt-documents' ) ); ?>
						<?php else : ?>
							<input type="text" id="blt-site-id" class="regular-text" readonly value="" placeholder="<?php esc_attr_e( 'Created when you save these settings', 'blt-documents' ); ?>" />
						<?php endif; ?>
						<p class="blt-field-desc"><?php esc_html_e( 'The Cloudflare operator needs it to issue this site’s own Worker Secret. It never changes, and it is not secret.', 'blt-documents' ); ?></p>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-worker-url"><?php esc_html_e( 'Worker URL', 'blt-documents' ); ?></label></div>
					<div>
						<input type="url" id="blt-worker-url" class="regular-text code" name="blt_settings[worker_url]" value="<?php echo esc_attr( $settings['worker_url'] ); ?>" placeholder="https://docs.example.com" />
						<p class="blt-field-desc"><?php esc_html_e( 'The address the Cloudflare operator gave you, without anything after the domain.', 'blt-documents' ); ?></p>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-worker-secret"><?php esc_html_e( 'Worker Secret', 'blt-documents' ); ?></label></div>
					<div>
						<input type="password" id="blt-worker-secret" class="regular-text code" name="blt_settings[worker_secret]" autocomplete="new-password" value="" placeholder="<?php echo $has_secret ? esc_attr__( 'Saved. Leave empty to keep it.', 'blt-documents' ) : ''; ?>" />
						<p class="blt-field-desc">
							<?php
							printf(
								/* translators: %s: command to run. */
								esc_html__( 'Paste this site’s own secret: the one issued for the Site ID above. It works for this site only, so do not reuse another site’s. The Cloudflare operator creates it by running %s in the Worker project.', 'blt-documents' ),
								'<code>npm run site-secret -- ' . esc_html( '' !== (string) $settings['site_id'] ? $settings['site_id'] : '<site-id>' ) . '</code>'
							);
							?>
						</p>
						<p class="blt-field-desc"><?php esc_html_e( 'Only a Worker that serves this one site and no other uses its master secret here directly. The secret is stored encrypted and never shown again.', 'blt-documents' ); ?></p>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'Connection', 'blt-documents' ); ?></div>
					<div>
						<div class="blt-doc-test">
							<button type="button" class="button" id="blt-test-connection"><?php esc_html_e( 'Test Connection', 'blt-documents' ); ?></button>
							<span id="blt-test-result" class="blt-doc-test-result" role="status" aria-live="polite"></span>
						</div>
						<p class="blt-field-desc"><?php esc_html_e( 'Tests the saved values, so save first if you changed something.', 'blt-documents' ); ?></p>
					</div>
				</div>
			</div>
		</div>

		<div class="blt-card">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Sharing', 'blt-documents' ); ?></h2>
			</div>
			<div class="blt-card-body">
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-link-base"><?php esc_html_e( 'Share links start with', 'blt-documents' ); ?></label></div>
					<div>
						<input type="text" id="blt-link-base" class="regular-text" name="blt_settings[link_base]" maxlength="64" value="<?php echo esc_attr( BLT_Documents_Links::base() ); ?>" data-saved="<?php echo esc_attr( BLT_Documents_Links::base() ); ?>" aria-describedby="blt-link-base-desc" />
						<p class="blt-field-desc">
							<?php esc_html_e( 'Example:', 'blt-documents' ); ?>
							<code id="blt-link-example"><?php echo esc_html( $blt_documents_example ); ?></code>
						</p>
						<div id="blt-link-base-desc">
							<p class="blt-field-desc"><?php esc_html_e( 'Changing this breaks every share link you have already handed out. Pick a word none of your pages uses in its address: if a page is called the same, the pages underneath it can no longer be opened.', 'blt-documents' ); ?></p>
							<?php if ( ! $blt_documents_pretty ) : ?>
								<p class="blt-field-desc"><?php esc_html_e( 'This word is not used while your site’s permalinks are set to “Plain”.', 'blt-documents' ); ?></p>
							<?php endif; ?>
						</div>
						<?php if ( '' !== $base_conflict ) : ?>
							<p class="blt-doc-slug-warning"><?php echo esc_html( $base_conflict ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'PDFs', 'blt-documents' ); ?></div>
					<div>
						<label class="blt-toggle">
							<input type="checkbox" name="blt_settings[pdf_inline]" value="1" <?php checked( ! empty( $settings['pdf_inline'] ) ); ?> />
							<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
							<span class="blt-toggle-text">
								<span class="blt-toggle-label"><?php esc_html_e( 'Open PDFs in the browser instead of downloading', 'blt-documents' ); ?></span>
								<span class="blt-toggle-desc"><?php esc_html_e( 'Other file types are always downloaded.', 'blt-documents' ); ?></span>
							</span>
						</label>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'Who can see previous versions', 'blt-documents' ); ?></div>
					<fieldset class="blt-doc-choices">
						<legend class="screen-reader-text"><?php esc_html_e( 'Who can see previous versions', 'blt-documents' ); ?></legend>
						<?php
						blt_documents_choice( 'blt_settings[history_access_default]', BLT_Documents_Access::HISTORY_RESTRICTED, __( 'Only people with permission to see history', 'blt-documents' ), esc_html__( 'Administrators and Board Members, unless your site changed this.', 'blt-documents' ), $settings['history_access_default'] );
						blt_documents_choice( 'blt_settings[history_access_default]', BLT_Documents_Access::HISTORY_VIEWERS, __( 'Anyone who can open the document', 'blt-documents' ), esc_html__( 'If a document is public, its earlier versions are public too.', 'blt-documents' ), $settings['history_access_default'] );
						?>
						<p class="blt-field-desc"><?php esc_html_e( 'Each document can have its own setting instead.', 'blt-documents' ); ?></p>
					</fieldset>
				</div>
			</div>
		</div>

		<div class="blt-card">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Uploads', 'blt-documents' ); ?></h2>
			</div>
			<div class="blt-card-body">
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-max-upload"><?php esc_html_e( 'Largest file (MB)', 'blt-documents' ); ?></label></div>
					<div>
						<input type="number" id="blt-max-upload" min="1" max="500" name="blt_settings[max_upload_mb]" value="<?php echo esc_attr( absint( $settings['max_upload_mb'] ) ); ?>" class="small-text" aria-describedby="blt-max-upload-desc" />
						<div id="blt-max-upload-desc">
							<?php if ( PHP_INT_MAX !== BLT_Documents_Admin::server_limit() ) : ?>
								<p class="blt-field-desc">
									<?php
									printf(
										/* translators: %s: size, e.g. "64 MB". */
										esc_html__( 'Your web server currently accepts files up to %s; ask your host if you need more.', 'blt-documents' ),
										esc_html( size_format( BLT_Documents_Admin::server_limit() ) )
									);
									?>
								</p>
							<?php endif; ?>
							<p class="blt-field-desc"><?php esc_html_e( 'Cloudflare has its own limit, set by the plan of the Cloudflare account: 100 MB on Free and Pro, 200 MB on Business, 500 MB on Enterprise. A larger upload is refused with “HTTP 413”, whatever you enter here.', 'blt-documents' ); ?></p>
						</div>
					</div>
				</div>
				<div class="blt-field">
					<div class="blt-field-label"><label for="blt-file-types"><?php esc_html_e( 'Document types', 'blt-documents' ); ?></label></div>
					<div>
						<textarea id="blt-file-types" name="blt_settings[file_types]" rows="6" class="regular-text"><?php echo esc_textarea( $blt_documents_types ); ?></textarea>
						<p class="blt-field-desc"><?php esc_html_e( 'One per line. These are the choices under “Type” when you add a document.', 'blt-documents' ); ?></p>
					</div>
				</div>
			</div>
		</div>

		<div class="blt-card">
			<div class="blt-card-header">
				<h2><?php esc_html_e( 'Advanced', 'blt-documents' ); ?></h2>
			</div>
			<div class="blt-card-body">
				<?php if ( '' !== $update_url ) : ?>
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Plugin updates', 'blt-documents' ); ?></div>
						<div>
							<a class="button" href="<?php echo esc_url( $update_url ); ?>"><?php esc_html_e( 'Check for Updates', 'blt-documents' ); ?></a>
							<?php if ( $last_check ) : ?>
								<p class="blt-field-desc">
									<?php
									printf(
										/* translators: %s: date and time of the last update check. */
										esc_html__( 'Last checked %s', 'blt-documents' ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_check ) )
									);
									?>
								</p>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>
				<div class="blt-field">
					<div class="blt-field-label"><?php esc_html_e( 'On uninstall', 'blt-documents' ); ?></div>
					<div>
						<label class="blt-toggle">
							<input type="checkbox" name="blt_settings[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?> />
							<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
							<span class="blt-toggle-text">
								<span class="blt-toggle-label"><?php esc_html_e( 'Delete all plugin data when the plugin is deleted', 'blt-documents' ); ?></span>
								<span class="blt-toggle-desc"><?php esc_html_e( 'Folders, documents, version records and settings. The stored files themselves are never deleted by the plugin; your Cloudflare operator can remove them.', 'blt-documents' ); ?></span>
							</span>
						</label>
					</div>
				</div>
			</div>
		</div>

		<div class="blt-settings-footer">
			<button type="submit" name="blt_settings_submit" value="1" class="button button-primary blt-save-button"><?php esc_html_e( 'Save Settings', 'blt-documents' ); ?></button>
		</div>
	</form>
</div>
