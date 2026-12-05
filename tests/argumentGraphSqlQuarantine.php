<?php

/**
 * Additional, disposable-only negative-control experiment. An in-place
 * change of supposedly immutable revision content must NOT be treated as
 * an ordinary page edit: revision/blob/parser caches can retain old data.
 * The global dirty marker is deliberately not drained by targeted repair.
 */
function installGraphSqlQuarantine( string $socket, string $database ): void {
	checkIsolatedSocket( $socket );
	if ( !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $database ) ) {
		throw new RuntimeException( 'Expected a disposable graph database' );
	}
	$conn = new mysqli( 'localhost', 'root', '', $database, 0, $socket );
	same( $database, $conn->query( 'SELECT DATABASE() AS db' )->fetch_assoc()['db'], 'Fixture identity' );
	$control = $conn->query( "SELECT COUNT(*) AS n FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc();
	same( 1, (int)$control['n'], 'Experimental journal exists' );
	$dirty = "INSERT INTO wk_argument_graph_change
		(wagc_namespace,wagc_title,wagc_page,wagc_generation,wagc_token)
		VALUES (-2,'',0,0,UNHEX(REPLACE(UUID(),'-','')))
		ON DUPLICATE KEY UPDATE wagc_generation=0,wagc_token=VALUES(wagc_token);";
	$create = static function ( string $table, string $event, ?string $condition = null )
		use ( $conn, $dirty ): void {
		// All identifiers and SQL expressions come from the fixed lists below.
		$name = 'wd_graph_quarantine_' . $table . '_' . strtolower( $event );
		$body = $condition === null ? $dirty : "IF $condition THEN $dirty END IF;";
		$conn->query( "CREATE TRIGGER $name AFTER $event ON $table FOR EACH ROW BEGIN $body END" );
	};
	$currentSlot = static fn ( string $row ): string =>
		"EXISTS (SELECT 1 FROM revision AS r JOIN page AS p ON p.page_id=r.rev_page
			AND p.page_latest=r.rev_id WHERE r.rev_id=$row.slot_revision_id)";
	// Normal save: slot inserted for a new revision before page_latest is
	// published. The existing page triggers capture publication. Changing
	// a slot already in use is different: cached immutable data is suspect.
	$create( 'slots', 'INSERT', $currentSlot( 'NEW' ) );
	$create( 'slots', 'DELETE', $currentSlot( 'OLD' ) );
	$create( 'slots', 'UPDATE', '(' . $currentSlot( 'OLD' ) . ' OR ' . $currentSlot( 'NEW' ) .
		') AND (NOT (OLD.slot_revision_id <=> NEW.slot_revision_id)
			OR NOT (OLD.slot_role_id <=> NEW.slot_role_id)
			OR NOT (OLD.slot_content_id <=> NEW.slot_content_id)
			OR NOT (OLD.slot_origin <=> NEW.slot_origin))' );

	// Repairing/reinserting a missing current revision or rewriting its
	// immutable metadata is not the ordinary new-revision path.
	$create( 'revision', 'INSERT', 'EXISTS (SELECT 1 FROM page WHERE page_id=NEW.rev_page AND page_latest=NEW.rev_id)' );
	$create( 'revision', 'UPDATE', '(EXISTS (SELECT 1 FROM page WHERE page_id=OLD.rev_page AND page_latest=OLD.rev_id)
		OR EXISTS (SELECT 1 FROM page WHERE page_id=NEW.rev_page AND page_latest=NEW.rev_id))
		AND (NOT (OLD.rev_sha1 <=> NEW.rev_sha1)
			OR NOT (OLD.rev_timestamp <=> NEW.rev_timestamp)
			OR NOT (OLD.rev_actor <=> NEW.rev_actor)
			OR NOT (OLD.rev_comment_id <=> NEW.rev_comment_id)
			OR NOT (OLD.rev_parent_id <=> NEW.rev_parent_id)
			OR NOT (OLD.rev_len <=> NEW.rev_len)
			OR NOT (OLD.rev_minor_edit <=> NEW.rev_minor_edit))' );

	// No reverse content-ID index in core. Rare destructive/in-place
	// operations conservatively quarantine the whole graph. Appending
	// immutable blobs/content and name-table entries does not do so.
	// This deliberately also catches historical/unreferenced row removal.
	foreach ( [ 'content', 'text', 'slot_roles', 'content_models' ] as $table ) {
		$create( $table, 'UPDATE' );
		$create( $table, 'DELETE' );
	}
	// Core restrictions normally affect editing rather than read access.
	// Custom permission hooks may use them, so treat changes as unknown.
	foreach ( [ 'INSERT', 'UPDATE', 'DELETE' ] as $event ) {
		$create( 'page_restrictions', $event );
	}
	$conn->close();
}
