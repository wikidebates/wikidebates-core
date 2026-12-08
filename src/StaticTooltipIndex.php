<?php

namespace MediaWiki\Extension\Wikidebates;

use Wikimedia\RemexHtml\Tokenizer\Attributes;
use Wikimedia\RemexHtml\Tokenizer\RelayTokenHandler;
use Wikimedia\RemexHtml\TreeBuilder\Dispatcher;
use Wikimedia\RemexHtml\TreeBuilder\NullTreeHandler;
use Wikimedia\RemexHtml\TreeBuilder\TreeBuilder;

/** Index byte ranges in already tidied HTML. Remex's dispatcher handles raw
 * text, comments and HTML tokenizer states; unmatched elements are not edited.
 */
final class StaticTooltipIndex extends RelayTokenHandler {
	public array $nodes = [];
	private array $stack = [];
	private const VOID = ['area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr'];

	public function __construct() {
		parent::__construct(new Dispatcher(new TreeBuilder(new NullTreeHandler(), [
			'ignoreErrors' => true, 'ignoreNulls' => true
		])));
	}

	public function startTag($name, Attributes $attrs, $selfClose, $sourceStart, $sourceLength) {
		$this->nextHandler->startTag($name, $attrs, $selfClose, $sourceStart, $sourceLength);
		$parent = $this->stack === [] ? null : end($this->stack);
		$i = count($this->nodes);
		if ($i >= 100000) { throw new \RuntimeException('Static tooltip markup exceeds node budget'); }
		$void = in_array($name, self::VOID, true) || $selfClose;
		$end = $sourceStart + $sourceLength;
		$blocked = ($parent !== null && $this->nodes[$parent]['blocked']) ||
			in_array($name, ['script','style','template','svg','math','textarea','select'], true);
		$this->nodes[] = [
			'name' => $name, 'attrs' => $attrs->getValues(), 'parent' => $parent,
			'children' => [], 'start' => $sourceStart, 'openEnd' => $end,
			'endStart' => $void ? $end : null, 'end' => $void ? $end : null, 'blocked' => $blocked
		];
		if ($parent !== null) { $this->nodes[$parent]['children'][] = $i; }
		if (!$void) { $this->stack[] = $i; }
	}

	public function endTag($name, $sourceStart, $sourceLength) {
		$this->nextHandler->endTag($name, $sourceStart, $sourceLength);
		for ($j = count($this->stack) - 1; $j >= 0; $j--) {
			$i = $this->stack[$j];
			if ($this->nodes[$i]['name'] !== $name) { continue; }
			$this->nodes[$i]['endStart'] = $sourceStart;
			$this->nodes[$i]['end'] = $sourceStart + $sourceLength;
			$this->stack = array_slice($this->stack, 0, $j);
			break;
		}
	}
}
