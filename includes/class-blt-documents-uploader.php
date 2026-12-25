<?php
/**
 * Upload / versioning service.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns an uploaded file into a new immutable version: validates it, pushes
 * the bytes to R2 through the Worker, records the version, and repoints the
 * file's current_version_id. Prior versions are never overwritten or removed.
 */
class BLT_Documents_Uploader {

	/**
	 * Default allowed extension => mime map for governance documents.
	 *
	 * @return array<string,string>
	 */
	public static function allowed_mimes() {
		$mimes = array(
			'pdf'  => 'application/pdf',
			'doc'  => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'  => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'  => 'application/vnd.ms-powerpoint',
			'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'txt'  => 'text/plain',
			'rtf'  => 'application/rtf',
			'csv'  => 'text/csv',
			'odt'  => 'application/vnd.oasis.opendocument.text',
			'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
		);

		/**
		 * Filter the allowed document extensions/mime types.
		 *
		 * @param array<string,string> $mimes Extension => mime map.
		 */
		return apply_filters( 'blt_documents_allowed_mimes', $mimes );
	}

	/**
	 * Validate a $_FILES upload entry.
	 *
	 * @param array<string,mixed> $upload A single $_FILES[...] entry.
	 * @return array{ext:string,mime:string}|WP_Error
	 */
	public static function validate( $upload ) {
		if ( ! is_array( $upload ) || ! isset( $upload['tmp_name'], $upload['name'], $upload['error'] ) ) {
			return new WP_Error( 'blt_documents_no_file', __( 'No file was uploaded.', 'blt-documents' ) );
		}

		if ( UPLOAD_ERR_OK !== (int) $upload['error'] ) {
			return new WP_Error( 'blt_documents_upload_error', __( 'The file failed to upload. Please try again.', 'blt-documents' ) );
		}

		if ( ! is_uploaded_file( $upload['tmp_name'] ) ) {
			return new WP_Error( 'blt_documents_not_uploaded', __( 'Invalid upload source.', 'blt-documents' ) );
		}

		$max_bytes = absint( BLT_Documents_Settings::get( 'max_upload_mb', 50 ) ) * 1024 * 1024;

		if ( $max_bytes > 0 && (int) $upload['size'] > $max_bytes ) {
			return new WP_Error(
				'blt_documents_too_large',
				sprintf(
					/* translators: %d: maximum size in megabytes. */
					__( 'File exceeds the maximum upload size of %d MB.', 'blt-documents' ),
					absint( BLT_Documents_Settings::get( 'max_upload_mb', 50 ) )
				)
			);
		}

		return self::check_file( $upload['tmp_name'], $upload['name'] );
	}

