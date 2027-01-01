<?php

/** Every broad recovery boundary, including untyped transaction-section errors. */
namespace Wikimedia\Rdbms {
	class DBError extends \RuntimeException {}
	class DBTransactionStateError extends DBError {}
}
namespace SMW\MediaWiki\Connection {
	class TransactionHandler {
		public static function markSectionTransaction(): void {
			throw new \RuntimeException('Invalid transaction section');
		}
		public static function detachSectionTransaction(): void {
			throw new \RuntimeException('Invalid transaction section');
		}
	}
}
namespace MediaWiki\Extension\WikiSEO {
	class Validator {
		public static function validateParams($params): void { \boundaryFailure(); }
	}
}
namespace MediaWiki\Registration {
	class ExtensionRegistry {
		public static function getInstance(): self { return new self; }
		public function isLoaded($name): bool { return true; }
	}
}
namespace MediaWiki\Parser {
	class Parser {
		const MARKER_PREFIX = "\x7f'\"`UNIQ-";
		public array $expiryUpdates = [];
		public function getOutput(): object {
			return new class($this) {
				public function __construct(private Parser $parser) {}
				public function updateCacheExpiry(int $seconds): void {
					$this->parser->expiryUpdates[] = $seconds;
				}
				public function getExtensionData(string $key): ?array {
					// The date was already computed; exercise the SEO write failure.
					return $key === \MediaWiki\Extension\Wikidebates\Seo\PublicationDate::DATA_KEY
						? ['timestamp' => null] : null;
				}
				public function setExtensionData(string $key, array $data): void { \boundaryFailure(); }
			};
		}
		public function getPreprocessor(): self { return $this; }
		public function newFrame(): PPFrame { return new PPFrame; }
	}
	class PPFrame {
		public function expand($value): void { \boundaryFailure(); }
		public function getArguments(): array { return []; }
	}
}
namespace {
	class ExtVariables {
		public static function pfObj_vardefine(...$args): void { boundaryFailure(); }
		public static function pfObj_var(...$args): void { boundaryFailure(); }
	}
	function boundaryFailure(): void { throw $GLOBALS['boundaryFailure']; }
	class_alias(\MediaWiki\Parser\Parser::class, 'Parser');
	class_alias(\MediaWiki\Parser\PPFrame::class, 'PPFrame');
	require __DIR__ . '/../../tests/bootstrap.php';
	use MediaWiki\Extension\DebatePHP\DatabaseFailure;
	use MediaWiki\Extension\DebatePHP\MediaWikiContext;
	use MediaWiki\Extension\DebatePHP\Telemetry;
	use MediaWiki\Extension\Wikidebates\RecentDebateChanges;

	$reflection = new ReflectionClass(MediaWikiContext::class);
	$context = $reflection->newInstanceWithoutConstructor();
	$parser = new Parser;
	$reflection->getProperty('parser')->setValue($context, $parser);
	$reflection->getProperty('caller')->setValue($context, new PPFrame);
	$reflection->getProperty('module')->setValue($context, new PPFrame);
	$reflection->getProperty('argumentMode')->setValue($context, true);
	$events = [];
	$telemetry = new Telemetry(true, true, [], static function($event) use (&$events): void { $events[] = $event; });
	$reflection->getProperty('telemetry')->setValue($context, $telemetry);
	$operations = [
		'seo' => static fn() => $context->seoSet([]),
		'variable write' => static fn() => $context->variableSet('SECRET', 'VALUE'),
		'variable read' => static fn() => $context->variableGet('SECRET'),
		'database guard' => static fn() => DatabaseFailure::rethrow($GLOBALS['boundaryFailure']),
		'recent changes' => static fn() => RecentDebateChanges::render($parser, new PPFrame, ['test'])
	];
	$failures = [new \Wikimedia\Rdbms\DBError('SECRET SQL'), new \Wikimedia\Rdbms\DBTransactionStateError('SECRET SQL'), new PDOException('SECRET SQL')];
	if (class_exists('mysqli_sql_exception')) { $failures[] = new mysqli_sql_exception('SECRET SQL'); }
	$failures[] = new RuntimeException('Wrapper', 0, $failures[0]);
	foreach ([['SMW\\MediaWiki\\Connection\\TransactionHandler', 'detachSectionTransaction'], ['SMW\\MediaWiki\\Connection\\TransactionHandler', 'markSectionTransaction']] as $thrower) {
		try { $thrower(); } catch (RuntimeException $e) { $failures[] = $e; }
	}
	$count = 0;
	foreach ($failures as $failure) {
		$GLOBALS['boundaryFailure'] = $failure;
		foreach ($operations as $name => $operation) {
			try { $operation(); throw new LogicException('Swallowed database failure at ' . $name); }
			catch (Throwable $caught) { same($failure, $caught, 'Original exception identity at ' . $name); }
			$count++;
		}
	}
	$GLOBALS['boundaryFailure'] = new RuntimeException('Recoverable');
	foreach ($operations as $name => $operation) {
		$parser->expiryUpdates = [];
		$value = $operation();
		if ($name === 'recent changes') {
			check(str_contains($value, 'class="error"') && !str_contains($value, 'Recoverable'),
				'Recoverable error is generic and does not reveal exception text');
		}
		else { same(null, $value, 'Non SQL fallback at ' . $name); }
		$count++;
	}
	$telemetry->report();
	check(!str_contains(json_encode($events), 'SECRET'), 'Diagnostics omit SQL, query and values');
	echo "$count SQL boundary checks: original exceptions/causes, untyped transactions, ordinary recovery and redacted logs\n";
}
