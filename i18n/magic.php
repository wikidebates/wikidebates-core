<?php

$magicWords = [];

/** English */
$magicWords['en'] = [
	'recentdebatechanges' => [ 0, 'recentdebatechanges' ],
	'debateportal' => [ 0, 'debateportal' ],
	'recentdebates' => [ 0, 'recentdebates' ],
	'wksearch' => [ 0, 'wksearch' ],
	'wkpagetype' => [ 0, 'wkpagetype' ],
	'wkinfo' => [ 0, 'wkinfo' ],
	// Used only by the single-use parser of ApiLinkPreview.
	'wdlinkpreviewvalue' => [ 0, 'wdlinkpreviewvalue' ],
];

/** French */
$magicWords['fr'] = [
	'recentdebatechanges' => [ 0, 'recentdebatechanges' ],
	'debateportal' => [ 0, 'debateportal' ],
	'recentdebates' => [ 0, 'recentdebates' ],
	'wksearch' => [ 0, 'wksearch' ],
	'wkpagetype' => [ 0, 'wkpagetype' ],
	'wkinfo' => [ 0, 'wkinfo' ],
	// Used only by the single-use parser of ApiLinkPreview.
	'wdlinkpreviewvalue' => [ 0, 'wdlinkpreviewvalue' ],
];

/* Match the original SMW spellings, but register the handler only when SMW
 * is not loaded. This avoids replacing SMW's implementation during coexistence
 * and keeps existing wiki source functional at cutover. */
$magicWords['en']['info'] = [ 0, 'info' ];
$magicWords['fr']['info'] = [ 0, 'infos' ];
