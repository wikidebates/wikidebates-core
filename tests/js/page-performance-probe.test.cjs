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

const { summarizeExperience, requestKind, assetKind, summarizeAssets, requestSnapshot } = require('../../maintenance/probePagePerformance.cjs');

test( 'CLS uses session windows, excludes recent input and reports unsupported data as null', () => {
	const probe = { clsSupported: true, eventSupported: false, shifts: [
		{ startTime: 0, value: 0.1 }, { startTime: 900, value: 0.2 },
		{ startTime: 1000, value: 1, hadRecentInput: true },
		{ startTime: 2000, value: 0.25 }
	], events: [] };
	assert.ok( Math.abs( summarizeExperience( probe ).cls - 0.3 ) < 1e-10 );
	assert.equal( summarizeExperience( { ...probe, clsSupported: false } ).cls, null );
	assert.equal( summarizeExperience( { ...probe, truncated: true } ).cls, null );
	assert.equal( summarizeExperience( { ...probe, shifts: Array.from( { length: 7 }, ( _, i ) => ( { startTime: i * 900, value: 1 } ) ) } ).cls, 6 );
} );

test( 'interaction estimate groups events and does not invent an unobserved latency', () => {
	const probe = { clsSupported: true, eventSupported: true, shifts: [], events: [
		{ interactionId: 7, duration: 40 }, { interactionId: 7, duration: 80 },
		{ interactionId: 14, duration: 32 }, { interactionId: 0, duration: 900 }
	], interactionCount: 2 };
	assert.equal( summarizeExperience( probe ).inpEstimateMs, 80 );
	assert.equal( summarizeExperience( { ...probe, interactionCount: 50 } ).inpEstimateMs, 32 );
	assert.equal( summarizeExperience( { ...probe, events: [] } ).inpEstimateMs, null );
	assert.equal( summarizeExperience( { ...probe, eventSupported: false } ).inpEstimateMs, null );
} );

test( 'counts GET and POST API calls and keeps CSS distinct from JS loader requests', () => {
	const origin = 'https://wiki.test';
	assert.equal( requestKind( origin + '/w/api.php?action=parse', 'GET', null, origin ), 'parse' );
	assert.equal( requestKind( origin + '/w/api.php', 'POST', 'action=wikidebatesreading', origin ), 'reading' );
	assert.equal( requestKind( origin + '/w/rest.php/v1/page/Test', 'GET', null, origin ), 'rest' );
	assert.equal( requestKind( 'https://other.test/w/api.php?action=parse', 'GET', null, origin ), 'external' );
	assert.equal( requestKind( 'data:text/plain,test', 'GET', null, origin ), 'other' );
	assert.equal( assetKind( origin + '/w/load.php?only=styles', 'script' ), 'css' );
	assert.equal( assetKind( origin + '/w/load.php?only=scripts', 'link' ), 'javascript' );
	assert.deepEqual( summarizeAssets( [
		{ name: origin + '/w/load.php?only=styles', transferSize: 200 },
		{ name: origin + '/w/load.php?only=scripts', transferSize: 100 },
		{ name: 'https://other.test/main.js', transferSize: 0 }
	], new Map(), origin ), { javascriptTransferBytes: 100, cssTransferBytes: 200, unknownAssetTransferCount: 1 } );
	assert.deepEqual( requestSnapshot( { 'page-resource': 5, external: 2, api: 1, parse: 3, reading: 1, rest: 1, other: 2 } ),
		{ httpRequests: 13, apiRequests: 6, parseRequests: 3, readingRequests: 1, externalRequests: 2 } );
} );
