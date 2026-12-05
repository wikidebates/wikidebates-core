<?php

/**
 * Disposable MariaDB experiment ONLY. No runtime or maintenance installer.
 *
 * Supplement the experimental pre-commit PHP hooks with transactional
 * capture of page identity/current revision and existing revision changes.
 * This deliberately does not claim coverage of every table or operation.
 */
function installGraphSqlComplement( string $socket, string $database, bool $dirtyOnly = false ): void {
	checkIsolatedSocket( $socket );
	if ( !preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $database ) ) {
		throw new RuntimeException( 'Expected the disposable graph test database' );
	}
	$connection = new mysqli( 'localhost', 'root', '', $database, 0, $socket );
	$actual = $connection->query( 'SELECT DATABASE() AS db' )->fetch_assoc()['db'];
	same( $database, $actual, 'Trigger experiment database identity' );
	$control = $connection->query( "SELECT COUNT(*) AS n FROM wk_argument_graph_change
		WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0" )->fetch_assoc();
	same( 1, (int)$control['n'], 'Experimental journal already initialized' );

	// The control-row increment and dirty entry share the originating
	// InnoDB transaction. If the journal is unavailable, the mutation fails;
	// it must not silently commit while retaining a matching checkpoint.
	$invalidate = <<<'SQL'
		UPDATE wk_argument_graph_change
			SET wagc_generation=wagc_generation+1, wagc_checkpoint=NULL,
				wagc_valid_until=0, wagc_contract=NULL
			WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0;
		IF ROW_COUNT() <> 1 THEN
			SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing graph journal control row';
		END IF;
		SELECT wagc_generation INTO next_generation FROM wk_argument_graph_change
			WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0;
		SQL;
	// Trial only: the control generation becomes a repair epoch. Source
	// mutations write a new token to the affected identity, without locking
	// the shared control row. Dirty rows themselves veto the read gate.
	$columns = 'wagc_namespace, wagc_title, wagc_page, wagc_generation';
	$tokenValue = '';
	$onDuplicate = 'wagc_generation=VALUES(wagc_generation)';
	if ( $dirtyOnly ) {
		$connection->query( 'ALTER TABLE wk_argument_graph_change ADD wagc_token BINARY(16) NULL' );
		$invalidate = 'SET next_generation=0;';
		$columns .= ', wagc_token';
		$tokenValue = ", UNHEX(REPLACE(UUID(),'-',''))";
		$onDuplicate = 'wagc_token=VALUES(wagc_token)';
	}
	// ImportableOldRevisionImporter can publish a new page_latest after
	// RevisionRecordInserted, without RevisionFromEditComplete. Observe the
	// actual page changes rather than an earlier revision insertion.
	$record = static fn ( string $row ): string => "INSERT INTO wk_argument_graph_change
		($columns)
		VALUES ($row.page_namespace, $row.page_title, $row.page_id, next_generation$tokenValue)
		ON DUPLICATE KEY UPDATE $onDuplicate;";
	$old = $record( 'OLD' );
	$new = $record( 'NEW' );
	$connection->query( "CREATE TRIGGER wd_graph_lab_page_insert AFTER INSERT ON page
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			$invalidate
			$new
		END" );
	$connection->query( "CREATE TRIGGER wd_graph_lab_page_update AFTER UPDATE ON page
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			IF NOT (OLD.page_latest <=> NEW.page_latest)
				OR NOT (OLD.page_namespace <=> NEW.page_namespace)
				OR NOT (OLD.page_title <=> NEW.page_title)
				OR NOT (OLD.page_id <=> NEW.page_id)
				OR NOT (OLD.page_touched <=> NEW.page_touched)
				OR NOT (OLD.page_is_redirect <=> NEW.page_is_redirect)
				OR NOT (OLD.page_content_model <=> NEW.page_content_model)
				OR NOT (OLD.page_lang <=> NEW.page_lang) THEN
				$invalidate
				$old
				IF NOT (OLD.page_namespace <=> NEW.page_namespace)
					OR NOT (OLD.page_title <=> NEW.page_title)
					OR NOT (OLD.page_id <=> NEW.page_id) THEN
					$new
				END IF;
			END IF;
		END" );
	$connection->query( "CREATE TRIGGER wd_graph_lab_page_delete AFTER DELETE ON page
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			$invalidate
			$old
		END" );

	// Resolve a revision's page ID on the primary. A missing page or a
	// reassigned identity still requires the conservative global marker.
	// Even an ordinary revision metadata change is relevant to the
	// existing AnonymousCacheSafety contract (all nonzero bits).
	$global = "INSERT INTO wk_argument_graph_change
		($columns)
		VALUES (-2, '', 0, next_generation$tokenValue)
		ON DUPLICATE KEY UPDATE $onDuplicate;";
	$scope = static fn ( string $pageId ): string => "SELECT MAX(page_namespace), MAX(page_title)
		INTO affected_namespace, affected_title FROM page WHERE page_id=$pageId;
		IF affected_namespace IS NULL OR affected_title IS NULL THEN
			$global
		ELSE
			INSERT INTO wk_argument_graph_change
				($columns)
				VALUES (affected_namespace, affected_title, $pageId, next_generation$tokenValue)
				ON DUPLICATE KEY UPDATE $onDuplicate;
		END IF;";
	$updateScope = $scope( 'NEW.rev_page' );
	$deleteScope = $scope( 'OLD.rev_page' );
	$connection->query( "CREATE TRIGGER wd_graph_lab_revision_update AFTER UPDATE ON revision
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			DECLARE affected_namespace INT DEFAULT NULL;
			DECLARE affected_title VARBINARY(255) DEFAULT NULL;
			IF NOT (OLD.rev_deleted <=> NEW.rev_deleted)
				OR NOT (OLD.rev_page <=> NEW.rev_page)
				OR NOT (OLD.rev_id <=> NEW.rev_id)
				OR NOT (OLD.rev_sha1 <=> NEW.rev_sha1) THEN
				$invalidate
				IF OLD.rev_page=NEW.rev_page AND OLD.rev_id=NEW.rev_id THEN
					$updateScope
				ELSE
					$global
				END IF;
			END IF;
		END" );
	// Large asynchronous deletions may remove revisions in committed
	// batches before the page row itself disappears.
	$connection->query( "CREATE TRIGGER wd_graph_lab_revision_delete AFTER DELETE ON revision
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			DECLARE affected_namespace INT DEFAULT NULL;
			DECLARE affected_title VARBINARY(255) DEFAULT NULL;
			$invalidate
			$deleteScope
		END" );
	$connection->close();
}
