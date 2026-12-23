<?php

/** Exercise the real transition on a disposable database in separate PHP processes. */
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Extension\WikidebatesLuaArchive\ArchiveContentHandler;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

$phase = $argv[1] ?? '';
$lab = realpath($argv[2] ?? '');
if (!in_array($phase, ['seed', 'verify', 'verify-integrated', 'verify-both'], true) || !$lab ||
	dirname($lab) !== realpath(sys_get_temp_dir()) ||
	!preg_match('/^wd-lua-archive-test\.[A-Za-z0-9]+$/D', basename($lab)) ||
	getenv('WD_TEST_MARIADB_SOCKET')) {
	throw new RuntimeException('Use only a private disposable SQLite archive test directory');
}
define('WD_FULLSTACK_TEST', true);
define('WD_TEST_LUA_ARCHIVE_DESTINATION', true);
if (in_array($phase, ['seed', 'verify'], true)) {
	define('WD_TEST_WITHOUT_WIKIDEBATES', true);
}
putenv('WD_TEST_LANGUAGE=fr');
putenv('WD_TEST_EXTENSIONS=' . ($phase === 'seed' ? 'Scribunto' : ''));
if (in_array($phase, ['verify', 'verify-both'], true)) {
	define('WD_TEST_LUA_ARCHIVE', true);
}
if ($phase !== 'seed') {
	define('WD_TEST_LUA_ARCHIVE_FIXTURE', $lab . '/fixture.sqlite');
}
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

$services = MediaWikiServices::getInstance();
$registry = ExtensionRegistry::getInstance();
$lookup = $services->getRevisionLookup();
$old = "-- <script>alert(1)</script> {{SITENAME}}\nlocal p = {}; function p.hello() return 'WD_LUA_EXECUTED' end; return p";
$new = "local p = {}; function p.hello() return 'WD_LUA_NEW' end; return p";
$hidden = "return { secret = 'WD_PRIVATE_SOURCE' }";
$converted = "Public documentation, no interpreter required.";

if ($phase === 'seed') {
	check($registry->isLoaded('Scribunto') && !$registry->isLoaded('WikidebatesLuaArchive'), 'Original runtime loads alone');
	check(!file_exists($lab . '/fixture.sqlite') && !file_exists($lab . '/fixture.json'), 'Fresh export destination');
	$fsUser = \MediaWiki\User\User::newSystemUser('Lua archive migration fixture', ['steal' => false]);
	check($fsUser !== null, 'Disposable author exists');
	$save = static function(string $name, string $text, string $model) use ($services, $fsUser): int {
		$title = Title::newFromText($name);
		check($title !== null, 'Valid fixture title');
		$page = $services->getWikiPageFactory()->newFromTitle($title);
		$updater = $page->newPageUpdater($fsUser);
		$updater->setContent(SlotRecord::MAIN, ContentHandler::makeContent($text, $title, $model));
		$updater->saveRevision(CommentStoreComment::newUnsavedComment('Lua archive migration fixture'), EDIT_SUPPRESS_RC);
		check($updater->wasSuccessful(), 'Original runtime saves fixture: ' . $name);
		return $updater->getNewRevision()->getId();
	};
	$ids = [
		'old' => $save('Module:WD archive', $old, CONTENT_MODEL_SCRIBUNTO),
		'hidden' => $save('Module:WD archive', $hidden, CONTENT_MODEL_SCRIBUNTO),
		'current' => $save('Module:WD archive', $new, CONTENT_MODEL_SCRIBUNTO),
		'convertedOld' => $save('Module:WD converted', $old, CONTENT_MODEL_SCRIBUNTO),
		'converted' => $save('Module:WD converted', $converted, CONTENT_MODEL_WIKITEXT)
	];
	fsFlush();
	$services->getConnectionProvider()->getPrimaryDatabase()->newUpdateQueryBuilder()
		->update('revision')->set(['rev_deleted' => RevisionRecord::DELETED_TEXT | RevisionRecord::DELETED_RESTRICTED])
		->where(['rev_id' => $ids['hidden']])->caller(__METHOD__)->execute();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
	$source = new SQLite3($temporary . '/wikidebates_test.sqlite', SQLITE3_OPEN_READONLY);
	$destination = new SQLite3($lab . '/fixture.sqlite');
	check($source->backup($destination), 'Committed SQLite snapshot copied without altering original rows');
	$destination->close();
	$source->close();
	check(file_put_contents($lab . '/fixture.json', json_encode($ids, JSON_THROW_ON_ERROR)) !== false, 'Record original revision IDs');
	echo "OK: seeded real Scribunto revisions, converted page, restricted revision and original IDs\n";
	exit;
}

