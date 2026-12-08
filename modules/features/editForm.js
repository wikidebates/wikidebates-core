/*	Wikidébats — editForm (FormEdit uniquement) */
( function () {
	'use strict';

	var W = window;
	var D = document;
	var $ = jQuery;
	var $D = $( D );

	var WK = W.Wikidebates || ( W.Wikidebates = {} );

	function ensureSmwTooltips( root ) {
		var el = ( WK.wkRootNode ? WK.wkRootNode( root ) : ( root || D ) );
		try {
			if ( !el || !el.querySelector || !el.querySelector( '.logo-aide' ) ) return;
		} catch ( e ) { return; }

		// The tooltip module subscribes to the same content dispatcher.
		// Its own initial scan covers late loading; do not reinitialize it
		// again from each form notification.
		WK.wkLoadOnce( 'ext.wikidebates.features.smwTooltips', true );
	}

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

/*	The real Page Forms names include the instance index and a [] suffix
	for tokens. Never search another instance or use Select2's result label. */
function wkArgumentTitlePair( page ) {
	var match = /^(Argument pour|Argument contre|Pro argument|Con argument|Justification|Objection)\[(\d+[ab]?)\]\[page\](?:\[\])?$/.exec( page.name || '' );
	if ( !match || !page.form || page.disabled || page.closest( '.multipleTemplateStarter, .pf-removed-instance, .hiddenByPF' ) ) return null;
	var suffix = match[1] === 'Argument pour' || match[1] === 'Argument contre' ? 'titre-affiché' :
		match[1] === 'Pro argument' || match[1] === 'Con argument' ? 'displayed-title' : null;
	var prefix = match[1] + '[' + match[2] + ']';
	var names = suffix ? [ suffix ] : [ 'titre-affiché', 'displayed-title' ];
	var labels = names.map( function ( name ) {
		return page.form.elements.namedItem( prefix + '[' + name + ']' );
	} ).filter( Boolean );
	if ( labels.length !== 1 ) return null;
	var label = labels[0];
	if ( !label.tagName || !( label.tagName === 'TEXTAREA' || ( label.tagName === 'INPUT' && label.type === 'text' ) ) ||
		label.disabled || label.readOnly || label.form !== page.form ||
		label.closest( '.multipleTemplateStarter, .pf-removed-instance, .hiddenByPF' ) ) return null;
	var instance = '.multipleTemplateInstance, .multipleTemplateInstanceTable';
	if ( !page.closest( instance ) || page.closest( instance ) !== label.closest( instance ) ) return null;
	return label;
}

function wkTitleWhitespace( value ) {
	return String( value || '' ).replace( /^[ \t\r\n\v\f]+|[ \t\r\n\v\f]+$/g, '' );
}

function wkArgumentPageValue( page ) {
	var value = $( page ).val();
	if ( Array.isArray( value ) ) value = value.length === 1 ? value[0] : '';
	return wkTitleWhitespace( value );
}

/*	Resolve only while editing. A single query serves up to 40 distinct
	titles. An unverified, broken or nonargument redirect never authorizes
	overwriting an explicitly stored label. No query on article views. */
function wkArgumentTitleResults( titles, query ) {
	query = query || {};
	var normalized = new Map( ( query.normalized || [] ).map( function ( row ) { return [ row.from, row.to ]; } ) );
	var redirects = new Map( ( query.redirects || [] ).map( function ( row ) { return [ row.from, row ]; } ) );
	var pages = new Map( ( query.pages || [] ).map( function ( row ) { return [ row.title, row ]; } ) );
	return titles.map( function ( raw ) {
		var title = normalized.get( raw ) || raw;
		var visited = new Set();
		var unknown = { kind: 'unknown', title: raw };
		while ( redirects.has( title ) ) {
			var edge = redirects.get( title );
			if ( visited.has( title ) || visited.size >= 5 || edge.tofragment || edge.interwiki || !edge.to ) return unknown;
			visited.add( title );
			title = edge.to;
		}
		var page = pages.get( title );
		if ( !page || page.ns !== 0 || page.invalid || page.redirect ) return unknown;
		if ( !visited.size ) return { kind: 'direct', title: raw };
		if ( page.missing || !Array.isArray( page.categories ) || !page.categories.some( function ( category ) {
			return /^(?:Category|Catégorie):Arguments$/.test( category.title );
		} ) ) return unknown;
		return { kind: 'redirect', title: title };
	} );
}

function wkArgumentTitleLookup() {
	var cache = new Map();
	var pending = new Map();
	var timer = null;
	function flush() {
		timer = null;
		var entries = Array.from( pending.entries() );
		pending.clear();
		for ( var i = 0; i < entries.length; i += 40 ) {
			( function ( batch ) {
				var titles = batch.map( function ( entry ) { return entry[0]; } );
				Promise.resolve().then( function () { return mw.loader.using( 'mediawiki.api' ); } ).then( function () {
					return new mw.Api().post( {
						action: 'query', formatversion: 2, redirects: 1, titles: titles.join( '|' ),
						prop: 'categories', clcategories: 'Category:Arguments', cllimit: 'max'
					}, { timeout: 8000 } );
				} ).then( function ( response ) {
					var values = wkArgumentTitleResults( titles, response && response.query );
					batch.forEach( function ( entry, index ) { entry[1]( values[index] ); } );
				} ).catch( function () {
					batch.forEach( function ( entry ) {
						cache.delete( entry[0] );
						entry[1]( { kind: 'unknown', title: entry[0] } );
					} );
				} );
			} )( entries.slice( i, i + 40 ) );
		}
	}
	return function ( title ) {
		if ( !title || /[|#\[\]{}<>]/.test( title ) ) return Promise.resolve( { kind: 'unknown', title: title } );
		if ( !cache.has( title ) ) {
			cache.set( title, new Promise( function ( resolve ) { pending.set( title, resolve ); } ) );
			if ( timer === null ) timer = setTimeout( flush, 0 );
		}
		return cache.get( title );
	};
}

function wkBindCopyTitleFromPfTokens() {
	var pages = new WeakMap();
	var labels = new WeakMap();
	var lookup = wkArgumentTitleLookup();
	var selector = 'select.pfTokens, input.pfTokens';
	function active( state ) {
		return state.page.isConnected && pages.get( state.page ) === state && labels.get( state.label ) === state &&
			wkArgumentTitlePair( state.page ) === state.label;
	}
	/* A submission-only field, never declared as a template parameter.
		Use the actual field name (including the current instance index).
		The server independently verifies both values and the actual target. */
	function syncMarker( state ) {
		var name = state.page.name.replace( /\[page\](?:\[\])?$/, '[_wdAutomaticTitle]' );
		var isActive = active( state );
		if ( isActive ) {
			// Discard stale/cloned/restored copies of this reserved submission field.
			var found = state.page.form.elements.namedItem( name );
			var candidates = !found ? [] : found.tagName ? [ found ] : Array.from( found );
			candidates.forEach( function ( field ) {
				if ( field !== state.marker && field.tagName === 'INPUT' && field.type === 'hidden' && field.name === name ) field.remove();
			} );
		}
		if ( state.marker && !state.marker.isConnected ) state.marker = null;
		var enabled = isActive && state.automatic && !state.editingBlank && state.target !== '' &&
			wkArgumentPageValue( state.page ) === state.target && state.label.value === state.defaultTitle;
		// A generated presentation value is not an explicit edit, including
		// while a title lookup is pending. The server independently decides
		// whether the corresponding parameter may actually be omitted.
		// Never infer automatic intent for an unresolved explicit old alias.
		if ( enabled ) {
			state.label.setAttribute( 'data-pf-summary-derived', state.label.value );
		} else {
			state.label.removeAttribute( 'data-pf-summary-derived' );
		}
		if ( !enabled ) {
			if ( state.marker ) state.marker.remove();
			state.marker = null;
			return;
		}
		if ( !state.marker ) {
			// A starter is never initialized. If another control already has
			// this name (e.g. a restored draft), do not create a duplicate.
			if ( state.page.form.elements.namedItem( name ) ) return;
			state.marker = D.createElement( 'input' );
			state.marker.type = 'hidden';
			state.label.parentNode.appendChild( state.marker );
		}
		state.marker.name = name;
		state.marker.value = JSON.stringify( { page: state.target, label: state.label.value } );
	}
	function render( state ) {
		if ( active( state ) && state.automatic && !state.editingBlank && state.label.value !== state.defaultTitle ) {
			state.writing = true;
			try {
				// This must precede the input event and any initial PageForms
				// snapshot, not depend on the asynchronous lookup finishing.
				if ( state.target !== '' ) {
					state.label.setAttribute( 'data-pf-summary-derived', state.defaultTitle );
				}
				state.label.value = state.defaultTitle;
				fireNativeInputEvent( state.label );
			} finally { state.writing = false; }
		}
		syncMarker( state );
	}
	function resolveCurrent( state ) {
		var target = state.target;
		var generation = ++state.generation;
		state.defaultTitle = target;
		state.resolution = 'pending';
		render( state );
		state.currentLookup = lookup( target ).then( function ( result ) {
			if ( !active( state ) || state.generation !== generation || wkArgumentPageValue( state.page ) !== target ) return;
			state.defaultTitle = result.title;
			state.resolution = result.kind;
			if ( state.resetOnResolve && result.kind !== 'unknown' && state.label.value === result.title ) state.automatic = true;
			state.resetOnResolve = false;
			render( state );
		} );
	}
	function register( page ) {
		var label = wkArgumentTitlePair( page );
		if ( !label ) return null;
		var existing = pages.get( page );
		if ( existing && existing.label === label ) return existing;
		var target = wkArgumentPageValue( page );
		var state = { page: page, label: label, target: target, defaultTitle: target, generation: 0,
			automatic: !wkTitleWhitespace( label.value ), initialEqual: target !== '' && label.value === target,
			initialTarget: target, initialLabel: label.value, initialStatus: 'pending', initialLookup: null,
			currentLookup: null, editingBlank: false, writing: false, resetOnResolve: false, resolution: 'pending', marker: null };
		pages.set( page, state );
		labels.set( label, state );
		// An explicit old alias is not an automatic title, even when it
		// happens to equal the raw page field. Verify before following edits.
		if ( state.initialEqual ) state.initialLookup = lookup( target ).then( function ( result ) {
			if ( !active( state ) || !state.initialEqual ) return;
			// A restored or manually edited value is no longer the original label.
			if ( state.label.value !== state.initialLabel ) {
				state.initialEqual = false;
				return;
			}
			state.initialStatus = result.kind;
			// Unknown must not be mistaken for an explicit, reviewed label on a
			// different target. Keep the ambiguity until the editor decides.
			state.initialEqual = result.kind === 'unknown';
			if ( result.kind === 'direct' ) {
				state.automatic = true;
				render( state );
				// The initial value was an exact direct-title default, even
				// if the summary baseline was taken before verification.
				// Do not recapture edited controls or normalize redirects.
				if ( mw.pageFormsSummary && mw.pageFormsSummary.confirmDerivedInitial ) {
					mw.pageFormsSummary.confirmDerivedInitial(
						$( state.page.form ), state.label, state.initialLabel, state.initialTarget
					);
				}
			}
		} );
		resolveCurrent( state );
		return state;
	}
	function scan( root ) {
		if ( !root || !root.querySelectorAll ) return;
		Array.from( root.querySelectorAll( selector ) ).forEach( function ( page ) {
			var state = register( page );
			if ( state ) syncMarker( state );
		} );
	}
	function updateTarget( state ) {
		var value = wkArgumentPageValue( state.page );
		if ( value === state.target ) return;
		state.target = value;
		state.editingBlank = false;
		state.resetOnResolve = false;
		resolveCurrent( state );
	}
	/* Page Forms awaits this before taking its validation snapshot. The same
		preparation is used for preview, ordinary save and save-and-continue.
		Rescan after every await: rows may be removed, reordered or edited.
		Neither the original target nor an API reply can silently replace a
		custom label. On an unverifiable changed legacy target, ask for a
		decision instead of serializing an ambiguous old label. */
	function prepareTitles( $form ) {
		var form = $form[0];
		function settle() {
			if ( !form || !form.isConnected ) return false;
			var pending = [];
			var ambiguous = null;
			Array.from( form.querySelectorAll( selector ) ).forEach( function ( page ) {
				var state = register( page );
				if ( !state || !active( state ) ) return;
				if ( state.initialEqual && state.label.value !== state.initialLabel ) state.initialEqual = false;
				updateTarget( state );
				if ( state.initialEqual && state.initialStatus === 'pending' && state.initialLookup ) {
					pending.push( state.initialLookup );
				} else if ( state.initialEqual && state.target !== state.initialTarget ) {
					ambiguous = ambiguous || state;
				}
				if ( ( state.automatic || state.resetOnResolve ) && state.resolution === 'pending' && state.currentLookup ) {
					pending.push( state.currentLookup );
				}
				syncMarker( state );
			} );
			if ( pending.length ) return Promise.all( pending ).then( settle );
			if ( ambiguous ) {
				mw.pageFormsSubmission.showError( $form, mw.msg( 'wk-argument-title-unverified', ambiguous.target ) );
				return false;
			}
			return true;
		}
		return Promise.resolve().then( settle );
	}
	mw.hook( 'pf.formPreparation' ).add( function ( $form, pending ) {
		pending.push( prepareTitles( $form ) );
	} );
	$D.off( '.wkArgumentTitle' );
	$D.on( 'change.wkArgumentTitle select2:select.wkArgumentTitle select2:unselect.wkArgumentTitle select2:clear.wkArgumentTitle', selector, function () {
		var state = register( this );
		if ( state ) updateTarget( state );
	} );
	$D.on( 'input.wkArgumentTitle', 'textarea, input[type=text]', function () {
		var state = labels.get( this );
		if ( !state || state.writing || !active( state ) ) return;
		state.initialEqual = false;
		var blank = !wkTitleWhitespace( this.value );
		state.editingBlank = blank;
		state.resetOnResolve = !blank && state.resolution === 'pending';
		state.automatic = blank || ( state.resolution !== 'unknown' && state.resolution !== 'pending' && this.value === state.defaultTitle );
		syncMarker( state );
	} );
	$D.on( 'blur.wkArgumentTitle', 'textarea, input[type=text]', function () {
		var state = labels.get( this );
		if ( state && state.editingBlank ) {
			state.editingBlank = false;
			render( state );
		}
	} );
	mw.hook( 'pf.addTemplateInstance' ).add( function ( $instance ) { scan( $instance && $instance[0] ); } );
	mw.hook( 'pf.formSetupAfter' ).add( function () { scan( D ); } );
	mw.hook( 'pf.formValidationBefore' ).add( function () { scan( D ); } );
	scan( D );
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
		WK.wkBindContentScan( function ( root ) {
			wkHideTitlebarOnAutoEval();
			ensureSmwTooltips( root );
		} );
	}

	init();

}() );
