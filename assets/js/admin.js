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

	// The eye at the end of every field where a password is written. Not in one that comes filled in
	// (the license), nor in that of the notice of the old backups, which has its own (aviso.js).
	document.querySelectorAll( '.wrap.apg-backup input[type="password"]' ).forEach( function ( field ) {
		if ( ! cfg.eye || field.getAttribute( 'value' ) || field.closest( '.apg-backup-phrase-input' ) ) {
			return;
		}
		var box    = document.createElement( 'span' );
		var button = document.createElement( 'button' );
		var icon   = document.createElement( 'span' );
		function show( visible ) {
			var label = visible ? cfg.eye.hide : cfg.eye.show;
			field.type = visible ? 'text' : 'password';
			button.setAttribute( 'aria-label', label );
			button.title   = label;
			icon.className = 'dashicons dashicons-' + ( visible ? 'hidden' : 'visibility' );
		}
		box.className    = 'apg-backup-eye';
		button.className = 'apg-backup-eye-button';
		button.type      = 'button';
		icon.setAttribute( 'aria-hidden', 'true' );
		if ( field.id ) { button.setAttribute( 'aria-controls', field.id ); }
		button.appendChild( icon );
		field.parentNode.insertBefore( box, field );
		box.appendChild( field );
		box.appendChild( button );
		show( false );
		button.addEventListener( 'click', function () {
			show( 'password' === field.type );
			field.focus();
		} );
		// Hidden again before it is sent: the browser would offer it later as a text already written.
		if ( field.form ) { field.form.addEventListener( 'submit', function () { show( false ); } ); }
	} );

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
		testDestination( button );
	} );

	// The window of the test says that it is testing, then the answer and, when it fails, what to
	// try. An answer that comes after the window was closed, or of an older test, is left out.
	var testDialog = document.getElementById( 'apg-backup-test-dialog' );
	var testRound  = 0;
	var testButton = null;

	function testDestination( button ) {
		if ( ! testDialog ) {
			return;
		}
		var round = ++testRound;
		var part  = function ( name ) { return testDialog.querySelector( name ); };
		var again = part( '.apg-backup-test-again' );
		var edit  = part( '.apg-backup-test-edit' );
		var line  = part( '.apg-backup-test-result' );
		var show  = function ( state, text, tips ) {
			line.className = 'apg-backup-test-result is-' + state;
			part( '.spinner' ).classList.toggle( 'is-active', 'busy' === state );
			part( '.dashicons' ).className = 'dashicons' + ( 'ok' === state ? ' dashicons-yes-alt' : ( 'error' === state ? ' dashicons-warning' : '' ) );
			part( '.apg-backup-test-text' ).textContent = text;
			var list = part( '.apg-backup-test-tips ul' );
			list.textContent = '';
			( tips || [] ).forEach( function ( tip ) {
				var item = document.createElement( 'li' );
				item.textContent = tip;
				list.appendChild( item );
			} );
			part( '.apg-backup-test-tips' ).hidden = ! list.children.length;
			again.hidden = 'error' !== state;
			edit.hidden  = 'error' !== state || ! button.getAttribute( 'data-edit' );
		};
		testButton = button;
		part( 'h2' ).textContent = ( cfg.tested || '%s' ).replace( '%s', function () { return button.getAttribute( 'data-name' ) || ''; } );
		if ( button.getAttribute( 'data-edit' ) ) {
			edit.setAttribute( 'href', button.getAttribute( 'data-edit' ) );
		}
		// "Test again" hides while it tests: the focus does not get lost with it.
		if ( testDialog.open ) {
			part( '.apg-backup-close-dialog' ).focus();
		}
		show( 'busy', cfg.testing );
		if ( ! testDialog.open ) {
			testDialog.showModal();
		}
		post( { action: 'apg_backup_test_destination', id: button.getAttribute( 'data-id' ) } ).then( function ( r ) {
			if ( round === testRound ) {
				var data = r && r.data ? r.data : {};
				show( r && r.success ? 'ok' : 'error', data.message || cfg.no_reply, data.tips );
			}
		} ).catch( function () {
			// No JSON back: the host cut a request that took too long (a server that does not
			// answer), or the session ended. Never a blank: say that there was no answer.
			if ( round === testRound ) {
				show( 'error', cfg.no_reply );
			}
		} );
	}
	if ( testDialog ) {
		testDialog.addEventListener( 'close', function () { ++testRound; } );
		testDialog.querySelector( '.apg-backup-test-again' ).addEventListener( 'click', function () { testDestination( testButton ); } );
	}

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
		// Once: reloading the page would open the window of the test again.
		if ( window.history.replaceState && window.URL ) {
			var clean = new URL( window.location.href );
			clean.searchParams.delete( 'test' );
			window.history.replaceState( null, '', clean.toString() );
		}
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
				Array.prototype.forEach.call( box.querySelectorAll( '.apg-backup-actions button' ), function ( b ) { b.disabled = r.data.blocked; } );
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
