/*	Wikidébats — boot Vector */
( function () {
	'use strict';

	try {
		var skin = mw && mw.config ? mw.config.get( 'skin' ) : '';
		if ( skin !== 'vector-2022' && skin !== 'vector' ) return;
	} catch ( e ) {}

	var D = document;
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	var contentFeatures = [
		{ selector: '.hover-map, .hover-wikipedia, .hover-link', module: 'ext.wikidebates.features.hover' },
		{ selector: '.reference', module: 'ext.wikidebates.vector.refTooltips' }
	];

	function wkRemoveSomeTooltipsIn( root ) {
		var el = root && root.nodeType ? root : D;
		var nodes, i;

		try {
			nodes = el.querySelectorAll( '.hover-map a[title], .hover-link a[title]' );
		} catch ( e ) {
			return;
		}

		for ( i = 0; i < nodes.length; i++ ) {
			nodes[ i ].removeAttribute( 'title' );
		}
	}

	function onContent( root ) {
		WK.wkDetectFeatures( root, contentFeatures );
		// These attributes can be inserted again after the hover module loads.
		if ( WK.wkHasIn( root, '.hover-map a[title], .hover-link a[title]' ) ) {
			WK.wkIdle( function () { wkRemoveSomeTooltipsIn( root ); } );
		}
	}

	function initPageFeatures() {
		/*	NS0 view : Vector UI */
		try {
			if ( typeof WK.wkIsNs === 'function' && typeof WK.wkIsView === 'function' && WK.wkIsNs( 0 ) && WK.wkIsView() ) {
				WK.wkLoadOnce( 'ext.wikidebates.vector.headerButtons' );
				WK.wkLoadOnce( 'ext.wikidebates.vector.ns0.idleTooltips', true );
			}
		} catch ( e2 ) {}
	}

	function init() {
		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:vector:booted' ) ) return;
		}

		initPageFeatures();
		WK.wkBindContentScan( onContent );
	}

	function boot() {
		// ResourceLoader has already installed the common messages.
		try { init(); } catch ( e ) { console.error( 'WK Vector boot failed', e ); }
	}

	if ( D.readyState === 'loading' ) D.addEventListener( 'DOMContentLoaded', boot, { once: true } );
	else boot();

}() );
