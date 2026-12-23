/* Wikidebates — Minerva reading sibling lookup and prefetch */
( function () {
	'use strict';

	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	var M = WK.minervaReading;

	// Give the displayed argument a quiet interval before optional neighbor
	// requests. Explicit touch previews still start without this delay.
	var neighborDelay = 750;

	M.createNavigation = function ( ui ) {
		var neighborTimer = null;
		function getListEls() {
			var list = ui.siblings.querySelector( '.wk-reading-siblings__list' );
			if ( !list ) return null;

			var items = list.querySelectorAll( '.wk-reading-siblings__item' );
			if ( !items || !items.length ) return null;

			return Array.prototype.slice.call( items );
		}

		function getCurrentIndex( items ) {
			for ( var i = 0; i < items.length; i++ ) {
				var t = items[ i ].querySelector( '.wk-reading-siblings__title' );
				if ( t && t.classList.contains( 'is-current' ) ) return i;
			}
			return -1;
		}

		function openByIndex( items, idx ) {
			if ( idx < 0 || idx >= items.length ) return false;

			var a = items[ idx ].querySelector( 'a.wk-reading-siblings__link[data-page]' );
			if ( !a ) return false;

			a.click();
			return true;
		}

		function getSiblingTargets() {
			var items = getListEls();
			if ( !items || !items.length ) return { prev: '', next: '' };

			var cur = getCurrentIndex( items );
			if ( cur === -1 ) return { prev: '', next: '' };

			function getPageAt( idx ) {
				if ( idx < 0 || idx >= items.length ) return '';
				var a = items[ idx ].querySelector( 'a.wk-reading-siblings__link[data-page]' );
				return a ? ( a.getAttribute( 'data-page' ) || '' ) : '';
			}

			return {
				prev: getPageAt( cur - 1 ),
				next: getPageAt( cur + 1 )
			};
		}

		function prefetchPage( page ) {
			if ( !page ) return;
			WK.wkReadingPrefetchPage( page ).catch( function () {
				// Speculative failures/cancellations are silent; a click can retry.
			} );
		}

		function prefetchSiblings() {
			if ( !ui.root || !ui.root.isConnected || !document.documentElement.classList.contains( 'wk-reading-active' ) ) return;
			// Automatic neighbor requests are optional; an actual swipe or click is not.
			if ( !WK.wkReadingCanPrefetch() ) return;
			var t = getSiblingTargets();
			if ( t.next ) prefetchPage( t.next );
			if ( t.prev ) prefetchPage( t.prev );
		}

		function scheduleSiblings( openSeq ) {
			if ( neighborTimer !== null ) W.clearTimeout( neighborTimer );
			neighborTimer = W.setTimeout( function () {
				neighborTimer = null;
				if ( !WK.WK_READING || WK.WK_READING.state._wkOpenSeq !== openSeq ||
					!ui.root.isConnected || ui.root.hasAttribute( 'data-wk-reading-activity' ) ||
					ui.content.hasAttribute( 'aria-busy' ) || document.visibilityState === 'hidden' ) return;
				prefetchSiblings();
			}, neighborDelay );
		}

		function getSiblingTitleByPage( page ) {
			if ( !page || !ui.siblings ) return '';

			var links = ui.siblings.querySelectorAll( 'a.wk-reading-siblings__link[data-page]' );
			for ( var i = 0; i < links.length; i++ ) {
				if ( links[ i ].getAttribute( 'data-page' ) === page ) {
					return ( links[ i ].textContent || '' ).replace( /\s+/g, ' ' ).trim();
				}
			}

			// The current label is a fallback only for the current page, not an
			// unknown destination or a neighbor removed by a later navigation.
			if ( WK.WK_READING && WK.WK_READING.state._wkCurrentPage === page ) {
				var cur = ui.siblings.querySelector( '.wk-reading-siblings__title.is-current .wk-reading-siblings__current' );
				if ( cur ) return ( cur.textContent || '' ).replace( /\s+/g, ' ' ).trim();
			}

			return '';
		}

		return {
			getListEls: getListEls, getCurrentIndex: getCurrentIndex, openByIndex: openByIndex,
			getSiblingTargets: getSiblingTargets, prefetchPage: prefetchPage,
			prefetchSiblings: prefetchSiblings, scheduleSiblings: scheduleSiblings,
			getSiblingTitleByPage: getSiblingTitleByPage
		};
	};

}() );