foreach (['Scribunto', 'SemanticScribunto', 'VariablesLua'] as $name) {
	check(!$registry->isLoaded($name), 'No runtime extension: ' . $name);
}
same($phase !== 'verify-integrated', $registry->isLoaded('WikidebatesLuaArchive'), 'Standalone loader only when explicitly requested');
same($phase !== 'verify', $registry->isLoaded('Wikidebates'), 'Core loader selected as requested');
$handler = $services->getContentHandlerFactory()->getContentHandler('Scribunto');
check($handler instanceof ArchiveContentHandler, 'Original stored model has an inert handler');
check($handler->isSupportedFormat(CONTENT_FORMAT_TEXT) && $handler->isSupportedFormat('CONTENT_FORMAT_TEXT'), 'Both historical format spellings remain readable');
same(828, Title::newFromText('Module:WD archive')->getNamespace(), 'Original module namespace');
same(829, Title::newFromText('Discussion module:WD archive')->getNamespace(), 'Original localized talk namespace');
$ids = json_decode(file_get_contents($lab . '/fixture.json'), true, 512, JSON_THROW_ON_ERROR);
$contents = [];
foreach (['old' => $old, 'current' => $new, 'convertedOld' => $old, 'converted' => $converted] as $key => $expected) {
	$rev = $lookup->getRevisionById($ids[$key]);
	check($rev !== null && $rev->getId() === $ids[$key], 'Original revision ID readable: ' . $key);
	$content = $rev->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
	check($content !== null, 'Public source readable: ' . $key);
	same($expected, $content->serialize(), 'Original source bytes: ' . $key);
	same($key === 'converted' ? CONTENT_MODEL_WIKITEXT : 'Scribunto', $content->getModel(), 'Original slot model: ' . $key);
	$contents[$key] = $content;
	if ($key === 'converted') {
		continue;
	}
	same(false, $content->getWikitextForTransclusion(), 'Lua source cannot become a wiki transclusion');
	$title = Title::newFromText($key === 'convertedOld' ? 'Module:WD converted' : 'Module:WD archive');
	$html = $services->getContentRenderer()->getParserOutput($content, $title, $rev, ParserOptions::newFromAnon())->getRawText();
	check(str_contains($html, '<pre') && str_contains($html, 'mw-code'), 'Revision is rendered as literal source');
	check(!str_contains($html, '<script>'), 'No active script element in source display');
	// Core Html serialization may encode only the opening angle bracket or
	// represent other literal characters as entities. Check the actual visible source.
	$visible = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	same($expected, trim($visible, "\r\n"), 'Escaped source and magic words stay literal: ' . $key . ' / ' . $html);
}
check(!$contents['old']->diff($contents['current'])->isEmpty(), 'Native text diff compares original revisions');
$restricted = $lookup->getRevisionById($ids['hidden']);
check($restricted !== null, 'Restricted revision metadata still exists');
same(null, $restricted->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC), 'Restricted source is not exposed');
$title = Title::newFromText('WD archive caller');
$parser = $services->getParserFactory()->create();
$html = $parser->parse('{{#invoke:WD archive|hello}}{{:Module:WD archive}}', $title, ParserOptions::newFromAnon())->getText();
check(!str_contains($html, 'WD_LUA_EXECUTED') && !str_contains($html, 'WD_LUA_NEW'), 'No legacy invoke or module transclusion executes or includes Lua');
check(!class_exists(\MediaWiki\Extension\Scribunto\Engines\LuaCommon\LuaEngine::class, false), 'No Lua engine is loaded');
echo "OK: same database and IDs; source, historical models, diffs and visibility preserved; no Lua execution\n";

