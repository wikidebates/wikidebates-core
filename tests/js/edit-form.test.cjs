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
