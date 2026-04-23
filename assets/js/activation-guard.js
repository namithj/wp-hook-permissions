/**
 * WP Hook Permissions — Activation Guard
 *
 * Intercepts plugin/theme "Activate" link clicks on plugins.php and themes.php,
 * shows a hook-review modal, and only proceeds with activation once the user
 * has reviewed (and optionally adjusted) the Allow/Deny choices.
 *
 * Flow:
 *  1. User clicks "Activate".
 *  2. JS intercepts, prevents default navigation.
 *  3. AJAX preflight: fetch hook list for the item.
 *  4. Modal opens with the hook table.
 *  5. "Accept & Activate" → AJAX save permissions → server returns signed URL.
 *  6. JS redirects to that URL → activation proceeds normally.
 *  7. "Go Back" → modal closes, nothing changes.
 */

/* global wphpGuard, jQuery */
( function ( $ ) {
	'use strict';

	var guard = window.wphpGuard || {};
	var $modal = null;
	var $overlay = null;

	// -----------------------------------------------------------------------
	// Init
	// -----------------------------------------------------------------------

	function init() {
		buildModal();
		bindActivateLinks();
		showBlockedNotice();
	}

	// -----------------------------------------------------------------------
	// Modal structure
	// -----------------------------------------------------------------------

	function buildModal() {
		var html = [
			'<div class="wphp-guard-overlay" role="dialog" aria-modal="true" aria-labelledby="wphp-modal-title" style="display:none">',
			'  <div class="wphp-guard-modal">',
			'    <div class="wphp-guard-modal__header">',
			'      <h2 id="wphp-modal-title"></h2>',
			'    </div>',
			'    <div class="wphp-guard-modal__body"></div>',
			'    <div class="wphp-guard-modal__footer">',
			'      <button type="button" class="button wphp-btn-back"></button>',
			'      <button type="button" class="button button-primary wphp-btn-activate" disabled></button>',
			'    </div>',
			'  </div>',
			'</div>',
		].join( '' );

		$overlay = $( html );
		$modal   = $overlay.find( '.wphp-guard-modal' );

		$( 'body' ).append( $overlay );

		// Close on backdrop click.
		$overlay.on( 'click', function ( e ) {
			if ( $( e.target ).hasClass( 'wphp-guard-overlay' ) ) {
				closeModal();
			}
		} );

		// Close on Escape.
		$( document ).on( 'keydown', function ( e ) {
			if ( 27 === e.which && $overlay.is( ':visible' ) ) {
				closeModal();
			}
		} );

		$overlay.find( '.wphp-btn-back' ).on( 'click', closeModal );
	}

	// -----------------------------------------------------------------------
	// Link interception
	// -----------------------------------------------------------------------

	function bindActivateLinks() {
		// Delegate so dynamically inserted rows (plugin auto-updates) are caught too.
		$( document ).on( 'click', 'a[href*="action=activate"]', function ( e ) {
			var href = $( this ).attr( 'href' ) || '';

			// Ignore links that already carry our token (post-AJAX redirect).
			if ( href.indexOf( 'wphp_token=' ) !== -1 ) {
				return;
			}

			var parsed = parseActivationHref( href );
			if ( ! parsed ) {
				return;
			}

			e.preventDefault();
			openModal( parsed.itemType, parsed.item );
		} );
	}

	/**
	 * Parses the item type and identifier from a WP activation link.
	 *
	 * @param  {string} href
	 * @return {{ itemType: string, item: string }|null}
	 */
	function parseActivationHref( href ) {
		var qs = href.split( '?' )[ 1 ] || '';
		var params = parseQueryString( qs );

		if ( params.plugin ) {
			return { itemType: 'plugin', item: decodeURIComponent( params.plugin ) };
		}

		if ( params.stylesheet ) {
			return { itemType: 'theme', item: decodeURIComponent( params.stylesheet ) };
		}

		return null;
	}

	// -----------------------------------------------------------------------
	// Modal open / close
	// -----------------------------------------------------------------------

	function openModal( itemType, item ) {
		var title = guard.i18n.modalTitle || 'Hook Permissions Review';

		$overlay.find( '#wphp-modal-title' ).text( title );
		$overlay.find( '.wphp-guard-modal__body' ).html(
			'<p class="wphp-guard-loading">' + esc( guard.i18n.loading ) + '</p>'
		);
		$overlay.find( '.wphp-btn-back' ).text( guard.i18n.goBack ).prop( 'disabled', false );
		$overlay.find( '.wphp-btn-activate' ).text( guard.i18n.activate ).prop( 'disabled', true );

		$overlay.show();
		$overlay.find( '.wphp-btn-back' ).trigger( 'focus' );

		// Fetch hook list.
		$.ajax( {
			url: guard.ajaxUrl,
			method: 'POST',
			data: {
				action: guard.isThemes ? 'wphp_preflight' : 'wphp_preflight',
				_ajax_nonce: guard.nonce,
				item_type: itemType,
				item: item,
			},
			success: function ( response ) {
				if ( response.success ) {
					renderHookTable( response.data.hooks );
					bindActivateButton( itemType, item );
					$overlay.find( '.wphp-btn-activate' ).prop( 'disabled', false );
				} else {
					var msg = ( response.data && response.data.message )
						? response.data.message
						: guard.i18n.errorLoad;
					showBodyError( msg );
				}
			},
			error: function () {
				showBodyError( guard.i18n.errorLoad );
			},
		} );
	}

	function closeModal() {
		$overlay.hide();
		$overlay.find( '.wphp-guard-modal__body' ).html( '' );
		$overlay.find( '.wphp-btn-activate' ).off( 'click' ).prop( 'disabled', true );
	}

	// -----------------------------------------------------------------------
	// Hook table rendering
	// -----------------------------------------------------------------------

	function renderHookTable( hooks ) {
		var $body = $overlay.find( '.wphp-guard-modal__body' );

		if ( ! hooks || ! hooks.length ) {
			$body.html( '<p>' + esc( guard.i18n.noHooks ) + '</p>' );
			return;
		}

		var rows = '';
		var currentGroup = null;

		hooks.forEach( function ( h ) {
			// Group separator row.
			if ( h.group !== currentGroup ) {
				currentGroup = h.group;
				rows += '<tr class="wphp-group-row"><td colspan="4">' + esc( currentGroup ) + '</td></tr>';
			}

			var checked = h.allowed ? ' checked' : '';
			rows += '<tr>';
			rows += '<td><code class="wphp-callback">' + esc( h.hook ) + '</code>';

			if ( h.type ) {
				rows += ' <span class="wphp-hook-type">(' + esc( h.type ) + ')</span>';
			}

			rows += '</td>';
			rows += '<td>' + esc( h.group ) + '</td>';
			rows += '<td class="wphp-note">';

			if ( h.core_desc ) {
				rows += '<span class="wphp-note-core">' + esc( h.core_desc ) + '</span>';
			}

			if ( h.author_note ) {
				rows += '<span class="wphp-note-author"><strong>' + esc( guard.i18n.authorNote ) + '</strong> ' + esc( h.author_note ) + '</span>';
			}

			rows += '</td>';
			rows += '<td class="wphp-perm-cell">';
			rows += '<label class="wphp-perm-label">';
			rows += '<input type="checkbox" class="wphp-perm-check" data-hook="' + escAttr( h.hook ) + '" value="1"' + checked + '> ';
			rows += esc( guard.i18n.colAllow );
			rows += '</label>';
			rows += '</td>';
			rows += '</tr>';
		} );

		var html = '<div class="notice notice-warning wphp-guard-notice inline">';
		html += '<p>' + esc( guard.i18n.warningNote ) + '</p>';
		html += '</div>';
		html += '<table class="widefat wphp-table wphp-guard-table">';
		html += '<thead><tr>';
		html += '<th>' + esc( guard.i18n.colHook ) + '</th>';
		html += '<th>' + esc( guard.i18n.colGroup ) + '</th>';
		html += '<th>' + esc( guard.i18n.colNote ) + '</th>';
		html += '<th>' + esc( guard.i18n.colAllow ) + '</th>';
		html += '</tr></thead>';
		html += '<tbody>' + rows + '</tbody>';
		html += '</table>';

		$body.html( html );
	}

	// -----------------------------------------------------------------------
	// Accept & Activate
	// -----------------------------------------------------------------------

	function bindActivateButton( itemType, item ) {
		$overlay.find( '.wphp-btn-activate' ).off( 'click' ).on( 'click', function () {
			var $btn = $( this );
			$btn.prop( 'disabled', true ).text( guard.i18n.activating );

			// Collect current Allow/Deny state.
			var permissions = {};
			$overlay.find( '.wphp-perm-check' ).each( function () {
				var hook = $( this ).data( 'hook' );
				permissions[ hook ] = $( this ).is( ':checked' ) ? 1 : 0;
			} );

			$.ajax( {
				url: guard.ajaxUrl,
				method: 'POST',
				data: {
					action: 'wphp_activate',
					_ajax_nonce: guard.nonce,
					item_type: itemType,
					item: item,
					permissions: permissions,
				},
				success: function ( response ) {
					if ( response.success && response.data && response.data.redirect ) {
						window.location.href = response.data.redirect;
					} else {
						var msg = ( response.data && response.data.message )
							? response.data.message
							: guard.i18n.errorLoad;
						showBodyError( msg );
						$btn.prop( 'disabled', false ).text( guard.i18n.activate );
					}
				},
				error: function () {
					showBodyError( guard.i18n.errorLoad );
					$btn.prop( 'disabled', false ).text( guard.i18n.activate );
				},
			} );
		} );
	}

	// -----------------------------------------------------------------------
	// Blocked-activation notice
	// -----------------------------------------------------------------------

	/**
	 * Surfaces a notice when a direct activation was blocked by the server.
	 */
	function showBlockedNotice() {
		if ( window.location.search.indexOf( 'wphp_guard_required=1' ) === -1 ) {
			return;
		}

		var $notice = $(
			'<div class="notice notice-warning is-dismissible">' +
			'<p>' + esc( guard.i18n.guardBlocked ) + '</p>' +
			'</div>'
		);

		var $heading = $( '.wrap h1, .wrap h2' ).first();

		if ( $heading.length ) {
			$heading.after( $notice );
		} else {
			$( '.wrap' ).prepend( $notice );
		}
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	function showBodyError( msg ) {
		$overlay.find( '.wphp-guard-modal__body' ).html(
			'<div class="notice notice-error inline"><p>' + esc( msg ) + '</p></div>'
		);
	}

	/** Minimal HTML-escape. */
	function esc( str ) {
		return $( '<div>' ).text( String( str ) ).html();
	}

	/** Minimal attribute-value escape. */
	function escAttr( str ) {
		return String( str )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	/** Parses a query string into a plain object. */
	function parseQueryString( qs ) {
		var result = {};

		if ( ! qs ) {
			return result;
		}

		qs.split( '&' ).forEach( function ( pair ) {
			var idx = pair.indexOf( '=' );

			if ( idx === -1 ) {
				result[ decodeURIComponent( pair ) ] = '';
			} else {
				result[ decodeURIComponent( pair.slice( 0, idx ) ) ] = pair.slice( idx + 1 );
			}
		} );

		return result;
	}

	// -----------------------------------------------------------------------
	// Boot
	// -----------------------------------------------------------------------

	$( document ).ready( init );
} )( jQuery );
