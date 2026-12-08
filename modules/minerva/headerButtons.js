/*	Wikidébats — Minerva header buttons (NS0 et NS2) */
( function () {
	'use strict';

	var D = document;
	var W = window;
	var $ = jQuery;
	var $D = $( D );

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	function wkReplaceUserEditLink_Minerva() {
		if ( D.getElementById( 'wk-ca-form-edit' ) ) return;
		function replaceLink() {
			var caEdit = D.querySelector( '#ca-edit' );
			var pageName = mw.config.get( 'wgPageName' );

			if ( !caEdit || !pageName ) return false;

			var formName = WK.wkForm( 'wk-form-user-page' );

			caEdit.href = mw.util.getUrl( 'Special:FormEdit/' + formName + '/' + pageName );
			return true;
		}

		WK.wkWaitForDom( function () {
			return D.querySelector( '#ca-edit' );
		}, function () {
			replaceLink();
		}, 4000 );

		// ResourceLoader has already installed the messages and wiki names.
	}

	function wkMoveButtonsNS0_Minerva() {
		var pendingSubject = null;
		function moveHeaderControls() {
			var rename = D.getElementById( 'bouton-renommer' );
			var heading = D.getElementById( 'firstHeading' );
			if ( rename && heading && rename.parentNode !== heading ) {
				if ( !rename.firstChild || rename.firstChild.nodeType !== 3 || !/^\s/.test( rename.firstChild.nodeValue ) ) {
					rename.prepend( ' ' );
				}
				WK.wkMovePageControl( rename, heading, { display: 'inline-flex' } );
			}
			var subject = D.getElementById( 'bouton-modifier-sujet' );
			var tagline = D.querySelector( '.pre-content.heading-holder .tagline' );
			if ( subject && tagline ) {
				if ( pendingSubject ) { pendingSubject(); pendingSubject = null; }
				WK.wkMovePageControl( subject, tagline, { cssFloat: 'right', display: 'inline' } );
			} else if ( subject && ( !pendingSubject || !pendingSubject.pending ) ) {
				pendingSubject = WK.wkWaitForDom( function () {
					var control = D.getElementById( 'bouton-modifier-sujet' );
					var target = D.querySelector( '.pre-content.heading-holder .tagline' );
					return control && target ? { control: control, target: target } : null;
				}, function ( result ) {
					pendingSubject = null;
					WK.wkMovePageControl( result.control, result.target, { cssFloat: 'right', display: 'inline' } );
				}, 4000 );
			}
			WK.wkMoveCategoryControl();
		}
		moveHeaderControls();
		WK.wkBindContentScan( moveHeaderControls );

		function moveInterlanguage() {
			var body = D.body;

			if ( body.classList.contains( 'ns-0' ) && body.classList.contains( 'is-authenticated' ) ) {
				var bouton = D.getElementById( 'bouton-modifier-interlangue' );
				if ( !bouton ) return;

				var lien = bouton.querySelector( 'a' );
				if ( lien && lien.href ) {
					var ul = D.getElementById( 'p-tb' );

					if ( ul && ul.tagName === 'UL' ) {
						var li = D.createElement( 'li' );
						li.className = 'toggle-list-item';
						// Move the native link rather than discarding its tooltip attributes.
						var link = lien;
						link.className = 'toggle-list-item__anchor mw-ui-icon mw-ui-icon-before mw-ui-icon-wikimedia-language-base20';
						link.replaceChildren();
						var icon = D.createElement( 'span' );
						icon.className = 'toggle-list-item__icon';
						var label = D.createElement( 'span' );
						label.className = 'toggle-list-item__label';
						label.textContent = WK.wkMsg( 'wk-interlanguage-label' );
						icon.appendChild( label );
						link.appendChild( icon );
						li.appendChild( link );
						ul.appendChild( li );
						// Retain the source until the actual destination exists.
						bouton.remove();
					}
				}
			}
		}


		function replaceEditIcon() {
			if ( !D.body.classList.contains( 'is-authenticated' ) ) return;
			var editLink = D.querySelector( '#p-tb li a.menu__item--page-actions-overflow-editfull' );
			if ( editLink ) {
				var icon = editLink.querySelector( '.minerva-icon' );
				if ( icon && icon.classList.contains( 'minerva-icon--edit' ) ) {
					icon.classList.remove( 'minerva-icon--edit' );
					icon.classList.add( 'minerva-icon--wikicode' );
				}
			}
		}


		var pendingEdit = null, pendingMenu = null;
		function findEditLink() {
			var caEdit = D.querySelector( '#ca-edit' );
			if ( !caEdit ) return null;
			var boutonSujet = D.querySelector( '#bouton-modifier-sujet a' );
			if ( boutonSujet && boutonSujet.href ) return { caEdit: caEdit, href: boutonSujet.href, mode: 'sujet' };
			var boutonCats = D.querySelector( '#bouton-modifier-categories a' );
			if ( boutonCats && boutonCats.href ) return { caEdit: caEdit, href: boutonCats.href, mode: 'cats' };
			return null;
		}
		function updateEditLink( result ) {
			var href = result.mode === 'sujet' ? result.href.replace( 'Sujet_de_d', 'D' ) :
				result.href.replace( "Rubriques_d%27a", 'A' );
			if ( result.caEdit.href !== href ) result.caEdit.href = href;
		}
		WK.wkBindContentScan( function () {
			moveInterlanguage();
			replaceEditIcon();
			if ( D.body.classList.contains( 'is-authenticated' ) &&
				D.getElementById( 'bouton-modifier-interlangue' ) && !D.querySelector( 'ul#p-tb' ) &&
				( !pendingMenu || !pendingMenu.pending ) ) {
				pendingMenu = WK.wkWaitForDom( function () {
					return D.querySelector( 'ul#p-tb' );
				}, function () {
					pendingMenu = null;
					moveInterlanguage();
					replaceEditIcon();
				}, 4000 );
			}
			if ( D.getElementById( 'wk-ca-form-edit' ) ) {
				if ( pendingEdit ) { pendingEdit(); pendingEdit = null; }
				return;
			}
			var result = findEditLink();
			if ( result ) {
				if ( pendingEdit ) { pendingEdit(); pendingEdit = null; }
				updateEditLink( result );
			} else if ( ( !pendingEdit || !pendingEdit.pending ) && D.querySelector( '#bouton-modifier-sujet a, #bouton-modifier-categories a' ) ) {
				pendingEdit = WK.wkWaitForDom( findEditLink, function ( value ) {
					pendingEdit = null;
					updateEditLink( value );
				}, 4000 );
			}
		} );
	}

	function init() {
		try {
			if ( mw && mw.config && mw.config.get( 'skin' ) !== 'minerva' ) return;
		} catch ( e ) {}

		try {
			if ( typeof WK.wkIsNs === 'function' && typeof WK.wkIsView === 'function' ) {
				if ( ( !WK.wkIsNs( 0 ) && !WK.wkIsNs( 2 ) ) || !WK.wkIsView() ) return;
			}
		} catch ( e2 ) {}

		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:minerva:headerButtons' ) ) return;
		}

		try {
			if ( WK.wkIsNs( 0 ) ) wkMoveButtonsNS0_Minerva();
			else if ( WK.wkIsNs( 2 ) ) wkReplaceUserEditLink_Minerva();
		} catch ( e3 ) {}
	}

	try { init(); } catch ( e ) {}

}() );
