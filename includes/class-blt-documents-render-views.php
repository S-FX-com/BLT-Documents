<?php
/**
 * Front-end markup.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds escaped HTML from the display items BLT_Documents_Render prepares.
 *
 * No permission decisions are made here: a locked item arrives without any URL
 * to the file. Markup is concatenated without newlines so that wpautop and
 * page builders cannot inject paragraphs into it.
 */
class BLT_Documents_Render_Views {

	/**
	 * The empty state.
	 *
	 * @param string $message Unescaped message.
	 * @return string
	 */
	public static function nothing( $message ) {
		return '<div class="blt-doc-wrap"><p class="blt-doc-empty">' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Table, list or card view.
	 *
	 * @param string                         $view   'table'|'list'|'cards'.
	 * @param array<int,array<string,mixed>> $items  Display items.
	 * @param string                         $folder Folder name ('' = all).
	 * @param bool                           $search Whether to offer the filter box.
	 * @return string
	 */
	public static function collection( $view, array $items, $folder, $search ) {
		$label = '' === $folder
			? __( 'Documents', 'blt-documents' )
			/* translators: %s: folder name. */
			: sprintf( __( 'Documents in %s', 'blt-documents' ), $folder );

		if ( 'table' === $view ) {
			// The frame is the query container; see the stylesheet.
			$body = '<div class="blt-doc-frame">' . self::table( $items, $label ) . '</div>';
		} else {
			$body = '<ul class="blt-doc-' . ( 'cards' === $view ? 'cards' : 'list' ) . '" role="list" aria-label="' . esc_attr( $label ) . '">';

			foreach ( $items as $item ) {
				$body .= '<li class="blt-doc-item" data-blt-item>' . self::item( $item ) . '</li>';
			}

			$body .= '</ul>';
		}

		return '<div class="blt-doc-wrap blt-doc-view-' . esc_attr( $view ) . '">' . ( $search ? self::search() : '' ) . $body . '</div>';
	}

	/**
	 * Folder tree view.
	 *
	 * @param array<int,array<string,mixed>> $nodes  Pruned tree.
	 * @param array<int,array<string,mixed>> $loose  Items in no folder.
	 * @param bool                           $search Whether to offer the filter box.
	 * @return string
	 */
	public static function tree( array $nodes, array $loose, $search ) {
		$html = $nodes ? self::branches( $nodes, true ) : '';

		if ( $loose ) {
			$html .= self::tree_items( $loose, __( 'Documents not in a folder', 'blt-documents' ) );
		}

		return '<div class="blt-doc-wrap blt-doc-view-tree">' . ( $search ? self::search() : '' ) . $html . '</div>';
	}

	/**
	 * One document: button, link, card or row.
	 *
	 * @param string              $view  View name.
	 * @param array<string,mixed> $item  Display item.
	 * @param string              $label Link/button text override.
	 * @return string
	 */
	public static function single( $view, array $item, $label ) {
		if ( 'link' === $view ) {
			$meta  = implode( ', ', array_filter( array( $item['ext'], $item['size'] ), 'strlen' ) );
			$text  = '' !== $label ? $label : $item['title'];
			$inner = '<a class="blt-doc-link" rel="nofollow" data-blt-download href="' . esc_url( $item['url'] ) . '" aria-label="' . esc_attr( self::link_name( $item, $label ) . ( '' !== $meta ? ' (' . $meta . ')' : '' ) ) . '">' . esc_html( $text ) . '</a>';

			if ( '' !== $meta ) {
				$inner .= ' <span class="blt-doc-muted">(' . esc_html( $meta ) . ')</span>';
			}

			$history = self::history( $item );

			// Inline by default; a block wrapper only when the list comes with it.
			if ( '' !== $history ) {
				return '<div class="blt-doc-wrap blt-doc-single blt-doc-single--link">' . $inner . $history . '</div>';
			}

			return '<span class="blt-doc-wrap blt-doc-wrap--inline">' . $inner . '</span>';
		}

		if ( 'button' === $view ) {
			$text = '' !== $label ? $label : sprintf(
				/* translators: %s: document title. */
				__( 'Download %s', 'blt-documents' ),
				$item['title']
			);

			$inner  = self::button( $item['url'], $text, self::link_name( $item, $label ) );
			$inner .= self::meta( $item );
			$inner .= self::history( $item );

			return '<div class="blt-doc-wrap blt-doc-single blt-doc-single--button">' . $inner . '</div>';
		}

		return '<div class="blt-doc-wrap blt-doc-single blt-doc-single--' . esc_attr( $view ) . '"><div class="blt-doc-item">' . self::item( $item, $label ) . '</div></div>';
	}

	/**
	 * Nested folders as native disclosure widgets.
	 *
	 * @param array<int,array<string,mixed>> $nodes Pruned tree nodes.
	 * @param bool                           $open  Whether these start open.
	 * @return string
	 */
	private static function branches( array $nodes, $open ) {
		$html = '<ul class="blt-doc-tree" role="list">';

		foreach ( $nodes as $node ) {
			$count = sprintf(
				/* translators: %d: number of documents in a folder. */
				_n( '%d document', '%d documents', $node['count'], 'blt-documents' ),
				$node['count']
			);

			$html .= '<li class="blt-doc-folder" data-blt-folder><details' . ( $open ? ' open' : '' ) . '>';
			$html .= '<summary><span class="blt-doc-folder-name">' . esc_html( $node['folder']->name ) . '</span> <span class="blt-doc-muted blt-doc-count">' . esc_html( $count ) . '</span></summary>';
			$html .= '<div class="blt-doc-folder-body">';

			if ( $node['items'] ) {
				$html .= self::tree_items( $node['items'], (string) $node['folder']->name );
			}

			if ( $node['children'] ) {
				$html .= self::branches( $node['children'], false );
			}

			$html .= '</div></details></li>';
		}

		return $html . '</ul>';
	}

	/**
	 * The documents of one folder in the tree.
	 *
	 * @param array<int,array<string,mixed>> $items Display items.
	 * @param string                         $label List name.
	 * @return string
	 */
	private static function tree_items( array $items, $label ) {
		$html = '<ul class="blt-doc-list" role="list" aria-label="' . esc_attr( $label ) . '">';

		foreach ( $items as $item ) {
			$html .= '<li class="blt-doc-item" data-blt-item>' . self::item( $item ) . '</li>';
		}

		return $html . '</ul>';
	}

	/**
	 * The table view. Explicit roles keep table semantics when CSS stacks it.
	 *
	 * @param array<int,array<string,mixed>> $items Display items.
	 * @param string                         $label Caption.
	 * @return string
	 */
	private static function table( array $items, $label ) {
		$columns = array(
			'name'    => __( 'Document', 'blt-documents' ),
			'file'    => __( 'File', 'blt-documents' ),
			'updated' => __( 'Last updated', 'blt-documents' ),
			'action'  => __( 'Download', 'blt-documents' ),
		);

		$html = '<table class="blt-doc-table" role="table"><caption class="blt-doc-sr">' . esc_html( $label ) . '</caption><thead role="rowgroup"><tr role="row">';

		foreach ( $columns as $key => $heading ) {
			$html .= '<th scope="col" role="columnheader" class="blt-doc-col-' . esc_attr( $key ) . '">' . esc_html( $heading ) . '</th>';
		}

		$html .= '</tr></thead><tbody role="rowgroup">';

		foreach ( $items as $item ) {
			$cells = array(
				'file'    => self::type( $item ) . ( '' === $item['size'] ? '' : '<span class="blt-doc-muted blt-doc-sub">' . esc_html( $item['size'] ) . '</span>' ),
				'updated' => self::date( $item ) . ( $item['version'] ? '<span class="blt-doc-muted blt-doc-sub">' . esc_html( self::version_label( $item['version'] ) ) . '</span>' : '' ),
				'action'  => self::action( $item ),
			);

			$html .= '<tr class="blt-doc-row" role="row" data-blt-item>';
			$html .= '<th scope="row" role="rowheader" class="blt-doc-cell blt-doc-col-name">' . self::title( $item ) . self::description( $item ) . self::history( $item ) . '</th>';

			foreach ( $cells as $key => $cell ) {
				// The inner div keeps each cell's content together when stacked.
				$html .= '<td role="cell" class="blt-doc-cell blt-doc-col-' . esc_attr( $key ) . ( '' === $cell ? ' blt-doc-cell--empty' : '' ) . '" data-label="' . esc_attr( $columns[ $key ] ) . '"><div>' . $cell . '</div></td>';
			}

			$html .= '</tr>';
		}

		return $html . '</tbody></table>';
	}

	/**
	 * Body of a list item, card or row.
	 *
	 * @param array<string,mixed> $item  Display item.
	 * @param string              $label Button text override.
	 * @return string
	 */
	private static function item( array $item, $label = '' ) {
		return '<div class="blt-doc-info">' . self::title( $item ) . self::description( $item ) . self::meta( $item ) . '</div><div class="blt-doc-action">' . self::action( $item, $label ) . '</div>' . self::history( $item );
	}

	/**
	 * Document title.
	 *
	 * @param array<string,mixed> $item Display item.
	 * @return string
	 */
	private static function title( array $item ) {
		return '<span class="blt-doc-title" data-blt-search>' . esc_html( $item['title'] ) . '</span>';
	}

	/**
	 * Optional description.
	 *
	 * @param array<string,mixed> $item Display item.
	 * @return string
	 */
	private static function description( array $item ) {
		if ( '' === $item['description'] ) {
			return '';
		}

		return '<span class="blt-doc-desc" data-blt-search>' . esc_html( preg_replace( '/\s+/', ' ', $item['description'] ) ) . '</span>';
	}

	/**
	 * Type label and extension badge.
	 *
	 * @param array<string,mixed> $item Display item.
	 * @return string
	 */
	private static function type( array $item ) {
		$html = '';

		if ( '' !== $item['ext'] ) {
			$html .= '<span class="blt-doc-badge" data-blt-search>' . esc_html( $item['ext'] ) . '</span> ';
		}

		if ( '' !== $item['type'] ) {
			$html .= '<span class="blt-doc-type" data-blt-search>' . esc_html( $item['type'] ) . '</span>';
		}

		return trim( $html );
	}

	/**
	 * Machine-readable date.
	 *
	 * @param array<string,mixed> $item Display item or history entry.
	 * @return string
	 */
	private static function date( array $item ) {
		return '<time datetime="' . esc_attr( $item['datetime'] ) . '">' . esc_html( $item['date'] ) . '</time>';
	}

	/**
	 * "Version 3".
	 *
	 * @param int $number Version number.
	 * @return string Unescaped.
	 */
	private static function version_label( $number ) {
		/* translators: %d: version number. */
		return sprintf( __( 'Version %d', 'blt-documents' ), $number );
	}

	/**
	 * Type, size, date and version on one line.
	 *
	 * @param array<string,mixed> $item Display item.
	 * @return string
	 */
	private static function meta( array $item ) {
		$parts = array(
			self::type( $item ),
			esc_html( $item['size'] ),
			'' === $item['date'] ? '' : esc_html__( 'Updated', 'blt-documents' ) . ' ' . self::date( $item ),
			$item['version'] ? esc_html( self::version_label( $item['version'] ) ) : '',
		);
		$html  = '';

		foreach ( array_filter( $parts, 'strlen' ) as $part ) {
			$html .= '<span>' . $part . '</span> ';
		}

		return '<span class="blt-doc-meta blt-doc-muted">' . trim( $html ) . '</span>';
	}

	/**
	 * Accessible name of a download link; always includes the title.
	 *
	 * @param array<string,mixed> $item  Display item.
	 * @param string              $label Visible text override.
	 * @return string Unescaped.
	 */
	private static function link_name( array $item, $label ) {
		if ( '' !== $label ) {
			return false !== stripos( $label, $item['title'] ) ? $label : $label . ': ' . $item['title'];
		}

		/* translators: %s: document title. */
		return sprintf( __( 'Download %s', 'blt-documents' ), $item['title'] );
	}

	/**
	 * A download button.
	 *
	 * @param string $url  Share link.
	 * @param string $text Visible text.
	 * @param string $name Accessible name.
	 * @return string
	 */
	private static function button( $url, $text, $name ) {
		return '<a class="blt-doc-btn" rel="nofollow" data-blt-download href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $name ) . '">' . self::icon( 'download' ) . '<span>' . esc_html( $text ) . '</span></a>';
	}

	/**
	 * Download button, or the lock notice.
	 *
	 * @param array<string,mixed> $item  Display item.
	 * @param string              $label Button text override.
	 * @return string
	 */
	private static function action( array $item, $label = '' ) {
		if ( ! $item['locked'] ) {
			return self::button( $item['url'], '' !== $label ? $label : __( 'Download', 'blt-documents' ), self::link_name( $item, $label ) );
		}

		if ( '' === $item['login_url'] ) {
			return '<span class="blt-doc-locked">' . self::icon( 'lock' ) . '<span>' . esc_html__( 'Restricted', 'blt-documents' ) . '</span></span>';
		}

		/* translators: %s: document title. */
		$name = sprintf( __( 'Log in to view %s', 'blt-documents' ), $item['title'] );

		return '<a class="blt-doc-locked blt-doc-login" rel="nofollow" href="' . esc_url( $item['login_url'] ) . '" aria-label="' . esc_attr( $name ) . '">' . self::icon( 'lock' ) . '<span>' . esc_html__( 'Log in to view', 'blt-documents' ) . '</span></a>';
	}

	/**
	 * The "Previous versions" disclosure.
	 *
	 * @param array<string,mixed> $item Display item.
	 * @return string
	 */
	private static function history( array $item ) {
		if ( $item['locked'] || empty( $item['history'] ) ) {
			return '';
		}

		$html = '<details class="blt-doc-history"><summary>' . esc_html__( 'Previous versions', 'blt-documents' ) . '<span class="blt-doc-sr"> ' . esc_html( $item['title'] ) . '</span></summary><ul role="list">';

		foreach ( $item['history'] as $version ) {
			$name = sprintf(
				/* translators: 1: version number, 2: document title. */
				__( 'Download version %1$d of %2$s', 'blt-documents' ),
				$version['version'],
				$item['title']
			);

			$html .= '<li><span>' . esc_html( self::version_label( $version['version'] ) ) . '</span> ' . self::date( $version ) . ' <span>' . esc_html( $version['size'] ) . '</span> ';
			$html .= '<a rel="nofollow" data-blt-download href="' . esc_url( $version['url'] ) . '" aria-label="' . esc_attr( $name ) . '">' . esc_html__( 'Download', 'blt-documents' ) . '</a></li>';
		}

		return $html . '</ul></details>';
	}

	/**
	 * The filter box. Hidden until the script reveals it.
	 *
	 * @return string
	 */
	private static function search() {
		$id = wp_unique_id( 'blt-doc-search-' );

		/* translators: %d: number of documents matching the search. */
		$status = __( 'Documents shown: %d', 'blt-documents' );

		return '<div class="blt-doc-search" role="search" hidden data-status="' . esc_attr( $status ) . '" data-none="' . esc_attr__( 'No matching documents.', 'blt-documents' ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Search documents', 'blt-documents' ) . '</label><input type="search" id="' . esc_attr( $id ) . '" autocomplete="off"><p class="blt-doc-search-status blt-doc-muted" role="status" aria-live="polite"></p></div>';
	}

	/**
	 * Decorative inline SVG.
	 *
	 * @param string $name 'download'|'lock'.
	 * @return string
	 */
	private static function icon( $name ) {
		$paths = array(
			'download' => 'M8 2v8m-3.5-3L8 10.5 11.5 7M3 13.5h10',
			'lock'     => 'M4 7.5h8v6H4zM5.5 7.5V5a2.5 2.5 0 0 1 5 0v2.5',
		);

		return '<svg class="blt-doc-icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="' . esc_attr( $paths[ $name ] ) . '" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}
}
