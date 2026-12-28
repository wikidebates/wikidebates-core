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

/* Keep the literal relation label in sync with the Page Forms field.
 * Explicit labels stay explicit; automatic labels are only presentation. */
function wkBindCopyTitleFromPfTokens() {
	const selector = 'select.pfTokens, input.pfTokens';
	const pages = new WeakMap();
	const labels = new WeakMap();

	function pair( page ) {
		const match = /^(Argument pour|Argument contre|Pro argument|Con argument|Justification|Objection)\[(\d+[ab]?)\]\[page\](?:\[\])?$/.exec( page.name || '' );
		const excluded = '.multipleTemplateStarter, .pf-removed-instance, .hiddenByPF';
		if ( !match || !page.form || page.disabled || page.closest( excluded ) ) {
			return null;
		}
		const names = match[1] === 'Argument pour' || match[1] === 'Argument contre' ? [ 'titre-affiché' ] :
			match[1] === 'Pro argument' || match[1] === 'Con argument' ? [ 'displayed-title' ] : [ 'titre-affiché', 'displayed-title' ];
		const candidates = names.map( ( name ) => page.form.elements.namedItem( match[1] + '[' + match[2] + '][' + name + ']' ) ).filter( Boolean );
		if ( candidates.length !== 1 ) {
			return null;
		}
		const label = candidates[0];
		const instance = '.multipleTemplateInstance, .multipleTemplateInstanceTable';
		if ( !label.tagName || !( label.tagName === 'TEXTAREA' || ( label.tagName === 'INPUT' && label.type === 'text' ) ) ||
			label.disabled || label.readOnly || label.form !== page.form || label.closest( excluded ) ||
			!page.closest( instance ) || page.closest( instance ) !== label.closest( instance ) ) {
			return null;
		}
		return label;
	}

	function whitespace( value ) {
		return String( value || '' ).replace( /^[ \t\r\n\v\f]+|[ \t\r\n\v\f]+$/g, '' );
	}

	function pageValue( page ) {
		let value = $( page ).val();
		if ( Array.isArray( value ) ) {
			value = value.length === 1 ? value[0] : '';
		}
		return whitespace( value );
	}

	function active( state ) {
		return state.page.isConnected && pages.get( state.page ) === state &&
			labels.get( state.label ) === state && pair( state.page ) === state.label;
	}

	// The generated value is presentation only. The serialization hook verifies
	// the marker against the literal page and label before omitting the parameter.
	function syncMarker( state ) {
		const name = state.page.name.replace( /\[page\](?:\[\])?$/, '[_wdAutomaticTitle]' );
		const isActive = active( state );
		if ( isActive ) {
			const found = state.page.form.elements.namedItem( name );
			const candidates = !found ? [] : found.tagName ? [ found ] : Array.from( found );
			candidates.forEach( ( field ) => {
				if ( field !== state.marker && field.tagName === 'INPUT' && field.type === 'hidden' && field.name === name ) {
					field.remove();
				}
			} );
		}
		if ( state.marker && !state.marker.isConnected ) {
			state.marker = null;
		}
		const enabled = isActive && state.automatic && !state.editingBlank && state.target !== '' &&
			pageValue( state.page ) === state.target && state.label.value === state.target;
		if ( !enabled ) {
			state.label.removeAttribute( 'data-pf-summary-derived' );
			if ( state.marker ) {
				state.marker.remove();
				state.marker = null;
			}
			return;
		}
		state.label.setAttribute( 'data-pf-summary-derived', state.label.value );
		if ( !state.marker ) {
			if ( state.page.form.elements.namedItem( name ) ) {
				return;
			}
			state.marker = document.createElement( 'input' );
			state.marker.type = 'hidden';
			state.label.parentNode.appendChild( state.marker );
		}
		state.marker.name = name;
		state.marker.value = JSON.stringify( { page: state.target, label: state.label.value } );
	}

	function render( state ) {
		if ( active( state ) && state.automatic && !state.editingBlank && state.label.value !== state.target ) {
			state.writing = true;
			try {
				state.label.value = state.target;
				state.lastLabel = state.label.value;
				syncMarker( state );
				state.label.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} finally {
				state.writing = false;
			}
		}
		syncMarker( state );
	}

	function register( page ) {
		const label = pair( page );
		if ( !label ) {
			return null;
		}
		const existing = pages.get( page );
		if ( existing && existing.label === label ) {
			return existing;
		}
		// A stored nonempty label is explicit, even if it equals an old alias.
		// No network request or classification of the destination is needed.
		const state = {
			page, label, target: pageValue( page ), automatic: !whitespace( label.value ),
			editingBlank: false, writing: false, marker: null, lastLabel: label.value
		};
		pages.set( page, state );
		labels.set( label, state );
		render( state );
		return state;
	}

	function updateTarget( state ) {
		const value = pageValue( state.page );
		if ( value === state.target ) {
			return;
		}
		// A restored draft may have assigned both controls before emitting change.
		// Never overwrite a distinct restored label with a generated value.
		if ( state.automatic && whitespace( state.label.value ) &&
			state.label.value !== state.target && state.label.value !== value ) {
			state.automatic = false;
		}
		state.target = value;
		state.editingBlank = false;
		render( state );
	}

	function scan( root ) {
		if ( !root || !root.querySelectorAll ) {
			return;
		}
		Array.from( root.querySelectorAll( selector ) ).forEach( ( page ) => {
			const state = register( page );
			if ( state ) {
				updateTarget( state );
				syncMarker( state );
			}
		} );
	}

	const $document = $( document );
	$document.off( '.wkArgumentTitle' );
	$document.on( 'change.wkArgumentTitle select2:select.wkArgumentTitle select2:unselect.wkArgumentTitle select2:clear.wkArgumentTitle', selector, function () {
		const state = register( this );
		if ( state ) {
			updateTarget( state );
		}
	} );
	$document.on( 'input.wkArgumentTitle change.wkArgumentTitle', 'textarea, input[type=text]', function ( event ) {
		const state = labels.get( this );
		if ( !state || state.writing || !active( state ) ||
			( event.type === 'change' && this.value === state.lastLabel ) ) {
			return;
		}
		state.target = pageValue( state.page );
		state.lastLabel = this.value;
		state.editingBlank = !whitespace( this.value );
		state.automatic = state.editingBlank || this.value === state.target;
		syncMarker( state );
	} );
	$document.on( 'blur.wkArgumentTitle', 'textarea, input[type=text]', function () {
		const state = labels.get( this );
		if ( state && state.editingBlank ) {
			state.editingBlank = false;
			render( state );
		}
	} );
	mw.hook( 'pf.addTemplateInstance' ).add( ( $instance ) => scan( $instance && $instance[0] ) );
	mw.hook( 'pf.formSetupAfter' ).add( () => scan( document ) );
	mw.hook( 'pf.formPreparation' ).add( ( $form ) => scan( $form[0] ) );
	mw.hook( 'pf.formValidationBefore' ).add( () => scan( document ) );
	scan( document );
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
	wkBindCopyTitleFromPfTokens();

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
