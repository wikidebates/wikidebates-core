const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { environment, tick } = require('./fixture.cjs');

test('static HTML no longer schedules JavaScript tooltip modules', async t=>{
	const {window,run,loads,close}=await environment(
		'<span class="wk-help-tooltip"><button class="wk-native-help-trigger" popovertarget="help">Help</button>'+
		'<span id="help" data-wk-popover="help" popover="auto">Contents</span></span>'+
		'<sup class="reference wk-native-cite-ready"><a class="wk-native-cite-fallback" href="#cite_note-A">[1]</a></sup>');
	t.after(close);
	run('modules/features/scan.js');
	run('modules/boot/vector.js');
	await tick();
	for(const name of ['ext.wikidebates.features.helpTooltips','ext.wikidebates.vector.refTooltips','ext.wikidebates.vector.ns0.idleTooltips']){
		assert.ok(!loads.includes(name));
	}
	const modules=JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../extension.json'),'utf8')).ResourceModules;
	assert.deepEqual(modules['ext.wikidebates.staticTooltips.styles'],{styles:['features/staticTooltips.css']});
	for(const name of ['ext.wikidebates.features.helpTooltips','ext.wikidebates.vector.refTooltips','ext.wikidebates.vector.ns0.idleTooltips'])assert.equal(modules[name],undefined);
});

test('each inserted fragment scopes native popover targets independently',async t=>{
	const {window,run,close}=await environment('<div id="wk-popover-A"></div><div id="left"></div><div id="right"></div>');
	t.after(close);
	run('modules/common/parse.js');
	run('modules/reading/core.js');
	const D=window.document,WK=window.Wikidebates;
	const html='<button popovertarget="wk-popover-A">Help</button><span id="wk-popover-A" data-wk-popover="help" popover="auto">Contents</span>';
	for(const id of ['left','right']){
		const target=D.getElementById(id);
		target.innerHTML=html;
		WK.wkReadingScopePopoverTargets(target);
		assert.equal(target.querySelector('button').getAttribute('popovertarget'),target.querySelector('span').id);
	}
	assert.equal(new Set(Array.from(D.querySelectorAll('[id]'),n=>n.id)).size,D.querySelectorAll('[id]').length);
});
