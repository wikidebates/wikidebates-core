/*	Wikidébats — core commun (MW 1.43) */
( function () {
	'use strict';

	var D = document;
	var W = window;

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	var WK_ONCE = Object.create( null );

	function wkOnce( key ) {
		if ( WK_ONCE[ key ] ) return false;
		WK_ONCE[ key ] = true;
		return true;
	}

	function wkIdle( fn ) {
		if ( W.requestIdleCallback ) W.requestIdleCallback( fn, { timeout: 500 } );
		else setTimeout( fn, 0 );
	}

	function wkWaitFor( test, done, timeout, interval ) {
		var start = Date.now();
		var delay = ( typeof interval === 'number' && interval > 0 ) ? interval : 50;
		var t = null;

		function tick() {
			var r = null;

			try { r = test(); } catch ( e ) {}

			if ( r ) {
				if ( t ) clearInterval( t );
				try { done( r ); } catch ( e2 ) {}
				return;
			}

			if ( timeout && Date.now() - start >= timeout ) {
				if ( t ) clearInterval( t );
			}
		}

		t = setInterval( tick, delay );
		tick();
	}

	// DOM-dependent controls need no periodic timer. Test immediately, then
	// observe real insertions/attribute changes until success or a deadline.
	// Disconnect before invoking the mutating callback.
	function wkWaitForDom( test, done, timeout, root ) {
		var observer = null, timer = null, stopped = false;
		function stop() {
			if ( stopped ) return;
			stopped = true;
			stop.pending = false;
			if ( observer ) observer.disconnect();
			if ( timer !== null ) W.clearTimeout( timer );
		}
		function check() {
			if ( stopped ) return;
			var result = null;
			try { result = test(); } catch ( e ) {}
			if ( result ) {
				stop();
				try { done( result ); } catch ( e ) { console.error( 'WK DOM control failed', e ); }
			}
		}
		stop.pending = true;
		check();
		if ( !stopped && typeof W.MutationObserver === 'function' ) {
			observer = new W.MutationObserver( check );
			observer.observe( root || D.documentElement, {
				childList: true, subtree: true, attributes: true,
				attributeFilter: [ 'id', 'class', 'href' ]
			} );
		}
		if ( !stopped ) timer = W.setTimeout( function () { check(); stop(); }, timeout || 4000 );
		return stop;
	}

	function wkMovePageControl( control, destination, styles ) {
		if ( !control || !destination ) return false;
		if ( control.parentNode !== destination ) destination.appendChild( control );
		Object.keys( styles || {} ).forEach( function ( name ) {
			if ( control.style[ name ] !== styles[ name ] ) control.style[ name ] = styles[ name ];
		} );
		return true;
	}

	function wkMoveCategoryControl() {
		var control = D.getElementById( 'bouton-modifier-categories' );
		var categories = D.getElementById( 'mw-normal-catlinks' );
		var list = categories && categories.querySelector( 'ul' );
		return wkMovePageControl( control, list && list.querySelector( 'li:last-child' ), { display: 'inline' } );
	}

	function wkRootNode( root ) {
		if ( !root ) return D;
		if ( root.jquery && root.length ) return root[ 0 ];
		if ( root.nodeType ) return root;
		return D;
	}

	var contentScans = [];
	var pendingRoots = [];
	var scanScheduled = false;
	var scanHooksBound = false;

	function queueContentScan() {
		if ( scanScheduled ) return;
		scanScheduled = true;
		setTimeout( function () {
			var roots = pendingRoots;
			pendingRoots = [];
			scanScheduled = false;
			contentScans.slice().forEach( function ( entry ) {
				var targets = entry.initialized ? roots : [ D ];
				entry.initialized = true;
				targets.forEach( function ( root ) {
					try { entry.scan( root ); } catch ( error ) { console.error( 'WK content scan failed', error ); }
				} );
			} );
		}, 0 );
	}

	function scheduleContentScan( root ) {
		var el = wkRootNode( root );
		if ( pendingRoots.some( function ( parent ) { return parent === el || parent.contains( el ); } ) ) return;
		pendingRoots = pendingRoots.filter( function ( child ) { return !el.contains( child ); } );
		pendingRoots.push( el );
		queueContentScan();
	}

	// Share the hooks, pending roots and scheduled flush. Late subscribers
	// get their own initial document scan without rescanning earlier ones.
	function wkBindContentScan( scan ) {
		contentScans.push( { scan: scan, initialized: false } );
		if ( !scanHooksBound ) {
			scanHooksBound = true;
			mw.hook( 'wikipage.ready' ).add( function () {
				if ( !contentScans.some( function ( entry ) { return entry.initialized; } ) ) queueContentScan();
			} );
			mw.hook( 'wikipage.content' ).add( scheduleContentScan );
		}
		queueContentScan();
	}

	function wkHasIn( root, selector ) {
		var el = wkRootNode( root );
		try { return !!( ( el.matches && el.matches( selector ) ) || ( el.querySelector && el.querySelector( selector ) ) ); }
		catch ( e ) { return false; }
	}

	function wkLoadOnce( moduleName, idle ) {
		if ( !wkOnce( 'wk:module:' + moduleName ) ) return;
		var load = function () { try { mw.loader.load( moduleName ); } catch ( e ) {} };
		if ( idle ) WK.wkIdle( load );
		else load();
	}

	function wkDetectFeatures( root, features ) {
		features.forEach( function ( feature ) {
			if ( !feature.loaded && wkHasIn( root, feature.selector ) ) {
				feature.loaded = true;
				wkLoadOnce( feature.module, true );
			}
		} );
	}

	function wkIsNs( ns ) {
		try { return mw.config.get( 'wgNamespaceNumber' ) === ns; } catch ( e ) { return false; }
	}

	function wkIsView() {
		return D.body && D.body.classList.contains( 'action-view' );
	}

	function wkIsFormEdit() {
		return !!D.querySelector( '.mw-special-FormEdit, .mw-editable.action-formedit' );
	}

	function wkReplaceHtml( $target, html ) {
		if ( !$target || !$target.length ) return;

		// Keep the historical string API. Callers that already parsed and
		// validated the HTML can pass its fragment without serializing it.
		var frag = html;
		if ( typeof html === 'string' ) {
			var tmp = D.createElement( 'div' );
			tmp.innerHTML = html;
			frag = D.createDocumentFragment();
			while ( tmp.firstChild ) frag.appendChild( tmp.firstChild );
		}
		if ( !frag || frag.nodeType !== 11 ) throw new Error( 'wkReplaceHtml:invalid-fragment' );
		$target[ 0 ].replaceWith( frag );
	}

	/*	hrefToPageTitle — version robuste (Minerva) */
	function hrefToPageTitle( href ) {
		if ( !href ) return '';
		try {
			var url = new URL( href, W.location.origin );
			// Identical /wiki paths on another host are not local wiki pages.
			if ( ( url.protocol !== 'http:' && url.protocol !== 'https:' ) ||
				url.origin !== W.location.origin ) return '';

			var t = url.searchParams.get( 'title' );
			// URLSearchParams already decoded the query value, including literal %.
			if ( t ) return t.replace( /_/g, ' ' );

			var path = url.pathname || '';
			var articlePath = mw.config.get( 'wgArticlePath' ) || '/wiki/$1';
			var prefix = articlePath.replace( '$1', '' );

			if ( path.indexOf( prefix ) === 0 ) {
				return decodeURIComponent( path.slice( prefix.length ) ).replace( /_/g, ' ' );
			}
		} catch ( e ) {}
		return '';
	}

	// Same adapter selection and ResourceLoader bridge for ordinary reading
	// and the assessment launcher. These helpers do not load a module by
	// themselves; the respective click/idle policies remain in the callers.
	function wkReadingUiModule( skin ) {
		if ( skin === 'minerva' || skin === 'minervaneue' || skin === 'minervaNeue' ) return 'ext.wikidebates.reading.ui.minerva';
		if ( skin === 'vector' || skin === 'vector-2022' ) return 'ext.wikidebates.reading.ui.vector';
		return null;
	}

	function wkLoadModules( modules ) {
		return Promise.resolve().then( function () {
			var request = mw.loader.using( modules );
			// A resolved jQuery thenable schedules a timer. Bridge its
			// done/fail callbacks directly while accepting native promises.
			if ( request && typeof request.done === 'function' && typeof request.fail === 'function' ) {
				return new Promise( function ( resolve, reject ) {
					request.done( function () { resolve(); } ).fail( reject );
				} );
			}
			return request;
		} );
	}

	WK.wkReadingUiModule = wkReadingUiModule;
	WK.wkLoadModules = wkLoadModules;

	WK.D = D;
	WK.W = W;

	WK.wkOnce = wkOnce;
	WK.wkIdle = wkIdle;
	WK.wkWaitFor = wkWaitFor;
	WK.wkWaitForDom = wkWaitForDom;
	WK.wkMovePageControl = wkMovePageControl;
	WK.wkMoveCategoryControl = wkMoveCategoryControl;
	WK.wkRootNode = wkRootNode;
	WK.wkBindContentScan = wkBindContentScan;
	WK.wkHasIn = wkHasIn;
	WK.wkLoadOnce = wkLoadOnce;
	WK.wkDetectFeatures = wkDetectFeatures;

	WK.wkIsNs = wkIsNs;
	WK.wkIsView = wkIsView;
	WK.wkIsFormEdit = wkIsFormEdit;

	WK.wkReplaceHtml = wkReplaceHtml;
	WK.hrefToPageTitle = hrefToPageTitle;

	/*	Alias legacy (pour limiter les changements immédiats) */
	W.wkOnce = wkOnce;
	W.wkIdle = wkIdle;
	W.wkWaitFor = wkWaitFor;
	W.wkRootNode = wkRootNode;
	W.wkIsNs = wkIsNs;
	W.wkIsView = wkIsView;
	W.wkIsFormEdit = wkIsFormEdit;
	W.wkReplaceHtml = wkReplaceHtml;
	W.hrefToPageTitle = hrefToPageTitle;

}() );
