( function () {
	'use strict';

	const targets = mw.config.get( 'wgWikidebatesAuthNavigationTargets' );
	if ( !targets || typeof targets !== 'object' ) {
		return;
	}
	const pending = new Map();

	function reset( link ) {
		const entry = pending.get( link );
		if ( entry && link.getAttribute( 'href' ) === entry.expanded ) {
			link.setAttribute( 'href', entry.original );
		}
		pending.delete( link );
	}

	function activate( event ) {
		if ( ( event.type === 'click' && event.button !== 0 ) ||
			( event.type === 'auxclick' && event.button !== 1 ) || event.defaultPrevented ) {
			return;
		}
		const node = event.target;
		const link = node && typeof node.closest === 'function' && node.closest( 'a[href]' );
		if ( !link ) {
			return;
		}
		for ( const id of [ 'login', 'signup', 'minerva-login', 'mobile', 'watch' ] ) {
			const target = targets[ id ];
			if ( !target || !link.closest( '.wd-auth-return-' + id ) ||
				link.getAttribute( 'href' ) !== target.href ||
				typeof target.path !== 'string' || typeof target.query !== 'string' ) {
				continue;
			}
			const expanded = target.path + '?' + target.query;
			try {
				if ( !expanded.startsWith( '/' ) || expanded.startsWith( '//' ) ||
					new URL( expanded, window.location.origin ).origin !== window.location.origin ) {
					return;
				}
			} catch ( e ) {
				return;
			}
			pending.set( link, { original: target.href, expanded: expanded } );
			link.setAttribute( 'href', expanded );
			// Retain the browser's own navigation (including modifier keys).
			// Never leave the expanded URL in a restored or still-open page.
			setTimeout( function () { reset( link ); }, 0 );
			return;
		}
	}

	document.addEventListener( 'click', activate, true );
	document.addEventListener( 'auxclick', activate, true );
	window.addEventListener( 'pageshow', function () {
		pending.forEach( function ( entry, link ) { reset( link ); } );
	} );
}() );
