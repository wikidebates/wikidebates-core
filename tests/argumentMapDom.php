<?php

/** Decode entities and compare the actual DOM, including attributes and text. */
function fsArgumentMapDom(string $html): array {
	$doc = new DOMDocument();
	$errors = libxml_use_internal_errors(true);
	try {
		check($doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' .
			$html . '</body></html>', LIBXML_NONET), 'Parse map HTML for DOM comparison');
	} finally {
		libxml_clear_errors();
		libxml_use_internal_errors($errors);
	}
	$walk = static function(DOMNode $node) use (&$walk): ?array {
		if ($node instanceof DOMText) {
			// Ignore indentation only at block-container boundaries. Preserve
			// text in links, labels, and inline elements, including NBSP.
			$parent = $node->parentNode;
			return trim($node->nodeValue) === '' && $parent instanceof DOMElement &&
				in_array($parent->tagName, ['body', 'div'], true) &&
				($node->previousSibling instanceof DOMElement && $node->previousSibling->tagName === 'div' ||
					$node->nextSibling instanceof DOMElement && $node->nextSibling->tagName === 'div')
				? null : ['text', $node->nodeValue];
		}
		if (!$node instanceof DOMElement) {
			return null;
		}
		$attributes = [];
		foreach ($node->attributes as $attribute) {
			$attributes[$attribute->nodeName] = $attribute->nodeValue;
		}
		ksort($attributes);
		$children = [];
		foreach ($node->childNodes as $child) {
			$value = $walk($child);
			if ($value !== null) {
				$children[] = $value;
			}
		}
		return [$node->tagName, $attributes, $children];
	};
	return $walk($doc->getElementsByTagName('body')->item(0));
}

