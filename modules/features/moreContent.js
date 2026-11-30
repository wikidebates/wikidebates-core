/*	Wikidébats — more (commun) */
( function () {
	'use strict';

	var D = document;
	var $D = jQuery( D );
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	var WK_OPEN = '{{';
	var WK_CLOSE = '}}';
	var WK_SEP = '|';

	function moreContentCall() {
		if ( !WK.wkOnce( 'wkMoreInit' ) ) return;

		$D.on( 'click.wkMore', '.more-content-button', function () {
			var ds = this.dataset || null;
			// Native recent-portal buttons carry a bounded snapshot of public IDs,
			// not a template name, property value or arbitrary wikitext.
			if ( ds && ds.recentDebates ) {
				var mode = ds.recentDebates;
				var ids = ds.recentDebatesIds || '';
				if ( ( mode !== 'modified' && mode !== 'created' ) ||
					!/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9})*$/.test( ids ) ||
					ids.split( ',' ).length > ( mode === 'modified' ? 6 : 15 ) ) return;
				var nativeQuery = WK_OPEN + '#recentdebates:' + mode + '|view=extra|ids=' + ids + WK_CLOSE;
				// Reuse the nonpersistent recent-contribution bucket and retry UI.
				WK.wkExpandWikitext( this, 'more-content-wrapper', 'more-content-drop',
					nativeQuery, 'latest', 'wk-recent-debates-extra' );
				return;
			}

			// Other wiki pages may still use the generic additional-content button.
			WK.wkWarmI18nCaches();
			var page = ds && ds.page ? ds.page : jQuery( this ).data( 'page' );
			if ( !page ) return;

			var query = WK_OPEN + WK.WK_T.more + WK_SEP + WK.WK_P.page + ' = ' + page + WK_CLOSE;
			WK.wkExpandWikitext( this, 'more-content-wrapper', 'more-content-drop', query, 'more' );
		} );
	}

	WK.moreContentCall = moreContentCall;

	try { moreContentCall(); } catch ( e ) {}

}() );
