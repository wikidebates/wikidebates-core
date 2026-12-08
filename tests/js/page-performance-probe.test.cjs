'use strict';
const assert=require('node:assert/strict');
const test=require('node:test');
const {parseOptions}=require('../../maintenance/probePagePerformance.cjs');
test('performance probe accepts bounded canonical anonymous navigation only',()=>{
	const options=parseOptions(['--url=https://wiki.test/wiki/Debate','--skin=minerva','--rounds=3','--argument=no']);
	assert.equal(options.rounds,3);
	assert.equal(options.argument,false);
	assert.equal(options.skin,'minerva');
	for(const args of [
		['--url=https://name:pass@wiki.test/wiki/Debate'],
		['--url=https://wiki.test/wiki/Debate?action=purge'],
		['--url=http://wiki.test/wiki/Debate'],
		['--url=https://wiki.test/wiki/Debate','--rounds=4'],
		['--url=https://wiki.test/wiki/Debate','--rounds=1','--rounds=2'],
		['--url=https://wiki.test/wiki/Debate','--skin=unknown']
	])assert.throws(()=>parseOptions(args));
});
