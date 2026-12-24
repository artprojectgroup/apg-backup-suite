/* APG Backup Suite — administration. */
( function () {
	'use strict';

	var cfg = window.apgBackup || {};

	function post( data ) {
		var body = new FormData();
		Object.keys( data ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		body.append( 'nonce', cfg.nonce );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
	}

	// Read-only fields (a key, an address, the passphrase): the text is selected on focus and
	// copied on a click, with "Copied" beside it for a moment (and for screen readers).
	document.addEventListener( 'focusin', function ( event ) {
		if ( event.target && event.target.hasAttribute && event.target.hasAttribute( 'data-apg-backup-select' ) ) {
			event.target.select();
		}
	} );
	document.addEventListener( 'click', function ( event ) {
		var field = event.target;
		if ( ! field || ! field.hasAttribute || ! field.hasAttribute( 'data-apg-backup-select' ) || '' === field.value ) {
			return;
		}
		field.select();
		var said = function () {
			var note = field.parentNode.querySelector( '.apg-backup-copied' );
			if ( ! note ) {
				note = document.createElement( 'span' );
				note.className = 'apg-backup-copied';
				note.setAttribute( 'role', 'status' );
				field.insertAdjacentElement( 'afterend', note );
			}
			note.textContent = cfg.copied || '';
			window.clearTimeout( note.apgTimer );
			note.apgTimer = window.setTimeout( function () { note.textContent = ''; }, 2500 );
		};
		// The clipboard of the browser, or the old copy of the selection where it is refused.
		var legacy = function () {
			field.select();
			try { if ( document.execCommand( 'copy' ) ) { said(); } } catch ( e ) {}
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then( said, legacy );
		} else {
			legacy();
		}
	} );


	// Windows (dialog): a button with data-dialog opens its window; Cancel or a click on the
	// shadow around it closes it, as Escape does. The focus goes back to the button.
	document.addEventListener( 'click', function ( event ) {
		var opener = event.target.closest ? event.target.closest( '.apg-backup-open-dialog' ) : null;
		if ( opener ) {
			var win = document.getElementById( opener.getAttribute( 'data-dialog' ) );
			if ( win && win.showModal ) {
				win.showModal();
			}
			return;
		}
		var closer = event.target.closest ? event.target.closest( '.apg-backup-close-dialog' ) : null;
		if ( closer ) {
			closer.closest( 'dialog' ).close();
			return;
		}
		if ( 'DIALOG' === event.target.nodeName && event.target.classList.contains( 'apg-backup-dialog' ) ) {
			var r = event.target.getBoundingClientRect();
			if ( event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom ) {
				event.target.close();
			}
		}
	} );

	// Confirmation of destructive forms.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		// Without the backup before the restore, the question says so.
		var safety = form.querySelector ? form.querySelector( 'input[name="safety"]' ) : null;
		var ask    = form.getAttribute( safety && ! safety.checked && form.hasAttribute( 'data-confirm-now' ) ? 'data-confirm-now' : 'data-confirm' );
		if ( form.classList && form.classList.contains( 'apg-backup-confirm' ) && ! window.confirm( ask ) ) {
			event.preventDefault();
		}
		// A button that asks on its own (one form with a harmless button and a destructive one).
		var button = event.submitter;
		if ( ! event.defaultPrevented && button && button.hasAttribute( 'data-confirm' ) && ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
			event.preventDefault();
		}
	} );



	// Test of a destination.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.apg-backup-test' ) : null;
		if ( ! button ) {
			return;
		}
		// In the form of a destination, Test sends the form (saves, then tests) when something
		// changed or the destination is new; otherwise it tests what is saved, here.
		var form = button.getAttribute( 'data-form' ) ? document.getElementById( button.getAttribute( 'data-form' ) ) : null;
		if ( form && ( 'new' === button.getAttribute( 'data-id' ) || form.getAttribute( 'data-apg-backup-dirty' ) ) ) {
			return;
		}
		event.preventDefault();
		var id     = button.getAttribute( 'data-id' );
		var result = document.querySelector( '.apg-backup-test-result[data-for="' + id + '"]' );
		result.textContent = cfg.testing;
		button.disabled    = true;
		post( { action: 'apg_backup_test_destination', id: id } ).then( function ( r ) {
			result.textContent = r && r.data ? r.data.message : '';
			result.className   = 'apg-backup-test-result ' + ( r && r.success ? 'is-ok' : 'is-error' );
		} ).catch( function () {
			// No JSON back: the host cut a request that took too long (a server that does not
			// answer), or the session ended. Never a blank: say that there was no answer.
			result.textContent = cfg.no_reply;
			result.className   = 'apg-backup-test-result is-error';
		} ).then( function () {
			button.disabled = false;
		} );
	} );

	// A form of a destination that changed: Test saves it first (see above).
	var destinationForm = document.getElementById( 'apg-backup-destination-form' );
	if ( destinationForm ) {
		var dirty = function () {
			destinationForm.setAttribute( 'data-apg-backup-dirty', '1' );
		};
		destinationForm.addEventListener( 'input', dirty );
		destinationForm.addEventListener( 'change', dirty );
	}
	// Back from "save and test": the test runs on its own.
	var autotest = document.querySelector( '.apg-backup-test[data-autotest]' );
	if ( autotest ) {
		autotest.click();
	}

	// State of the running job.
	var box = document.querySelector( '.apg-backup-status' );
	if ( box ) {
		var wasRunning = ! box.querySelector( '.apg-backup-status-text' ).hidden;
		var tick = function () {
			post( { action: 'apg_backup_status' } ).then( function ( r ) {
				if ( ! r || ! r.success ) {
					return;
				}
				box.querySelector( '.apg-backup-status-text' ).hidden = ! r.data.running;
				box.querySelector( '.apg-backup-cancel' ).hidden      = ! r.data.running;
				box.querySelector( '.apg-backup-running' ).textContent = r.data.text;
				box.querySelector( '.apg-backup-last' ).textContent    = r.data.last;
				Array.prototype.forEach.call( box.querySelectorAll( '.apg-backup-actions button' ), function ( b ) { b.disabled = r.data.running; } );
				if ( wasRunning && ! r.data.running ) {
					window.location.reload();
				}
				wasRunning = r.data.running;
			} );
		};
		window.setInterval( tick, 5000 );
	}

	// Side menu, as in WPOptimizing: the button at its foot folds it to the icons on a computer
	// (remembered; the inline script of the page applies it before painting), and the dark button
	// on top opens it on a phone.
	var sidebar = document.querySelector( '.apg-backup-sidebar' );
	if ( sidebar ) {
		var layout = sidebar.closest( '.apg-backup-layout' );
		var fold   = sidebar.querySelector( '.apg-backup-sidebar-toggle' );
		var mobile = sidebar.querySelector( '.apg-backup-mobile-toggle' );
		var words  = cfg.menu || {};
		var label  = fold.querySelector( '.apg-backup-nav-text' );
		var drawFold = function () {
			var folded = layout.classList.contains( 'is-collapsed' );
			fold.setAttribute( 'aria-expanded', folded ? 'false' : 'true' );
			label.textContent = folded ? words.expand : words.collapse;
			fold.title        = label.textContent;
		};
		var setOpen = function ( open ) {
			layout.classList.toggle( 'is-mobile-open', open );
			mobile.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		};
		layout.classList.add( 'apg-backup-js' );
		fold.hidden = false;
		drawFold();
		fold.addEventListener( 'click', function () {
			var folded = layout.classList.toggle( 'is-collapsed' );
			try { window.localStorage.setItem( 'apgBackupMenu', folded ? 'collapsed' : 'open' ); } catch ( e ) {}
			drawFold();
		} );
		mobile.addEventListener( 'click', function () {
			var open = ! layout.classList.contains( 'is-mobile-open' );
			setOpen( open );
			if ( open ) {
				var first = sidebar.querySelector( '.apg-backup-nav-item.is-active' ) || sidebar.querySelector( '.apg-backup-nav-item' );
				if ( first ) { first.focus(); }
			}
		} );
		// Escape closes the menu of a phone and gives the focus back to its button.
		sidebar.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && layout.classList.contains( 'is-mobile-open' ) ) {
				setOpen( false );
				mobile.focus();
			}
		} );
	}



}() );
