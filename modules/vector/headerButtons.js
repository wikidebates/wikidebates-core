/*	Wikidébats — Vector header buttons (NS0) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	function isVector() {
		try {
			var skin = mw && mw.config ? mw.config.get( 'skin' ) : '';
			return ( skin === 'vector' || skin === 'vector-2022' );
		} catch ( e ) {}
		return false;
	}

	function vectorHeaderButtons() {
		if ( !isVector() ) return;
		if ( !WK.wkIsNs || !WK.wkIsView ) return;
		if ( !WK.wkIsNs( 0 ) || !WK.wkIsView() ) return;

		try {
			var span = D.getElementById( 'bouton-renommer' );
			var heading = D.querySelector( '.firstHeading' ) || D.getElementById( 'firstHeading' );
			if ( WK.wkMovePageControl( span, heading, { display: 'inline' } ) ) {
				var a = span.querySelector( 'a' );
				if ( a && a.textContent ) {
					// Cached pre-migration icons retain a readable name.
					if ( !a.hasAttribute( 'aria-label' ) ) {
						a.setAttribute( 'aria-label', typeof WK.wkMsg === 'function' ? WK.wkMsg( 'wk-rename-page' ) : a.textContent.trim() );
					}
					a.textContent = '';
				}
			}

			var bouton = D.getElementById( 'bouton-modifier-sujet' );
			var contentSub = D.getElementById( 'contentSub' );
			WK.wkMovePageControl( bouton, contentSub, { display: 'inline-flex', verticalAlign: 'middle' } );
			WK.wkMoveCategoryControl();

			var marker = D.querySelector( '#bouton-modifier-interlangue' );
			var container = D.querySelector( '#p-lang-btn .vector-dropdown-content' );
			var NEW_ID = 'modifier-langues-lien';

			if ( marker && container && !D.getElementById( NEW_ID ) ) {
				var sourceLink = marker.querySelector( 'a' );
				if ( sourceLink && sourceLink.href ) {
					var wantedTooltip = ( marker.getAttribute( 'data-wk-tooltip' ) || '' ).trim();

					// Move the server's link, preserving its actual title and other attributes.
					var newLink = sourceLink;
					newLink.id = NEW_ID;
					newLink.textContent = ( sourceLink.textContent || '' ).trim() || WK.wkMsg( 'wk-edit' );
					newLink.className = ( ( sourceLink.getAttribute( 'class' ) || '' ).trim() +
						' interlanguage-edit-link wk-icon-before wk-icon-edit' ).trim();
					newLink.setAttribute( 'rel', 'nofollow' );

					if ( wantedTooltip ) {
						newLink.setAttribute( 'title', wantedTooltip );
						newLink.setAttribute( 'data-tooltip', wantedTooltip );
						newLink.setAttribute( 'aria-label', wantedTooltip );
					}

					var wrap = D.createElement( 'div' );
					wrap.className = 'modifier-langues';
					wrap.appendChild( newLink );

					container.appendChild( wrap );
					marker.remove();
				}
			}
		} catch ( e ) {}
	}

	function init() {
		if ( !isVector() ) return;
		try {
			if ( typeof WK.wkIsNs === 'function' && typeof WK.wkIsView === 'function' ) {
				if ( !WK.wkIsNs( 0 ) || !WK.wkIsView() ) return;
			}
		} catch ( e ) {}

		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:vector:headerButtons' ) ) return;
		}

		var pendingMenu = null;
		function update() {
			vectorHeaderButtons();
			if ( !D.getElementById( 'bouton-modifier-interlangue' ) ) {
				if ( pendingMenu ) { pendingMenu(); pendingMenu = null; }
				return;
			}
			if ( ( !pendingMenu || !pendingMenu.pending ) && !D.querySelector( '#p-lang-btn .vector-dropdown-content' ) ) {
				pendingMenu = WK.wkWaitForDom( function () {
					return D.querySelector( '#p-lang-btn .vector-dropdown-content' );
				}, function () {
					pendingMenu = null;
					vectorHeaderButtons();
				}, 4000 );
			}
		}
		update();
		WK.wkBindContentScan( update );
	}

	WK.vectorHeaderButtons = vectorHeaderButtons;

	try { init(); } catch ( e ) {}

}() );
