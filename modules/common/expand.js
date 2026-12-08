/* Shared expansion controls; load the wikitext engine on activation. */
( function () {
	'use strict';
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	if ( WK.wkExpandWikitext ) return;

	/**
	 * Shared UI for two on-demand wikitext expansions. Keep the trigger available
	 * on errors, and allow a real retry instead of replaying a throttled failure.
	 */
	function wkExpandWikitext( button, wrapperClass, dropClass, wikitext, bucket, expectedClass ) {
		var $button = jQuery( button );
		if ( !$button.length || $button.data( 'wk-expand-loading' ) ) return;

		var $wrapper = $button.parent().find( '.' + wrapperClass ).first();
		if ( !$wrapper.length || !wikitext ) return;

		var $status = $button.next( '.wk-expand-status' );
		if ( !$status.length ) {
			$status = jQuery( '<span class="wk-expand-status" role="status" aria-live="polite"></span>' );
			$status.insertAfter( $button );
		}
		var msg = function ( key, fallback ) {
			return typeof WK.wkMsgD === 'function' ? WK.wkMsgD( key, fallback ) : fallback;
		};
		$button.data( 'wk-expand-loading', true ).attr( {
			'aria-busy': 'true', 'aria-disabled': 'true'
		} ).prop( 'disabled', true );
		$status.attr( 'role', 'status' ).text( msg( 'wk-expand-loading', 'Loading...' ) );

		return Promise.resolve().then( function () {
			if ( typeof WK.wkParseWikitext !== 'function' ) {
				return WK.wkLoadModules( 'ext.wikidebates.common.wikitextParse' );
			}
		} ).then( function () {
			if ( !$button[ 0 ].isConnected || !$wrapper[ 0 ].isConnected ) return null;
			return WK.wkParseWikitext( wikitext, bucket, { retry: true } );
		} ).then( function ( html ) {
			if ( html === null ) return;
			if ( !$button[ 0 ].isConnected ) return;
			if ( !$wrapper[ 0 ].isConnected ) throw new Error( 'wkExpand:missing-target' );
			if ( expectedClass && !new W.DOMParser().parseFromString( html, 'text/html' ).getElementsByClassName( expectedClass ).length ) {
				throw new Error( 'wkExpand:invalid-content' );
			}
			WK.wkReplaceHtml( $wrapper, '<div class="' + wrapperClass + '"><div class="' +
				dropClass + ' show"></div>' + html + '</div>' );
			$button.hide();
			$status.remove();
		} ).catch( function () {
			if ( $button[ 0 ].isConnected ) {
				$status.attr( 'role', 'alert' ).text( msg( 'wk-expand-load-error',
					'Unable to load this content. Select the button again to retry.' ) );
			}
		} ).then( function () {
			$button.removeData( 'wk-expand-loading' ).removeAttr( 'aria-busy aria-disabled' )
				.prop( 'disabled', false );
		} );
	}

	WK.wkExpandWikitext = wkExpandWikitext;
}() );
