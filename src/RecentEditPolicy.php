<?php

namespace MediaWiki\Extension\Wikidebates;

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
}
