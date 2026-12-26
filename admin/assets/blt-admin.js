/**
 * BLT Documents — admin scripts (vanilla JS, no jQuery).
 *
 * Enhances server-rendered forms: copy buttons, confirmations, the connection
 * test, live link previews, the shortcode builder and upload progress text.
 * Every form works without it.
 */
( function () {
	'use strict';

	var cfg = window.bltDocuments || {};
	var i18n = cfg.i18n || {};
	var live = null;

	function byId( id ) {
		return document.getElementById( id );
	}

	/**
	 * Say something to screen readers.
	 *
	 * @param {string} text Message.
	 */
	function announce( text ) {
		if ( ! live ) {
			live = document.createElement( 'div' );
			live.className = 'screen-reader-text';
			live.setAttribute( 'role', 'status' );
			document.body.appendChild( live );
		}

		// Clearing first makes a repeated message count as new.
		live.textContent = '';
		window.setTimeout( function () {
			live.textContent = text;
		}, 50 );
	}

	/* --- Copy buttons --- */

	/**
	 * Copy without the clipboard API, which only exists on HTTPS sites.
	 *
	 * @param {string} text Text to copy.
	 * @return {boolean} Whether it worked.
	 */
	function legacyCopy( text ) {
		var area = document.createElement( 'textarea' );
		var ok = false;

		area.value = text;
		area.className = 'screen-reader-text';
		document.body.appendChild( area );
		area.select();

		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}

		area.remove();

		return ok;
	}

	/**
	 * Copy a button's text, or the value of the field it belongs to.
	 *
	 * @param {HTMLElement} button Copy button (data-copy or data-copy-from).
	 */
	function copy( button ) {
		var from = button.getAttribute( 'data-copy-from' );
		var text = from ? byId( from ).value : button.getAttribute( 'data-copy' );

		function report( ok ) {
			if ( ! ok ) {
				window.prompt( i18n.copyErr, text );
				return;
			}

			if ( ! button.bltLabel ) {
				button.bltLabel = button.innerHTML;
			}

			// Keep the width, so nothing around the button moves.
			button.style.minWidth = button.offsetWidth + 'px';
			button.textContent = i18n.copied;
			announce( i18n.copied );

			window.clearTimeout( button.bltTimer );
			button.bltTimer = window.setTimeout( function () {
				button.innerHTML = button.bltLabel;
				button.style.minWidth = '';
			}, 1500 );
		}

		function legacy() {
			var ok = legacyCopy( text );
			button.focus();
			report( ok );
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( function () {
				report( true );
			}, legacy );
		} else {
			legacy();
		}
	}

	/* --- Connection test --- */

	function testConnection( button ) {
		var result = byId( 'blt-test-result' );
		var body = new URLSearchParams();

		body.set( 'action', 'blt_documents_ajax_test' );
		body.set( 'nonce', cfg.nonce || '' );

		function show( text, state ) {
			result.textContent = text;
			result.className = 'blt-doc-test-result ' + state;
		}

		button.disabled = true;
		show( i18n.testing, '' );

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.json();
		} ).then( function ( envelope ) {
			var data = envelope.data || {};

			show( [ data.message, data.detail ].filter( Boolean ).join( ' ' ) || i18n.testErr, envelope.success ? 'is-ok' : 'is-error' );
		} ).catch( function () {
			show( i18n.testErr, 'is-error' );
		} ).then( function () {
			button.disabled = false;
			button.focus();
		} );
	}

	/* --- Link previews --- */

	/**
	 * Approximate WordPress's sanitize_title(). Only used for previews; the
	 * server decides the real value.
	 *
	 * @param {string} text Typed text.
	 * @return {string}
	 */
	function slugify( text ) {
		// Accents go from Latin letters only, as on the server: the same marks
		// are part of Greek and Cyrillic letters.
		return text.normalize( 'NFD' ).replace( /([a-z])[\u0300-\u036f]+/gi, '$1' ).normalize( 'NFC' ).toLowerCase()
			.replace( /[.\/\u2013\u2014]/g, '-' )
			.replace( /[\u0000-\u007f]/g, function ( c ) {
				return /[a-z0-9_\-\s]/.test( c ) ? c : '';
			} )
			.replace( /\s+/g, '-' )
			.replace( /-+/g, '-' )
			.replace( /^-|-$/g, '' );
	}

	function initSlug() {
		var slug = byId( 'blt-edit-slug' );
		var link = byId( 'blt-doc-link' );

		if ( ! slug || ! link ) {
			return;
		}

		function update() {
			// Untouched, the server's own link stands: this preview only guesses.
			if ( slug.value === slug.getAttribute( 'data-saved' ) ) {
				link.value = link.defaultValue;
				byId( 'blt-slug-warning' ).firstElementChild.hidden = true;
				return;
			}

			// Emptied, the server builds it from the title.
			var value = slugify( slug.value ) || slugify( byId( 'blt-edit-title' ).value );
			var changed = value !== slug.getAttribute( 'data-saved' );

			link.value = slug.getAttribute( 'data-link' ).replace( '--slug--', encodeURIComponent( value ).toLowerCase() );
			byId( 'blt-slug-warning' ).firstElementChild.hidden = ! changed;
		}

		slug.addEventListener( 'input', update );
		update();
	}

	function initLinkBase() {
		var base = byId( 'blt-link-base' );
		var example = byId( 'blt-link-example' );

		if ( ! base ) {
			return;
		}

		var template = example.textContent;
		var saved = base.getAttribute( 'data-saved' );

		base.addEventListener( 'input', function () {
			// With plain permalinks the example does not contain the base.
			example.textContent = template.replace( '/' + saved + '/bylaws', '/' + ( slugify( base.value ) || saved ) + '/bylaws' );
		} );
	}

	/* --- "Currently: …" follows the chosen folder --- */

	function initInheritedAccess() {
		document.querySelectorAll( '.blt-doc-folder-select' ).forEach( function ( select ) {
			var target = select.form && select.form.querySelector( '.blt-doc-inherited-access' );

			if ( target ) {
				select.addEventListener( 'change', function () {
					target.textContent = select.options[ select.selectedIndex ].getAttribute( 'data-access' );
				} );
			}
		} );
	}

	/* --- Shortcode builder --- */

	function initBuilder() {
		var builder = byId( 'blt-doc-builder' );

		if ( ! builder ) {
			return;
		}

		function isOn( key ) {
			return byId( 'blt-builder-' + key ).checked;
		}

		function update() {
			var view = builder.querySelector( 'input[name="blt-builder-view"]:checked' ).value;
			var sort = byId( 'blt-builder-sort' ).value.split( ' ' );
			var atts = [ [ 'folder', builder.getAttribute( 'data-folder' ) ], [ 'view', view ] ];

			// Defaults are left out, to keep the shortcode short.
			if ( isOn( 'subfolders' ) && 'tree' !== view ) {
				atts.push( [ 'subfolders', 'yes' ] );
			}
			if ( 'updated_at DESC' !== sort.join( ' ' ) ) {
				atts.push( [ 'orderby', sort[ 0 ] ], [ 'order', sort[ 1 ] ] );
			}
			if ( ! isOn( 'versions' ) ) {
				atts.push( [ 'versions', 'hide' ] );
			}
			if ( isOn( 'locked' ) ) {
				atts.push( [ 'locked', 'show' ] );
			}
			if ( isOn( 'search' ) ) {
				atts.push( [ 'search', 'yes' ] );
			}

			byId( 'blt-builder-subfolders' ).disabled = 'tree' === view;
			byId( 'blt-doc-shortcode' ).value = '[blt_documents ' + atts.map( function ( att ) {
				return att[ 0 ] + '="' + att[ 1 ] + '"';
			} ).join( ' ' ) + ']';

			builder.querySelectorAll( '.blt-select-card' ).forEach( function ( card ) {
				card.classList.toggle( 'is-selected', card.querySelector( 'input' ).checked );
			} );
		}

		builder.addEventListener( 'change', update );
		update();
	}

	/* --- Forms --- */

	var guarded = document.querySelector( '.blt-doc-guard' );
	var dirty = false;

	if ( guarded ) {
		guarded.addEventListener( 'input', function () {
			dirty = true;
		} );
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	}

	/**
	 * Whether "Specific roles" is chosen in a form without any role ticked.
	 * Shows or hides the message that says so.
	 *
	 * @param {HTMLFormElement} form Form.
	 * @return {HTMLElement|null} The role list when a role is missing.
	 */
	function rolesMissing( form ) {
		var roles = form.querySelector( '.blt-doc-roles' );
		var chosen = form.querySelector( 'input[name="access"][value="roles"]' );
		var missing = !! roles && !! chosen && chosen.checked && ! roles.querySelector( 'input[type="checkbox"]:checked:not(:disabled)' );
		var error = roles && roles.querySelector( '.blt-doc-roles-error' );

		if ( error ) {
			error.hidden = ! missing;
		}

		return missing ? roles : null;
	}

	document.addEventListener( 'change', function ( event ) {
		var error = event.target.form && event.target.form.querySelector( '.blt-doc-roles-error' );

		// Once shown, the message goes away as soon as the choice is fixed.
		if ( error && ! error.hidden ) {
			rolesMissing( event.target.form );
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var question = form.getAttribute( 'data-confirm' );
		var roles = rolesMissing( form );

		// The server refuses this too; stopping here keeps a chosen file chosen.
		if ( roles ) {
			var first = roles.querySelector( 'input[type="checkbox"]:not(:disabled)' );

			event.preventDefault();

			if ( first ) {
				first.focus();
			}
			return;
		}

		if ( question && ! window.confirm( question ) ) {
			event.preventDefault();
			return;
		}

		// Submitting another form on the page would drop unsaved changes.
		if ( dirty && form !== guarded && ! window.confirm( i18n.unsaved ) ) {
			event.preventDefault();
			return;
		}

		dirty = false;

		if ( form.classList.contains( 'blt-doc-upload-form' ) ) {
			// A second click would upload the file twice.
			if ( form.bltBusy ) {
				event.preventDefault();
				return;
			}
			form.bltBusy = true;
			form.querySelector( '.blt-doc-upload-status' ).textContent = i18n.uploading;
		}
	} );

	// Coming back with the browser's Back button restores the page as it was left.
	window.addEventListener( 'pageshow', function () {
		document.querySelectorAll( '.blt-doc-upload-form' ).forEach( function ( form ) {
			form.bltBusy = false;
			form.querySelector( '.blt-doc-upload-status' ).textContent = '';
		} );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.blt-doc-copy' );

		if ( button ) {
			copy( button );
			return;
		}

		button = event.target.closest( '#blt-test-connection' );

		if ( button ) {
			testConnection( button );
		}
	} );

	initSlug();
	initLinkBase();
	initInheritedAccess();
	initBuilder();
}() );
