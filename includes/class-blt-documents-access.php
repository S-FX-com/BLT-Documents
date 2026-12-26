<?php
/**
 * Permission locks: who may see a document, and who may see its history.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the effective access level of a document or folder and decides
 * whether a visitor satisfies it.
 *
 * Resolution order: the file's own level, else the nearest ancestor folder
 * that sets one, else public.
 *
 * This is a security boundary, so everything ambiguous fails CLOSED. When the
 * inherited level cannot be determined — the folder chain points at a folder
 * that no longer exists, or loops back on itself — or when a stored level is
 * not one this class knows, the result is the "roles" level with an empty role
 * list, which only document managers satisfy. The missing part of a chain may
 * well have been the part that carried the lock, so falling back to "public"
 * there would publish a document just because its folder was deleted.
 */
class BLT_Documents_Access {

	const INHERIT   = 'inherit';
	const OPEN      = 'public';
	const LOGGED_IN = 'logged_in';
	const ROLES     = 'roles';

	const HISTORY_DEFAULT    = 'default';
	const HISTORY_RESTRICTED = 'restricted';
	const HISTORY_VIEWERS    = 'viewers';

	/**
	 * Width of the access_roles columns.
	 */
	const ROLES_MAX_LENGTH = 500;

	/**
	 * Access levels and their labels.
	 *
	 * @param bool $with_inherit Whether to include "inherit".
	 * @return array<string,string> Level => label.
	 */
	public static function levels( $with_inherit = true ) {
		$levels = array(
			self::INHERIT   => __( 'Inherit from folder', 'blt-documents' ),
			self::OPEN      => __( 'Public', 'blt-documents' ),
			self::LOGGED_IN => __( 'Logged-in users', 'blt-documents' ),
			self::ROLES     => __( 'Specific roles', 'blt-documents' ),
		);

		if ( ! $with_inherit ) {
			unset( $levels[ self::INHERIT ] );
		}

		return $levels;
	}

	/**
	 * Whether a value is a storable access level.
	 *
	 * @param mixed $value Candidate level.
	 * @return bool
	 */
	public static function is_level( $value ) {
		return in_array( $value, array( self::INHERIT, self::OPEN, self::LOGGED_IN, self::ROLES ), true );
	}

	/**
	 * Normalize a submitted access level.
	 *
	 * Unknown input becomes the column default ("inherit"), or "public" where
	 * inheriting is not an option. The repositories do not rely on this: they
	 * refuse an unknown level instead of storing a default for it.
	 *
	 * @param mixed $value         Raw level.
	 * @param bool  $allow_inherit Whether "inherit" is acceptable.
	 * @return string
	 */
	public static function sanitize_level( $value, $allow_inherit = true ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';

		if ( self::is_level( $value ) && ( $allow_inherit || self::INHERIT !== $value ) ) {
			return $value;
		}

		return $allow_inherit ? self::INHERIT : self::OPEN;
	}

	/**
	 * Normalize a history_access value.
	 *
	 * @param mixed $value Raw value.
	 * @return string 'default'|'restricted'|'viewers'.
	 */
	public static function sanitize_history( $value ) {
		return in_array( $value, array( self::HISTORY_RESTRICTED, self::HISTORY_VIEWERS ), true ) ? $value : self::HISTORY_DEFAULT;
	}

	/**
	 * Reduce a role list to a CSV of role slugs that exist on this site.
	 *
	 * @param mixed $value Array of slugs, or a CSV string.
	 * @return string
	 */
	public static function sanitize_roles( $value ) {
		$csv = '';

		if ( is_array( $value ) ) {
			$value = implode( ',', array_filter( $value, 'is_scalar' ) );
		}

		foreach ( self::roles_array( $value ) as $role ) {
			if ( ! wp_roles()->is_role( $role ) ) {
				continue;
			}

			$next = '' === $csv ? $role : $csv . ',' . $role;

			// Never let the column cut a slug in half: it could become another role.
			if ( strlen( $next ) > self::ROLES_MAX_LENGTH ) {
				break;
			}

			$csv = $next;
		}

		return $csv;
	}

	/**
	 * Split a stored CSV into role slugs.
	 *
	 * @param mixed $csv Stored value.
	 * @return array<int,string>
	 */
	public static function roles_array( $csv ) {
		if ( ! is_scalar( $csv ) ) {
			return array();
		}

		$roles = array_map( 'trim', explode( ',', (string) $csv ) );

		return array_values( array_unique( array_filter( $roles, 'strlen' ) ) );
	}

