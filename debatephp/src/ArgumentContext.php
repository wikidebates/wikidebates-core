<?php
namespace MediaWiki\Extension\DebatePHP;

interface ArgumentContext extends Context {
	public function currentDate(): string;
	public function publicationDate(): ?string;
	public function autoEdit(array $params): string;
	public function expandQuotes(string $text): string;
	public function readArgumentMap(string $page, string $language): string;
	public function titleInfo(string $text): ?array;
	public function titleByPageId(int $pageId): ?string;
	public function variableSet(string $name, string $value): void;
	public function variableGet(string $name): ?string;
}
