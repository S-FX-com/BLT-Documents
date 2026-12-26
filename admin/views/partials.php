<?php
/**
 * Shared admin view helpers.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'blt_documents_page_header' ) ) {
	/**
	 * Render the page header: brand mark, title and an optional back link.
	 *
	 * The empty rule marks where WordPress places admin notices.
	 *
	 * @param string $title    Page title.
	 * @param string $sub      Subtitle ('' for none).
	 * @param string $back_url Back link ('' for none).
	 * @return void
	 */
	function blt_documents_page_header( $title, $sub = '', $back_url = '' ) {
		?>
		<div class="blt-admin-page-header">
			<h1>
				<?php
				echo BLT_Family_Brand::inline_mark( BLT_DOCUMENTS_DIR ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG markup, KSES-filtered in inline_mark().
				echo esc_html( $title );
				?>
				<?php if ( '' !== $sub ) : ?>
					<span class="blt-admin-page-header-sub"><?php echo esc_html( $sub ); ?></span>
				<?php endif; ?>
			</h1>
			<?php if ( '' !== $back_url ) : ?>
				<div class="blt-admin-page-actions">
					<a class="button" href="<?php echo esc_url( $back_url ); ?>"><span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Back to documents', 'blt-documents' ); ?></a>
				</div>
			<?php endif; ?>
		</div>
		<hr class="wp-header-end" />
		<?php
	}
}

if ( ! function_exists( 'blt_documents_form_fields' ) ) {
	/**
	 * Render the nonce and the hidden fields every action form needs.
	 *
	 * @param string            $action Action name.
	 * @param array<string,int> $ids    Further hidden fields (name => id).
	 * @return void
	 */
	function blt_documents_form_fields( $action, array $ids = array() ) {
		wp_nonce_field( BLT_Documents_Admin::NONCE_ACTION, BLT_Documents_Admin::NONCE_FIELD, true );
		echo '<input type="hidden" name="blt_documents_action" value="' . esc_attr( $action ) . '" />';

		foreach ( $ids as $name => $id ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . absint( $id ) . '" />';
		}
	}
}

if ( ! function_exists( 'blt_documents_not_configured_callout' ) ) {
	/**
	 * Explain that uploads need the storage connection first.
	 *
	 * @return void
	 */
	function blt_documents_not_configured_callout() {
		?>
		<div class="blt-callout">
			<strong><?php esc_html_e( 'One step before you can add documents', 'blt-documents' ); ?></strong>
			<span><?php esc_html_e( 'This site is not connected to its private document storage yet. It takes two values from whoever runs your Cloudflare account.', 'blt-documents' ); ?></span>
			<span><a href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'page' => BLT_Documents_Admin::SETTINGS_SLUG ) ) ); ?>"><?php esc_html_e( 'Open settings', 'blt-documents' ); ?></a></span>
		</div>
		<?php
	}
}

if ( ! function_exists( 'blt_documents_copy_field' ) ) {
	/**
	 * Render a read-only value with a Copy button.
	 *
	 * @param string $id    Input id.
	 * @param string $value Value.
	 * @param string $label What the value is, for screen readers.
	 * @param bool   $long  Whether to show it over several lines.
	 * @return void
	 */
	function blt_documents_copy_field( $id, $value, $label, $long = false ) {
		?>
		<span class="blt-doc-copyfield">
			<?php if ( $long ) : ?>
				<textarea id="<?php echo esc_attr( $id ); ?>" class="code" rows="2" readonly aria-label="<?php echo esc_attr( $label ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
			<?php else : ?>
				<input type="text" id="<?php echo esc_attr( $id ); ?>" class="code" readonly value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" />
			<?php endif; ?>
			<button type="button" class="button blt-doc-copy" data-copy-from="<?php echo esc_attr( $id ); ?>">
				<?php esc_html_e( 'Copy', 'blt-documents' ); ?><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span>
			</button>
		</span>
		<?php
	}
}