	/**
	 * Effective access of a file. Pure when $folders_by_id is supplied.
	 *
	 * @param object                 $file          File row.
	 * @param array<int,object>|null $folders_by_id Folder map (default: Folders::map()).
	 * @return array{level:string,roles:array<int,string>,source:string,source_id:int}
	 */
	public static function effective( $file, $folders_by_id = null ) {
		$own = self::own_level( $file );

		if ( self::INHERIT !== $own ) {
			return self::shape( $own, $file, 'file', isset( $file->id ) ? (int) $file->id : 0 );
		}

		return self::effective_for_folder( isset( $file->folder_id ) ? (int) $file->folder_id : 0, $folders_by_id );
	}

	/**
	 * Effective access of a folder. Pure when $folders_by_id is supplied.
	 *
	 * Always terminates: a folder seen twice ends the walk. See the class
	 * docblock for why a broken or looping chain resolves to managers only.
	 *
	 * @param int                    $folder_id     Folder id (0 = top level, i.e. no folder).
	 * @param array<int,object>|null $folders_by_id Folder map (default: Folders::map()).
	 * @return array{level:string,roles:array<int,string>,source:string,source_id:int}
	 */
	public static function effective_for_folder( $folder_id, $folders_by_id = null ) {
		$folder_id = (int) $folder_id;
		$seen      = array();

		if ( null === $folders_by_id ) {
			$folders_by_id = $folder_id ? BLT_Documents_Folders::map() : array();
		}

		while ( 0 !== $folder_id ) {
			if ( isset( $seen[ $folder_id ] ) || ! isset( $folders_by_id[ $folder_id ] ) ) {
				return self::shape( self::ROLES, null, 'folder', $folder_id );
			}

			$seen[ $folder_id ] = true;
			$folder             = $folders_by_id[ $folder_id ];
			$level              = self::own_level( $folder );

			if ( self::INHERIT !== $level ) {
				return self::shape( $level, $folder, 'folder', $folder_id );
			}

			$folder_id = (int) $folder->parent_id;
		}

		return self::shape( self::OPEN, null, 'default', 0 );
	}

	/**
	 * Decide whether a visitor satisfies an effective access level. Pure.
	 *
	 * @param array<string,mixed> $effective Result of effective().
	 * @param array<string,mixed> $ctx       logged_in (bool), roles (string[]), can_manage (bool).
	 * @return bool
	 */
	public static function decide( array $effective, array $ctx ) {
		if ( ! empty( $ctx['can_manage'] ) ) {
			return true;
		}

		$level     = isset( $effective['level'] ) ? $effective['level'] : '';
		$logged_in = ! empty( $ctx['logged_in'] );

		if ( self::OPEN === $level ) {
			return true;
		}

		if ( self::LOGGED_IN === $level ) {
			return $logged_in;
		}

		if ( self::ROLES === $level && $logged_in ) {
			$allowed = isset( $effective['roles'] ) ? (array) $effective['roles'] : array();
			$held    = isset( $ctx['roles'] ) ? (array) $ctx['roles'] : array();

			return array() !== array_intersect( $allowed, $held );
		}

		return false;
	}

	/**
	 * Whether a user may open a document (its current version).
	 *
	 * @param object|null $file    File row.
	 * @param int|null    $user_id User id (null = current user, 0 = logged out).
	 * @return bool
	 */
	public static function user_can_view( $file, $user_id = null ) {
		return self::can_view( $file, self::context( $user_id ), null );
	}

	/**
	 * Whether a user may open versions of a document other than the current one.
	 *
	 * @param object|null $file    File row.
	 * @param int|null    $user_id User id (null = current user, 0 = logged out).
	 * @return bool
	 */
	public static function user_can_view_history( $file, $user_id = null ) {
		$ctx = self::context( $user_id );

		if ( ! self::can_view( $file, $ctx, null ) ) {
			return false;
		}

		return self::HISTORY_VIEWERS === self::history_mode( $file ) || $ctx['can_history'];
	}

	/**
	 * Effective history mode of a file. Anything unrecognized is restricted.
	 *
	 * @param object $file File row.
	 * @return string 'restricted'|'viewers'
	 */
	public static function history_mode( $file ) {
		$mode = isset( $file->history_access ) ? $file->history_access : self::HISTORY_DEFAULT;

		if ( self::HISTORY_DEFAULT === $mode ) {
			$mode = BLT_Documents_Settings::get( 'history_access_default' );
		}

		return self::HISTORY_VIEWERS === $mode ? self::HISTORY_VIEWERS : self::HISTORY_RESTRICTED;
	}

