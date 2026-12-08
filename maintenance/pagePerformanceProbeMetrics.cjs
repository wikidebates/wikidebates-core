'use strict';

// Only aggregate numeric costs and safe ResourceLoader module labels are emitted.
// In particular, never persist raw resource URLs, arbitrary query values or payloads.
function summarizeLoaderBundles( resources, origin ) {
	const bundles = new Map();
	for ( const resource of resources ) {
		const url = new URL( resource.name );
		if ( url.origin !== origin || !/\/load\.php$/.test( url.pathname ) ) continue;
		const packed = url.searchParams.get( 'modules' ) || '';
		const only = url.searchParams.get( 'only' );
		const kind = only === 'styles' || only === 'scripts' ? only : 'combined-or-unspecified';
		// Preserve the packed module expression (prefix compression is possible).
		// Reject arbitrary query strings and bound the label size.
		const modules = packed.length <= 4096 && /^[A-Za-z0-9_.-]+(?:[|,][A-Za-z0-9_.-]+)*$/.test( packed ) ?
			packed : null;
		const key = JSON.stringify( [ kind, modules ] );
		const bundle = bundles.get( key ) || {
			kind, packedModules: modules, entries: 0, transferBytes: 0, encodedBodyBytes: 0, decodedBodyBytes: 0
		};
		bundle.entries++;
		bundle.transferBytes += resource.transferSize || 0;
		bundle.encodedBodyBytes += resource.encodedBodySize || 0;
		bundle.decodedBodyBytes += resource.decodedBodySize || 0;
		bundles.set( key, bundle );
	}
	return Array.from( bundles.values() );
}

function summarizeLongTasks( probe ) {
	if ( !probe.longTaskSupported || probe.truncated ) return null;
	return {
		count: probe.longTasks.length,
		totalDurationMs: probe.longTasks.reduce( ( sum, task ) => sum + task.duration, 0 ),
		blockingPortionMs: probe.longTasks.reduce( ( sum, task ) => sum + Math.max( 0, task.duration - 50 ), 0 ),
		maxDurationMs: Math.max( 0, ...probe.longTasks.map( task => task.duration ) )
	};
}

module.exports = { summarizeLoaderBundles, summarizeLongTasks };