	/**
	 * Decide the extension and content type of a local file, from its name and
	 * its bytes. The one check behind both HTTP uploads and imports.
	 *
	 * @param string $path Absolute local path.
	 * @param string $name Original filename.
	 * @return array{ext:string,mime:string}|WP_Error
	 */
	public static function check_file( $path, $name ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'blt_documents_unreadable', __( 'Source file is not readable.', 'blt-documents' ) );
		}

		// An empty document has nothing to publish, and R2 takes no empty body.
		if ( (int) filesize( $path ) < 1 ) {
			return new WP_Error( 'blt_documents_empty_file', __( 'The file is empty.', 'blt-documents' ) );
		}

		$allowed = self::allowed_mimes();
		$check   = wp_check_filetype_and_ext( $path, $name, $allowed );
		$found   = '';

		// WordPress says only that name and content disagree, not what the content is.
		if ( ( empty( $check['ext'] ) || empty( $check['type'] ) ) && function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$found = $finfo ? (string) finfo_file( $finfo, $path ) : '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- First bytes of a local file.
		$head = (string) file_get_contents( $path, false, null, 0, 1024 );

		return self::resolve_type( $name, (array) $check, $found, $head, $allowed );
	}

	/**
	 * The type decision itself. Pure.
	 *
	 * WordPress reports a file whose bytes do not match its extension as having
	 * no type. That happens to genuine documents too (an old .doc read as
	 * "CDFV2", a .csv read as plain text), so a mismatch alone falls back to the
	 * extension. It is refused when the bytes are plainly something else: a web
	 * page, a program or a script under a document's name, or a .pdf that does
	 * not carry the PDF signature.
	 *
	 * @param string               $name    Original filename.
	 * @param array<string,mixed>  $check   Result of wp_check_filetype_and_ext().
	 * @param string               $found   Content type read from the bytes ('' = unknown,
	 *                                      or WordPress accepted the file).
	 * @param string               $head    First bytes of the file (1024 is enough).
	 * @param array<string,string> $allowed Extension => mime map.
	 * @return array{ext:string,mime:string}|WP_Error
	 */
	public static function resolve_type( $name, array $check, $found, $head, array $allowed ) {
		// WordPress hands the extension back as typed ("PDF"); the map is lowercase.
		$ext = strtolower( ! empty( $check['ext'] ) ? (string) $check['ext'] : (string) pathinfo( (string) $name, PATHINFO_EXTENSION ) );

		if ( '' === $ext || ! isset( $allowed[ $ext ] ) ) {
			return new WP_Error(
				'blt_documents_bad_type',
				sprintf(
					/* translators: %s: comma-separated list of allowed extensions. */
					__( 'Unsupported file type. Allowed: %s.', 'blt-documents' ),
					implode( ', ', array_keys( $allowed ) )
				)
			);
		}

		$found   = strtolower( trim( (string) $found ) );
		$is_text = 0 === strpos( (string) $allowed[ $ext ], 'text/' );
		$foreign = '' !== $found && ! $is_text && in_array( $found, self::foreign_types(), true );

		// Acrobat's own rule: the signature may follow up to 1024 bytes of leading junk.
		if ( $foreign || ( 'pdf' === $ext && false === strpos( substr( (string) $head, 0, 1024 ), '%PDF-' ) ) ) {
			return new WP_Error(
				'blt_documents_content_mismatch',
				sprintf(
					/* translators: %s: file extension, e.g. pdf. */
					__( 'The contents of this file are not a .%s document. Check that you chose the right file.', 'blt-documents' ),
					$ext
				)
			);
		}

		return array(
			'ext'  => $ext,
			'mime' => ! empty( $check['type'] ) ? (string) $check['type'] : (string) $allowed[ $ext ],
		);
	}

	/**
	 * Detected content types that are never a document, whatever the file is
	 * called: web pages, programs and scripts.
	 *
	 * @return array<int,string>
	 */
	private static function foreign_types() {
		return array(
			'text/html',
			'application/xhtml+xml',
			'application/x-dosexec',
			'application/x-msdownload',
			'application/vnd.microsoft.portable-executable',
			'application/x-executable',
			'application/x-pie-executable',
			'application/x-sharedlib',
			'application/x-elf',
			'application/x-mach-binary',
			'text/x-php',
			'application/x-php',
			'application/x-httpd-php',
			'text/x-shellscript',
			'application/x-shellscript',
			'application/x-sh',
			'text/javascript',
			'application/javascript',
			'application/x-javascript',
			'text/x-python',
			'text/x-script.python',
			'text/x-perl',
			'text/x-ruby',
			'text/x-msdos-batch',
		);
	}

	/**
	 * Store a new version for an existing file from an HTTP upload.
	 *
	 * @param int                 $file_id File id.
	 * @param array<string,mixed> $upload  A single $_FILES[...] entry.
	 * @param string              $notes   Optional changelog note.
	 * @return int|WP_Error New version id, or error.
	 */
	public static function store_version( $file_id, $upload, $notes = '' ) {
		$file = BLT_Documents_Files::get( $file_id );

		if ( ! $file ) {
			return new WP_Error( 'blt_documents_no_file_record', __( 'Document not found.', 'blt-documents' ) );
		}

		if ( ! BLT_Documents_Settings::is_configured() ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'Connect the Cloudflare Worker in Settings before uploading.', 'blt-documents' ) );
		}

		$valid = self::validate( $upload );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return self::persist( $file, $upload['tmp_name'], $upload['name'], $valid['mime'], $valid['ext'], $notes );
	}

	/**
	 * Store a new version from a trusted local file path (migration / WP-CLI).
	 *
	 * Unlike store_version(), this does not require an HTTP upload; the caller
	 * is responsible for providing a legitimate local path.
	 *
	 * @param int    $file_id       File id.
	 * @param string $path          Absolute local path to the source file.
	 * @param string $original_name Original filename to record.
	 * @param string $notes         Optional note.
	 * @return int|WP_Error New version id, or error.
	 */
	public static function store_version_from_path( $file_id, $path, $original_name, $notes = '' ) {
		$file = BLT_Documents_Files::get( $file_id );

		if ( ! $file ) {
			return new WP_Error( 'blt_documents_no_file_record', __( 'Document not found.', 'blt-documents' ) );
		}

		if ( ! BLT_Documents_Settings::is_configured() ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'Connect the Cloudflare Worker in Settings before importing.', 'blt-documents' ) );
		}

		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'blt_documents_unreadable', __( 'Source file is not readable.', 'blt-documents' ) );
		}

		$valid = self::check_file( $path, $original_name );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return self::persist( $file, $path, $original_name, $valid['mime'], $valid['ext'], $notes );
	}

	/**
	 * Shared version-persistence core: build key, push to R2, record version,
	 * repoint current version.
	 *
	 * @param object $file          File row.
	 * @param string $path          Local source path.
	 * @param string $original_name Original filename.
	 * @param string $mime          Content type.
	 * @param string $ext           Extension (no dot).
	 * @param string $notes         Optional note.
	 * @return int|WP_Error
	 */
	private static function persist( $file, $path, $original_name, $mime, $ext, $notes ) {
		$folder      = $file->folder_id ? BLT_Documents_Folders::get( $file->folder_id ) : null;
		$folder_slug = $folder ? $folder->slug : 'root';
		$file_slug   = BLT_Documents_Files::file_slug( $file );
		$version_no  = BLT_Documents_Versions::next_version_number( $file->id );
		$sha256      = hash_file( 'sha256', $path );
		$size        = (int) filesize( $path );

		if ( ! $sha256 ) {
			return new WP_Error( 'blt_documents_read_failed', __( 'Could not read the upload file.', 'blt-documents' ) );
		}

		$key = BLT_Documents_Worker_Client::object_key( $folder_slug, $file_slug, $version_no, $ext, $sha256 );

		$put = BLT_Documents_Worker_Client::put_object( $key, $path, $mime, $sha256 );

		if ( is_wp_error( $put ) ) {
			return $put;
		}

		// The number above was read before the transfer. If an overlapping upload
		// of this document took it meanwhile, the next free one is used. The key
		// keeps the number it was stored under: it is saved per version and never
		// recomputed, so the two do not have to agree.
		$version_id = BLT_Documents_Versions::create_numbered(
			array(
				'file_id'           => $file->id,
				'version_number'    => $version_no,
				'r2_key'            => $key,
				'original_filename' => $original_name,
				'mime_type'         => $mime,
				'file_size'         => $size,
				'sha256'            => $sha256,
				'uploaded_by'       => get_current_user_id(),
				'notes'             => $notes,
			)
		);

		if ( ! $version_id ) {
			return new WP_Error( 'blt_documents_version_failed', __( 'The file was stored but the version record could not be saved.', 'blt-documents' ) );
		}

		if ( ! BLT_Documents_Files::set_current_version( $file->id, $version_id ) ) {
			return new WP_Error( 'blt_documents_current_failed', __( 'The new version was saved but could not be made the current one.', 'blt-documents' ) );
		}

		return $version_id;
	}
}
