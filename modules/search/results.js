( function () {
	'use strict';

	function positionSelection() {
		var navigation = document.getElementById( 'wk-native-search-types' );
		var selection = document.getElementById( 'wk-native-search-selection' );
		var nativeResults = document.querySelector( '.searchresults' );
		if ( navigation && nativeResults && nativeResults.parentNode && nativeResults.contains( navigation ) ) {
			nativeResults.parentNode.insertBefore( navigation, nativeResults );
		}
		if ( selection && nativeResults && nativeResults.parentNode && !selection.contains( nativeResults ) ) {
			nativeResults.parentNode.insertBefore( selection, nativeResults );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', positionSelection, { once: true } );
	} else {
		positionSelection();
	}
}() );
