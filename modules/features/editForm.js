/*	Wikidébats — editForm (FormEdit uniquement) */
( function () {
	'use strict';

	var W = window;
	var D = document;
	var $ = jQuery;
	var $D = $( D );

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	function init() {
		try {
			if ( typeof WK.wkIsFormEdit === 'function' && !WK.wkIsFormEdit() ) return;
		} catch ( e ) {}

		if ( typeof WK.wkOnce === 'function' ) {
			if ( !WK.wkOnce( 'wk:editForm:init' ) ) return;
		}

/* ==========================================================
	Wikidébats — FormEdit : contrôleurs spécifiques au site
	MW 1.43 — indentation par tabulations
   ========================================================== */

/* =========================
	Utils
   ========================= */
function getSummaryField() {
	/*	Avec OOUI, #wpSummary peut être le conteneur du widget.
		Il faut retourner le véritable contrôle de formulaire. */
	return $(
		'#pfForm textarea[name="wpSummary"], ' +
		'#pfForm input[name="wpSummary"], ' +
		'textarea#wpSummary, input#wpSummary'
	).first();
}

function fireNativeInputEvent( el ) {
	if ( !el || !el.dispatchEvent ) return;

	el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
}

function ensureSummaryTextarea() {
	try {
		/*	PageForms rend maintenant directement un widget OOUI multiligne.
			Dans ce cas, #wpSummary désigne généralement le conteneur du widget,
			et le textarea réel est identifié par name="wpSummary". */
		var textarea = D.querySelector(
			'#pfForm textarea[name="wpSummary"], ' +
			'textarea#wpSummary[name="wpSummary"]'
		);

		if ( textarea ) {
			textarea.rows = 1;
			textarea.classList.add( 'autoGrow', 'pf-singleline-text', 'pf-summary-textarea' );

			/*	Initialise l’autogrow sur le vrai textarea si le module est disponible. */
			mw.loader.using( 'ext.pageforms.autogrow' ).then( function () {
				if (
					typeof $.fn.autoGrow === 'function' &&
					!textarea.classList.contains( 'pf-autogrow-initialized' )
				) {
					textarea.classList.add( 'pf-autogrow-initialized' );
					$( textarea ).autoGrow();
				}
				fireNativeInputEvent( textarea );
			} );
			return;
		}

		/*	Compatibilité avec une ancienne version de PageForms qui rend encore
			le résumé sous forme d’input. */
		var input = D.querySelector( '#wpSummary input.oo-ui-inputWidget-input' )
			|| D.querySelector( 'input[name="wpSummary"].oo-ui-inputWidget-input' )
			|| D.querySelector( 'input[name="wpSummary"]' );

		if ( !input || input.tagName.toLowerCase() !== 'input' ) return;
		if ( input.dataset && input.dataset.wkSummaryTextarea === '1' ) return;

		textarea = D.createElement( 'textarea' );
		textarea.name = input.name;
		textarea.id = input.id;
		textarea.title = input.title;
		textarea.accessKey = input.accessKey;
		textarea.className = ( input.className ? input.className : '' ) +
			' autoGrow pf-singleline-text pf-summary-textarea';
		textarea.tabIndex = input.tabIndex;
		textarea.placeholder = input.placeholder || '';
		textarea.value = input.value;
		textarea.rows = 1;

		if ( input.disabled ) textarea.disabled = true;
		if ( input.readOnly ) textarea.readOnly = true;
		if ( input.maxLength && input.maxLength > 0 ) textarea.maxLength = input.maxLength;

		textarea.dataset.wkSummaryTextarea = '1';

		if ( input.parentNode ) input.parentNode.replaceChild( textarea, input );

		mw.loader.using( 'ext.pageforms.autogrow' ).then( function () {
			if ( typeof $.fn.autoGrow === 'function' ) {
				textarea.classList.add( 'pf-autogrow-initialized' );
				$( textarea ).autoGrow();
			}
			fireNativeInputEvent( textarea );
		} );
	} catch ( e ) {}
}

/* =========================
	API : remplir résumé
   ========================= */

function fillEditSummary( message ) {
	if ( typeof message === 'undefined' || message === null ) return;

	var $input = getSummaryField();
	if ( !$input.length ) return;

	var summary = $input.val() || '';

	if ( summary ) {
		var condition = summary.substr( -3 );
		if ( condition === '*/ ' ) summary += message;
		else summary += ' + ' + message;
	} else {
		summary = message;
	}

	$input.val( summary );
	fireNativeInputEvent( $input.get( 0 ) );
}

/* =========================
	FormEdit : site-specific presentation only
   ========================= */

function wkInitEditSummaries() {
	try {
		if ( typeof WK.wkIsFormEdit === 'function' && !WK.wkIsFormEdit() ) return;
	} catch ( e ) {}

	if ( typeof WK.wkOnce === 'function' ) {
		if ( !WK.wkOnce( 'wk:formedit:summaries:common' ) ) return;
	}

	ensureSummaryTextarea();
	// The native fork owns literal title presentation and submission markers.
	if ( mw.pageFormsArgumentTitles ) {
		mw.pageFormsArgumentTitles.init();
	}

	// PageForms alone owns automatic net edit summaries. Unconfigured
	// forms and explicit opt-outs retain ordinary manual comments.
	var netConfig = mw.config.get( 'wgPageFormsNetSummary' );
	if ( !netConfig || !Array.isArray( netConfig.rules ) || !netConfig.rules.length ) {
		var section = $( '#formName' ).data( 'section' );
		var $summary = getSummaryField();
		if ( $summary.length && ( $summary.val() || '' ).trim() === '' && section ) {
			$summary.val( '/* ' + String( section ).replace( /\/\*|\*\//g, '' ) + ' */ ' );
			fireNativeInputEvent( $summary.get( 0 ) );
		}
	}

	$D.off( 'click.wkResumeOps' ).on( 'click.wkResumeOps', '.resume-modifications', function () {
		var text = ( $( this ).text() || '' ).trim();
		if ( !text ) return;
		if ( !mw.pageFormsSummary || typeof mw.pageFormsSummary.appendManual !== 'function' ||
			!mw.pageFormsSummary.appendManual( $( '#pfForm' ), text ) ) {
			fillEditSummary( text );
		}
	} );
}

/* ==========================================================
	Divers
   ========================================================== */

		function wkHideTitlebarOnAutoEval() {
			try {
				if ( !WK.wkIsNs || !WK.wkIsNs( -1 ) ) return;
				if ( !D.body || !D.body.classList.contains( 'mw-special-FormEdit' ) ) return;
				if ( !D.body.classList.contains( 'action-view' ) ) return;
				if ( !D.querySelector( '#accepte-autoevaluation' ) ) return;
			} catch ( e ) { return; }

			/*	Minerva */
			var titlebar = D.querySelector( '.page-heading' );
			if ( titlebar ) {
				titlebar.style.display = 'none';
				return;
			}

			/*	Vector */
			titlebar = D.querySelector( '.mw-body-header.vector-page-titlebar' )
				|| D.querySelector( '.mw-page-container-inner .vector-page-titlebar' )
				|| D.querySelector( '.mw-body-header' );
			if ( titlebar ) titlebar.style.display = 'none';
		}

		/*	Init FormEdit (module séparé) */
		try { wkInitEditSummaries(); } catch ( e2 ) {}

		/* Initial titlebar fix and coalesced dynamic-content updates. */
		wkHideTitlebarOnAutoEval();
		WK.wkBindContentScan( wkHideTitlebarOnAutoEval );
	}

	init();

}() );
