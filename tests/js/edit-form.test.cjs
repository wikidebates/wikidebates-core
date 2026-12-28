const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment, tick } = require( './fixture.cjs' );

async function setup( t, config = {}, summary = 'Manual note', section = '' ) {
	const env = await environment(
		'<div id="formName" data-section="' + section + '"></div><form id="pfForm">' +
		'<textarea name="wpSummary">' + summary + '</textarea>' +
		'<input class="zone-sujet-debat" value="Original subject">' +
		'<div class="zone-interlangue"><select class="pfTokens"><option>Old page</option><option>New page</option></select></div>' +
		'<div class="zone-bandeaux"><input type="checkbox"></div>' +
		'<button type="button" class="resume-modifications">Correction</button></form>',
		config
	);
	t.after( env.close );
	env.window.Wikidebates.wkIsFormEdit = () => true;
	env.window.Wikidebates.wkMsg = ( key, value ) => key + ':' + value;
	return env;
}

async function editFields( env ) {
	env.$( '.zone-sujet-debat' ).val( 'New subject' ).trigger( 'input' ).trigger( 'change' ).trigger( 'blur' );
	env.$( '.zone-interlangue .pfTokens' ).val( 'New page' ).trigger( 'change' );
	env.$( '.zone-bandeaux input' ).prop( 'checked', true ).trigger( 'change' );
	await tick();
	const form = env.window.document.getElementById( 'pfForm' );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );
	form.dispatchEvent( new env.window.Event( 'submit', { bubbles: true, cancelable: true } ) );
}

test( 'unknown forms and explicit opt-outs never replay legacy field events', async ( t ) => {
	const env = await setup( t );
	env.run( 'modules/features/editForm.js' );
	await tick();
	const summary = env.$( '[name=wpSummary]' );
	let writes = 0;
	summary.on( 'input', () => writes++ );
	await editFields( env );
	assert.equal( summary.val(), 'Manual note' );
	assert.equal( writes, 0 );
	env.$( '.resume-modifications' ).trigger( 'click' );
	assert.equal( summary.val(), 'Manual note + Correction' );
} );

test( 'manual-only focused forms retain their section marker and quick comments', async ( t ) => {
	const env = await setup( t, {}, '', 'Présentation' );
	env.run( 'modules/features/editForm.js' );
	await tick();
	assert.equal( env.$( '[name=wpSummary]' ).val(), '/* Présentation */ ' );
	await editFields( env );
	env.$( '.resume-modifications' ).trigger( 'click' );
	assert.equal( env.$( '[name=wpSummary]' ).val(), '/* Présentation */ Correction' );
} );

test( 'configured net summaries delegate manual comments once and never write event summaries', async ( t ) => {
	const env = await setup( t, { wgPageFormsNetSummary: { rules: [ { id: 'topic' } ] } } );
	const manual = [];
	env.window.mw.pageFormsSummary = {
		appendManual: ( $form, text ) => { manual.push( [ $form[ 0 ].id, text ] ); return true; }
	};
	env.run( 'modules/features/editForm.js' );
	await tick();
	await editFields( env );
	assert.equal( env.$( '[name=wpSummary]' ).val(), 'Manual note' );
	env.$( '.resume-modifications' ).trigger( 'click' );
	assert.deepEqual( manual, [ [ 'pfForm', 'Correction' ] ] );
	assert.equal( env.$( '[name=wpSummary]' ).val(), 'Manual note' );
} );

test( 'a configured form whose PageForms controller could not bind preserves manual editing', async ( t ) => {
	const env = await setup( t, { wgPageFormsNetSummary: { rules: [ { id: 'topic' } ] } } );
	env.window.mw.pageFormsSummary = { appendManual: () => false };
	env.run( 'modules/features/editForm.js' );
	await tick();
	await editFields( env );
	env.$( '.resume-modifications' ).trigger( 'click' );
	assert.equal( env.$( '[name=wpSummary]' ).val(), 'Manual note + Correction' );
} );

function titleRow( env, template, field, index, page, label = '' ) {
	const $row = env.$( '<div class="multipleTemplateInstance"><select multiple class="pfTokens"></select><textarea></textarea></div>' );
	const prefix = template + '[' + index + ']';
	const $page = $row.find( 'select' ).attr( 'name', prefix + '[page][]' );
	$page.append( new env.window.Option( 'Widget label (not the page name)', page, true, true ) );
	$row.find( 'textarea' ).attr( 'name', prefix + '[' + field + ']' ).val( label );
	$row.appendTo( env.$( '#pfForm' ) );
	return $row;
}

function titleMarker( $row ) {
	const input = $row.find( 'input[name$="[_wdAutomaticTitle]"]' );
	return input.length ? JSON.parse( input.val() ) : null;
}

function selectTitle( env, $row, title, fire = true ) {
	const $page = $row.find( 'select' );
	$page.append( new env.window.Option( 'Suggestion text', title, true, true ) ).val( [ title ] );
	if ( fire ) {
		$page.trigger( 'change' );
	}
}