	/**
	 * Keep only the rows a user may view.
	 *
	 * @param array<int,object> $rows    File rows.
	 * @param int|null          $user_id User id (null = current user, 0 = logged out).
	 * @return array<int,object> Re-indexed rows.
	 */
	public static function filter_viewable( array $rows, $user_id = null ) {
		if ( empty( $rows ) ) {
			return array();
		}

		$ctx     = self::context( $user_id );
		$folders = BLT_Documents_Folders::map();
		$out     = array();

		foreach ( $rows as $row ) {
			if ( self::can_view( $row, $ctx, $folders ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * Human label for an effective access level.
	 *
	 * @param array<string,mixed> $effective Result of effective().
	 * @return string Unescaped label, e.g. "Roles: Board Member".
	 */
	public static function describe( array $effective ) {
		$level = isset( $effective['level'] ) ? $effective['level'] : '';

		if ( self::ROLES !== $level ) {
			$levels = self::levels();
			return isset( $levels[ $level ] ) ? $levels[ $level ] : __( 'Document managers only', 'blt-documents' );
		}

		if ( empty( $effective['roles'] ) ) {
			return __( 'Document managers only', 'blt-documents' );
		}

		$known  = wp_roles()->get_names();
		$labels = array();

		foreach ( $effective['roles'] as $role ) {
			$labels[] = isset( $known[ $role ] ) ? translate_user_role( $known[ $role ] ) : $role;
		}

		return sprintf(
			/* translators: %s: comma-separated list of role names. */
			__( 'Roles: %s', 'blt-documents' ),
			implode( ', ', $labels )
		);
	}

	/**
	 * Status gate + access decision for an already-built context.
	 *
	 * @param object|null            $file    File row.
	 * @param array<string,mixed>    $ctx     Result of context().
	 * @param array<int,object>|null $folders Folder map, or null to load it.
	 * @return bool
	 */
	private static function can_view( $file, array $ctx, $folders ) {
		if ( ! is_object( $file ) || ! isset( $file->status ) ) {
			return false;
		}

		if ( 'draft' === $file->status ) {
			return $ctx['can_manage'];
		}

		return 'published' === $file->status && self::decide( self::effective( $file, $folders ), $ctx );
	}

	/**
	 * Describe a user for decide().
	 *
	 * @param int|null $user_id User id (null = current user, 0 = logged out).
	 * @return array{logged_in:bool,roles:array<int,string>,can_manage:bool,can_history:bool}
	 */
	private static function context( $user_id ) {
		$user = null === $user_id ? wp_get_current_user() : get_userdata( (int) $user_id );

		if ( ! $user || ! $user->ID ) {
			return array(
				'logged_in'   => false,
				'roles'       => array(),
				'can_manage'  => false,
				'can_history' => false,
			);
		}

		$can_manage = user_can( $user, BLT_Documents_Roles::CAP_MANAGE );

		// On a network one login covers every site. "Logged-in users" means the
		// accounts of this site, not of the whole network.
		$member = ! is_multisite() || $can_manage || is_user_member_of_blog( $user->ID, get_current_blog_id() );

		return array(
			'logged_in'   => $member,
			'roles'       => array_values( (array) $user->roles ),
			'can_manage'  => $can_manage,
			'can_history' => user_can( $user, BLT_Documents_Roles::CAP_HISTORY ),
		);
	}

	/**
	 * The level stored on a row itself.
	 *
	 * A row without the column predates schema 1.1.0, when locks did not exist,
	 * so it inherits. A value that is present but unknown is treated as a lock
	 * nobody but a manager can open.
	 *
	 * @param object $row File or folder row.
	 * @return string
	 */
	private static function own_level( $row ) {
		if ( ! isset( $row->access ) ) {
			return self::INHERIT;
		}

		return self::is_level( $row->access ) ? $row->access : self::ROLES;
	}

	/**
	 * Build the effective-access array.
	 *
	 * @param string      $level     Resolved level.
	 * @param object|null $row       Row the level came from (null = no role list).
	 * @param string      $source    'file'|'folder'|'default'.
	 * @param int         $source_id Id of the source row.
	 * @return array{level:string,roles:array<int,string>,source:string,source_id:int}
	 */
	private static function shape( $level, $row, $source, $source_id ) {
		// An unknown stored level never honours a role list stored next to it.
		$use_roles = null !== $row && isset( $row->access, $row->access_roles ) && self::ROLES === $row->access;

		return array(
			'level'     => $level,
			'roles'     => $use_roles ? self::roles_array( $row->access_roles ) : array(),
			'source'    => $source,
			'source_id' => $source_id,
		);
	}
}
