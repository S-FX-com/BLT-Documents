/**
 * BLT Documents — front-end progressive enhancement.
 *
 * Downloads are real links and work without this file. It guards against
 * accidental double-clicks and runs the optional search box. No jQuery.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( 'a.blt-doc-btn[data-blt-download]' );

		if ( ! link ) {
			return;
		}

		// Deferred so that this click itself still navigates.
		window.setTimeout( function () {
			link.classList.add( 'is-downloading' );
		}, 0 );

		window.setTimeout( function () {
			link.classList.remove( 'is-downloading' );
		}, 2000 );
	} );

	// Text a row is matched on: its own fields plus the folders it sits in.
	function haystack( item, wrap ) {
		var text = Array.prototype.map.call( item.querySelectorAll( '[data-blt-search]' ), function ( node ) {
			return node.textContent;
		} );
		var folder = item.closest( '[data-blt-folder]' );

		while ( folder && wrap.contains( folder ) ) {
			text.push( folder.querySelector( '.blt-doc-folder-name' ).textContent );
			folder = folder.parentElement.closest( '[data-blt-folder]' );
		}

		return text.join( ' ' ).toLocaleLowerCase();
	}

	function setUp( box ) {
		var wrap = box.parentElement;
		var input = box.querySelector( 'input' );
		var status = box.querySelector( '.blt-doc-search-status' );
		var items = wrap.querySelectorAll( '[data-blt-item]' );
		var folders = wrap.querySelectorAll( '[data-blt-folder]' );
		var wasOpen = null;

		function filter() {
			var query = input.value.trim().toLocaleLowerCase();
			var shown = 0;

			// Remember which folders were open before the search started.
			if ( query && ! wasOpen ) {
				wasOpen = Array.prototype.map.call( folders, function ( folder ) {
					return folder.querySelector( 'details' ).open;
				} );
			}

			items.forEach( function ( item ) {
				var match = ! query || haystack( item, wrap ).indexOf( query ) !== -1;

				item.hidden = ! match;
				shown += match ? 1 : 0;
			} );

			folders.forEach( function ( folder, index ) {
				var details = folder.querySelector( 'details' );

				folder.hidden = ! folder.querySelector( '[data-blt-item]:not([hidden])' );

				if ( query ) {
					details.open = true;
				} else if ( wasOpen ) {
					details.open = wasOpen[ index ];
				}
			} );

			if ( ! query ) {
				wasOpen = null;
				status.textContent = '';
			} else {
				status.textContent = shown ? box.dataset.status.replace( '%d', shown ) : box.dataset.none;
			}
		}

		input.addEventListener( 'input', filter );
		box.hidden = false;

		// The browser may restore a typed value on back navigation.
		if ( input.value ) {
			filter();
		}
	}

	function init() {
		document.querySelectorAll( '.blt-doc-search' ).forEach( setUp );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
