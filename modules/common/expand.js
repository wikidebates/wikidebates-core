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
		var doc = $button[ 0 ].ownerDocument;
		var restoreFocus = delayedFeedback && doc.activeElement === $button[ 0 ];
		var replacement = null;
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
			// Hiding the trigger is the immediate acknowledgement of activation.
			// A quick success needs no visible intermediate status.
			$button.hide();
			$wrapper.attr( 'aria-busy', 'true' );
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
			var template = doc.createElement( 'template' );
			template.innerHTML = html;
			// A parser-function refusal can arrive inside a successful HTTP
			// response. Do not hide the recent-contributions trigger in that case.
			if ( bucket === 'latest' && !recentDebates && template.content.querySelector( '.error' ) ) {
				throw new Error( 'wkExpand:recent-contributions-unavailable' );
			}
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
			replacement = wrapper;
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
			if ( delayedFeedback ) {
				$wrapper.removeAttr( 'aria-busy' );
				// Restore the original trigger on failure or abandoned insertion.
				if ( !replacement ) $button.show();
				// A hidden keyboard trigger loses focus. Return it to the retry
				// control or the inserted content, without stealing moved focus.
				if ( restoreFocus && ( doc.activeElement === doc.body ||
					doc.activeElement === doc.documentElement || doc.activeElement === $button[ 0 ] ) ) {
					var target = replacement || $button[ 0 ];
					if ( target.isConnected ) {
						if ( replacement ) target.tabIndex = -1;
						target.focus( { preventScroll: true } );
					}
				}
			}
		} );
	}

	WK.wkExpandWikitext = wkExpandWikitext;
}() );
