<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\EditPage\EditPage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/** Attach one existing child, without modifying its content or revision. */
final class ArgumentAttachment {
	private static ?array $guardedEdit = null;

	/** The scoped native edit filter already rechecks this exact plan. */
	public static function isGuardedEdit( \MediaWiki\Title\Title $title, string $text ): bool {
		return self::$guardedEdit !== null && self::$guardedEdit['title']->equals( $title ) &&
			self::$guardedEdit['text'] === $text;
	}

	public static function selection( string $value ): ?array {
		if ( !preg_match( '/^([1-9][0-9]*):([1-9][0-9]*)$/D', $value, $matches ) ) {
			return null;
		}
		$page = (int)$matches[1];
		$revision = (int)$matches[2];
		return (string)$page === $matches[1] && (string)$revision === $matches[2]
			? [ $page, $revision ] : null;
	}

	/**
	 * Read a fresh, bounded graph and prepare the exact parent transformation.
	 * No edits or side effects. An unverified branch fails closed.
	 */
	public static function prepare(
		IContextSource $context, int $parentId, string $type, string $selection, ?array &$proof = null
	): array {
		$selected = self::selection( $selection );
		if ( $selected === null ) {
			return [ 'status' => 'invalid-child' ];
		}
		$parent = ArgumentCandidates::parent( $context, $parentId, $type );
		if ( $parent === null ) {
			return [ 'status' => 'invalid-context' ];
		}
		[ $childId, $childRev ] = $selected;
		$factory = MediaWikiServices::getInstance()->getWikiPageFactory();
		$page = $factory->newFromID( $childId, IDBAccessObject::READ_LATEST );
		if ( !$page || $page->getTitle()->getNamespace() !== NS_MAIN ) {
			return [ 'status' => 'invalid-child' ];
		}
		$config = $parent['config'];
		$isArgument = $config['types'][$type]['order'] === 'argument';
		$observed = $proof ?? [];
		$trace = $isArgument || $proof !== null ? [] : null;
		$child = ArgumentCandidates::resolveArgument(
			$context, $page->getTitle(), $config, IDBAccessObject::READ_LATEST, $trace
		);
		if ( $trace !== null && !ArgumentCycleGuard::observeResolution( $observed, $child, $trace ) ) {
			return [ 'status' => 'graph-unverified' ];
		}
		if ( $child['status'] !== 'argument' || $child['revision']->getPageId() !== $childId ||
			$child['revision']->getId() !== $childRev ) {
			return [ 'status' => 'invalid-child' ];
		}
		if ( $childId === $parentId ) {
			return [ 'status' => 'cycle' ];
		}

		$text = $parent['content']->getText();
		$plan = AutoParentLink::planLink( $text, $child['title']->getText(), $type, $config );
		if ( $plan['status'] === 'already-linked' ) {
			return [ 'status' => 'already-linked', 'parent' => $parent ];
		}
		if ( $plan['status'] !== 'insert' ) {
			return [ 'status' => 'invalid-context' ];
		}
		$targets = AutoParentLink::relationTargets( $text, $type, $config );
		if ( $targets === null ) {
			return [ 'status' => 'graph-unverified' ];
		}

		// Memoize resolved titles within this validation, including redirection
		// aliases and missing leaves. Limit work before making further DB reads.
		[ $maxTitles, $maxEdges ] = ArgumentCycleGuard::limits();
		$resolved = [ $child['title']->getDBkey() => $child ];
		$edges = 0;
		$traceRequired = $isArgument || $proof !== null;
		$resolve = static function ( string $name ) use ( $context, $config, $maxTitles, $maxEdges,
			$traceRequired, &$resolved, &$edges, &$observed ): array {
			$title = ArgumentCandidates::title( $name );
			if ( !$title || ++$edges > $maxEdges ) {
				return [ 'status' => 'invalid' ];
			}
			$key = $title->getDBkey();
			if ( !isset( $resolved[$key] ) ) {
				if ( count( $resolved ) >= $maxTitles ) {
					return [ 'status' => 'invalid' ];
				}
				$trace = $traceRequired ? [] : null;
				$item = ArgumentCandidates::resolveArgument(
					$context, $title, $config, IDBAccessObject::READ_LATEST, $trace
				);
				if ( $trace !== null && ( !ArgumentCycleGuard::observeResolution( $observed, $item, $trace ) ||
					count( $observed ) > $maxTitles ) ) {
					return [ 'status' => 'invalid' ];
				}
				$resolved[$key] = $item;
				if ( $trace !== null && in_array( $item['status'], [ 'argument', 'missing' ], true ) ) {
					foreach ( $trace as $step ) {
						$resolved[$step['title']] ??= $item;
					}
					$resolved[$item['title']->getDBkey()] ??= $item;
				}
			}
			return $resolved[$key];
		};
		foreach ( $targets as $target ) {
			$item = $resolve( $target );
			if ( $item['status'] === 'argument' && $item['revision']->getPageId() === $childId ) {
				return [ 'status' => 'already-linked', 'parent' => $parent ];
			}
			if ( $item['status'] !== 'argument' && $item['status'] !== 'missing' ) {
				return [ 'status' => 'graph-unverified' ];
			}
		}

		// Only argument-to-argument relations can form a cycle in this schema.
		// Walk both justification and objection edges, not just the chosen role.
		if ( $isArgument ) {
			$pending = [ $child ];
			$seen = [];
			while ( $pending ) {
				$item = array_pop( $pending );
				$id = $item['revision']->getPageId();
				if ( $id === $parentId ) {
					return [ 'status' => 'cycle' ];
				}
				if ( isset( $seen[$id] ) ) {
					continue;
				}
				$seen[$id] = true;
				if ( count( $seen ) > $maxTitles ) {
					return [ 'status' => 'graph-unverified' ];
				}
				foreach ( $config['types'] as $role => $map ) {
					if ( $map['order'] !== 'argument' ) {
						continue;
					}
					$descendants = AutoParentLink::relationTargets( $item['content']->getText(), $role, $config );
					if ( $descendants === null ) {
						return [ 'status' => 'graph-unverified' ];
					}
					foreach ( $descendants as $name ) {
						$descendant = $resolve( $name );
						if ( $descendant['status'] === 'argument' ) {
							$pending[] = $descendant;
						} elseif ( $descendant['status'] !== 'missing' ) {
							return [ 'status' => 'graph-unverified' ];
						}
					}
				}
			}
		}
		if ( $proof !== null ) {
			$proof = $observed;
		}
		return [ 'status' => 'insert', 'text' => $plan['text'], 'parent' => $parent, 'child' => $child ];
	}

