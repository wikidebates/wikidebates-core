<?php
namespace MediaWiki\Extension\DebatePHP;

/** JSON catalogue lookup with an optional cache confined to a single instance. */
final class I18n {
	private array $messages = [];

	private function __construct(private bool $memoize) {}

	public static function bundled(bool $memoize = false): self {
		return new self($memoize);
	}

	public static function normalize(string $code): string {
		$code = trim($code, " \t\r\n\v\f");
		preg_match('/^[a-zA-Z]+/', $code, $m);
		return strtolower($m[0] ?? $code);
	}

	public function language(array $args, string $contentLanguage): string {
		$param = self::normalize($args['lang'] ?? $args['language'] ?? '');
		return str_starts_with($param !== '' ? $param : self::normalize($contentLanguage), 'fr') ? 'fr' : 'en';
	}

	public function message(string $domain, string $lang, string $key, ...$args): string {
		$lang = str_starts_with(self::normalize($lang), 'fr') ? 'fr' : 'en';
		if ($this->memoize) {
			$cacheKey = $domain . "\0" . $lang . "\0" . $key;
			$text = $this->messages[$cacheKey] ??= MessageCatalog::template($domain, $lang, $key, $key);
		} else {
			$text = MessageCatalog::template($domain, $lang, $key, $key);
		}
		return $args ? MessageCatalog::substitute($text, $args) : MessageCatalog::legacyTemplate($text);
	}
}
