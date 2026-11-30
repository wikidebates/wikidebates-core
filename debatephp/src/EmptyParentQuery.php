<?php
namespace MediaWiki\Extension\DebatePHP;

/** A proven empty, untruncated union cannot gain parents by querying its two branches. */
final class EmptyParentQuery {
	public static function certified(\SMW\Query\QueryResult $result, array $parameters): bool {
		if (array_keys($parameters) !== [1, 2, 3, 4, 5] || $parameters[4] !== 'limit=200' || $parameters[5] !== 'link=none') { return false; }
		// A cached union can predate newer data visible to its individual fallback queries.
		if ($result->getCount() !== 0 || $result->hasFurtherResults() || $result->isFromCache()) { return false; }
		$query = $result->getQuery();
		if ($query->querymode !== \SMW\Query\Query::MODE_INSTANCES || $query->getOffset() !== 0 || $query->getLimit() !== 200) { return false; }
		// Certify only the exact, warning-free internal two-parent union.
		if (!is_string($parameters[1]) || !preg_match('/^\[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\] OR \[\[[^\[\]{}|<>]+::[^\[\]{}|<>]+\]\]$/uD', $parameters[1])) { return false; }
		if ($result->getErrors()) { return false; }
		$description = $query->getDescription();
		if (!$description instanceof \SMW\Query\Language\Disjunction) { return false; }
		$branches = $description->getDescriptions();
		if (count($branches) !== 2) { return false; }
		$target = null;
		foreach ($branches as $branch) {
			if (!$branch instanceof \SMW\Query\Language\SomeProperty) { return false; }
			$value = $branch->getDescription();
			if (!$value instanceof \SMW\Query\Language\ValueDescription || $value->getComparator() !== SMW_CMP_EQ) { return false; }
			$item = $value->getDataItem();
			if (!$item instanceof \SMW\DataItems\WikiPage) { return false; }
			$page = $item->getSerialization();
			if ($target !== null && $target !== $page) { return false; }
			$target = $page;
		}
		return true;
	}
}
