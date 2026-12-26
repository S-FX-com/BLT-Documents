<?php
/**
 * Settings storage & retrieval.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the single blt_documents_settings option, including at-rest
 * encryption of the storage secrets and the configurable file-type list.
 */
class BLT_Documents_Settings {

	/**
	 * Option key in wp_options.
	 */
	const OPTION = 'blt_documents_settings';

	/**
	 * Settings stored encrypted and never sent back to the browser.
	 */
	const SECRETS = array( 'worker_secret', 'r2_secret_access_key' );

	/**
	 * R2 jurisdictions that have an endpoint of their own.
	 */
	const JURISDICTIONS = array( 'eu', 'us', 'fedramp' );

	/**
	 * Default settings values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			// '' = not chosen yet, see storage_mode().
			'storage'                  => '',
			'r2_account_id'            => '',
			'r2_bucket'                => '',
			'r2_access_key_id'         => '',
			'r2_secret_access_key'     => '',
			'r2_jurisdiction'          => '',
			'worker_url'               => '',
			'worker_secret'            => '',
			'site_id'                  => '',
			'max_upload_mb'            => 50,
			'file_types'               => array( 'Bylaws', 'Rules & Regs', 'Minutes', 'Policy', 'Deed' ),
			'link_base'                => 'doc',
			'pdf_inline'               => false,
			'history_access_default'   => 'restricted',
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Seed defaults on activation without clobbering existing values.
	 *
	 * @return void
	 */
	public static function seed_defaults() {
		$existing = get_option( self::OPTION, array() );

		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		update_option( self::OPTION, wp_parse_args( $existing, self::defaults() ) );
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return wp_parse_args( $stored, self::defaults() );
	}

