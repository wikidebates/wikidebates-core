/*	Wikidébats — boot Minerva */
( function () {
	'use strict';

	var W = window;
	var D = document;

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	/*	Minerva uniquement */
	function isMinerva() {
		try {
			var skin = ( mw && mw.config ) ? mw.config.get( 'skin' ) : '';
			return ( skin === 'minerva' || skin === 'minervaneue' || skin === 'minervaNeue' );
		} catch ( e ) {}
		return false;
	}
	if ( !isMinerva() ) return;

	/*	Helpers */
	function once( key, fn ) {
		if ( !WK.wkOnce( key ) ) return;
		if ( fn ) fn();
	}

	function env() {
		if ( typeof WK.wkEnv === 'function' ) return WK.wkEnv();
		return {
			action: ( D.body && D.body.classList.contains( 'action-view' ) ) ? 'view' : '',
			isFormEdit: !!D.querySelector( '.mw-special-FormEdit, .mw-editable.action-formedit' )
		};
	}

	function preloadVE_Minerva() {
		once( 'wk:minerva:common:ve-preload', function () {
			var e = env();
			if ( e.action !== 'view' ) return;
			if ( !e.isFormEdit ) return;

			var hasVEField = !!D.querySelector(
				'#pfForm .ve-area-wrapper textarea.visualeditor,' +
				'form#pfForm .ve-area-wrapper textarea.visualeditor,' +
				'.ve-area-wrapper textarea.visualeditor'
			);
			if ( !hasVEField ) return;

			// The PageForms provider already starts the real mobile VE platform
			// near the viewport or on focus. Preloading the article editor here
			// bypasses that lazy policy even for an offscreen form field.
			// Keep the legacy path for older providers and explicit eager mode.
			if ( mw.config.get( 'wgVEForAllLazyPageForms' ) === true &&
				D.querySelector( '#pfForm textarea.visualeditor' ) &&
				mw.loader.getState( 'ext.veforall.main' ) !== null &&
				mw.loader.getState( 'ext.veforall.core.mobile' ) !== null &&
				mw.loader.getState( 'ext.visualEditor.core.mobile' ) !== null ) {
				return;
			}

			var modules = [
				'ext.visualEditor.targetLoader',
				'ext.visualEditor.core',
				'ext.visualEditor.core.mobile',
				'ext.visualEditor.mediawiki',
				'ext.visualEditor.mwcore',
				'ext.visualEditor.base',
				'ext.visualEditor.mobileArticleTarget'
			];

			var available = modules.filter( function ( m ) {
				return mw.loader.getState( m ) !== null;
			} );

			if ( available.length ) mw.loader.load( available );

			mw.loader.using( [ 'ext.visualEditor.core' ].concat( available ) ).then( function () {
				if ( W.ve && !ve.ui.MobileWindowManager && ve.ui.SurfaceWindowManager ) {
					ve.ui.MobileWindowManager = ve.ui.SurfaceWindowManager;
				}
			} );
		} );
	}

	function lazyMenu_Minerva() {
		function hasNativeMenu() {
			return !!D.querySelector( '#mw-mf-page-left[data-wk-native-menu="1"]' );
		}
		// Fresh native HTML needs neither the listener nor the legacy module.
		if ( hasNativeMenu() ) return;
		once( 'wk:minerva:menu:lazy', function () {
			var btn = D.getElementById( 'mw-mf-main-menu-button' );
			if ( !btn ) return;

			var loading = null;
			function loadFallback() {
				if ( typeof WK.wkApplyMinervaMenuPatches === 'function' ) return Promise.resolve();
				if ( !loading ) {
					loading = WK.wkLoadModules( 'ext.wikidebates.minerva.menuFallback' ).then( function () {
						loading = null;
						if ( typeof WK.wkApplyMinervaMenuPatches !== 'function' ) {
							throw new Error( 'WK Minerva menu fallback unavailable' );
						}
					}, function ( error ) {
						loading = null;
						throw error;
					} );
				}
				return loading;
			}

			function findMenu() {
				var menu = D.getElementById( 'mw-mf-page-left' );
				return menu && menu.querySelector( 'ul#p-navigation, ul#p-interaction' ) ? menu : null;
			}

			var pending = null, applying = false;
			var onOpen = function () {
				if ( applying || ( pending && pending.pending ) ) return;
				if ( hasNativeMenu() ) {
					btn.removeEventListener( 'click', onOpen );
					return;
				}
				pending = WK.wkWaitForDom( findMenu, function () {
					applying = true;
					loadFallback().then( function () {
						if ( !btn.isConnected ) return;
						if ( !hasNativeMenu() ) {
							if ( !findMenu() ) return;
							WK.wkApplyMinervaMenuPatches();
						}
						btn.removeEventListener( 'click', onOpen );
					} ).catch( function () {
						// Preserve the original menu and allow another click to retry.
					} ).then( function () {
						applying = false;
					} );
				}, 4000 );
			};
			btn.addEventListener( 'click', onOpen, { passive: true } );
			// Only old/unmarked HTML preloads the fallback; an early click
			// joins this same ResourceLoader request without losing the click.
			loadFallback().catch( function () {} );
		} );
	}

	function init() {
		if ( typeof WK.wkOnce === 'function' && !WK.wkOnce( 'wk:minerva:booted' ) ) return;

		/*	Minerva-only */
		lazyMenu_Minerva();

		/*	Préchargement VE mobile */
		preloadVE_Minerva();

		/*	Header buttons Minerva (si ns0 ou ns2 en lecture) */
		try {
			if ( WK.wkIsNs && WK.wkIsView && ( WK.wkIsNs( 0 ) || WK.wkIsNs( 2 ) ) && WK.wkIsView() ) {
				var heading = D.getElementById( 'firstHeading' );
				if ( !heading || !heading.hasAttribute( 'data-wk-native-header-ready' ) ) {
					WK.wkLoadOnce( 'ext.wikidebates.minerva.headerButtons' );
				}
			}
		} catch ( e ) {}
	}

	function boot() {
		// Common messages and feature dispatch are ResourceLoader dependencies.
		try { init(); } catch ( e ) { console.error( 'WK Minerva boot failed', e ); }
	}

	if ( D.readyState === 'loading' ) D.addEventListener( 'DOMContentLoaded', boot, { once: true } );
	else boot();

}() );
