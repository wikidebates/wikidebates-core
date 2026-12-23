/*	Wikidébats — reading core (commun) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var $ = W.jQuery;

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	// One page-lifetime store of displayed fragments for both reading modes.
	// Records contain one HTML string and, for native responses, validated
	// provenance. Weak keys bind loaded activity records to their request key
	// until successful insertion, without retaining prefetched HTML separately.
	var wkArgEmbedCache = new Map();
	var wkReadingActivityFragmentKeys = new WeakMap();
	var wkReadingCacheMeasurement = null;
	var wkReadingReturnFocus = null;
	var wkReadingActivity = null;
	// The view belongs to a single live sidebar, never to the reading history.
	var wkReadingSiblingViews = new WeakMap();
	var wkReadingBreadcrumbViews = new WeakMap();

	var WK_READING = {
		enabled: true,
		state: {
			chain: [],
			siblingsByDepth: Object.create( null ),
			h1Links: { editHref: '#', detailHref: '' }
		}
	};

	var UI = {
		ensureUi: null,
		isClickInsideReading: null,
		updateH1Actions: null,
		prependH1: null,
		applyContentTypeClass: null,
		setActivityHeading: null,
		onFragmentReady: null,
		getParseParams: null,
		closeUi: null
	};

	function wkMsgD( key, fallback ) {
		try {
			if ( typeof WK.wkMsgD === 'function' ) return WK.wkMsgD( key, fallback );
			if ( typeof WK.wkMsg === 'function' ) return WK.wkMsg( key ) || fallback || key;
		} catch ( e ) {}
		return fallback || key;
	}

	function wkReadingSetAdapter( adapter ) {
		if ( !adapter ) return;

		UI.ensureUi = adapter.ensureUi || null;
		UI.isClickInsideReading = adapter.isClickInsideReading || null;
		UI.updateH1Actions = adapter.updateH1Actions || null;
		UI.prependH1 = adapter.prependH1 || null;
		UI.applyContentTypeClass = adapter.applyContentTypeClass || null;
		UI.setActivityHeading = adapter.setActivityHeading || null;
		UI.onFragmentReady = adapter.onFragmentReady || null;
		UI.getParseParams = adapter.getParseParams || null;
		UI.closeUi = adapter.closeUi || null;
	}

	function wkReadingSetActive( on ) {
		D.documentElement.classList.toggle( 'wk-reading-active', !!on );
		D.body.classList.toggle( 'wk-reading-active', !!on );
	}

	function wkGetDebateTitleFromHeading() {
		var el = D.querySelector( '#firstHeading .mw-page-title-main' )
			|| D.querySelector( '#firstHeading' )
			|| D.querySelector( 'h1#section_0' )
			|| D.querySelector( 'h1' );
		if ( !el ) return '';
		return ( el.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	function wkGetArgumentTitleFromNode( titleEl ) {
		if ( !titleEl ) return '';
		var a = titleEl.querySelector( 'a' );
		if ( !a ) return '';
		return ( a.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	function wkReadingGetTypeFromTitleEl( titleEl ) {
		var ul = titleEl ? titleEl.closest( 'ul.argument-list' ) : null;
		if ( !ul ) return '';
		if ( ul.classList.contains( 'contre' ) || ul.classList.contains( 'is-con' ) ) return 'contre';
		if ( ul.classList.contains( 'pour' ) || ul.classList.contains( 'is-pro' ) ) return 'pour';
		return 'pour';
	}

	function wkReadingTypeCombine( parentAbsType, relationToParent ) {
		if ( parentAbsType !== 'pour' && parentAbsType !== 'contre' ) parentAbsType = 'pour';
		if ( relationToParent !== 'pour' && relationToParent !== 'contre' ) relationToParent = 'pour';
		return ( parentAbsType === relationToParent ) ? 'pour' : 'contre';
	}

	function wkReadingGetArgPageFromTitleEl( titleEl ) {
		if ( !titleEl ) return '';

		var a = titleEl.querySelector( 'a[href]' );
		if ( a ) {
			var href = a.getAttribute( 'href' ) || '';
			var page = href ? WK.hrefToPageTitle( href ) : '';
			if ( page ) return page;
		}

		try {
			if ( titleEl.dataset && titleEl.dataset.page ) return titleEl.dataset.page;
		} catch ( e ) {}

		return '';
	}

	function wkReadingBuildChainFromDom( titleEl ) {
		var chain = [];
		var curTitle = titleEl;

		while ( curTitle ) {
			var page = wkReadingGetArgPageFromTitleEl( curTitle );
			var title = wkGetArgumentTitleFromNode( curTitle ) || ( curTitle.textContent || '' ).trim();
			var type = wkReadingGetTypeFromTitleEl( curTitle );

			chain.push( { page: page, title: title, type: type,
				editHref: wkReadingGetEditDisplayedTitleHrefFromTitleEl( curTitle ),
				detailHref: wkReadingGetLinkFromTitleEl( curTitle ).href } );

			var ul = curTitle.closest( 'ul.argument-list' );
			var parentWrap = ul ? ul.closest( '.argument-wrapper' ) : null;

			if ( parentWrap ) {
				var prev = parentWrap.previousElementSibling;
				if ( prev && prev.classList && prev.classList.contains( 'argument-title' ) ) {
					curTitle = prev;
					continue;
				}
			}

			break;
		}

		chain.reverse();

		var acc = 'pour';
		for ( var i = 0; i < chain.length; i++ ) {
			if ( chain[ i ] && chain[ i ].type ) {
				acc = wkReadingTypeCombine( acc, chain[ i ].type );
				chain[ i ].type = acc;
			}
		}

		var debateTitle = wkGetDebateTitleFromHeading() || '';
		if ( debateTitle ) chain.unshift( { page: '', title: debateTitle, type: '' } );

		return chain;
	}

	function wkReadingGetLinkFromTitleEl( titleEl ) {
		var a = titleEl ? titleEl.querySelector( 'a[href]' ) : null;
		if ( !a ) return { page: '', href: '' };

		var href = a.getAttribute( 'href' ) || '';
		return { href: href, page: href ? WK.hrefToPageTitle( href ) : '' };
	}

	function wkReadingGetEditDisplayedTitleHrefFromTitleEl( titleEl ) {
		var lienModifierTitre = '#';
		if ( !titleEl ) return lienModifierTitre;

		var ulListe = titleEl.closest( 'ul.argument-list' );
		if ( !ulListe ) return lienModifierTitre;

		var precedent = ulListe.previousElementSibling;
		while ( precedent && precedent.tagName !== 'H2' ) precedent = precedent.previousElementSibling;

		if ( precedent ) {
			var a = precedent.querySelector( '.bouton-modifier a[href]' );
			if ( a && a.getAttribute( 'href' ) ) lienModifierTitre = a.getAttribute( 'href' );
		}

		return lienModifierTitre;
	}

	/* =========================
		Siblings snapshot / render
	   ========================= */

	function wkReadingSiblingsFromArgumentUl( ul ) {
		if ( !ul ) return [];

		var out = [];
		var links = ul.querySelectorAll( ':scope > li.argument > .argument-title > a[href]' );

		for ( var i = 0; i < links.length; i++ ) {
			var a = links[ i ];
			var page = WK.hrefToPageTitle( a.getAttribute( 'href' ) || '' );
			var title = ( a.textContent || '' ).replace( /\s+/g, ' ' ).trim();
			if ( page ) out.push( { page: page, title: title } );
		}

		return out;
	}

	function wkReadingGetDepthFromChain( chain ) {
		var n = 0;
		for ( var i = 0; i < ( chain ? chain.length : 0 ); i++ ) {
			if ( chain[ i ] && chain[ i ].page ) n++;
		}
		return n;
	}

	function wkReadingMarkLevel1Visited( argPage ) {
		if ( !argPage ) return;

		/*	Seuls les arguments portant explicitement .level-1 sont concernés.	*/
		var args = D.querySelectorAll( '.argument.level-1' );

		for ( var i = 0; i < args.length; i++ ) {
			var arg = args[ i ];
			if ( arg.closest && arg.closest( '#wk-reading-mode' ) ) continue;

			var titleEl = null;
			try { titleEl = arg.querySelector( ':scope > .argument-title' ); } catch ( e ) {}
			if ( !titleEl ) titleEl = arg.querySelector( '.argument-title' );
			if ( !titleEl || wkReadingGetArgPageFromTitleEl( titleEl ) !== argPage ) continue;

			/*	Liste des arguments : toujours marquée si l'argument est .level-1.	*/
			titleEl.classList.add( 'visited' );

			/*	Carte : synchronisation indépendante, uniquement si l'élément existe.	*/
			var id = arg.getAttribute( 'id' ) || '';
			var mapEl = id ? D.getElementById( id + '_map' ) : null;
			if ( mapEl ) mapEl.classList.add( 'visited' );
		}
	}

	function wkReadingStoreSiblingsAtDepth( depth, items ) {
		if ( !depth || !items || !items.length ) return;

		if ( !WK_READING.state.siblingsByDepth ) {
			WK_READING.state.siblingsByDepth = Object.create( null );
		}

		var out = [];
		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ] && items[ i ].page ) {
				out.push( { page: items[ i ].page, title: items[ i ].title } );
			}
		}

		if ( out.length ) WK_READING.state.siblingsByDepth[ depth ] = out;
	}

	function wkReadingStoreSiblingsSnapshotFromTitleEl( titleEl, chain ) {
		if ( !titleEl || !chain || !chain.length ) return;

		var ul = titleEl.closest( 'ul.argument-list' );
		var items = wkReadingSiblingsFromArgumentUl( ul );
		var depth = wkReadingGetDepthFromChain( chain );

		if ( items && items.length ) wkReadingStoreSiblingsAtDepth( depth, items );
	}

	// Shared by ordinary reading (links) and hosted activities (buttons).
	// Keep every unaffected row and its controls in the DOM. Only a change
	// of list structure, camp or navigation mode requires a new list.
	function wkReadingPatchSiblingRow( view, row, item, current ) {
		var isCurrent = row.key === current;
		var title = item.title || '';
		var assessment = view.activity && typeof item.completed === 'boolean';
		var completed = assessment && item.completed;
		var completedLabel = completed ? item.completedLabel : null;
		var replaceControl = !row.control || row.current !== isCurrent;
		if ( !replaceControl && row.title === title && row.assessment === assessment &&
			row.completed === completed && row.completedLabel === completedLabel ) return;

		if ( replaceControl ) {
			var control = D.createElement( isCurrent ? 'div' : view.activity ? 'button' : 'a' );
			control.className = isCurrent ? 'wk-reading-siblings__current' : 'wk-reading-siblings__link';
			row.box.classList.toggle( 'is-current', isCurrent );
			if ( isCurrent ) {
				control.setAttribute( 'aria-current', 'location' );
			} else if ( view.activity ) {
				control.type = 'button';
				control.addEventListener( 'click', function () {
					// The assessment supplies a fresh callback on each argument.
					// A retained control must use that callback, not an old closure.
					if ( control.isConnected && row.control === control &&
						wkReadingSiblingViews.get( view.container ) === view && view.select ) {
						view.select( row.key );
					}
				} );
			} else {
				control.dataset.page = row.key;
				control.href = mw.util.getUrl( row.key );
			}
			if ( row.control ) row.control.replaceWith( control );
			else row.box.prepend( control );
			row.control = control;
		}
		if ( replaceControl || row.title !== title ) row.control.textContent = title;

		// Assessment-only semantics, without adding completion marks to the
		// ordinary reader. An existing check is retained when the current changes.
		if ( row.assessment !== assessment ) row.box.classList.toggle( 'wk-reading-siblings__title--assessment', assessment );
		if ( completed ) {
			if ( !row.check ) {
				row.check = D.createElement( 'span' );
				row.check.className = 'wk-reading-siblings__completed';
				row.box.appendChild( row.check );
			}
			if ( replaceControl || !row.completed || row.completedLabel !== completedLabel ) {
				if ( isCurrent ) {
					row.check.removeAttribute( 'aria-hidden' );
					row.check.setAttribute( 'role', 'img' );
					row.check.setAttribute( 'aria-label', completedLabel );
				} else {
					row.check.removeAttribute( 'role' );
					row.check.removeAttribute( 'aria-label' );
					row.check.setAttribute( 'aria-hidden', 'true' );
				}
			}
		} else if ( row.check ) {
			row.check.remove();
			row.check = null;
		}
		if ( completed && !isCurrent ) {
			var accessibleLabel = title + ' — ' + completedLabel;
			if ( row.control.getAttribute( 'aria-label' ) !== accessibleLabel ) {
				row.control.setAttribute( 'aria-label', accessibleLabel );
			}
		} else if ( row.control.hasAttribute( 'aria-label' ) ) {
			row.control.removeAttribute( 'aria-label' );
		}
		row.current = isCurrent;
		row.title = title;
		row.assessment = assessment;
		row.completed = completed;
		row.completedLabel = completedLabel;
	}

	function wkReadingRenderSiblingList( ui, items, current, side, label, select ) {
		if ( !ui || !ui.siblings ) return;
		var container = ui.siblings;
		if ( !items || !items.length ) {
			wkReadingSiblingViews.delete( container );
			if ( container.hasChildNodes() ) container.replaceChildren();
			return;
		}

		var activity = typeof select === 'function';
		side = side === 'con' ? 'con' : 'pro';
		var entries = [];
		items.forEach( function ( item ) {
			var key = item && ( activity ? item.id : item.page );
			if ( key ) entries.push( { key: key, item: item } );
		} );
		var view = wkReadingSiblingViews.get( container );
		// Compare ordered keys, not object identity. Snapshots can be cloned
		// during normal navigation and browser back/forward. Ordered comparison
		// also preserves separate occurrences of the same ordinary page.
		var reuse = view && view.side === side && view.activity === activity &&
			view.label.parentNode === container && view.list.parentNode === container &&
			view.rows.length === entries.length && view.list.children.length === entries.length &&
			view.rows.every( function ( row, i ) {
				return row.key === entries[ i ].key && view.list.children[ i ] === row.li;
			} );

		if ( !reuse ) {
			var sep = D.createElement( 'div' );
			sep.className = 'wk-reading-siblings__sep';
			var h = D.createElement( 'div' );
			h.className = 'wk-reading-siblings__label';
			h.textContent = label;
			var ul = D.createElement( 'ul' );
			ul.className = 'wk-reading-siblings__list';
			ul.classList.add( 'is-' + side );
			view = { container: container, side: side, activity: activity, select: select,
				label: h, list: ul, rows: [] };
			entries.forEach( function ( entry ) {
				var li = D.createElement( 'li' );
				li.className = 'wk-reading-siblings__item';
				var box = D.createElement( 'div' );
				box.className = 'wk-reading-siblings__title wk-icon-before wk-icon-argument';
				li.appendChild( box );
				ul.appendChild( li );
				view.rows.push( { key: entry.key, li: li, box: box, control: null, check: null } );
			} );
			wkReadingSiblingViews.set( container, view );
			// Construct the list offscreen and attach it only after patching.
			view.rows.forEach( function ( row, i ) {
				wkReadingPatchSiblingRow( view, row, entries[ i ].item, current );
			} );
			container.replaceChildren( sep, h, ul );
			return;
		}

		view.select = select;
		if ( view.label.textContent !== label ) view.label.textContent = label;
		view.rows.forEach( function ( row, i ) {
			wkReadingPatchSiblingRow( view, row, entries[ i ].item, current );
		} );
	}

	function wkReadingRenderSiblingsFromSnapshot( ui, chain, stored ) {
		if ( !ui || !ui.siblings || !chain || !chain.length || !stored || !stored.length ) return;
		var current = null, lastType = 'pour';
		for ( var i = chain.length - 1; i >= 0; i-- ) {
			if ( chain[ i ] && chain[ i ].page ) { current = chain[ i ]; break; }
		}
		if ( !current ) return;
		for ( var k = chain.length - 1; k >= 0; k-- ) {
			if ( chain[ k ] && chain[ k ].page && chain[ k ].type ) { lastType = chain[ k ].type; break; }
		}
		wkReadingRenderSiblingList( ui, stored, current.page, lastType === 'contre' ? 'con' : 'pro',
			wkMsgD( 'wk-reading-siblings-label' ) );
	}

	// Both skins can mount the native navigation UI for a hosted activity.
	// No public reader state, history, visited markers or answers are changed.
	function wkReadingSetActivitySiblings( side, label, items, current, select ) {
		if ( !wkReadingActivity ) return false;
		var ui = wkReadingActivity.ui;
		if ( !ui.left || !ui.left.isConnected || !ui.siblings ) return false;
		var visible = ( side === 'pro' || side === 'con' ) && Array.isArray( items ) &&
			items.length > 0 && typeof select === 'function';
		if ( ui._wkLeftSetAvailable ) ui._wkLeftSetAvailable( visible );
		else ui.left.hidden = !visible;
		var ariaLabel = visible ? label : '';
		if ( ui.siblings.getAttribute( 'aria-label' ) !== ariaLabel ) ui.siblings.setAttribute( 'aria-label', ariaLabel );
		wkReadingRenderSiblingList( ui, visible ? items : [], current, side, label, select );
		return true;
	}

	function wkReadingRenderSiblings( ui, chain ) {
		if ( !ui || !ui.siblings ) return;
		if ( !chain || !chain.length ) return;

		var depth = wkReadingGetDepthFromChain( chain );
		var stored = WK_READING.state.siblingsByDepth
			? WK_READING.state.siblingsByDepth[ depth ]
			: null;

		if ( !stored || !stored.length ) return;

		wkReadingRenderSiblingsFromSnapshot( ui, chain, stored );
	}

	/* =========================
		Stack render (commun)
	   ========================= */

	function wkReadingApplyContentTypeClass( ui, chain ) {
		if ( UI.applyContentTypeClass ) {
			UI.applyContentTypeClass( ui, chain );
			return;
		}
	}

	// Both reading modes use the same incremental breadcrumb renderer and a
	// single delegated handler. Retained ancestors always use the latest chain,
	// including its edit/detail context, not a closure from an earlier render.
	function wkReadingBreadcrumbView( ui ) {
		var stack = ui.stack;
		var view = wkReadingBreadcrumbViews.get( stack );
		if ( view ) {
			view.ui = ui;
			return view;
		}
		view = { ui: ui, chain: [] };
		wkReadingBreadcrumbViews.set( stack, view );
		stack.addEventListener( 'click', function ( e ) {
			var item = e.target && e.target.closest ? e.target.closest( 'button.wk-reading__item' ) : null;
			if ( !item || item.parentNode !== stack || !item.isConnected ) return;
			var idx = Number( item.dataset.index );
			var chain = view.chain;
			if ( !Number.isInteger( idx ) || idx < 0 || idx >= chain.length - 1 ||
				stack.children[ idx ] !== item ) return;
			var page = chain[ idx ].page;
			if ( idx === 0 && !page ) {
				wkCloseReadingMode();
				var topEl = D.getElementById( 'top' );
				if ( topEl && topEl.scrollIntoView ) topEl.scrollIntoView( { block: 'start' } );
				else if ( $ ) $( 'html, body' ).stop( true ).animate( { scrollTop: 0 }, 120 );
				else W.scrollTo( 0, 0 );
				return;
			}
			if ( !page || wkReadingActivity ) return;
			if ( view.ui.content ) view.ui.content.scrollTop = 0;
			var chain2 = chain.slice( 0, idx + 1 );
			WK_READING.state.chain = chain2;
			wkOpenReadingModeFromPageTitle( page, chain2 );
		} );
		return view;
	}

	function wkReadingRenderBreadcrumbs( ui, chain ) {
		if ( !ui || !ui.stack ) return;
		var stack = ui.stack;
		var view = wkReadingBreadcrumbView( ui );
		// Copy the chain's navigation context independently of its visual text.
		view.chain = wkReadingHistoryCloneChain( chain );
		chain = view.chain;
		for ( var i = 0; i < chain.length; i++ ) {
			var it = chain[ i ];
			var isLast = i === chain.length - 1;
			var tag = isLast ? 'DIV' : 'BUTTON';
			var className = 'wk-reading__item' + ( isLast ? ' is-current' : '' ) +
				( i === 0 && !it.page ? ' is-root' : it.type === 'contre' ? ' is-con' : ' is-pro' );
			var item = stack.children[ i ];
			if ( !item || item.tagName !== tag || !item.firstElementChild ||
				!item.firstElementChild.classList.contains( 'wk-reading__title' ) ) {
				var node = D.createElement( tag.toLowerCase() );
				if ( isLast ) node.setAttribute( 'aria-current', 'location' );
				else node.type = 'button';
				var title = D.createElement( 'span' );
				title.className = 'wk-reading__title wk-icon-before wk-icon-argument';
				node.appendChild( title );
				node.className = className;
				node.dataset.page = it.page || '';
				node.dataset.index = String( i );
				title.textContent = it.title || '';
				if ( item ) item.replaceWith( node );
				else stack.appendChild( node );
				continue;
			}
			if ( item.className !== className ) item.className = className;
			if ( item.dataset.page !== ( it.page || '' ) ) item.dataset.page = it.page || '';
			if ( item.dataset.index !== String( i ) ) item.dataset.index = String( i );
			if ( item.firstElementChild.textContent !== ( it.title || '' ) ) {
				item.firstElementChild.textContent = it.title || '';
			}
		}
		while ( stack.children.length > chain.length ) stack.lastElementChild.remove();
	}

	function wkReadingRenderStack( ui, chain ) {
		if ( !ui || !ui.stack || !chain || !chain.length ) return;
		wkReadingApplyContentTypeClass( ui, chain );
		wkReadingRenderBreadcrumbs( ui, chain );
		wkReadingRenderSiblings( ui, chain );
	}

	/* =========================
		Siblings click (commun)
	   ========================= */

	function wkReadingBindSiblingsDelegation( ui ) {
		if ( !ui || !ui.siblings ) return;

		if ( ui.siblings.dataset.wkSiblingsBound === '1' ) return;
		ui.siblings.dataset.wkSiblingsBound = '1';

		ui.siblings.addEventListener( 'click', function ( e ) {
			var a = e.target && e.target.closest ? e.target.closest( 'a.wk-reading-siblings__link' ) : null;
			if ( !a ) return;

			if ( e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button === 1 ) return;

			e.preventDefault();
			e.stopPropagation();

			var page = '';
			var title = '';
			var href = a.getAttribute( 'href' ) || '';

			try { page = ( a.dataset && a.dataset.page ) ? a.dataset.page : ''; } catch ( e2 ) {}
			title = ( a.textContent || '' ).replace( /\s+/g, ' ' ).trim();

			if ( !page ) page = href ? WK.hrefToPageTitle( href ) : '';
			if ( !page ) return;

			if ( ui && ui.content ) ui.content.scrollTop = 0;

			var chain = ( WK_READING && WK_READING.state && WK_READING.state.chain )
				? WK_READING.state.chain.slice()
				: [];

			var idxLast = -1;
			for ( var i = chain.length - 1; i >= 0; i-- ) {
				if ( chain[ i ] && chain[ i ].page ) { idxLast = i; break; }
			}

			if ( idxLast !== -1 ) {
				chain[ idxLast ] = {
					page: page,
					title: title || chain[ idxLast ].title || '',
					type: chain[ idxLast ].type || 'pour',
					// Neighbors belong to the same editable list in the parent.
					editHref: chain[ idxLast ].editHref || '#',
					detailHref: href || mw.util.getUrl( page )
				};
			} else {
				var debateTitle = wkGetDebateTitleFromHeading() || '';
				if ( debateTitle ) chain.push( { page: '', title: debateTitle, type: '' } );
				chain.push( { page: page, title: title || page, type: 'pour' } );
			}

			WK_READING.state.chain = chain;

			wkOpenReadingModeFromPageTitle( page, chain );
		}, true );
	}

	/* =========================
		Fragment load / inject
	   ========================= */

	function wkReadingExtractFragment( html ) {
		function wkFindHeadingStartById( html2, id ) {
			var key = 'id="' + id + '"';
			var p = html2.indexOf( key );
			if ( p === -1 ) return -1;
			return html2.lastIndexOf( '<h2', p );
		}

		function wkExtractBetweenHeadingIds( html2, startId, endId ) {
			var a = wkFindHeadingStartById( html2, startId );
			if ( a === -1 ) return '';

			var key = 'id="' + endId + '"';
			var p = html2.indexOf( key, a + 1 );
			if ( p === -1 ) return '';

			var b = html2.lastIndexOf( '<h2', p );
			if ( b === -1 ) b = html2.lastIndexOf( '<div', p );
			if ( b === -1 || b <= a ) return '';

			return html2.slice( a, b );
		}

		return wkExtractBetweenHeadingIds( html, 'Summary', 'Parent_debates' );
	}

	function wkReadingLoadFragment( params, cacheKey, options ) {
		var requireNative = !!( options && options.requireNative );
		var prefetch = !!( options && options.prefetch );
		var measurement = prefetch ? null : wkReadingCacheMeasurement;
		var started, source;
		if ( measurement ) {
			started = W.performance.now();
			source = wkReadingDisplayedEntry( cacheKey, requireNative ) ? 'fragment' : WK.wkPageParseCache.state( cacheKey );
			measurement.opens++;
			if ( measurement.seen.has( cacheKey ) ) measurement.reopens++;
			measurement.seen.add( cacheKey );
		}

		// The same lookup is used by foreground reading, hosted activities and
		// mobile previews. A cache miss alone goes through the shared queue.
		var load;
		try {
			var entry = wkReadingLookupFragment( cacheKey, requireNative );
			load = entry ? Promise.resolve( entry ) : new Promise( function ( resolve, reject ) {
				WK.wkParsePage( params, { prefetch: prefetch } ).done( resolve ).fail( reject );
			} ).then( function ( data ) {
				return wkReadingEntryFromData( data, requireNative );
			} );
		} catch ( error ) {
			load = Promise.reject( error );
		}

		if ( !measurement ) return load;
		return load.then( function ( entry ) {
			var duration = W.performance.now() - started;
			var sample = measurement.sources[ source ];
			sample.count++;
			sample.totalMs += duration;
			sample.maxMs = Math.max( sample.maxMs, duration );
			if ( !entry.html ) measurement.empty++;
			return entry;
		}, function ( error ) {
			measurement.failures++;
			throw error;
		} );
	}

	function wkReadingFragmentFromData( data ) {
		if ( data && data.reading && typeof data.reading.html === 'string' ) return data.reading.html;
		var html = data && data.parse ? data.parse.text : '';
		return html ? ( wkReadingExtractFragment( html ) || '' ) : '';
	}

	// Native popover targets are local to the rendered fragment. When the
	// same cached HTML coexists with a page or swipe preview, avoid duplicate
	// IDs. This is fragment insertion bookkeeping, not a tooltip engine.
	var wkReadingPopoverSerial = 0;
	function wkReadingScopePopoverTargets( target ) {
		if ( !target.querySelector( '[data-wk-popover][id]' ) ) return;
		var ids = new Map();
		target.querySelectorAll( '[data-wk-popover][id]' ).forEach( function ( panel ) {
			var old = panel.id, next;
			do { next = 'wk-reading-popover-' + ++wkReadingPopoverSerial; } while ( D.getElementById( next ) );
			ids.set( old, next );
			panel.id = next;
		} );
		target.querySelectorAll( 'button[popovertarget]' ).forEach( function ( button ) {
			var id = ids.get( button.getAttribute( 'popovertarget' ) );
			if ( id ) button.setAttribute( 'popovertarget', id );
		} );
	}

	// The native fragment insertion is shared by the reader and hosted activities.
	function wkReadingSetFragmentHtml( target, fragment ) {
		if ( typeof fragment === 'string' ) target.innerHTML = fragment;
		else target.replaceChildren( fragment );
		wkReadingScopePopoverTargets( target );
		// The reader has its own scrolling surface, not MobileFrontend's page
		// section controller. The same fragment must be readable from either
		// the canonical public cache or the authenticated parser.
		target.querySelectorAll( 'section[id^="mf-section-"], div[id^="mf-section-"]' ).forEach( function ( section ) {
			if ( !/^mf-section-[0-9]+$/.test( section.id ) ||
				!( section.classList.contains( section.id ) || section.classList.contains( 'collapsible-block' ) ||
					section.classList.contains( 'mf-collapsible-content' ) ) ) return;
			while ( section.firstChild ) section.parentNode.insertBefore( section.firstChild, section );
			section.remove();
		} );
		target.querySelectorAll( 'h2.section-heading, h3.section-heading, h4.section-heading, ' +
			'h5.section-heading, h6.section-heading, .mw-heading.section-heading' ).forEach( function ( heading ) {
			var action = heading.getAttribute( 'onclick' );
			if ( action && /^mfTempOpenSection[(][0-9]+[)];?$/.test( action.trim() ) ) heading.removeAttribute( 'onclick' );
			heading.classList.remove( 'section-heading', 'in-block', 'open-block' );
			Array.from( heading.children ).forEach( function ( child ) {
				if ( child.matches( 'span.indicator.mf-icon' ) ) child.remove();
			} );
		} );
	}

	function wkReadingActivityLinks( root ) {
		// These are ordinary links, including native editing actions. No nested reader.
		root.querySelectorAll( '.argument-title a[href], .argument-title--map a[href], ' +
			'a.bouton-modifier[href], .bouton-modifier a[href], ' +
			'a.wk-adddata-editlink[href], .wk-adddata-editlink a[href], .mw-editsection a[href], ' +
			'a.wk-adddata-link[href], .wk-adddata-link a[href], ' +
			'a[data-wk-activity-link][href]' ).forEach( function ( link ) {
			var href = link.getAttribute( 'href' );
			if ( !href || href.charAt( 0 ) === '#' ) return;
			try {
				var url = new URL( href, W.location.href );
				if ( url.origin !== W.location.origin || !/^https?:$/.test( url.protocol ) ) return;
				link.target = '_blank';
				link.relList.add( 'noopener', 'noreferrer' );
			} catch ( e ) {}
		} );
	}

	// Only native, server-rendered reading fragments may be passed here; never
	// participant responses or arbitrary imported HTML. Keep the same renderer.
	function wkReadingRenderActivityFragment( target, fragment, requireSummary ) {
		if ( !wkReadingActivity || !target || !wkReadingActivity.root.contains( target ) ) return false;
		// Existing generic hosted callers may supply a string. Only a record
		// returned by the native loader can populate the shared fragment cache.
		var entry = fragment && typeof fragment === 'object' ? fragment : null;
		var cacheKey;
		if ( entry ) {
			cacheKey = wkReadingActivityFragmentKeys.get( entry );
			if ( cacheKey === undefined ) return false;
			fragment = entry.html;
			requireSummary = true;
		}
		if ( typeof fragment !== 'string' || !fragment.trim() ) return false;
		if ( requireSummary === true ) {
			// Parse and validate in an inert template, then adopt those same nodes.
			// Never insert an invalid fragment or parse the source a second time.
			var template = D.createElement( 'template' );
			template.innerHTML = fragment;
			if ( !template.content.querySelector( '[id="Summary"]' ) ) return false;
			fragment = template.content;
		}
		// A mobile activity may replace the whole scroll body. Keep its native
		// semantic heading when doing so, just as ordinary reading restores it.
		var fullTitle = target === wkReadingActivity.ui.content &&
			target.firstElementChild && target.firstElementChild.matches( '.wk-reading-full-title' ) ? target.firstElementChild : null;
		wkReadingSetFragmentHtml( target, fragment );
		if ( fullTitle ) target.insertBefore( fullTitle, target.firstChild );
		wkReadingActivityLinks( target );
		if ( entry ) wkArgEmbedCache.set( cacheKey, entry );
		return true;
	}

	// Validate the native response once on entry, independently of the
	// assessment's choices. Never compare editorial versions or scores.
	function wkReadingNativeResponseError( data ) {
		var meta = data && data.reading;
		if ( meta && meta.source === 'deferred-no-html' ) return 'cache-miss';
		if ( !meta ) return 'cache-api-unavailable';
		if ( [ 'fragment-cache', 'vector-file', 'minerva-file', 'parser-cache', 'parser' ].indexOf( meta.source ) === -1 ||
			typeof meta.html !== 'string' || !meta.html.trim() || meta.html.length > 4194304 ||
			typeof meta.title !== 'string' || !meta.title.trim() ||
			!Number.isSafeInteger( meta.pageid ) || meta.pageid < 1 ||
			!Number.isSafeInteger( meta.revid ) || meta.revid < 1 ) return 'invalid-reading-response';
		return null;
	}

	// The LRU is still the only store of merely fetched responses; do not
	// promote speculative work or retain a second decoded response cache.
	function wkReadingEntryFromData( data, requireNative ) {
		var error = wkReadingNativeResponseError( data );
		if ( requireNative && error ) throw new Error( error );
		var html = wkReadingFragmentFromData( data );
		return Object.freeze( error ? { html: html } : {
			html: html, title: data.reading.title, pageid: data.reading.pageid, revid: data.reading.revid
		} );
	}

	function wkReadingDisplayedEntry( cacheKey, requireNative ) {
		var entry = wkArgEmbedCache.get( cacheKey );
		return entry && ( !requireNative || typeof entry.title === 'string' ) ? entry : null;
	}

	function wkReadingLookupFragment( cacheKey, requireNative ) {
		var entry = wkReadingDisplayedEntry( cacheKey, requireNative );
		if ( entry ) return entry;
		var response = WK.wkPageParseCache.get( cacheKey );
		return response ? wkReadingEntryFromData( response, requireNative ) : null;
	}

	function wkReadingAvailableFragment( cacheKey ) {
		var entry = wkReadingLookupFragment( cacheKey, false );
		return entry ? entry.html : '';
	}

	function wkReadingCanPrefetch() {
		var connection = W.navigator.connection;
		return !( connection && ( connection.saveData || connection.effectiveType === 'slow-2g' ||
			connection.effectiveType === '2g' ) );
	}

	// Explicit swipe previews can request a fragment even with data saving
	// enabled; automatic neighbor/assessment speculation retains its guard.
	function wkReadingPrefetchPage( page, options ) {
		if ( typeof page !== 'string' || !page.trim() ||
			( options && options.automatic && !wkReadingCanPrefetch() ) ) return Promise.resolve( null );
		var params = wkReadingBuildParseRequestParams( page );
		var cacheKey = WK.wkPageParseCache.key( params );
		return wkReadingLoadFragment( params, cacheKey, {
			prefetch: true, requireNative: !!( options && options.requireNative )
		} );
	}

	function wkReadingLoadActivityFragment( argPage, retry, prefetch ) {
		if ( !wkReadingActivity || typeof argPage !== 'string' || !argPage.trim() ) {
			return Promise.reject( new Error( 'reading-activity-unavailable' ) );
		}
		if ( prefetch ) return wkReadingPrefetchPage( argPage, { automatic: true, requireNative: true } );
		var params = wkReadingBuildParseRequestParams( argPage );
		var cacheKey = WK.wkPageParseCache.key( params );
		if ( retry ) wkReadingDiscardCachedFragment( cacheKey );
		WK.wkCancelPagePrefetch( [ cacheKey ] );
		return wkReadingLoadFragment( params, cacheKey, { requireNative: true } ).then( function ( entry ) {
			// Only actual display can promote a response into the shared
			// unbounded fragment store; speculative requests stay bounded.
			wkReadingActivityFragmentKeys.set( entry, cacheKey );
			return entry;
		} );
	}

	function wkReadingDiscardCachedFragment( cacheKey ) {
		wkArgEmbedCache.delete( cacheKey );
		WK.wkPageParseCache.remove( cacheKey );
	}

	function wkReadingCachedFragment( cacheKey ) {
		var entry = wkReadingDisplayedEntry( cacheKey, false );
		return entry ? entry.html : '';
	}

	function wkReadingInjectFragment( ui, cacheKey, entry ) {
		if ( !ui || !ui.content || !entry || !entry.html ) return;

		// Keep the key captured when loading started, even if rendering settings
		// change while the request is pending. Both modes retain opened fragments.
		wkReadingSetFragmentHtml( ui.content, entry.html );
		wkArgEmbedCache.set( cacheKey, entry );

		if ( UI.prependH1 ) UI.prependH1( ui, WK_READING.state.chain );

		if ( UI.updateH1Actions ) {
			try { UI.updateH1Actions( ui ); } catch ( e ) {}
		}

		ui.content.scrollTop = 0;

		requestAnimationFrame( function () {
			WK.wkIdle( function () {
				if ( typeof WK.wkOnContent === 'function' ) WK.wkOnContent( ui.content );
			} );
		} );
	}

	function wkReadingInjectLoadError( ui, argPage, empty, retry ) {
		if ( !ui || !ui.content ) return;
		// Never leave the previous argument under the new argument's navigation.
		ui.content.textContent = '';
		WK.readingActions.renderLoadError( ui.content,
			empty ? wkMsgD( 'wk-reading-empty-fragment' ) : wkMsgD( 'wk-reading-load-error' ),
			wkMsgD( 'wk-reading-retry' ), retry,
			{ href: mw.util.getUrl( argPage ), label: wkMsgD( 'wk-view-detailed-page' ) } );
		if ( UI.prependH1 ) UI.prependH1( ui, WK_READING.state.chain );
		if ( UI.updateH1Actions ) UI.updateH1Actions( ui );
		ui.content.scrollTop = 0;
	}

	function wkReadingInjectMissingPageNotice( ui, argPage ) {
		if ( !ui || !ui.content ) return;

		var formName = wkMsgD( 'wk-reading-form-name' );
		var msgText = wkMsgD( 'wk-reading-missing-text' );
		var msgBtn = wkMsgD( 'wk-reading-missing-create' );

		var formUrl = mw.util.getUrl( 'Special:FormEdit/' + formName + '/' + argPage );

		ui.content.innerHTML =
			'<div class="wk-reading-missing cdx-message cdx-message--block cdx-message--warning" style="display: block;">' +
				'<b>' + msgText + '</b>' +
				'<p><a class="mw-ui-button mw-ui-progressive" href="' + formUrl + '">' + msgBtn + '</a></p>' +
			'</div>';

		if ( UI.prependH1 ) UI.prependH1( ui, WK_READING.state.chain );
		var more = ui.panel ? ui.panel.querySelector( '.wk-h1-more' ) : null;
		if ( more ) more.remove();

		ui.content.scrollTop = 0;
	}

	function wkReadingBindScrollTrap( ui ) {
		if ( !ui || !ui.content ) return;

		if ( ui.content.dataset.wkTrapBound === '1' ) return;
		ui.content.dataset.wkTrapBound = '1';

		function atTop() { return ui.content.scrollTop <= 0; }
		function atBottom() { return ui.content.scrollTop + ui.content.clientHeight >= ui.content.scrollHeight - 1; }

		ui.content.addEventListener( 'wheel', function ( e ) {
			if ( e.ctrlKey ) return;
			var dy = e.deltaY || 0;
			if ( ( dy > 0 && !atBottom() ) || ( dy < 0 && !atTop() ) ) return;
			e.preventDefault();
			e.stopPropagation();
		}, { passive: false } );

		var touchStartY = 0;

		ui.content.addEventListener( 'touchstart', function ( e ) {
			if ( !e.touches || !e.touches.length ) return;
			touchStartY = e.touches[ 0 ].clientY;
		}, { passive: true } );

		ui.content.addEventListener( 'touchmove', function ( e ) {
			if ( !e.touches || !e.touches.length ) return;
			var y = e.touches[ 0 ].clientY;
			var dy = touchStartY - y;
			if ( ( dy > 0 && !atBottom() ) || ( dy < 0 && !atTop() ) ) return;
			e.preventDefault();
			e.stopPropagation();
		}, { passive: false } );
	}

	/* =========================
		Open / close
	   ========================= */

	function wkReadingBuildChainForClick( titleEl, argPage ) {
		if ( !titleEl || !argPage ) return { chain: [], mode: '' };

		if ( UI.isClickInsideReading && UI.isClickInsideReading( titleEl ) ) {
			var chain2 = WK_READING.state.chain.slice();

			if ( !chain2.length ) {
				var debateTitle = wkGetDebateTitleFromHeading() || '';
				if ( debateTitle ) chain2.push( { page: '', title: debateTitle, type: '' } );
			} else if ( chain2[ 0 ] && chain2[ 0 ].page ) {
				var debateTitle2 = wkGetDebateTitleFromHeading() || '';
				if ( debateTitle2 ) chain2.unshift( { page: '', title: debateTitle2, type: '' } );
			}

			var parentType = 'pour';
			for ( var i = chain2.length - 1; i >= 0; i-- ) {
				if ( chain2[ i ] && chain2[ i ].page && chain2[ i ].type ) { parentType = chain2[ i ].type; break; }
			}

			var localType = wkReadingGetTypeFromTitleEl( titleEl );
			var combinedType = wkReadingTypeCombine( parentType, localType );

			chain2.push( {
				page: argPage,
				title: wkGetArgumentTitleFromNode( titleEl ) || ( titleEl.textContent || '' ).trim(),
				type: combinedType,
				editHref: wkReadingGetEditDisplayedTitleHrefFromTitleEl( titleEl ),
				detailHref: wkReadingGetLinkFromTitleEl( titleEl ).href
			} );

			return { chain: chain2, mode: 'append' };
		}

		return { chain: wkReadingBuildChainFromDom( titleEl ), mode: 'rebuild' };
	}

	// Action context belongs to a chain occurrence, not a globally remembered page:
	// the same argument may be displayed in different editable parent lists.
	function wkReadingUpdateH1Links( argPage, ui ) {
		var chain = WK_READING.state.chain;
		var current = chain[ chain.length - 1 ];
		var links = { editHref: '#', detailHref: mw.util.getUrl( argPage ) };
		if ( current && current.page === argPage ) {
			links.editHref = current.editHref || '#';
			if ( current.detailHref && WK.hrefToPageTitle( current.detailHref ) === argPage ) {
				links.detailHref = current.detailHref;
			}
		}
		WK_READING.state.h1Links = links;
		if ( ui.panel ) {
			ui.panel.dataset.wkEditTitleHref = links.editHref;
			ui.panel.dataset.wkDetailHref = links.detailHref;
		}
		// Update existing controls immediately, including while the next load is pending.
		if ( UI.updateH1Actions ) UI.updateH1Actions( ui );
	}

	function wkReadingHistoryIsOn() {
		try { return !!( W.history && W.history.pushState ); } catch ( e ) {}
		return false;
	}

	function wkReadingHistoryIsReadingState( st ) {
		try { return !!( st && st.wkReading === 1 ); } catch ( e ) {}
		return false;
	}

	function wkReadingHistoryIsRestorableState( st ) {
		if ( !wkReadingHistoryIsReadingState( st ) ) return false;
		if ( !st.page || !Array.isArray( st.chain ) || !st.chain.length ) return false;
		return true;
	}

	function wkReadingHistoryCloneChain( chain ) {
		var out = [];

		for ( var i = 0; i < ( chain ? chain.length : 0 ); i++ ) {
			var it = chain[ i ];
			if ( !it ) continue;

			var entry = { page: it.page || '', title: it.title || '', type: it.type || '' };
			// Absence is retained so older browser-history entries remain recognizable.
			if ( typeof it.editHref === 'string' ) entry.editHref = it.editHref;
			if ( typeof it.detailHref === 'string' ) entry.detailHref = it.detailHref;
			out.push( entry );
		}

		return out;
	}

	function wkReadingHistoryGetSiblingsSnapshot( chain ) {
		var depth = wkReadingGetDepthFromChain( chain );
		var stored = WK_READING.state.siblingsByDepth
			? WK_READING.state.siblingsByDepth[ depth ]
			: null;
		var out = [];

		for ( var i = 0; i < ( stored ? stored.length : 0 ); i++ ) {
			if ( stored[ i ] && stored[ i ].page ) {
				out.push( {
					page: stored[ i ].page,
					title: stored[ i ].title || ''
				} );
			}
		}

		return out;
	}

	function wkReadingHistoryNewSessionId() {
		return String( Date.now() ) + '-' + String( Math.random() ).slice( 2 );
	}

	function wkReadingHistoryBuildState( argPage, chain, step ) {
		return {
			wkReading: 1,
			wkReadingVersion: 3,
			wkReadingSession: WK_READING.state._wkHistorySession || '',
			wkReadingStep: step,
			page: argPage,
			chain: wkReadingHistoryCloneChain( chain ),
			h1Links: {
				editHref: ( WK_READING.state.h1Links && WK_READING.state.h1Links.editHref ) || '#',
				detailHref: ( WK_READING.state.h1Links && WK_READING.state.h1Links.detailHref ) || ''
			},
			siblings: wkReadingHistoryGetSiblingsSnapshot( chain )
		};
	}

	function wkReadingHistoryPushState( argPage, chain, activity ) {
		if ( !wkReadingHistoryIsOn() || ( !activity && ( !argPage || !chain || !chain.length ) ) ) return;

		try {
			if ( !WK_READING.state._wkHistorySession ) {
				WK_READING.state._wkHistorySession = wkReadingHistoryNewSessionId();
				WK_READING.state._wkHistoryStep = 0;
			}

			var step = ( WK_READING.state._wkHistoryStep || 0 ) + 1;
			// The activity history entry contains no argument, answer or score.
			var st = activity ? { wkReading: 1, wkReadingActivity: 1,
				wkReadingSession: WK_READING.state._wkHistorySession, wkReadingStep: step } :
				wkReadingHistoryBuildState( argPage, chain, step );

			W.history.pushState( st, '', W.location.href );
			WK_READING.state._wkHistoryStep = step;
		} catch ( e ) {}
	}

	function wkReadingHistoryRestoreState( st ) {
		if ( !wkReadingHistoryIsRestorableState( st ) ) return false;

		var chain = wkReadingHistoryCloneChain( st.chain );
		if ( !chain.length ) return false;

		WK_READING.state._wkHistorySession = st.wkReadingSession || wkReadingHistoryNewSessionId();
		WK_READING.state._wkHistoryStep = Number( st.wkReadingStep ) || 1;
		WK_READING.state.chain = chain;
		var current = chain[ chain.length - 1 ];
		// Older history stored links only for the current entry. Recover them only
		// when their destination matches; a stale child's edit link is not safe.
		if ( current && current.page === st.page && typeof current.editHref !== 'string' &&
			st.h1Links && WK.hrefToPageTitle( st.h1Links.detailHref ) === st.page ) {
			current.editHref = st.h1Links.editHref || '#';
			current.detailHref = st.h1Links.detailHref;
		}

		if ( st.siblings && st.siblings.length ) {
			wkReadingStoreSiblingsAtDepth( wkReadingGetDepthFromChain( chain ), st.siblings );
		}

		wkOpenReadingModeFromPageTitle( st.page, chain, { history: false } );
		return true;
	}

	function wkReadingHistoryResetSession() {
		WK_READING.state._wkHistorySession = '';
		WK_READING.state._wkHistoryStep = 0;
	}

	function wkReadingHistoryBindBack() {
		if ( typeof WK.wkOnce !== 'function' ) return;
		if ( !WK.wkOnce( 'wk:reading:back' ) ) return;

		W.addEventListener( 'popstate', function ( e ) {
			if ( wkReadingActivity ) {
				wkCloseReadingMode( { fromPop: true } );
				return;
			}
			if ( WK_READING.state._wkHistorySkipNextPop ) {
				WK_READING.state._wkHistorySkipNextPop = 0;
				wkReadingHistoryResetSession();
				return;
			}

			/*	Un retour système ferme aussi le sommaire mobile avant de restaurer l’étape précédente.	*/
			try {
				if ( UI.ensureUi && D.documentElement.classList.contains( 'wk-reading-active' ) ) {
					var ui = UI.ensureUi();
					if ( ui && ui.root && ui.root.classList.contains( 'is-sheet-open' ) && ui._wkLeftClose ) {
						ui._wkLeftClose();
					}
				}
			} catch ( e2 ) {}

			if ( wkReadingHistoryRestoreState( e.state ) ) return;

			if ( D.documentElement.classList.contains( 'wk-reading-active' ) ) {
				wkCloseReadingMode( { fromPop: true } );
			}
		}, true );
	}

	// Reuse the current skin adapter, scroll trap and close/focus lifecycle.
	// An activity owns its content and session; the reader owns only the surface.
	function wkOpenReadingActivity( options ) {
		if ( !options || typeof options.mount !== 'function' ||
			typeof options.title !== 'string' || !UI.ensureUi || wkReadingActivity ||
			D.documentElement.classList.contains( 'wk-reading-active' ) ||
			D.getElementById( 'wk-reading-mode' ) || WK_READING.state._wkHistorySkipNextPop ) return false;
		var previousFocus = D.activeElement;
		var debateTitle = typeof options.debateTitle === 'string' && options.debateTitle.trim()
			? ( wkGetDebateTitleFromHeading() || options.debateTitle ) : '';
		var ui = UI.ensureUi( { activity: true, title: options.title, siblings: options.siblings === true } );
		if ( !ui || !ui.root || !ui.content ) return false;
		wkReadingReturnFocus = previousFocus !== D.body ? previousFocus : null;
		wkReadingActivity = { root: ui.root, ui: ui, onClose: options.onClose, debateTitle: debateTitle };
		wkReadingSetActive( true );
		wkReadingBindScrollTrap( ui );
		ui.content.tabIndex = -1;
		ui.content.setAttribute( 'role', 'region' );
		ui.content.setAttribute( 'aria-label', options.title );
		try {
			wkReadingSetActivityHeading( options.title );
			options.mount( ui.content );
			wkReadingActivityLinks( ui.content );
			WK.readingActions.focus( ui.content );
			wkReadingHistoryPushState( null, null, true );
			return true;
		} catch ( e ) {
			wkCloseReadingMode( { fromPop: true } );
			return false;
		}
	}

	function wkReadingSetActivityHeading( title, side, focus, titleEl ) {
		if ( !wkReadingActivity || typeof title !== 'string' || !title.trim() ) return false;
		var ui = wkReadingActivity.ui;
		if ( !ui.root.isConnected ) return false;
		// Close a mobile contents sheet before moving focus to the new heading.
		if ( ui._wkLeftClose ) ui._wkLeftClose();
		var link = titleEl && wkReadingGetLinkFromTitleEl( titleEl );
		ui.activityHeadingLinks = link ? {
			editHref: wkReadingGetEditDisplayedTitleHrefFromTitleEl( titleEl ),
			detailHref: link.href
		} : null;
		var heading = ( UI.setActivityHeading || WK.readingActions.setActivityHeading )( ui, title, side );
		if ( !heading ) return false;
		if ( wkReadingActivity.debateTitle && ui.stack && ui.stack.isConnected ) {
			// The root uses the same return-to-debate action as ordinary reading.
			// No argument page or answer is written into the native reading chain.
			var chain = ( side === 'pro' || side === 'con' ) ? [
				{ title: wkReadingActivity.debateTitle, page: '' },
				{ title: title, page: '', type: side === 'con' ? 'contre' : 'pour' }
			] : [];
			wkReadingRenderBreadcrumbs( ui, chain );
			// Vector initially hides the empty activity stack. Reveal it only
			// for a real breadcrumb, and clear it again on the summary.
			if ( ui.stack.hidden !== !chain.length ) ui.stack.hidden = !chain.length;
		}
		ui.content.scrollTop = 0;
		if ( focus ) WK.readingActions.focus( heading );
		return true;
	}

	function wkOpenReadingModeFromPageTitle( argPage, chainOpt, options ) {
		if ( !WK_READING.enabled || wkReadingActivity ) return;
		if ( !UI.ensureUi ) return;

		var previousFocus = D.activeElement;
		var wasActive = D.documentElement.classList.contains( 'wk-reading-active' );
		var ui = UI.ensureUi();
		if ( !ui ) return;
		if ( !wasActive ) wkReadingReturnFocus = previousFocus !== D.body ? previousFocus : null;
		var useHistory = !( options && options.history === false );

		if ( ui.panel && !wasActive ) {
			ui.panel.classList.add( 'is-loading' );
		}

		wkReadingSetActive( true );

		wkReadingBindScrollTrap( ui );
		wkReadingBindSiblingsDelegation( ui );

		if ( chainOpt && chainOpt.length ) WK_READING.state.chain = wkReadingHistoryCloneChain( chainOpt );

		wkReadingUpdateH1Links( argPage, ui );

		wkReadingMarkLevel1Visited( argPage );

		if ( useHistory ) wkReadingHistoryPushState( argPage, WK_READING.state.chain );

		// Move focus before replacing a parent control or argument subtree. A late
		// response never moves it again, so subsequent user focus changes are kept.
		ui.content.tabIndex = -1;
		ui.content.setAttribute( 'role', 'region' );
		var current = WK_READING.state.chain[ WK_READING.state.chain.length - 1 ];
		ui.content.setAttribute( 'aria-label', current ? ( current.title || argPage ) : argPage );
		if ( !wasActive || previousFocus === D.body ||
			( UI.isClickInsideReading && UI.isClickInsideReading( previousFocus ) ) ) {
			WK.readingActions.focus( ui.content );
		}
		wkReadingRenderStack( ui, WK_READING.state.chain );

		ui.content.scrollTop = 0;

		var openSeq = ( WK_READING.state._wkOpenSeq || 0 ) + 1;
		WK_READING.state._wkOpenSeq = openSeq;
		WK_READING.state._wkCurrentPage = argPage;

		var parseParams = wkReadingBuildParseRequestParams( argPage );
		var cacheKey = WK.wkPageParseCache.key( parseParams );
		WK.wkCancelPagePrefetch( [ cacheKey ] );
		var retryChain = wkReadingHistoryCloneChain( WK_READING.state.chain );
		function retry() {
			if ( WK_READING.state._wkOpenSeq !== openSeq ||
				!D.documentElement.classList.contains( 'wk-reading-active' ) ) return;
			// Explicit retry bypasses only this fragment and response, not other
			// pages or a request already shared with a prefetch.
			wkReadingDiscardCachedFragment( cacheKey );
			wkOpenReadingModeFromPageTitle( argPage, retryChain, { history: false } );
		}
		ui.content.setAttribute( 'aria-busy', 'true' );
		wkReadingLoadFragment( parseParams, cacheKey )
			.then( function ( entry ) {
				if ( WK_READING.state._wkOpenSeq !== openSeq ) return;
				if ( !D.documentElement.classList.contains( 'wk-reading-active' ) ) return;

				ui.content.removeAttribute( 'aria-busy' );
				if ( !entry.html ) {
					wkReadingInjectLoadError( ui, argPage, true, retry );
					if ( ui.panel ) ui.panel.classList.remove( 'is-loading' );
					return;
				}

				wkReadingInjectFragment( ui, cacheKey, entry );

				requestAnimationFrame( function () {
					if ( WK_READING.state._wkOpenSeq !== openSeq ) return;
					if ( ui.panel ) ui.panel.classList.remove( 'is-loading' );
					// Only a successfully displayed, still-current argument may
					// schedule speculative work; adapters must not delay the read.
					if ( UI.onFragmentReady ) UI.onFragmentReady( ui, openSeq );
				} );
			} )
			.catch( function ( err ) {
				if ( WK_READING.state._wkOpenSeq !== openSeq ) return;
				if ( !D.documentElement.classList.contains( 'wk-reading-active' ) ) return;

				ui.content.removeAttribute( 'aria-busy' );
				if ( err === 'missingtitle' ) {
					wkReadingInjectMissingPageNotice( ui, argPage );
				} else {
					wkReadingInjectLoadError( ui, argPage, false, retry );
				}

				if ( ui.panel ) ui.panel.classList.remove( 'is-loading' );
			} );
	}

	function wkOpenReadingModeFromTitleEl( titleEl ) {
		if ( !titleEl || wkReadingActivity ) return;

		var ownArg = titleEl.closest ? titleEl.closest( '.argument' ) : null;
		if ( ownArg && ownArg.classList.contains( 'level-1' ) ) {
			if ( $ ) $( titleEl ).addClass( 'visited' );
			else titleEl.classList.add( 'visited' );
		}

		var link = wkReadingGetLinkFromTitleEl( titleEl );
		var argPage = link ? link.page : '';
		if ( !argPage ) return;

		var built = wkReadingBuildChainForClick( titleEl, argPage );
		var chain = built && built.chain ? built.chain : null;
		if ( !chain || !chain.length ) return;

		wkReadingStoreSiblingsSnapshotFromTitleEl( titleEl, chain );

		WK_READING.state.chain = chain;

		wkOpenReadingModeFromPageTitle( argPage, chain );
	}

	function wkReadingBindGlobalEsc() {
		if ( typeof WK.wkOnce !== 'function' ) return;
		if ( !WK.wkOnce( 'wk:reading:esc' ) ) return;

		D.addEventListener( 'keydown', function ( e ) {
			var key = e.key || '';
			var code = e.keyCode || 0;

			if ( key !== 'Escape' && key !== 'Esc' && code !== 27 ) return;
			if ( !D.documentElement.classList.contains( 'wk-reading-active' ) || e.defaultPrevented ) return;
			e.preventDefault();
			if ( WK.readingActions.closeOpenMenus( true ) ) return;
			var ui = UI.ensureUi ? UI.ensureUi() : null;
			if ( ui && ui.root && ui.root.classList.contains( 'is-sheet-open' ) && ui._wkLeftClose ) {
				ui._wkLeftClose( true );
				return;
			}
			if ( typeof WK.wkCloseReadingMode === 'function' ) WK.wkCloseReadingMode();
		} );
	}

	wkReadingBindGlobalEsc();
	wkReadingHistoryBindBack();

	function wkCloseReadingMode( options ) {
		var activity = wkReadingActivity;
		// Capture before deactivating or removing the scroll container.
		var activityScrollTop = activity && activity.ui.content ? activity.ui.content.scrollTop : 0;
		wkReadingActivity = null;
		var fromPop = !!( options && options.fromPop );
		var shouldReturnToDebate = false;
		var historyStep = Number( WK_READING.state._wkHistoryStep ) || 0;

		/*	Une fermeture volontaire quitte toute la session de lecture d’un coup.	*/
		try {
			if ( !fromPop && historyStep > 0 && wkReadingHistoryIsOn() ) {
				var st = W.history.state;
				if (
					wkReadingHistoryIsReadingState( st ) &&
					( !WK_READING.state._wkHistorySession || st.wkReadingSession === WK_READING.state._wkHistorySession )
				) {
					shouldReturnToDebate = true;
					WK_READING.state._wkHistorySkipNextPop = 1;
					W.history.go( -historyStep );
				}
			}
		} catch ( e ) {}

		WK_READING.state._wkOpenSeq = ( WK_READING.state._wkOpenSeq || 0 ) + 1;
		WK_READING.state._wkCurrentPage = '';
		WK.wkCancelPagePrefetch();
		wkReadingSetActive( false );

		try {
			if ( UI.closeUi ) {
				UI.closeUi();
			} else {
				var root = D.getElementById( 'wk-reading-mode' );
				if ( root && root.parentNode ) root.parentNode.removeChild( root );
			}
		} catch ( e2 ) {}

		if ( activity && typeof activity.onClose === 'function' ) {
			try { activity.onClose( activityScrollTop ); } catch ( e3 ) {}
		}
		WK.readingActions.focus( wkReadingReturnFocus );
		wkReadingReturnFocus = null;

		if ( !shouldReturnToDebate ) {
			WK_READING.state._wkHistorySkipNextPop = 0;
			wkReadingHistoryResetSession();
		}
	}

	function wkReadingBuildParseRequestParams( argPage ) {
		var base = {
			action: 'parse',
			formatversion: 2,
			page: argPage,
			prop: 'text',
			usearticle: 1,
			uselang: ( mw.config.get( 'wgUserLanguage' ) || 'fr' ).toLowerCase(),
			redirects: 1
		};

		var extra = ( UI.getParseParams ? UI.getParseParams() : null ) || {};
		for ( var k in extra ) base[ k ] = extra[ k ];

		return base;
	}

	/* =========================
		Exports
	   ========================= */

	WK.WK_READING = WK_READING;

	WK.wkReadingSetAdapter = wkReadingSetAdapter;

	if ( WK._wkReadingPendingAdapter ) {
		wkReadingSetAdapter( WK._wkReadingPendingAdapter );
		WK._wkReadingPendingAdapter = null;
	}

	WK.wkOpenReadingModeFromTitleEl = wkOpenReadingModeFromTitleEl;
	WK.wkOpenReadingModeFromPageTitle = wkOpenReadingModeFromPageTitle;
	WK.wkCloseReadingMode = wkCloseReadingMode;

	WK.wkReadingRenderStack = wkReadingRenderStack;
	WK.wkOpenReadingActivity = wkOpenReadingActivity;
	WK.wkReadingSetActivityHeading = wkReadingSetActivityHeading;
	WK.wkReadingSetActivitySiblings = wkReadingSetActivitySiblings;
	WK.wkReadingRenderActivityFragment = wkReadingRenderActivityFragment;
	WK.wkReadingLoadActivityFragment = wkReadingLoadActivityFragment;
	WK.wkReadingActivityLinks = wkReadingActivityLinks;

	W.WK_READING = WK_READING;
	W.wkOpenReadingModeFromTitleEl = wkOpenReadingModeFromTitleEl;
	W.wkOpenReadingModeFromPageTitle = wkOpenReadingModeFromPageTitle;
	W.wkCloseReadingMode = wkCloseReadingMode;

	WK.wkReadingBuildParseRequestParams = wkReadingBuildParseRequestParams;
	W.wkReadingBuildParseRequestParams = wkReadingBuildParseRequestParams;
	WK.wkReadingExtractFragment = wkReadingExtractFragment;
	WK.wkReadingFragmentFromData = wkReadingFragmentFromData;
	WK.wkReadingScopePopoverTargets = wkReadingScopePopoverTargets;
	WK.wkReadingCachedFragment = wkReadingCachedFragment;
	WK.wkReadingAvailableFragment = wkReadingAvailableFragment;
	WK.wkReadingCanPrefetch = wkReadingCanPrefetch;
	WK.wkReadingPrefetchPage = wkReadingPrefetchPage;
	W.wkReadingExtractFragment = wkReadingExtractFragment;

	// Local, opt-in measurements. No content, titles, samples or events are sent
	// anywhere. Snapshot sizes count HTML code units, not JavaScript heap usage.
	function wkReadingCacheSnapshot() {
		var codeUnits = 0;
		wkArgEmbedCache.forEach( function ( entry ) { codeUnits += entry.html.length; } );
		var result = {
			fragments: { entries: wkArgEmbedCache.size, htmlCodeUnits: codeUnits },
			responses: WK.wkPageParseCache.stats(),
			measurement: null
		};
		var measurement = wkReadingCacheMeasurement;
		if ( measurement ) {
			result.measurement = {
				opens: measurement.opens, reopens: measurement.reopens,
				distinctKeys: measurement.seen.size,
				failures: measurement.failures, empty: measurement.empty, sources: {}
			};
			Object.keys( measurement.sources ).forEach( function ( source ) {
				var sample = measurement.sources[ source ];
				result.measurement.sources[ source ] = {
					count: sample.count, meanMs: sample.count ? sample.totalMs / sample.count : 0,
					maxMs: sample.maxMs
				};
			} );
		}
		return result;
	}

	WK.wkReadingCacheDiagnostics = {
		start: function () {
			wkReadingCacheMeasurement = {
				opens: 0, reopens: 0, failures: 0, empty: 0,
				seen: new Set(), sources: {}
			};
			[ 'fragment', 'response', 'pending', 'network' ].forEach( function ( source ) {
				wkReadingCacheMeasurement.sources[ source ] = { count: 0, totalMs: 0, maxMs: 0 };
			} );
		},
		snapshot: wkReadingCacheSnapshot,
		stop: function () {
			var result = wkReadingCacheSnapshot();
			wkReadingCacheMeasurement = null;
			return result;
		}
	};

}() );
