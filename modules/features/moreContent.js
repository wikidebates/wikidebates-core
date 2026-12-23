/*	Wikidébats — more (commun) */
( function () {
	'use strict';

	var D = document;
	var $D = jQuery( D );
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	var WK_OPEN = '{{';
	var WK_CLOSE = '}}';

	function moreContentCall() {
		if ( !WK.wkOnce( 'wkMoreInit' ) ) return;

		$D.on( 'click.wkMore', '.more-content-button[data-recent-debates]', function () {
			var ds = this.dataset;
			if ( !ds ) return;
			// Native recent-portal buttons carry a bounded snapshot of public IDs,
			// not a template name, property value or arbitrary wikitext.
			var mode = ds.recentDebates;
			var ids = ds.recentDebatesIds || '';
			if ( ( mode !== 'modified' && mode !== 'created' ) ||
				!/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9})*$/.test( ids ) ||
				ids.split( ',' ).length > ( mode === 'modified' ? 6 : 15 ) ) return;
			var snapshot = ids.split( ',' );
			if ( new Set( snapshot ).size !== snapshot.length || snapshot.some( function ( id ) { return Number( id ) > 4294967295; } ) ) return;
			// Keep the legacy expression as the internal expansion key and for
			// older already-loaded JS; the current transport only sends mode/IDs.
			var nativeQuery = WK_OPEN + '#recentdebates:' + mode + '|view=extra|ids=' + ids + WK_CLOSE;
			// Reuse the nonpersistent recent-contribution bucket and retry UI.
			WK.wkExpandWikitext( this, 'more-content-wrapper', 'more-content-drop',
				nativeQuery, 'latest', 'wk-recent-debates-extra', { mode: mode, ids: ids } );
		} );
	}

	WK.moreContentCall = moreContentCall;

	try { moreContentCall(); } catch ( e ) {}

}() );
