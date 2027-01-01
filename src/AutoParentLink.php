<?php

namespace MediaWiki\Extension\Wikidebates;

use CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\TextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMoveViewGate;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

class AutoParentLink {

	private const LOG_CHANNEL = 'Wikidebates-autoparent';

	private const WIKI_CONFIG = [
		'fr' => [
			'argumentTemplate' => 'Argument',
			'debateTemplate' => 'Débat',
			'initializationParam' => 'initialisation',
			'childPageParam' => 'page',
			'childDisplayTitleParam' => 'titre-affiché',
			'childWarningsParam' => 'avertissements',
			'types' => [
				'Argument pour' => [
					'parameter' => 'arguments-pour',
					'template' => 'Argument pour',
					'order' => 'debate',
					'parentTemplate' => 'Débat',
				],
				'Argument contre' => [
					'parameter' => 'arguments-contre',
					'template' => 'Argument contre',
					'order' => 'debate',
					'parentTemplate' => 'Débat',
				],
				'Justification' => [
					'parameter' => 'justifications',
					'template' => 'Justification',
					'order' => 'argument',
					'parentTemplate' => 'Argument',
				],
				'Objection' => [
					'parameter' => 'objections',
					'template' => 'Objection',
					'order' => 'argument',
					'parentTemplate' => 'Argument',
				],
			],
			'orderDebate' => [
				'sujet',
				'sujet-complet',
				'avancement',
				'avertissements-titre',
				'avertissements-débat',
				'introduction',
				'articles-Wikipédia',
				'arguments-pour',
				'arguments-contre',
				'bibliographie-pour',
				'bibliographie-contre',
				'bibliographie-ni-pour-ni-contre',
				'sitographie-pour',
				'sitographie-contre',
				'sitographie-ni-pour-ni-contre',
				'vidéographie-pour',
				'vidéographie-contre',
				'vidéographie-ni-pour-ni-contre',
				'débats-connexes',
				'rubriques',
				'mots-clés',
				'interlangue',
				'date-création',
			],
			'orderArgument' => [
				'initialisation',
				'nom',
				'avertissements-titre',
				'avertissements-argument',
				'avertissements-résumé',
				'résumé',
				'citations',
				'avertissements-références',
				'références-bibliographiques',
				'références-sitographiques',
				'références-vidéographiques',
				'avertissements-justifications',
				'justifications',
				'avertissements-objections',
				'objections',
				'débat-détaillé',
				'rubriques',
				'mots-clés',
				'interlangue',
				'date-création',
			],
		],
		'en' => [
			'argumentTemplate' => 'Argument',
			'debateTemplate' => 'Debate',
			'initializationParam' => 'initialization',
			'childPageParam' => 'page',
			'childDisplayTitleParam' => 'displayed-title',
			'childWarningsParam' => 'warnings',
			'types' => [
				'Pro argument' => [
					'parameter' => 'pro-arguments',
					'template' => 'Pro argument',
					'order' => 'debate',
					'parentTemplate' => 'Debate',
				],
				'Con argument' => [
					'parameter' => 'con-arguments',
					'template' => 'Con argument',
					'order' => 'debate',
					'parentTemplate' => 'Debate',
				],
				'Justification' => [
					'parameter' => 'justifications',
					'template' => 'Justification',
					'order' => 'argument',
					'parentTemplate' => 'Argument',
				],
				'Objection' => [
					'parameter' => 'objections',
					'template' => 'Objection',
					'order' => 'argument',
					'parentTemplate' => 'Argument',
				],
			],
			'orderDebate' => [
				'topic',
				'complete-topic',
				'progress',
				'title-warnings',
				'debate-warnings',
				'introduction',
				'wikipedia-articles',
				'pro-arguments',
				'con-arguments',
				'pro-bibliography',
				'con-bibliography',
				'bibliography',
				'pro-webliography',
				'con-webliography',
				'webliography',
				'pro-videography',
				'con-videography',
				'videography',
				'related-debates',
				'sections',
				'keywords',
				'creation-date',
			],
			'orderArgument' => [
				'initialization',
				'name',
				'title-warnings',
				'argument-warnings',
				'summary-warnings',
				'summary',
				'quotes',
				'reference-warnings',
				'bibliography',
				'webliography',
				'videography',
				'justification-warnings',
				'justifications',
				'objection-warnings',
				'objections',
				'detailed-debate',
				'sections',
				'keywords',
				'creation-date',
			],
		],
	];

