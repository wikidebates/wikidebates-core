/*	Wikidébats — hover (commun) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var $D = jQuery( D );

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	var WK_OPEN = '{{';
	var WK_CLOSE = '}}';
	var WK_SEP = '|';
	var WK_HOVER_SELECTOR = '.hover-map, .hover-wikipedia, .hover-link';

	var wkHoverCurrent = null;
	var wkHoverTimer = 0;
	var wkHoverToken = 0;
	var wkHoverStore = ( typeof WeakMap !== 'undefined' ) ? new WeakMap() : null;

	function hoverContentCall() {
		if ( !WK.wkOnce( 'wkHoverInit' ) ) return;

		function wkGetHoverTypeAndTpl( $wrap ) {
			if ( $wrap.hasClass( 'hover-map' ) ) {
				return { type: 'map' };
			}
			if ( $wrap.hasClass( 'hover-wikipedia' ) ) {
				return { type: 'wikipedia' };
			}
			if ( $wrap.hasClass( 'hover-link' ) ) {
				// Old See also Wikipedia markup uses hover-link. Recognize the
				// actual FR/EN Wikipedia URL, not a legacy template name or label.
				var $a = wkGetLinkNode( $wrap );
				var target = $a && wkGetWikipediaTarget( $a );
				return target ? { type: 'wikipedia', target: target } : { type: 'link' };
			}
			return null;
		}

		function wkEnsureLocalHoverWrapper( $wrap ) {
			var $w = $wrap.find( '.hover-wrapper' );
			if ( !$w.length ) {
				$w = jQuery( '<div class="hover-wrapper" aria-hidden="true"></div>' );
				$wrap.append( $w );
			}
			return $w;
		}

		function wkGetLinkNode( $wrap ) {
			var $a = $wrap.find( 'a' ).first();
			return $a.length ? $a : null;
		}

		function wkGetParamForMap( $a ) {
			var t = ( $a.attr( 'title' ) || '' ).trim();
			if ( t ) return t;
			return WK.hrefToPageTitle( $a.attr( 'href' ) || '' );
		}

		function wkGetWikipediaTarget( $a ) {
			try {
				var url = new URL( $a.attr( 'href' ) || '', W.location.href );
				var host = /^(fr|en)(?:\.m)?\.wikipedia\.org$/.exec( url.hostname );
				if ( !host || ( url.protocol !== 'https:' && url.protocol !== 'http:' ) ||
					url.port || url.username || url.password || url.pathname.indexOf( '/wiki/' ) !== 0 ) return null;
				var article = decodeURIComponent( url.pathname.slice( 6 ) ).replace( /[ _]+/g, ' ' ).trim();
				if ( !article || /[\[\]{}|<>#\x00-\x1f\x7f]/.test( article ) ) return null;
				return { language: host[ 1 ], article: article };
			} catch ( e ) {
				return null;
			}
		}

		// Read one local page, never a title or a property query supplied by data attributes.
		function wkGetLocalPreviewTitle( $a ) {
			var href = $a.attr( 'href' ) || '';
			if ( !href || $a.hasClass( 'new' ) ) return '';
			try {
				var url = new URL( href, W.location.href );
				var action = url.searchParams.get( 'action' );
				if ( ( action && action !== 'view' ) || url.searchParams.has( 'oldid' ) ||
					url.searchParams.has( 'diff' ) || url.searchParams.has( 'redlink' ) ) return '';
			} catch ( e ) { return ''; }
			var title = WK.hrefToPageTitle( href );
			// Reject invalid MediaWiki title characters. The API accepts a literal
			// title, not a query; legal titles resembling SMW operators are safe.
			if ( !title || /[\[\]{}|<>#\x00-\x1f\x7f]/.test( title ) ) return '';
			return title;
		}

		function wkHasLinkPreview( html ) {
			var body = new W.DOMParser().parseFromString( html, 'text/html' ).body;
			if ( body.querySelector( '.error, .smw-query-error' ) ) return false;
			return !!( body.textContent.trim() || body.querySelector( 'img, svg, video, audio, iframe, object, hr' ) );
		}

		function wkBuildHoverQuery( info, el, $a ) {
			if ( !info ) return null;

			var ds = ( el && el.dataset ) ? el.dataset : null;

			if ( info.type === 'wikipedia' ) {
				var target = info.target || wkGetWikipediaTarget( $a );
				if ( !target ) return null;

				var key = JSON.stringify( [ target.language, target.article ] );
				return {
					query: 'wikipedia-preview:' + key,
					key: 'wikipedia|' + key,
					wikipediaPreview: target
				};
			}

			if ( info.type === 'link' ) {
				var title = wkGetLocalPreviewTitle( $a );
				if ( !title ) return null;
				return {
					// A namespaced cache key, never sent as wikitext.
					query: 'link-preview:' + JSON.stringify( title ),
					key: 'link|' + title,
					linkPreview: title
				};
			}

			var p1m = wkGetParamForMap( $a );
			if ( !p1m ) return null;

			var p2 = '';
			var p3 = '';

			if ( ds && ds.debate ) {
				p2 = ds.debate;
				p3 = 'debate';
			} else if ( ds && ds.argument ) {
				p2 = ds.argument;
			}

			// data-debate/data-argument are QUERY-encoded by the renderers,
			// including existing cached HTML. Decode once, then encode both
			// titles as literal URI components so wiki parameter delimiters
			// cannot change the parser function call.
			var source = p2;
			try { source = decodeURIComponent( p2.replace( /\+/g, ' ' ) ); } catch ( e ) {}

			return {
				query: WK_OPEN
					+ '#argumentmap:render'
					+ WK_SEP + encodeURIComponent( p1m )
					+ WK_SEP + encodeURIComponent( source )
					+ WK_SEP + ( p3 || '' )
					+ WK_SEP + 'encoding=uri'
					+ WK_CLOSE,
				key: 'map|' + p1m + '|' + ( p2 || '' ) + '|' + ( p3 || '' ),
				map: { page: p1m, source: source, mode: source.trim() === '' ? 'full' : ( p3 ? 'debate' : 'argument' ) }
			};
		}

		function wkHoverVisible( el, $wrap ) {
			if ( $wrap.is( ':hidden' ) || el.offsetParent === null ) return false;
			try {
				var r = el.getBoundingClientRect();
				var vh = W.innerHeight || D.documentElement.clientHeight || 0;
				if ( r.bottom < 0 || r.top > vh ) return false;
			} catch ( e ) {}
			return true;
		}

		$D.on( 'mouseenter.wkHover', WK_HOVER_SELECTOR, function () {
			var el = this;
			var $wrap = jQuery( el );

			wkHoverCurrent = $wrap;

			if ( wkHoverTimer ) clearTimeout( wkHoverTimer );

			var myToken = ++wkHoverToken;

			// A fresh shared map is already available: no timer or network.
			if ( $wrap.hasClass( 'hover-map' ) && wkHoverVisible( el, $wrap ) ) {
				var a = wkGetLinkNode( $wrap );
				var map = a && wkBuildHoverQuery( { type: 'map' }, el, a );
				var cached = map ? WK.wkGetCachedMap( map.query ) : null;
				if ( cached !== null ) {
					wkEnsureLocalHoverWrapper( $wrap ).attr( 'aria-hidden', 'false' ).html( cached ).show();
					return;
				}
				var active = map && WK.wkGetActiveMap( map.query );
				if ( active ) {
					showHover( map, active );
					return;
				}
			}

			// A repeated Wikipedia hover can open immediately from the bounded
			// shared cache, without a new timer, parse or API request.
			var hoverInfo = wkGetHoverTypeAndTpl( $wrap );
			if ( hoverInfo && hoverInfo.type === 'wikipedia' && wkHoverVisible( el, $wrap ) ) {
				var wikiLink = wkGetLinkNode( $wrap );
				var wiki = wikiLink && wkBuildHoverQuery( hoverInfo, el, wikiLink );
				var wikiCached = wiki ? WK.wkGetCachedWikipedia( wiki.query ) : null;
				if ( wikiCached !== null && wkHasLinkPreview( wikiCached ) ) {
					wkEnsureLocalHoverWrapper( $wrap ).attr( 'aria-hidden', 'false' ).html( wikiCached ).show();
					return;
				}
				var wikiActive = wiki && WK.wkGetActiveWikipedia( wiki.query );
				if ( wikiActive ) {
					showHover( wiki, wikiActive );
					return;
				}
			}

			function showHover( built, pending ) {

				if ( myToken !== wkHoverToken ) return;
				if ( !wkHoverCurrent || wkHoverCurrent[ 0 ] !== el ) return;

				if ( !wkHoverVisible( el, $wrap ) ) return;

				if ( !built ) {
					var info = wkGetHoverTypeAndTpl( $wrap );
					var $a = wkGetLinkNode( $wrap );
					built = $a && wkBuildHoverQuery( info, el, $a );
				}
				if ( !built || !built.query || !built.key ) return;

				var $local = wkEnsureLocalHoverWrapper( $wrap );
				$local.attr( 'aria-hidden', 'false' );

				// The shared parse cache distinguishes user languages. Keep this
				// element-local cache equally strict, including the complete query.
				var language = mw.config.get( 'wgUserLanguage' );
				var cacheKey = JSON.stringify( [ language, built.query ] );
				var stored = !built.map && !built.wikipediaPreview && wkHoverStore ? wkHoverStore.get( el ) : null;
				if ( stored && stored.key === cacheKey && stored.html ) {
					$local.html( stored.html ).show();
					return;
				}

				$local.hide().empty();

				( pending || WK.wkParseWikitext( built.query, 'hover', { map: built.map, linkPreview: built.linkPreview, wikipediaPreview: built.wikipediaPreview } ) ).then( function ( html ) {
					if ( myToken !== wkHoverToken ) return;
					if ( !wkHoverCurrent || wkHoverCurrent[ 0 ] !== el ) return;
					// An in-flight response belongs to the language and query at
					// submission time, even when the element is reused.
					if ( mw.config.get( 'wgUserLanguage' ) !== language ) return;
					var currentInfo = wkGetHoverTypeAndTpl( $wrap );
					var currentLink = wkGetLinkNode( $wrap );
					var currentQuery = currentLink && wkBuildHoverQuery( currentInfo, el, currentLink );
					if ( !currentQuery || currentQuery.query !== built.query ) return;

					if ( ( built.linkPreview || built.wikipediaPreview ) && !wkHasLinkPreview( html ) ) {
						$local.attr( 'aria-hidden', 'true' ).hide().empty();
						return;
					}
					if ( !built.map && !built.wikipediaPreview && wkHoverStore ) {
						wkHoverStore.set( el, { key: cacheKey, html: html } );
					}

					$local.html( html ).show();
				} ).catch( function () {} );
			}

			wkHoverTimer = setTimeout( function () {
				wkHoverTimer = 0;
				showHover( null, null );
			}, 140 );
		} );

		$D.on( 'mouseleave.wkHover', WK_HOVER_SELECTOR, function () {
			var el = this;
			var $wrap = jQuery( el );

			if ( wkHoverTimer ) clearTimeout( wkHoverTimer );
			wkHoverTimer = 0;

			wkHoverToken++;

			try {
				var info = wkGetHoverTypeAndTpl( $wrap );
				var $a = wkGetLinkNode( $wrap );

				if ( info && $a ) {
					var built = wkBuildHoverQuery( info, el, $a );
					if ( built && built.query ) WK.wkParseCancel( 'hover', built.query );
				}
			} catch ( e ) {}

			var $local = $wrap.find( '.hover-wrapper' );
			if ( $local.length ) $local.attr( 'aria-hidden', 'true' ).hide().empty();
		} );
	}

	WK.hoverContentCall = hoverContentCall;

	/*
		Auto-init : le module est chargé à la demande (Vector),
		mais doit binder ses handlers immédiatement.
	*/
	try { hoverContentCall(); } catch ( e ) {}

}() );
