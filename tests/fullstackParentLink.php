<?php

// The compatibility fix must also preserve the existing PageSaveComplete hook.
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

fsSave('Template:Debate', '<includeonly>{{#debate:render|lang=en|topic={{{topic|}}}|pro-arguments={{{pro-arguments|}}}}}</includeonly>');
fsSave('Template:Pro argument', '<includeonly>{{{page|}}}⟬{{{displayed-title|}}}⟬{{{warnings|}}}⟭</includeonly>');
fsSave('WD FS auto parent', '{{Debate|topic=Synthetic parent}}');
fsFlush();
$parent = Title::newFromText('WD FS auto parent');
fsSave('WD FS auto child', '{{Argument|initialization=Pro argument@' . $parent->getArticleID() . '|résumé=Synthetic child}}');
fsFlush();
$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle($parent);
$content = $page->getContent(SlotRecord::MAIN)->getText();
check(str_contains($content, 'WD FS auto child'), 'Existing automatic parent hook inserts the new child');
check(str_contains($content, 'pro-arguments'), 'Existing hook updates the expected parent parameter');
$values = fsValues('WD FS auto parent', 'Pro argument');
same([[9, 'WD_FS_auto_child#0##']], $values, 'Automatic parent edit reaches the real semantic store');
$report['automatic_parent_link'] = ['child_inserted' => true, 'semantic_value' => $values];
echo "OK: existing automatic parent link hook edits and persists the synthetic parent\n";

// Exercise the existing direct SQL reader against the genuine SMW SQLStore schema.
fsSave('WD FS recent child', '{{#set:Parent debate=WD FS auto parent|Breadcrumb=WD FS auto parent⟭WD FS auto child⟭WD FS recent child}}');
fsFlush();
$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
$out = $parser->parse('{{#recentdebatechanges:page=WD FS auto parent|limit=10}}', $parent, \MediaWiki\Parser\ParserOptions::newFromAnon());
check(str_contains($out->getText(), 'WD FS recent child'), 'Recent contributions finds the semantic child in real SQLStore tables');
check(str_contains($out->getText(), 'related argument:') && str_contains($out->getText(), 'WD FS auto child'), 'Recent contributions reads the real semantic breadcrumb');
check(!str_contains($out->getText(), 'Exception'), 'Recent contributions has no SQL/schema exception');
$report['recent_contributions'] = ['semantic_child_found' => true, 'related_argument_found' => true];
echo "OK: recent contributions reads real SMW parent relations and breadcrumbs\n";


// The data cache is shared: a permission or visibility change must take effect
// on already-fetched rows, without waiting for the sixty-second WAN TTL.
$recentClass = \MediaWiki\Extension\Wikidebates\RecentDebateChanges::class;
$fetchRecent = new ReflectionMethod($recentClass, 'fetchRecentChanges');
$publicRecent = new ReflectionMethod($recentClass, 'applyPublicRevisionVisibility');
$cachedRows = $fetchRecent->invoke(null, $parent->getPrefixedText(), 10);
check(is_array($cachedRows), 'Recent contributions cache returns rows');
$recentRows = array_values(array_filter($cachedRows, static fn(array $item): bool => $item['title'] === 'WD FS recent child'));
check(count($recentRows) === 1, 'Real semantic relation has a cached contribution row');
$recentRow = $recentRows[0];
same('WD FS auto child', $recentRow['argument_concerne'], 'Real breadcrumb references the related argument');
same($recentRows, $publicRecent->invoke(null, $recentRows), 'Unrestricted rows survive fresh authorization');
$wrongTitle = $recentRow;
$wrongTitle['title'] = 'WD FS old title';
same([], $publicRecent->invoke(null, [$wrongTitle]), 'Cached page identity cannot outlive a move');
$missingRevision = $recentRow;
$missingRevision['revision_id'] = 0;
same([], $publicRecent->invoke(null, [$missingRevision]), 'Unverifiable revision is not displayed');

foreach (['WD FS recent child', 'WD FS auto child', 'WD FS auto parent'] as $deniedName) {
	$deniedTitle = Title::newFromText($deniedName);
	$calls = 0;
	$scope = $services->getHookContainer()->scopedRegister('getUserPermissionsErrors',
		static function ($title, $user, $action, &$result) use ($deniedTitle, &$calls): bool {
			if ($action === 'read' && !$user->isRegistered() && $title->equals($deniedTitle)) {
				$calls++;
				$result = 'badaccess-group0';
				return false;
			}
			return true;
		});
	try {
		if ($deniedName === 'WD FS auto parent') {
			same([], $fetchRecent->invoke(null, $parent->getPrefixedText(), 10),
				'Denied debate cannot expose the cached contribution list');
		} elseif ($deniedName === 'WD FS recent child') {
			same([], $publicRecent->invoke(null, $recentRows), 'Denied child is not displayed from a warm cache');
		} else {
			$expected = $recentRow;
			$expected['argument_concerne'] = '';
			same([$expected], $publicRecent->invoke(null, $recentRows),
				'Denied related argument is removed without hiding public revision metadata');
		}
		check($calls > 0, 'Actual MediaWiki read restriction checked: ' . $deniedName);
	} finally {
		$scope = null;
	}
}
same($recentRows, $publicRecent->invoke(null, $recentRows), 'Restored rights restore normal public results');

$db = $services->getConnectionProvider()->getPrimaryDatabase();
$revisionId = $recentRow['revision_id'];
$revisionFlags = (int)$db->newSelectQueryBuilder()->select('rev_deleted')->from('revision')
	->where(['rev_id' => $revisionId])->caller(__METHOD__)->fetchField();
try {
	$db->newUpdateQueryBuilder()->update('revision')
		->set(['rev_deleted' => $revisionFlags | \MediaWiki\Revision\RevisionRecord::DELETED_TEXT])
		->where(['rev_id' => $revisionId])->caller(__METHOD__)->execute();
	same([], $publicRecent->invoke(null, $recentRows), 'Hidden source text must not expose derived semantic membership');
	$db->newUpdateQueryBuilder()->update('revision')
		->set(['rev_deleted' => $revisionFlags | \MediaWiki\Revision\RevisionRecord::DELETED_USER | \MediaWiki\Revision\RevisionRecord::DELETED_COMMENT])
		->where(['rev_id' => $revisionId])->caller(__METHOD__)->execute();
	$masked = $publicRecent->invoke(null, $recentRows);
	check(count($masked) === 1 && $masked[0]['user_page'] === '' && $masked[0]['summary'] === '',
		'Metadata-only suppression retains public membership but masks author and summary');
} finally {
	$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => $revisionFlags])
		->where(['rev_id' => $revisionId])->caller(__METHOD__)->execute();
}
same($recentRows, $publicRecent->invoke(null, $recentRows), 'Restored revision visibility restores public results');
echo "OK: cached contributions revalidate page identity, access and source visibility\n";
