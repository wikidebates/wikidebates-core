/* Shared expansion controls; load the wikitext engine on activation. */
( function () {
	'use strict';
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	if ( WK.wkExpandWikitext ) return;
	var pendingTransport = null;
	var RECENT_CONTRIBUTIONS_LOADING_DELAY = 1000;

	function ensureTransport() {
		if ( typeof WK.wkParseWikitext === 'function' ) return Promise.resolve();
		if ( !pendingTransport ) {
			pendingTransport = WK.wkLoadModules( 'ext.wikidebates.common.wikitextParse' ).then( function () {
				pendingTransport = null;
			}, function ( error ) {
				pendingTransport = null;
				throw error;
			} );
		}
		return pendingTransport;
	}

	/**
	 * Shared UI for two on-demand wikitext expansions. Keep the trigger available
	 * on errors, and allow a real retry instead of replaying a throttled failure.
	 */
	function wkExpandWikitext( button, wrapperClass, dropClass, wikitext, bucket, expectedClass, recentDebates ) {
		var $button = jQuery( button );
		if ( !$button.length || $button.data( 'wk-expand-loading' ) ) return;

		var $wrapper = $button.parent().find( '.' + wrapperClass ).first();
		if ( !$wrapper.length || !wikitext ) return;

		// Both callers share the latest transport bucket. Only the contributions
		// widget should defer its visible feedback; keep portal expansion as is.
		var delayedFeedback = wrapperClass === 'latest-changes-wrapper';
		var $status = $button.next( '.wk-expand-status' );
		var loadingTimer = null;
		var msg = function ( key, fallback ) {
			return typeof WK.wkMsgD === 'function' ? WK.wkMsgD( key, fallback ) : fallback;
		};
		function showStatus( role, text ) {
			if ( !$status.length ) {
				// Put exceptional contributions feedback on its own line.
				$status = jQuery( delayedFeedback ? '<div></div>' : '<span></span>' )
					.addClass( 'wk-expand-status' ).attr( { role: role, 'aria-live': 'polite' } );
				$status.insertAfter( $button );
			}
			$status.attr( 'role', role ).text( text );
		}
		function showLoading() {
			if ( $button[ 0 ].isConnected && $wrapper[ 0 ].isConnected ) {
				showStatus( 'status', msg( 'wk-expand-loading', 'Loading...' ) );
			}
		}
		$button.data( 'wk-expand-loading', true ).attr( {
			'aria-busy': 'true', 'aria-disabled': 'true'
		} ).prop( 'disabled', true );
		if ( delayedFeedback ) {
			// Clear the previous error on retry. Do not insert any status node
			// for a quick successful request, even while the transport loads.
			$status.remove();
			$status = jQuery();
			loadingTimer = W.setTimeout( showLoading, RECENT_CONTRIBUTIONS_LOADING_DELAY );
		} else {
			showLoading();
		}

		return Promise.resolve().then( function () {
			if ( !$button[ 0 ].isConnected ) return;
			if ( !$wrapper[ 0 ].isConnected ) throw new Error( 'wkExpand:missing-target' );
			return ensureTransport();
		} ).then( function () {
			if ( !$button[ 0 ].isConnected ) return null;
			if ( !$wrapper[ 0 ].isConnected ) throw new Error( 'wkExpand:missing-target' );
			return WK.wkParseWikitext( wikitext, bucket, { retry: true, recentDebates: recentDebates } );
		} ).then( function ( html ) {
			if ( html === null ) return;
			if ( !$button[ 0 ].isConnected ) return;
			if ( !$wrapper[ 0 ].isConnected ) throw new Error( 'wkExpand:missing-target' );
			// Parse once in an inert template. Validate the response itself,
			// before moving its original nodes into the live document.
			var doc = $wrapper[ 0 ].ownerDocument;
			var template = doc.createElement( 'template' );
			template.innerHTML = html;
			if ( expectedClass && !template.content.querySelector( '.' + expectedClass ) ) {
				throw new Error( 'wkExpand:invalid-content' );
			}
			var wrapper = doc.createElement( 'div' );
			wrapper.className = wrapperClass;
			var drop = doc.createElement( 'div' );
			drop.className = dropClass + ' show';
			wrapper.appendChild( drop );
			wrapper.appendChild( template.content );
			var fragment = doc.createDocumentFragment();
			fragment.appendChild( wrapper );
			WK.wkReplaceHtml( $wrapper, fragment );
			$button.hide();
			$status.remove();
		} ).catch( function () {
			if ( $button[ 0 ].isConnected ) {
				showStatus( 'alert', msg( 'wk-expand-load-error',
					'Unable to load this content. Select the button again to retry.' ) );
			}
		} ).finally( function () {
			if ( loadingTimer !== null ) W.clearTimeout( loadingTimer );
			if ( !$button[ 0 ].isConnected ) $status.remove();
			$button.removeData( 'wk-expand-loading' ).removeAttr( 'aria-busy aria-disabled' )
				.prop( 'disabled', false );
		} );
	}

	WK.wkExpandWikitext = wkExpandWikitext;
}() );
