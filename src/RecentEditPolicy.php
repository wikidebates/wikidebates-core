<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IDatabase;

/** Bot accounts shared by the debate contribution lists and recent portals. */
final class RecentEditPolicy {
	public const AUTOMATED_ACCOUNTS = [ 'Wikirobot', 'ChatGPT' ];

	/** Indexed lookups of the explicitly named accounts and current bot-group members. */
	public static function botActorIds( IDatabase $db ): array {
		$named = $db->newSelectQueryBuilder()
			->select( 'actor_id' )->from( 'actor' )
			->where( [ 'actor_name' => self::AUTOMATED_ACCOUNTS ] )
			->caller( __METHOD__ )->fetchFieldValues();
		$group = $db->newSelectQueryBuilder()
			->select( 'actor_id' )->from( 'user_groups' )
			->join( 'actor', null, 'actor_user = ug_user' )
			->where( [ 'ug_group' => 'bot' ] )
			->andWhere( $db->expr( 'ug_expiry', '=', null )
				->or( 'ug_expiry', '>', $db->timestamp() ) )
			->caller( __METHOD__ )->fetchFieldValues();
		return array_values( array_unique( array_map( 'intval', array_merge( $named, $group ) ) ) );
	}

	/** The flag is available only for revisions still in MediaWiki's recentchanges table. */
	public static function markedBotRevisionSQL( IDatabase $db, string $revisionAlias ): string {
		// The alias must be internal, not part of a parser argument.
		if ( !preg_match( '/^[a-z_]+$/D', $revisionAlias ) ) {
			throw new \InvalidArgumentException( 'Invalid revision alias' );
		}
		return $db->newSelectQueryBuilder()
			->select( '1' )->from( 'recentchanges', 'bot_rc' )
			->where( 'bot_rc.rc_this_oldid = ' . $revisionAlias . '.rev_id' )
			->andWhere( [ 'bot_rc.rc_bot' => 1 ] )
			->getSQL();
	}
	/** Shared predicates; caller supplies only internal SQL aliases. */
	public static function humanConditions( IDatabase $db, string $alias, array $bots ): array {
		$marked = self::markedBotRevisionSQL( $db, $alias );
		$conditions = [
			'(' . $alias . '.rev_deleted & ' . ( RevisionRecord::DELETED_TEXT | RevisionRecord::DELETED_USER ) . ') = 0',
			'NOT EXISTS (' . $marked . ')',
		];
		if ( $bots ) {
			$conditions[] = $db->expr( $alias . '.rev_actor', '!=', $bots );
		}
		return $conditions;
	}

	/** Indexed per-page latest human revision; reused by contribution panels and diagnostics. */
	public static function latestHumanRevisionSQL( IDatabase $db, string $pageAlias, array $bots ): string {
		if ( !preg_match( '/^[a-z_]+$/D', $pageAlias ) ) {
			throw new \InvalidArgumentException( 'Invalid page alias' );
		}
		return $db->newSelectQueryBuilder()
			->select( 'human_rev.rev_id' )->from( 'revision', 'human_rev' )
			->where( 'human_rev.rev_page = ' . $pageAlias . '.page_id' )
			->andWhere( self::humanConditions( $db, 'human_rev', $bots ) )
			->orderBy( [ 'human_rev.rev_timestamp', 'human_rev.rev_id' ], 'DESC' )
			->limit( 1 )->getSQL();
	}
}