	/**
	 * Get a single setting. The secrets are transparently decrypted.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Fallback when unset.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$all = self::all();

		if ( in_array( $key, self::SECRETS, true ) ) {
			return BLT_Documents_Crypto::decrypt( $all[ $key ] );
		}

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Persist a sanitized settings array.
	 *
	 * Secrets are encrypted at rest; a blank submitted secret preserves the
	 * previously stored value (so the field can render masked). A value that
	 * cannot be right (see the sanitizers below) keeps the stored one too.
	 * Any other field missing from the input keeps its stored value, except
	 * checkboxes, which browsers omit when unchecked.
	 *
	 * @param array<string,mixed> $input Raw input (already unslashed).
	 * @return array<string,mixed> The stored settings.
	 */
	public static function save( array $input ) {
		$current = self::all();
		$clean   = array();

		$clean['storage'] = isset( $input['storage'] ) && in_array( $input['storage'], array( 'r2', 'worker' ), true )
			? $input['storage']
			: $current['storage'];

		$clean['r2_account_id']   = $current['r2_account_id'];
		$clean['r2_jurisdiction'] = isset( $input['r2_jurisdiction'] )
			&& ( '' === $input['r2_jurisdiction'] || in_array( $input['r2_jurisdiction'], self::JURISDICTIONS, true ) )
				? $input['r2_jurisdiction']
				: $current['r2_jurisdiction'];

		if ( isset( $input['r2_account_id'] ) ) {
			$account = self::parse_account_id( $input['r2_account_id'] );

			if ( '' !== $account['account'] || '' === trim( (string) $input['r2_account_id'] ) ) {
				$clean['r2_account_id'] = $account['account'];
			}

			// A pasted endpoint address says which jurisdiction it belongs to.
			if ( '' !== $account['jurisdiction'] ) {
				$clean['r2_jurisdiction'] = $account['jurisdiction'];
			}
		}

		foreach ( array(
			'r2_bucket'        => '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/',
			'r2_access_key_id' => '/^[A-Za-z0-9]{16,128}$/',
		) as $key => $shape ) {
			$value         = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : null;
			$clean[ $key ] = null !== $value && ( '' === $value || preg_match( $shape, $value ) )
				? $value
				: $current[ $key ];
		}

		if ( isset( $input['worker_url'] ) ) {
			$url = trim( (string) $input['worker_url'] );

			// Typed as a bare host name: esc_url_raw() would make it http://,
			// and the secret travels with every request.
			if ( '' !== $url && false === strpos( $url, '://' ) ) {
				$url = 'https://' . $url;
			}

			$clean['worker_url'] = esc_url_raw( $url );
		} else {
			$clean['worker_url'] = $current['worker_url'];
		}

		foreach ( self::SECRETS as $key ) {
			$value         = isset( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			$clean[ $key ] = '' !== $value ? BLT_Documents_Crypto::encrypt( $value ) : $current[ $key ];
		}

		// site_id is a stable slug; keep the existing one unless a valid new
		// value is supplied (changing it orphans existing R2 objects).
		if ( isset( $input['site_id'] ) && '' !== sanitize_key( $input['site_id'] ) ) {
			$clean['site_id'] = sanitize_key( $input['site_id'] );
		} else {
			$clean['site_id'] = $current['site_id'];
		}

		$clean['max_upload_mb'] = isset( $input['max_upload_mb'] )
			? max( 1, min( 500, absint( $input['max_upload_mb'] ) ) )
			: $current['max_upload_mb'];

		$clean['file_types'] = self::sanitize_file_types(
			isset( $input['file_types'] ) ? $input['file_types'] : $current['file_types']
		);

		// An empty or reserved base keeps the previous one: changing it breaks
		// every share link already handed out. So does a base other content
		// already has addresses under, which the share links would take over.
		$link_base = BLT_Documents_Links::sanitize_base( isset( $input['link_base'] ) ? $input['link_base'] : '' );

		if ( '' !== $link_base && '' !== BLT_Documents_Links::base_collision( $link_base ) ) {
			$link_base = '';
		}

		$clean['link_base']  = '' !== $link_base ? $link_base : $current['link_base'];
		$clean['pdf_inline'] = ! empty( $input['pdf_inline'] );

		$clean['history_access_default'] = isset( $input['history_access_default'] )
			&& in_array( $input['history_access_default'], array( 'restricted', 'viewers' ), true )
				? $input['history_access_default']
				: $current['history_access_default'];

		$clean['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );

		// Never swap a working connection for an unfinished one: every download
		// would fail until it was finished. What was typed is still kept.
		$old_mode = self::mode_of( $current );
		$new_mode = self::mode_of( $clean );

		if ( $old_mode !== $new_mode && ! self::missing( $current, $old_mode ) && self::missing( $clean, $new_mode ) ) {
			$clean['storage'] = $old_mode;
		}

		update_option( self::OPTION, $clean );

		return $clean;
	}

	/**
	 * A Cloudflare account ID, typed alone or as part of the S3 endpoint
	 * address Cloudflare shows next to the keys.
	 *
	 * @param mixed $value Raw input.
	 * @return array{account:string,jurisdiction:string} Both '' when unusable.
	 */
	public static function parse_account_id( $value ) {
		$value = strtolower( trim( (string) $value ) );

		if ( preg_match( '#^(?:https://)?([a-f0-9]{32})(?:\.(' . implode( '|', self::JURISDICTIONS ) . '))?(?:\.r2\.cloudflarestorage\.com(?:/.*)?)?$#', $value, $match ) ) {
			return array(
				'account'      => $match[1],
				'jurisdiction' => isset( $match[2] ) ? $match[2] : '',
			);
		}

		return array(
			'account'      => '',
			'jurisdiction' => '',
		);
	}

	/**
	 * How this site reaches its files: 'r2' (its own bucket) or 'worker'.
	 *
	 * A site set up with a Worker before the choice existed stays on it.
	 *
	 * @return string
	 */
	public static function storage_mode() {
		return self::mode_of( self::all() );
	}

	/**
	 * The storage mode a set of settings means.
	 *
	 * @param array<string,mixed> $settings Stored settings.
	 * @return string
	 */
	private static function mode_of( array $settings ) {
		if ( in_array( $settings['storage'], array( 'r2', 'worker' ), true ) ) {
			return $settings['storage'];
		}

		return '' !== (string) $settings['worker_url'] ? 'worker' : 'r2';
	}

	/**
	 * Keep or restore a storage mode.
	 *
	 * @param string $mode 'r2' or 'worker'.
	 * @return void
	 */
	public static function set_storage_mode( $mode ) {
		$settings            = self::all();
		$settings['storage'] = 'worker' === $mode ? 'worker' : 'r2';

		update_option( self::OPTION, $settings );
	}

	/**
	 * The connection values a mode still needs.
	 *
	 * @param array<string,mixed> $settings Stored settings, secrets encrypted.
	 * @param string              $mode     'r2' or 'worker'.
	 * @return array<int,string> Setting keys.
	 */
	public static function missing( array $settings, $mode ) {
		$needed = 'worker' === $mode
			? array( 'worker_url', 'worker_secret' )
			: array( 'r2_account_id', 'r2_bucket', 'r2_access_key_id', 'r2_secret_access_key' );

		return array_values(
			array_filter(
				$needed,
				function ( $key ) use ( $settings ) {
					$value = (string) $settings[ $key ];

					// A secret that no longer decrypts (changed salts) is missing too.
					return '' === ( in_array( $key, self::SECRETS, true ) ? BLT_Documents_Crypto::decrypt( $value ) : $value );
				}
			)
		);
	}

	/**
	 * Which bucket or Worker the files are looked for in.
	 *
	 * @return string
	 */
	public static function storage_place() {
		$all = self::all();

		return 'worker' === self::mode_of( $all )
			? 'worker|' . $all['worker_url']
			: implode( '|', array( 'r2', $all['r2_account_id'], $all['r2_jurisdiction'], $all['r2_bucket'] ) );
	}

	/**
	 * Normalize the file-type list into a de-duplicated array of labels.
	 *
	 * Accepts either an array of labels or a newline-separated string.
	 *
	 * @param mixed $value Raw file-type input.
	 * @return array<int,string>
	 */
	public static function sanitize_file_types( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}

		if ( ! is_array( $value ) ) {
			$value = array();
		}

		$out = array();

		foreach ( $value as $label ) {
			$label = sanitize_text_field( (string) $label );
			$label = trim( $label );

			if ( '' !== $label && ! in_array( $label, $out, true ) ) {
				$out[] = $label;
			}
		}

		return $out;
	}

	/**
	 * The configured file-type labels.
	 *
	 * @return array<int,string>
	 */
	public static function file_types() {
		$types = self::get( 'file_types', array() );
		return is_array( $types ) ? $types : array();
	}

	/**
	 * Generate and persist a stable random site id if none is set.
	 *
	 * The site id is the top-level R2 key prefix ({site-id}/folder/file/vN.ext),
	 * so it must never change once objects exist.
	 *
	 * @return string
	 */
	public static function ensure_site_id() {
		$settings = self::all();

		if ( '' !== (string) $settings['site_id'] ) {
			return $settings['site_id'];
		}

		// 12 hex chars is plenty of entropy for a key namespace.
		$settings['site_id'] = substr( bin2hex( random_bytes( 8 ) ), 0, 12 );
		update_option( self::OPTION, $settings );

		return $settings['site_id'];
	}

	/**
	 * Whether the storage connection is fully configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$all = self::all();

		return '' !== (string) $all['site_id'] && ! self::missing( $all, self::mode_of( $all ) );
	}
}
