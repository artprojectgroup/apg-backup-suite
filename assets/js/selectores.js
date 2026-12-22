/**
 * APG Backup Suite: searchable selectors.
 *
 * Every select with the class apg-backup-select becomes a SelectWoo (or Select2) control with a
 * search box. data-placeholder sets the text shown while nothing is chosen. If neither library
 * loaded, the native select keeps working. Every string reaches the DOM as text.
 *
 * @package APG_Backup_Suite
 */
( function ( $, l10n ) {
	'use strict';

	l10n = l10n || {};

	function text( key ) {
		return function ( args ) {
			var value = l10n[ key ] || '';
			if ( args && 'inputTooShort' === key ) {
				value = value.replace( '%d', args.minimum - args.input.length );
			}
			return value;
		};
	}

	function enhance( $fields ) {
		var init = $.fn.selectWoo || $.fn.select2;
		if ( 'function' !== typeof init ) {
			return;
		}
		$fields.each( function () {
			var $field = $( this );
			if ( $field.hasClass( 'select2-hidden-accessible' ) ) {
				return;
			}
			var settings = {
				width: $field.data( 'width' ) ? String( $field.data( 'width' ) ) : ( $field.prop( 'multiple' ) ? '100%' : 'resolve' ),
				closeOnSelect: ! $field.prop( 'multiple' ),
				language: {
					noResults: text( 'noResults' ),
					searching: text( 'searching' ),
					inputTooShort: text( 'inputTooShort' ),
					removeAllItems: text( 'removeAll' ),
					removeItem: text( 'removeItem' ),
					search: text( 'search' )
				}
			};
			if ( $field.data( 'placeholder' ) ) {
				settings.placeholder = String( $field.data( 'placeholder' ) );
			}
			init.call( $field, settings );
		} );
	}

	$( function () {
		enhance( $( 'select.apg-backup-select' ) );
	} );
}( jQuery, window.apg_backup_selectores ) );