if ( ! function_exists( 'blt_documents_file_type_select' ) ) {
	/**
	 * Render the document type <select> from the configured list.
	 *
	 * A type that has since been removed from the settings stays selectable, so
	 * saving an old document does not silently clear it.
	 *
	 * @param string            $id       Element id.
	 * @param string            $selected Selected label.
	 * @param array<int,string> $types    Available type labels.
	 * @return void
	 */
	function blt_documents_file_type_select( $id, $selected, array $types ) {
		$selected = (string) $selected;

		if ( '' !== $selected && ! in_array( $selected, $types, true ) ) {
			$types[] = $selected;
		}

		echo '<select id="' . esc_attr( $id ) . '" name="file_type">';
		echo '<option value="">' . esc_html__( 'No type', 'blt-documents' ) . '</option>';

		foreach ( $types as $label ) {
			echo '<option value="' . esc_attr( $label ) . '"' . selected( $selected, $label, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}
}

if ( ! function_exists( 'blt_documents_status_select' ) ) {
	/**
	 * Render the published/draft <select>.
	 *
	 * @param string $id       Element id.
	 * @param string $selected Selected status.
	 * @return void
	 */
	function blt_documents_status_select( $id, $selected ) {
		$options = array(
			'published' => __( 'Published – available on the site', 'blt-documents' ),
			'draft'     => __( 'Draft – hidden from visitors', 'blt-documents' ),
		);

		echo '<select id="' . esc_attr( $id ) . '" name="status">';

		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $selected, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}
}

if ( ! function_exists( 'blt_documents_folder_select' ) ) {
	/**
	 * Render an indented folder <select>.
	 *
	 * Each option carries the access its contents would inherit, which the
	 * script shows next to "Same as its folder".
	 *
	 * @param string         $id       Element id.
	 * @param string         $name     Field name.
	 * @param int            $selected Selected folder id.
	 * @param string         $none     Label of the "no folder" option.
	 * @param array<int,int> $exclude  Folder ids to leave out.
	 * @return void
	 */
	function blt_documents_folder_select( $id, $name, $selected, $none, array $exclude = array() ) {
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="blt-doc-folder-select">';
		echo '<option value="0" data-access="' . esc_attr( BLT_Documents_Access::describe( BLT_Documents_Access::effective_for_folder( 0 ) ) ) . '">' . esc_html( $none ) . '</option>';

		foreach ( BLT_Documents_Folders::flat_tree() as $item ) {
			$folder = $item['folder'];

			if ( in_array( (int) $folder->id, $exclude, true ) ) {
				continue;
			}

			printf(
				'<option value="%1$d" data-access="%2$s"%3$s>%4$s%5$s</option>',
				absint( $folder->id ),
				esc_attr( BLT_Documents_Access::describe( BLT_Documents_Access::effective_for_folder( (int) $folder->id ) ) ),
				selected( (int) $selected, (int) $folder->id, false ),
				esc_html( str_repeat( "\xe2\x80\x94 ", $item['depth'] ) ),
				esc_html( $folder->name )
			);
		}

		echo '</select>';
	}
}

if ( ! function_exists( 'blt_documents_access_field' ) ) {
	/**
	 * Render the "Who can open this" choice.
	 *
	 * @param string       $level         Stored level.
	 * @param array|string $roles         Stored roles (CSV or list).
	 * @param string       $inherit_label Label of the inherit option.
	 * @param int          $folder_id     Folder the level is inherited from.
	 * @return void
	 */
	function blt_documents_access_field( $level, $roles, $inherit_label, $folder_id ) {
		$checked = BLT_Documents_Access::roles_array( BLT_Documents_Access::sanitize_roles( $roles ) );
		$options = array(
			BLT_Documents_Access::INHERIT   => array(
				$inherit_label,
				sprintf(
					/* translators: %s: who can open it, e.g. "Public". */
					esc_html__( 'Currently: %s', 'blt-documents' ),
					'<strong class="blt-doc-inherited-access">' . esc_html( BLT_Documents_Access::describe( BLT_Documents_Access::effective_for_folder( (int) $folder_id ) ) ) . '</strong>'
				),
			),
			BLT_Documents_Access::OPEN      => array( __( 'Everyone (public)', 'blt-documents' ), esc_html__( 'Anyone with the link, without logging in.', 'blt-documents' ) ),
			BLT_Documents_Access::LOGGED_IN => array( __( 'Logged-in users', 'blt-documents' ), esc_html__( 'Anyone with an account on this site.', 'blt-documents' ) ),
			BLT_Documents_Access::ROLES     => array( __( 'Specific roles', 'blt-documents' ), esc_html__( 'Only people with a role you tick below.', 'blt-documents' ) ),
		);

		echo '<fieldset class="blt-doc-choices"><legend class="screen-reader-text">' . esc_html__( 'Who can open this', 'blt-documents' ) . '</legend>';

		foreach ( $options as $value => $option ) {
			blt_documents_choice( 'access', $value, $option[0], $option[1], $level );
		}

		echo '<fieldset class="blt-doc-roles"><legend class="screen-reader-text">' . esc_html__( 'Roles that can open this', 'blt-documents' ) . '</legend>';

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$role    = get_role( $slug );
			$manages = $role && $role->has_cap( BLT_Documents_Admin::CAP );

			printf(
				'<label><input type="checkbox" name="access_roles[]" value="%1$s"%2$s%3$s /> %4$s%5$s</label>',
				esc_attr( $slug ),
				checked( $manages || in_array( (string) $slug, $checked, true ), true, false ),
				disabled( $manages, true, false ),
				esc_html( translate_user_role( $name ) ),
				$manages ? ' <span class="blt-text-muted">' . esc_html__( '(always)', 'blt-documents' ) . '</span>' : ''
			);
		}

		echo '<p class="blt-field-desc">' . esc_html__( 'Tick at least one role. People who manage documents can always open everything.', 'blt-documents' ) . '</p>';
		echo '<p class="blt-doc-roles-error" role="alert" hidden>' . esc_html__( 'Tick at least one role, or choose another option above.', 'blt-documents' ) . '</p>';
		echo '</fieldset></fieldset>';
	}
}

if ( ! function_exists( 'blt_documents_choice' ) ) {
	/**
	 * Render one radio option with a line of explanation.
	 *
	 * @param string $name    Field name.
	 * @param string $value   Option value.
	 * @param string $label   Label.
	 * @param string $desc    Explanation; may contain basic markup.
	 * @param string $current Selected value.
	 * @return void
	 */
	function blt_documents_choice( $name, $value, $label, $desc, $current ) {
		?>
		<label class="blt-doc-choice">
			<input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?> />
			<span>
				<span class="blt-toggle-label"><?php echo esc_html( $label ); ?></span>
				<span class="blt-toggle-desc"><?php echo wp_kses_post( $desc ); ?></span>
			</span>
		</label>
		<?php
	}
}

if ( ! function_exists( 'blt_documents_access_text' ) ) {
	/**
	 * Render who can open something: a lock when it is not public, then words.
	 *
	 * @param array<string,mixed> $effective Result of Access::effective().
	 * @return void
	 */
	function blt_documents_access_text( array $effective ) {
		if ( BLT_Documents_Access::OPEN !== $effective['level'] ) {
			echo '<span class="dashicons dashicons-lock blt-doc-lock" aria-hidden="true"></span>';
		}

		echo esc_html( BLT_Documents_Access::describe( $effective ) );
	}
}

if ( ! function_exists( 'blt_documents_folder_tree' ) ) {
	/**
	 * Render the folder tree as nested lists of links.
	 *
	 * @param array<int,array{folder:object,children:array}> $nodes   Tree nodes.
	 * @param array<int,int>                                 $counts  Documents per folder id.
	 * @param int                                            $current Selected folder id.
	 * @return void
	 */
	function blt_documents_folder_tree( array $nodes, array $counts, $current ) {
		echo '<ul class="blt-doc-tree">';

		foreach ( $nodes as $node ) {
			$id        = (int) $node['folder']->id;
			$effective = BLT_Documents_Access::effective_for_folder( $id );

			echo '<li>';
			blt_documents_tree_link(
				array( 'folder' => $id ),
				$node['folder']->name,
				isset( $counts[ $id ] ) ? $counts[ $id ] : 0,
				$id === $current,
				BLT_Documents_Access::OPEN === $effective['level'] ? '' : BLT_Documents_Access::describe( $effective )
			);

			if ( $node['children'] ) {
				blt_documents_folder_tree( $node['children'], $counts, $current );
			}

			echo '</li>';
		}

		echo '</ul>';
	}
}

if ( ! function_exists( 'blt_documents_tree_link' ) ) {
	/**
	 * Render one sidebar entry.
	 *
	 * @param array<string,mixed> $args   Query args of the screen.
	 * @param string              $label  Label.
	 * @param int                 $count  Number of documents.
	 * @param bool                $active Whether it is the current screen.
	 * @param string              $lock   Who can open it, when restricted.
	 * @return void
	 */
	function blt_documents_tree_link( array $args, $label, $count, $active, $lock = '' ) {
		?>
		<a class="blt-doc-tree-link" href="<?php echo esc_url( BLT_Documents_Admin::url( $args ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
			<span class="blt-doc-tree-name"><?php echo esc_html( $label ); ?></span>
			<?php if ( '' !== $lock ) : ?>
				<span class="dashicons dashicons-lock blt-doc-lock" title="<?php echo esc_attr( $lock ); ?>" aria-hidden="true"></span>
				<span class="screen-reader-text"><?php echo esc_html( $lock ); ?></span>
			<?php endif; ?>
			<span class="blt-doc-tree-count" aria-hidden="true"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
			<span class="screen-reader-text">
				<?php
				/* translators: %s: number of documents. */
				echo esc_html( sprintf( _n( '%s document', '%s documents', $count, 'blt-documents' ), number_format_i18n( $count ) ) );
				?>
			</span>
		</a>
		<?php
	}
}

if ( ! function_exists( 'blt_documents_date' ) ) {
	/**
	 * Format a stored site-time date.
	 *
	 * @param string|null $date MySQL date.
	 * @param bool        $time Whether to add the time.
	 * @return string
	 */
	function blt_documents_date( $date, $time = false ) {
		return $date ? mysql2date( get_option( 'date_format' ) . ( $time ? ' ' . get_option( 'time_format' ) : '' ), $date ) : '—';
	}
}

if ( ! function_exists( 'blt_documents_upload_field' ) ) {
	/**
	 * Render the file input with what is accepted.
	 *
	 * @param string $id Element id.
	 * @return void
	 */
	function blt_documents_upload_field( $id ) {
		$extensions = array_keys( BLT_Documents_Uploader::allowed_mimes() );
		?>
		<input type="file" id="<?php echo esc_attr( $id ); ?>" name="document" required accept="<?php echo esc_attr( '.' . implode( ',.', $extensions ) ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>-desc" />
		<p class="blt-field-desc" id="<?php echo esc_attr( $id ); ?>-desc">
			<?php
			printf(
				/* translators: 1: size, e.g. "50 MB", 2: list of file extensions. */
				esc_html__( 'Up to %1$s. Accepted: %2$s.', 'blt-documents' ),
				esc_html( size_format( BLT_Documents_Admin::upload_limit() ) ),
				esc_html( implode( ', ', $extensions ) )
			);
			?>
		</p>
		<?php
	}
}

if ( ! function_exists( 'blt_documents_missing_screen' ) ) {
	/**
	 * Render a short explanation instead of a screen that cannot be shown.
	 *
	 * @param string $title Heading.
	 * @param string $text  Explanation ('' for none).
	 * @param bool   $trash Whether to point to the trash.
	 * @return void
	 */
	function blt_documents_missing_screen( $title, $text = '', $trash = false ) {
		?>
		<div class="wrap blt-ui blt-documents-wrap">
			<?php blt_documents_page_header( __( 'Documents', 'blt-documents' ) ); ?>

			<div class="blt-card">
				<div class="blt-card-body">
					<div class="blt-empty">
						<span class="blt-empty-title"><?php echo esc_html( $title ); ?></span>
						<?php if ( '' !== $text ) : ?>
							<span><?php echo esc_html( $text ); ?></span>
						<?php endif; ?>
						<?php if ( $trash ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( BLT_Documents_Admin::url( array( 'view' => 'trash' ) ) ); ?>"><?php esc_html_e( 'Open the trash', 'blt-documents' ); ?></a>
						<?php else : ?>
							<a class="button button-primary" href="<?php echo esc_url( BLT_Documents_Admin::url() ); ?>"><?php esc_html_e( 'Go to documents', 'blt-documents' ); ?></a>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