	/**
	 * Only this explicit POST enters the write path. Use the standard edit API,
	 * so permissions, blocks, rate limits, edit filters and normal cache
	 * invalidation still apply. The advisory lock serializes this new workflow
	 * per wiki; ordinary wiki edits do not participate in this graph lock.
	 *
	 * This is an outer request operation, not a nested edit/transaction helper.
	 * The caller must not have performed other article writes before calling it.
	 */
	public static function attach(
		IContextSource $context, int $parentId, string $type, string $selection, string $token
	): array {
		$request = $context->getRequest();
		if ( !$request->wasPosted() || !$context->getUser()->isRegistered() ||
			$request->getSession()->getUser()->getId() !== $context->getUser()->getId() ||
			!( new CsrfTokenSet( $request ) )->matchToken( $token ) ) {
			return [ 'status' => 'bad-token' ];
		}
		if ( self::selection( $selection ) === null ) {
			return [ 'status' => 'invalid-child' ];
		}

		$services = MediaWikiServices::getInstance();
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			return [ 'status' => 'edit-refused' ];
		}

		// In a real web request, session setup, authorization and token checks
		// can already have written SQL-backed cache entries. getScopedLockAndFlush
		// refuses to flush a transaction containing any such pending changes.
		// End that infrastructure transaction using the load-balancer factory
		// at this outer POST boundary, before planning or writing any wiki page.
		// Never commit a partial attachment or flush directly through IDatabase.
		$lbFactory = $services->getDBLoadBalancerFactory();
		if ( $lbFactory->hasPrimaryChanges() ) {
			$lbFactory->commitPrimaryChanges(
				__METHOD__, $services->getMainConfig()->get( 'MaxUserDBWriteDuration' )
			);
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$lockKey = 'wd-attach-' . substr( hash( 'sha256', WikiMap::getCurrentWikiId() ), 0, 40 );
		$lock = $db->getScopedLockAndFlush( $lockKey, __METHOD__, 2 );
		if ( $lock === null ) {
			return [ 'status' => 'busy' ];
		}
		try {
			$plan = self::prepare( $context, $parentId, $type, $selection );
			if ( $plan['status'] !== 'insert' ) {
				return $plan;
			}

			$parent = $plan['parent'];
			$parentTitle = $parent['title'];
			$baseId = $parent['revision']->getId();
			// EditPage may normally merge a stale revision. This operation must
			// not merge a stale graph plan: recheck the actual merged text and
			// fresh parent/child graph immediately before the normal save.
			$guard = $services->getHookContainer()->scopedRegister( 'EditFilterMergedContent',
				static function ( $editContext, $content, $status, $summary, $user, $minor ) use (
					$context, $parentId, $type, $selection, $parentTitle, $baseId, $plan
				): bool {
					if ( !$editContext->getTitle()->equals( $parentTitle ) ) {
						return true;
					}
					$proof = $plan['parent']['config']['types'][$type]['order'] === 'argument' ? [] : null;
					$fresh = self::prepare( $context, $parentId, $type, $selection, $proof );
					if ( !$content instanceof WikitextContent || $fresh['status'] !== 'insert' ||
						$fresh['parent']['revision']->getId() !== $baseId ||
						$fresh['text'] !== $plan['text'] || $content->getText() !== $plan['text'] ||
						( $proof !== null && !ArgumentCycleGuard::stage(
							$parentTitle, $fresh['parent']['revision'], $fresh['text'], $fresh['parent']['config'], $proof
						) ) ) {
						$status->fatal( 'wikidebates-addargument-conflict' );
						$status->value = EditPage::AS_HOOK_ERROR_EXPECTED;
						return false;
					}
					return true;
				}
			);
			$summary = wfMessage( 'wk-summary-add-argument-existing', $plan['child']['title']->getPrefixedText() )
				->inContentLanguage()->plain();
			$editContext = new DerivativeContext( $context );
			$editContext->setTitle( $parentTitle );
			$editContext->setRequest( new DerivativeRequest( $request, [
				'action' => 'edit',
				'pageid' => $parentId,
				'baserevid' => $baseId,
				'text' => $plan['text'],
				'summary' => $summary,
				'nocreate' => 1,
				'notminor' => 1,
				'watchlist' => 'nochange',
				'assert' => 'user',
				'token' => $token,
			], true ) );
			// ApiEditPage uses these legacy globals internally. Restore them
			// even on an edit-filter rejection or an exception.
			global $wgTitle, $wgRequest;
			$oldTitle = $wgTitle;
			$oldRequest = $wgRequest;
			$oldGuardedEdit = self::$guardedEdit;
			self::$guardedEdit = [ 'title' => $parentTitle, 'text' => $plan['text'] ];
			try {
				$api = new ApiMain( $editContext, true, true );
				$api->execute();
				$edit = $api->getResult()->getResultData( [ 'edit' ], [ 'Strip' => 'all' ] );
				if ( ( $edit['result'] ?? '' ) === 'Success' && (int)( $edit['pageid'] ?? 0 ) === $parentId ) {
					AutoParentLink::refreshLinkedArgument( $parentTitle, $plan['child']['title'],
						(int)$plan['child']['revision']->getId(), $type, $parent['config'], true,
						(int)( $edit['newrevid'] ?? 0 ) );
					return [ 'status' => 'attached', 'parent' => $parent ];
				}
				return [ 'status' => 'edit-refused' ];
			} catch ( ApiUsageException $e ) {
				return [ 'status' => 'edit-refused', 'detail' => $e->getMessageObject()->text() ];
			} finally {
				$wgTitle = $oldTitle;
				$wgRequest = $oldRequest;
				ArgumentCycleGuard::discard( $parentTitle );
				self::$guardedEdit = $oldGuardedEdit;
				$guard = null;
			}
		} finally {
			$lock = null;
		}
	}
}