function forbidTitleLookups( t, env ) {
	const requests = [];
	env.window.mw.Api = () => { requests.push( 'Api' ); throw new Error( 'Unexpected title lookup' ); };
	const using = env.window.mw.loader.using;
	env.window.mw.loader.using = ( dependency ) => {
		if ( dependency === 'mediawiki.api' ) { requests.push( dependency ); }
		return using( dependency );
	};
	t.after( () => assert.deepEqual( requests, [] ) );
}

test( 'all FR/EN relation forms display the literal page for an absent label without a lookup', async ( t ) => {
	const env = await setup( t );
	forbidTitleLookups( t, env );
	const rows = [
		[ 'Argument pour', 'titre-affiché' ], [ 'Argument contre', 'titre-affiché' ],
		[ 'Pro argument', 'displayed-title' ], [ 'Con argument', 'displayed-title' ],
		[ 'Justification', 'titre-affiché' ], [ 'Objection', 'titre-affiché' ],
		[ 'Justification', 'displayed-title' ], [ 'Objection', 'displayed-title' ]
	].map( ( [ template, field ], i ) => titleRow( env, template, field, i + 'a', 'Old alias' ) );
	env.run( 'modules/features/editForm.js' );
	await tick();
	for ( const $row of rows ) {
		assert.equal( $row.find( 'textarea' ).val(), 'Old alias' );
		assert.equal( $row.find( 'textarea' ).attr( 'data-pf-summary-derived' ), 'Old alias' );
		assert.deepEqual( titleMarker( $row ), { page: 'Old alias', label: 'Old alias' } );
	}
} );

test( 'retains a stored explicit label, including an explicit alias identical to page', async ( t ) => {
	const env = await setup( t );
	forbidTitleLookups( t, env );
	const $custom = titleRow( env, 'Objection', 'titre-affiché', '1a', 'Old alias', 'Custom wording' );
	const $equal = titleRow( env, 'Objection', 'titre-affiché', '2a', 'Old alias', 'Old alias' );
	env.run( 'modules/features/editForm.js' );
	$equal.find( 'textarea' ).trigger( 'change' );
	for ( const $row of [ $custom, $equal ] ) {
		selectTitle( env, $row, 'New target' );
		assert.equal( titleMarker( $row ), null );
		assert.equal( $row.find( 'textarea' ).attr( 'data-pf-summary-derived' ), undefined );
	}
	assert.equal( $custom.find( 'textarea' ).val(), 'Custom wording' );
	assert.equal( $equal.find( 'textarea' ).val(), 'Old alias' );
} );

test( 'new rows, title edits, resets and submission preparation remain synchronous', async ( t ) => {
	const env = await setup( t );
	forbidTitleLookups( t, env );
	env.run( 'modules/features/editForm.js' );
	const $row = titleRow( env, 'Objection', 'displayed-title', '1a', 'Old alias' );
	env.window.mw.hook( 'pf.addTemplateInstance' ).fire( $row );
	const label = $row.find( 'textarea' );
	assert.equal( label.val(), 'Old alias' );
	selectTitle( env, $row, 'Next' );
	assert.equal( label.val(), 'Next' );
	label.val( 'Explicit' ).trigger( 'input' );
	assert.equal( titleMarker( $row ), null );
	label.val( '' ).trigger( 'input' ).trigger( 'blur' );
	assert.equal( label.val(), 'Next' );
	assert.deepEqual( titleMarker( $row ), { page: 'Next', label: 'Next' } );
	selectTitle( env, $row, 'Final literal target', false );
	const pending = [];
	env.window.mw.hook( 'pf.formPreparation' ).fire( env.$( '#pfForm' ), pending );
	assert.equal( pending.length, 0 );
	assert.equal( label.val(), 'Final literal target' );
	assert.deepEqual( titleMarker( $row ), { page: 'Final literal target', label: 'Final literal target' } );
} );

test( 'draft restoration preserves a distinct restored label and starter controls are untouched', async ( t ) => {
	const env = await setup( t );
	forbidTitleLookups( t, env );
	const $row = titleRow( env, 'Objection', 'titre-affiché', '1a', 'Old alias' );
	const $starter = titleRow( env, 'Objection', 'titre-affiché', '2a', 'Old alias' ).addClass( 'multipleTemplateStarter' );
	const $unrelated = titleRow( env, 'Reference', 'titre-affiché', '3a', 'Other page' );
	env.run( 'modules/features/editForm.js' );
	assert.equal( $starter.find( 'textarea' ).val(), '' );
	assert.equal( $unrelated.find( 'textarea' ).val(), '' );
	assert.equal( titleMarker( $starter ), null );
	assert.equal( titleMarker( $unrelated ), null );
	// Page Forms drafts assign both values before emitting their change events.
	selectTitle( env, $row, 'Restored target', false );
	$row.find( 'textarea' ).val( 'Restored custom wording' );
	$row.find( 'select' ).trigger( 'change' );
	$row.find( 'textarea' ).trigger( 'change' );
	assert.equal( $row.find( 'textarea' ).val(), 'Restored custom wording' );
	assert.equal( titleMarker( $row ), null );
} );