	/** Return the source-link outcome, not the eventual semantic indexing status. */
	public static function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	): ?bool {
		if ( !method_exists( $editResult, 'isNew' ) || !$editResult->isNew() ) {
			return null;
		}

		$title = $wikiPage->getTitle();
		$config = self::getWikiConfig();

		if ( $title->getNamespace() !== NS_MAIN ) {
			return null;
		}

		$content = $wikiPage->getContent( SlotRecord::MAIN );
		if ( !$content ) {
			self::logProblem( 'Contenu principal absent pour page=' . $title->getPrefixedText() );
			return false;
		}

		$text = $content instanceof TextContent ? $content->getText() : null;
		if ( $text === null || $text === '' ) {
			self::logProblem( 'Texte principal vide pour page=' . $title->getPrefixedText() );
			return false;
		}

		$trimmedText = ltrim( $text );
		$expectedStart = '{{' . $config['argumentTemplate'];

		if ( substr( $trimmedText, 0, strlen( $expectedStart ) ) !== $expectedStart ) {
			return null;
		}

		$childTemplate = self::parseTopLevelTemplate( $text );
		if ( $childTemplate === null ) {
			self::logProblem( 'Impossible de parser le modèle enfant sur page=' . $title->getPrefixedText() );
			return false;
		}

		if ( $childTemplate['name'] !== $config['argumentTemplate'] ) {
			self::logProblem(
				'Le modèle principal enfant est inattendu sur page='
				. $title->getPrefixedText()
				. '; attendu=' . $config['argumentTemplate']
				. '; trouvé=' . $childTemplate['name']
			);
			return false;
		}

		$initialisation = self::getParameterValue( $childTemplate['parts'], $config['initializationParam'] );
		if ( $initialisation === null || trim( $initialisation ) === '' ) {
			self::logProblem(
				'Paramètre ' . $config['initializationParam'] . ' absent sur page=' . $title->getPrefixedText()
			);
			return false;
		}

		$parsedInit = self::parseInitialisation( $initialisation, $config );
		if ( $parsedInit === null ) {
			self::logProblem(
				'Initialisation invalide sur page=' . $title->getPrefixedText() . '; valeur=' . $initialisation
			);
			return false;
		}

		$type = $parsedInit['type'];
		$parentId = $parsedInit['parentId'];
		$services = MediaWikiServices::getInstance();
		$wikiPageFactory = $services->getWikiPageFactory();
		$permissionManager = $services->getPermissionManager();

		$parentPage = $wikiPageFactory->newFromID( $parentId );
		if ( !$parentPage ) {
			self::logProblem(
				'Parent introuvable pour page=' . $title->getPrefixedText() . '; page_id=' . $parentId
			);
			return false;
		}

		$parentTitle = $parentPage->getTitle();
		if ( !$parentTitle || !$parentTitle->exists() ) {
			self::logProblem(
				'Parent inexistant pour page=' . $title->getPrefixedText() . '; page_id=' . $parentId
			);
			return false;
		}

		if ( $parentTitle->equals( $title ) ) {
			self::logProblem( 'Le parent est la page elle-même pour page=' . $title->getPrefixedText() );
			return false;
		}

		// A bounded retry prevents concurrent additions from silently replacing each other.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( $attempt > 0 ) {
				// Do not reuse a WikiPage instance that may cache a stale revision.
				$parentPage = $wikiPageFactory->newFromID( $parentId );
				if ( !$parentPage || !$parentPage->getTitle()->equals( $parentTitle ) ) {
					self::logProblem( 'Parent disparu ou renommé pendant le conflit : ' . $parentId );
					return false;
				}
			}
			// Require both rights for a content-copying edit, including after a conflict.
			if ( !$permissionManager->userCan( 'read', $user, $parentTitle ) ||
				!$permissionManager->userCan( 'edit', $user, $parentTitle ) ) {
				self::logProblem(
					'Droits insuffisants pour lire ou modifier le parent=' . $parentTitle->getPrefixedText()
					. '; page enfant=' . $title->getPrefixedText()
				);
				return false;
			}
			// Use the revision remembered by PageUpdater as the transformation base.
			// The compare-and-swap check prevents overwriting concurrent parent edits.
			$pageUpdater = $parentPage->newPageUpdater( $user );
			$parentRevision = $pageUpdater->grabParentRevision();
			$parentContent = $parentRevision ? $parentRevision->getContent( SlotRecord::MAIN ) : null;
			if ( !$parentContent ) {
				self::logProblem( 'Contenu parent absent pour parent=' . $parentTitle->getPrefixedText() );
				return false;
			}

			$parentText = $parentContent instanceof TextContent ? $parentContent->getText() : null;
			if ( $parentText === null || $parentText === '' ) {
				self::logProblem( 'Texte parent vide pour parent=' . $parentTitle->getPrefixedText() );
				return false;
			}

			$childPageName = $title->getText();
			$plan = self::planLink( $parentText, $childPageName, $type, $config );
			if ( $plan['status'] !== 'insert' ) {
				if ( $plan['status'] === 'already-linked' ) {
					self::refreshLinkedArgument( $parentTitle, $title, (int)$revisionRecord->getId(), $type, $config );
					return true;
				}
				self::logProblem( 'Liaison refusée; parent=' . $parentTitle->getPrefixedText()
					. '; enfant=' . $childPageName . '; statut=' . $plan['status'] );
				return false;
			}
			$newParentText = $plan['text'];

			$proof = null;
			// A new argument can already have descendants. The automatic
			// PageUpdater write bypasses EditFilterMergedContent, so verify
			// the implicit parent edge too, using the existing attachment
			// contract and the exact revision about to be updated.
			if ( $config['types'][$type]['order'] === 'argument' ) {
				$context = new RequestContext();
				$context->setUser( $services->getUserFactory()->newFromUserIdentity( $user ) );
				$context->setTitle( $parentTitle );
				$proof = [];
				$checked = ArgumentAttachment::prepare(
					$context, $parentId, $type, $wikiPage->getId() . ':' . $revisionRecord->getId(), $proof
				);
				if ( $checked['status'] !== 'insert' || $checked['text'] !== $newParentText ||
					$checked['parent']['revision']->getId() !== $parentRevision->getId() ) {
					self::logProblem( 'Automatic argument edge refused: ' . $checked['status'] );
					return false;
				}
			}

			$newContent = ContentHandler::makeContent( $newParentText, $parentTitle );

			$pageUpdater->setContent( SlotRecord::MAIN, $newContent );
			$pageUpdater->addTag( 'argument added' );
			if ( $proof !== null && !ArgumentCycleGuard::stage(
				$parentTitle, $parentRevision, $newParentText, $config, $proof
			) ) {
				self::logProblem( 'Automatic argument edge changed before saving' );
				return false;
			}
			try {
				$pageUpdater->saveRevision(
					CommentStoreComment::newUnsavedComment(
						self::buildEditSummary( $type, $childPageName, $config )
					)
				);
			} finally {
				ArgumentCycleGuard::discard( $parentTitle );
			}
			if ( $pageUpdater->wasSuccessful() && $pageUpdater->wasRevisionCreated() ) {
				self::refreshLinkedArgument( $parentTitle, $title, (int)$revisionRecord->getId(), $type, $config );
				return true;
			}
			$status = $pageUpdater->getStatus();
			if ( $status->failedBecauseOfConflict() && $attempt === 0 ) {
				// A different argument may have modified the same parent. Re-read,
				// check whether this child is already present and retry only once.
				self::logProblem( 'Conflit sur le parent, nouvelle tentative : ' . $parentTitle->getPrefixedText() );
				continue;
			}
			self::logProblem(
				'Échec de liaison parent=' . $parentTitle->getPrefixedText()
				. '; enfant=' . $childPageName . '; statut=' . $status->getWikiText()
			);
			return false;
		}
		return false;
	}

	/**
	 * PageUpdater's normal LinksUpdate and SMW's store writes may run POSTSEND.
	 * A new child was parsed before its parent was edited; an existing child
	 * can also have a valid but outdated parser cache and semantic membership.
	 * Refresh just this pair, parent first, before the editor follows the
	 * redirect. Each deferred update gets its own transaction boundary.
	 * Keep normal secondary updates and jobs in place for everything else.
	 */
	public static function refreshLinkedArgument(
		Title $parent, Title $child, int $childRevisionId, string $type, array $config,
		bool $propagateDescendants = false, ?int $savedParentRevisionId = null
	): void {
		$semantic = NativeSemanticApi::available();
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use ( $parent, $child, $childRevisionId, $type, $config, $propagateDescendants, $semantic, $savedParentRevisionId ): void {
			$services = MediaWikiServices::getInstance();
			$lookup = $services->getRevisionLookup();
			$parentRevision = $lookup->getRevisionByTitle( $parent, 0, IDBAccessObject::READ_LATEST );
			$childRevision = $lookup->getRevisionByTitle( $child, 0, IDBAccessObject::READ_LATEST );
			$content = $parentRevision?->getContent( SlotRecord::MAIN );
			// Do not publish a stale plan after a move, removal or intervening edit.
			if ( !$childRevision || $childRevision->getId() !== $childRevisionId ||
				!$content instanceof TextContent ||
				self::planLink( $content->getText(), $child->getText(), $type, $config )['status'] !== 'already-linked' ) {
				return;
			}
			if ( !$semantic && PHP_SAPI !== 'cli' && $savedParentRevisionId === null ) {
				// Only creation needs a first-publication continuation. An existing
				// child can display its last published navigation during maintenance.
				try {
					GraphMoveViewGate::remember( RequestContext::getMain(), $child,
						$childRevision->getPageId(), $childRevisionId );
				} catch ( \Throwable $error ) {
					// The already-saved parent link must not fail with the session.
					wfDebugLog( 'WikidebatesGraphMove',
						'Argument link continuation unavailable: ' . get_class( $error ) );
				}
			}
			if ( $semantic ) {
				ArgumentSemanticRefresh::update( $parent );
			}
			DeferredUpdates::addCallableUpdate( static function () use ( $child, $childRevisionId, $config, $propagateDescendants, $semantic ): void {
				$services = MediaWikiServices::getInstance();
				$revision = $services->getRevisionLookup()->getRevisionByTitle( $child, 0, IDBAccessObject::READ_LATEST );
				if ( !$revision || $revision->getId() !== $childRevisionId ) {
					return;
				}
				try {
					if ( $semantic ) {
						ArgumentSemanticRefresh::update( $child );
					}
				} finally {
					ArgumentRelationRefresh::invalidateParentNavigation( $child );
				}
				// SQL readers derive inherited relations from current edges.
				// Never queue descendant semantic writes when SMW is absent.
				if ( $semantic && $propagateDescendants ) {
					ArgumentDescendantRefreshJob::enqueueAfterRefresh( $child, $revision, $config );
				}
			}, DeferredUpdates::PRESEND, $services->getConnectionProvider()->getPrimaryDatabase() );
		}, DeferredUpdates::PRESEND, $db );
	}

	/** Explicitly supported content languages; never guess a relation schema for a new UI. */
	public static function supportedConfig( string $language ): ?array {
		return self::WIKI_CONFIG[$language] ?? null;
	}

	/**
	 * Pure parent text transformation shared by automatic creation and future
	 * attachment of existing arguments. Authorization, revision checks and saving
	 * are the caller's responsibility. The child name must be a canonical local
	 * main-namespace page title supplied by the caller, not arbitrary wikitext.
	 *
	 * @return array{status:string,text?:string}
	 */
	public static function planLink(
		string $parentText, string $childPageName, string $type, array $config
	): array {
		$map = $config['types'][$type] ?? null;
		if ( $map === null || !Title::newFromText( $childPageName, NS_MAIN )
			|| strpbrk( $childPageName, '{}[]|<>#' ) !== false
			|| preg_match( '/[\x00-\x1f\x7f]/', $childPageName ) ) {
			return [ 'status' => 'invalid-input' ];
		}
		$expectedParentTemplate = $map['parentTemplate'];
		if ( !preg_match( '/^\{\{' . preg_quote( $expectedParentTemplate, '/' ) . '\b/u', $parentText ) ) {
			return [ 'status' => 'invalid-parent' ];
		}
		$parentTemplate = self::parseTopLevelTemplate( $parentText );
		if ( $parentTemplate === null || $parentTemplate['name'] !== $expectedParentTemplate ) {
			return [ 'status' => 'invalid-parent' ];
		}
		$parameterName = $map['parameter'];
		$templateName = $map['template'];
		$order = $map['order'] === 'debate' ? $config['orderDebate'] : $config['orderArgument'];
		$currentValue = self::getParameterValue( $parentTemplate['parts'], $parameterName );
		if ( $currentValue !== null &&
			self::parameterContainsChild( $currentValue, $templateName, $childPageName, $config ) ) {
			return [ 'status' => 'already-linked' ];
		}
		$updatedParts = self::upsertParameterInParts(
			$parentTemplate['parts'], $parameterName,
			self::buildChildBlock( $templateName, $childPageName, $config ), $order, true
		);
		if ( $updatedParts === null ) {
			return [ 'status' => 'invalid-parent' ];
		}
		$newParentText = substr( $parentText, 0, $parentTemplate['start'] ) .
			self::joinTemplateParts( $updatedParts ) . substr( $parentText, $parentTemplate['end'] );
		return $newParentText === $parentText ? [ 'status' => 'invalid-parent' ] :
			[ 'status' => 'insert', 'text' => $newParentText ];
	}

	/**
	 * Extract literal direct child targets for one relation using exactly the
	 * same effective parameter and legacy displayed-title rules as insertion.
	 * Null means the graph cannot safely be verified without evaluating wikitext.
	 *
	 * @return string[]|null
	 */
	public static function relationTargets( string $text, string $type, array $config ): ?array {
		$map = $config['types'][$type] ?? null;
		$parts = $map ? self::relationParts( $text, $map['parentTemplate'] ) : null;
		return $parts === null ? null : self::targetsFromParts( $parts, $map, $config );
	}

	/** Read both roles from one argument, preserving order, repetitions and refusals. */
	public static function argumentTargets( string $text, array $config ): ?array {
		$parts = self::relationParts( $text, $config['argumentTemplate'] );
		if ( $parts === null ) {
			return null;
		}
		$targets = [];
		foreach ( $config['types'] as $map ) {
			if ( $map['order'] !== 'argument' ) {
				continue;
			}
			$list = self::targetsFromParts( $parts, $map, $config );
			if ( $list === null ) {
				return null;
			}
			array_push( $targets, ...$list );
		}
		return $targets;
	}

	private static function relationParts( string $text, string $parent ): ?array {
		$root = self::parseTopLevelTemplate( $text );
		return $root !== null && $root['start'] === 0 && $root['name'] === $parent &&
			self::hasLiteralParameterNames( $root['parts'] ) ? $root['parts'] : null;
	}

	private static function targetsFromParts( array $parts, array $map, array $config ): ?array {
		$value = self::getParameterValue( $parts, $map['parameter'] );
		if ( $value === null || $value === '' ) {
			return [];
		}
		$templates = TemplateSyntax::literalTemplates( $value );
		if ( $templates === null ) {
			return null;
		}
		$expected = Title::newFromText( $map['template'], NS_TEMPLATE );
		$targets = [];
		foreach ( $templates as $template ) {
			$name = Title::newFromText( $template['name'], NS_TEMPLATE );
			if ( !$name || !$expected || !$name->equals( $expected ) ||
				!self::hasLiteralParameterNames( $template['parts'] ) ) {
				return null;
			}
			$target = self::getParameterValue( $template['parts'], $config['childPageParam'] );
			if ( $target === null ) {
				$target = self::getParameterValue( $template['parts'], $config['childDisplayTitleParam'] );
			}
			if ( $target === null || $target === '' || !Title::newFromText( $target, NS_MAIN ) ||
				strpbrk( $target, '{}[]|<>#' ) !== false ) {
				return null;
			}
			$targets[] = $target;
		}
		return $targets;
	}

	private static function hasLiteralParameterNames( array $parts ): bool {
		foreach ( array_slice( $parts, 1 ) as $part ) {
			$equals = self::findTopLevelEquals( $part );
			if ( $equals === null || strpbrk( substr( $part, 0, $equals ), '{}[]<>' ) !== false ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Preserve the form's generated wikitext and initialise only a new argument.
	 * The server-selected role and parent are authoritative. An inconsistent
	 * nonempty field is rejected, never silently replaced.
	 */
	public static function initialiseNewArgument(
		string $text, int $parentId, string $type, array $config
	): ?string {
		if ( $parentId < 1 || !isset( $config['types'][$type] ) ) {
			return null;
		}
		$root = self::parseTopLevelTemplate( $text );
		if ( $root === null || $root['start'] !== 0 || $root['name'] !== $config['argumentTemplate'] ||
			!self::hasLiteralParameterNames( $root['parts'] ) ) {
			return null;
		}
		$field = $config['initializationParam'];
		$value = $type . '@' . $parentId;
		$current = self::getParameterValue( $root['parts'], $field );
		if ( $current === $value ) {
			return $text;
		}
		if ( $current !== null && $current !== '' ) {
			return null;
		}
		$parts = self::upsertParameterInParts( $root['parts'], $field, $value, $config['orderArgument'] );
		if ( $parts === null || self::getParameterValue( $parts, $field ) !== $value ) {
			return null;
		}
		return self::joinTemplateParts( $parts ) . substr( $text, $root['end'] );
	}

	private static function getWikiConfig(): array {
		$lang = MediaWikiServices::getInstance()->getContentLanguage()->getCode();

		if ( isset( self::WIKI_CONFIG[$lang] ) ) {
			return self::WIKI_CONFIG[$lang];
		}

		return self::WIKI_CONFIG['fr'];
	}

	private static function buildEditSummary( string $type, string $title, array $config ): string {
		$key = match ( $type ) {
			'Argument pour', 'Pro argument' => 'pro',
			'Argument contre', 'Con argument' => 'con',
			'Justification' => 'justification',
			default => 'objection'
		};
		$language = $config['debateTemplate'] === 'Débat' ? 'fr' : 'en';
		return wfMessage( 'wikidebates-autoparent-' . $key, $title )->inLanguage( $language )->plain();
	}

	private static function parseInitialisation( string $value, array $config ): ?array {
		$value = trim( $value );
		$parts = explode( '@', $value, 2 );

		if ( count( $parts ) !== 2 ) {
			return null;
		}

		$type = trim( $parts[0] );
		// A cast alone accepts numeric prefixes, scientific notation and overflow.
		$rawId = trim( $parts[1] );
		if ( !preg_match( '/^[0-9]+$/D', $rawId ) ) {
			return null;
		}
		$parentId = (int)$rawId;

		if ( $type === '' || $parentId <= 0 || (string)$parentId !== ltrim( $rawId, '0' ) ) {
			return null;
		}

		if ( !isset( $config['types'][$type] ) ) {
			return null;
		}

		return [
			'type' => $type,
			'parentId' => $parentId,
		];
	}

	private static function buildChildBlock( string $templateName, string $pageName, array $config ): string {
		return '{{' . $templateName . "\n"
			. '|' . $config['childPageParam'] . '=' . $pageName . "\n"
			. '}}';
	}

	private static function parameterContainsChild(
		string $value,
		string $templateName,
		string $pageName,
		array $config
	): bool {
		$wanted = Title::newFromText( $pageName, NS_MAIN );
		$wantedTemplate = Title::newFromText( $templateName, NS_TEMPLATE );
		if ( !$wanted || !$wantedTemplate ) {
			return false;
		}
		foreach ( TemplateSyntax::templates( $value ) as $template ) {
			$name = Title::newFromText( $template['name'], NS_TEMPLATE );
			if ( !$name || !$name->equals( $wantedTemplate ) ) {
				continue;
			}
			$target = self::getParameterValue( $template['parts'], $config['childPageParam'] );
			// Only the legacy form without an explicit page may use its label.
			if ( $target === null ) {
				$target = self::getParameterValue( $template['parts'], $config['childDisplayTitleParam'] );
			}
			$title = $target === null ? null : Title::newFromText( $target, NS_MAIN );
			if ( $title && $title->equals( $wanted ) ) {
				return true;
			}
		}
		return false;
	}

	private static function upsertParameterInParts(
		array $parts,
		string $parameterName,
		string $childBlock,
		array $order,
		bool $relationList = false
	): ?array {
		if ( count( $parts ) === 0 ) {
			return null;
		}

		$targetIndex = null;

		foreach ( $parts as $index => $part ) {
			if ( $index === 0 ) {
				continue;
			}

			$eqPos = self::findTopLevelEquals( $part );
			if ( $eqPos === null ) {
				continue;
			}

			$name = trim( substr( $part, 0, $eqPos ) );
			if ( $name === $parameterName ) {
				// MediaWiki uses the last occurrence of a named parameter.
				$targetIndex = $index;
			}
		}

		if ( $targetIndex !== null ) {
			$eqPos = self::findTopLevelEquals( $parts[$targetIndex] );
			if ( $eqPos === null ) {
				return null;
			}

			$part = $parts[$targetIndex];
			$currentRawValue = substr( $part, $eqPos + 1 );
			$insertAt = strlen( rtrim( $part ) );
			$separator = trim( $currentRawValue ) === '' ? '' : "\n";
			if ( $relationList && $separator !== '' ) {
				// Juxtapose literal child templates, but keep the conservative
				// separator if the old value ends with a comment or other text.
				$trimmed = rtrim( $currentRawValue );
				$templates = TemplateSyntax::literalTemplates( $trimmed );
				if ( $templates && end( $templates )['end'] === strlen( $trimmed ) ) {
					$separator = '';
				}
			}
			$parts[$targetIndex] = substr( $part, 0, $insertAt ) . $separator . $childBlock . substr( $part, $insertAt );
		} else {
			$newPart = $parameterName . '=' . $childBlock . "\n";
			$targetIndex = self::findInsertionIndex( $parts, $order, $parameterName );
			array_splice( $parts, $targetIndex, 0, [ $newPart ] );
		}

		if ( $relationList ) {
			// Keep the opening template, the edited named relation and the
			// following pipe (or closing braces) on their own lines.
			$parts[0] = self::endLine( $parts[0] );
			if ( $targetIndex > 1 && self::findTopLevelEquals( $parts[$targetIndex - 1] ) !== null ) {
				// Named parameter values ignore trailing whitespace; positional
				// values do not, so do not change their boundary.
				$parts[$targetIndex - 1] = self::endLine( $parts[$targetIndex - 1] );
			}
			$parts[$targetIndex] = self::endLine( $parts[$targetIndex] );
		}

		return $parts;
	}

	private static function endLine( string $part ): string {
		return preg_match( '/\n[ \t]*$/D', $part ) ? $part : $part . "\n";
	}

	private static function findInsertionIndex( array $parts, array $order, string $parameterName ): int {
		$targetPos = array_search( $parameterName, $order, true );
		if ( $targetPos === false ) {
			return count( $parts );
		}

		for ( $i = $targetPos + 1; $i < count( $order ); $i++ ) {
			$nextName = $order[$i];

			foreach ( $parts as $partIndex => $part ) {
				if ( $partIndex === 0 ) {
					continue;
				}

				$eqPos = self::findTopLevelEquals( $part );
				if ( $eqPos === null ) {
					continue;
				}

				if ( trim( substr( $part, 0, $eqPos ) ) === $nextName ) {
					return $partIndex;
				}
			}
		}

		return count( $parts );
	}

	private static function getParameterValue( array $parts, string $parameterName ): ?string {
		foreach ( array_reverse( $parts, true ) as $index => $part ) {
			if ( $index === 0 ) {
				continue;
			}

			$eqPos = self::findTopLevelEquals( $part );
			if ( $eqPos === null ) {
				continue;
			}

			if ( trim( substr( $part, 0, $eqPos ) ) === $parameterName ) {
				return trim( substr( $part, $eqPos + 1 ) );
			}
		}

		return null;
	}

	private static function parseTopLevelTemplate( string $text ): ?array {
		return TemplateSyntax::parse( $text );
	}

	private static function joinTemplateParts( array $parts ): string {
		// Keep unrelated whitespace and comments byte-for-byte.
		return $parts ? implode( '|', $parts ) . '}}' : '';
	}

	private static function findTopLevelEquals( string $text ): ?int {
		return TemplateSyntax::equalsOffset( $text );
	}

	private static function logProblem( string $message ): void {
		wfDebugLog( self::LOG_CHANNEL, '[AutoParentLink][PROBLEM] ' . $message );
	}
}
