/*	Wikidébats — scan/dispatch (commun) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var $ = jQuery;

	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	var contentFeatures = [
		{ selector: '.fr-collapsible', module: 'ext.wikidebates.features.frCollapsible' },
		{ selector: '.more-content-button[data-recent-debates]', module: 'ext.wikidebates.features.moreContent' },
		{ selector: '.smw-highlighter', module: 'ext.wikidebates.features.smwTooltips' },
		{ selector: '.wk-help-tooltip', module: 'ext.wikidebates.features.helpTooltips' }
	];

	function bindOngletExterne() {
		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:ongletExterne' ) ) return;
		}

		$( D ).on( 'click', '.onglet-externe a', function () {
			var a = this;

			if ( a.getAttribute( 'target' ) !== '_blank' ) {
				a.setAttribute( 'target', '_blank' );
			}

			if ( a.relList && a.relList.add ) {
				a.relList.add( 'noopener' );
			} else {
				var rel = ( a.getAttribute( 'rel' ) || '' );
				if ( !/\bnoopener\b/.test( rel ) ) {
					a.setAttribute( 'rel', ( rel ? rel + ' ' : '' ) + 'noopener' );
				}
			}
		} );
	}

	function scanAndDispatch( root ) {
		WK.wkDetectFeatures( root, contentFeatures );
	}

	function initPageFeatures() {
		/*	FormEdit (module séparé) */
		try {
			if ( typeof WK.wkIsFormEdit === 'function' && WK.wkIsFormEdit() ) {
				WK.wkLoadOnce( 'ext.wikidebates.features.editForm' );
			}
		} catch ( e2 ) {}

		/*	NS0 view : features communes (contenu) */
		try {
			if ( typeof WK.wkIsNs === 'function' && typeof WK.wkIsView === 'function' && WK.wkIsNs( 0 ) && WK.wkIsView() ) {
				WK.wkLoadOnce( 'ext.wikidebates.view.ns0' );
				WK.wkLoadOnce( 'ext.wikidebates.view.ns0.idle', true );
			}
		} catch ( e3 ) {}
	}

	function boot() {
		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:scan:booted' ) ) return;
		}

		bindOngletExterne();
		initPageFeatures();
		WK.wkBindContentScan( scanAndDispatch );
	}

	if ( D.readyState === 'loading' ) D.addEventListener( 'DOMContentLoaded', boot, { once: true } );
	else boot();
	
}() );
