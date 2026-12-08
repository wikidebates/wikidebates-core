/*	Wikidébats — NS0 view (idle) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var $ = jQuery;
	var $D = $( D );

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	function latestChangesCall() {
		if ( !WK.wkOnce( 'wkLatestInit' ) ) return;

		$D.on( 'click.wkLatest', '.latest-changes-button.mw-ui-button', function () {
			// The title and trigger share a CSS class. Only the clicked trigger is used.
			WK.wkWarmI18nCaches();

			var ds = this.dataset || null;
			var page = ds && ds.page ? ds.page : jQuery( this ).data( 'page' );
			if ( !page ) return;

			var query = '{{#recentdebatechanges: page=' + page + '|limit=100}}';
			var button = this;
			if ( typeof WK.wkExpandWikitext === 'function' ) {
				WK.wkExpandWikitext( button, 'latest-changes-wrapper', 'latest-changes-drop', query, 'latest' );
				return;
			}
			// Prevent duplicate activation during the first module load.
			if ( button.getAttribute( 'aria-busy' ) === 'true' ) return;
			button.setAttribute( 'aria-busy', 'true' );
			WK.wkLoadModules( 'ext.wikidebates.common.wikitextParse' ).then( function () {
				button.removeAttribute( 'aria-busy' );
				if ( button.isConnected ) WK.wkExpandWikitext( button, 'latest-changes-wrapper', 'latest-changes-drop', query, 'latest' );
			}, function () {
				button.removeAttribute( 'aria-busy' );
				if ( button.isConnected ) {
					var status = $( button ).next( '.wk-expand-status' );
					if ( !status.length ) status = $( '<span class="wk-expand-status" role="alert"></span>' ).insertAfter( button );
					status.text( WK.wkMsgD( 'wk-expand-load-error', 'Unable to load this content. Select the button again to retry.' ) );
				}
			} );
		} );
	}

	function loadReadingUiForSkin() {
		try {
			var skin = mw && mw.config ? mw.config.get( 'skin' ) : '';
			if ( skin !== 'minerva' && skin !== 'vector' && skin !== 'vector-2022' ) return;
			var module = WK.wkReadingUiModule( skin );
			if ( module ) mw.loader.load( module );
		} catch ( e ) {}
	}

	function bindBoutonAjouterNavCapture() {
		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:navcapture' ) ) return;
		}

		D.addEventListener( 'click', function ( e ) {
			var btn = e && e.target && e.target.closest ? e.target.closest( '.bouton-ajouter' ) : null;
			if ( !btn ) return;

			if ( e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button === 1 ) return;

			var a = btn.querySelector( 'a.wk-js-nav' ) || btn.querySelector( 'a[href]' );
			if ( !a ) return;

			var url = a.getAttribute( 'data-href' ) || a.getAttribute( 'href' ) || '';
			if ( !url || url === 'javascript:void(0)' ) return;

			e.preventDefault();
			e.stopPropagation();

			W.location.assign( url );
		}, true );
	}

	function init() {
		try {
			if ( typeof WK.wkIsNs === 'function' && typeof WK.wkIsView === 'function' ) {
				if ( !WK.wkIsNs( 0 ) || !WK.wkIsView() ) return;
			}
		} catch ( e ) {}

		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:view:ns0:idle:init' ) ) return;
		}

		try { latestChangesCall(); } catch ( e1 ) {}
		try { loadReadingUiForSkin(); } catch ( e2 ) {}
		try { bindBoutonAjouterNavCapture(); } catch ( e3 ) {}
		try {
			$D.on( 'click', 'ul.argument-list .bandeau-avertissement', function ( e ) {
				e.stopPropagation();
			} );
		} catch ( e4 ) {}

		/*	autoId est une dépendance de ce module : son IIFE s'exécute à l'import */
	}

	WK.latestChangesCall = latestChangesCall;

	init();

}() );