$source = Title::newFromText('Module:WD archive');
$destination = Title::newFromText('Archive:Module:WD archive');
same(3200, $destination->getNamespace(), 'Archive namespace is configured');
check($handler->canBeUsedOn($destination), 'Inert Lua model allowed at archived module title');
check(!$handler->canBeUsedOn(Title::newFromText('Archive:Unrelated')), 'Unrelated archive remains disallowed');
check(!$handler->canBeUsedOn(Title::newFromText('WD unrelated')), 'Main namespace remains disallowed');
$originalId = $lookup->getRevisionById($ids['current'])->getPageId();
$fsUser = \MediaWiki\User\User::newSystemUser('Lua archive move fixture', ['steal' => false]);
check($fsUser !== null, 'Archive move author exists');
$status = $services->getMovePageFactory()->newMovePage($source, $destination)
	->move($fsUser, 'Archive Lua fixture', false);
check($status->isOK(), 'MediaWiki moves the original Lua page: ' . $status->getWikiText());
fsFlush();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
$row = $db->newSelectQueryBuilder()->select(['page_id', 'page_latest'])
	->from('page')->where(['page_namespace' => 3200, 'page_title' => 'Module:WD_archive'])
	->caller(__METHOD__)->fetchRow();
check($row !== false, 'Archive destination exists');
same($originalId, (int)$row->page_id, 'Original page identity retained');
check(!$db->newSelectQueryBuilder()->select('page_id')->from('page')
	->where(['page_namespace' => 828, 'page_title' => 'WD_archive'])->caller(__METHOD__)->fetchField(),
	'No redirect at the former module title');
$latest = $lookup->getRevisionById((int)$row->page_latest);
check($latest !== null, 'Moved current revision readable');
$content = $latest->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
same('Scribunto', $content->getModel(), 'Moved current revision retains the Lua model');
same($new, $content->serialize(), 'Moved current source is unchanged');
$oldRevision = $lookup->getRevisionById($ids['old']);
same($originalId, $oldRevision->getPageId(), 'Old revision belongs to the moved page');
same($old, $oldRevision->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC)->serialize(),
	'Historical source remains readable after move');
$html = $services->getContentRenderer()->getParserOutput($content, $destination, $latest, ParserOptions::newFromAnon())->getRawText();
same($new, trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), "\r\n"),
	'Archive renders unchanged literal source');
same(null, $lookup->getRevisionById($ids['hidden'])->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC),
	'Restricted source remains restricted after move');
echo "OK: native archive move preserves page identity, old revisions, current Lua model and visibility\n";

check(!$handler->canBeUsedOn(Title::newFromText('Discussion archive:Module:WD archive')), 'Archive talk rejects Lua model');
$html = $services->getParserFactory()->create()->parse(
	'{{:Archive:Module:WD archive}}', $title, ParserOptions::newFromAnon()
)->getText();
check(!str_contains($html, 'WD_LUA_NEW'), 'Archived Lua is not transcluded');
$back = $services->getMovePageFactory()->newMovePage(
	Title::newFromText('Archive:Module:WD archive'), Title::newFromText('Module:WD archive')
)->move($fsUser, 'Restore retired Lua source', false);
check($back->isOK(), 'Archived module can be moved back');
fsFlush();
$row = $db->newSelectQueryBuilder()->select(['page_namespace', 'page_title', 'page_latest'])
	->from('page')->where(['page_id' => $originalId])->caller(__METHOD__)->fetchRow();
check($row !== false, 'Restored page retains its original ID');
same(828, (int)$row->page_namespace, 'Restored module namespace');
same('WD_archive', $row->page_title, 'Restored module title');
$restored = $lookup->getRevisionById((int)$row->page_latest)->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
same('Scribunto', $restored->getModel(), 'Restored model remains inert');
same($new, $restored->serialize(), 'Restored current source is unchanged');
foreach (['old' => $old, 'current' => $new] as $key => $expected) {
	$revision = $lookup->getRevisionById($ids[$key]);
	same($originalId, $revision->getPageId(), 'Original revision still belongs to restored page');
	same($expected, $revision->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC)->serialize(), 'Original source preserved: ' . $key);
}
same(null, $lookup->getRevisionById($ids['hidden'])->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC), 'Restricted source remains restricted after restore');
echo "OK: reversible archive move preserves original revisions and inert model\n";
