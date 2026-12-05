<?php

/**
 * Disposable MariaDB experiment ONLY. No runtime or maintenance installer.
 *
 * Supplement the three pre-commit PHP hooks with transactional invalidation
 * for page deletion and changes to existing revision identities/visibility.
 * This deliberately does not claim coverage of every table or operation.
 */
function installGraphSqlComplement( string $socket, string $database ): void {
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
	$connection->query( "CREATE TRIGGER wd_graph_lab_page_delete AFTER DELETE ON page
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			$invalidate
			INSERT INTO wk_argument_graph_change
				(wagc_namespace, wagc_title, wagc_page, wagc_generation)
				VALUES (OLD.page_namespace, OLD.page_title, OLD.page_id, next_generation)
				ON DUPLICATE KEY UPDATE wagc_generation=VALUES(wagc_generation);
		END" );

	// A revision row has no trustworthy old title. Use a conservative global
	// revalidation marker rather than risk missing a parent or dependency.
	// This also catches rev_page changes during history reassignment.
	$connection->query( "CREATE TRIGGER wd_graph_lab_revision_update AFTER UPDATE ON revision
		FOR EACH ROW BEGIN
			DECLARE next_generation BIGINT UNSIGNED;
			IF NOT (OLD.rev_deleted <=> NEW.rev_deleted)
				OR NOT (OLD.rev_page <=> NEW.rev_page)
				OR NOT (OLD.rev_id <=> NEW.rev_id)
				OR NOT (OLD.rev_sha1 <=> NEW.rev_sha1) THEN
				$invalidate
				INSERT INTO wk_argument_graph_change
					(wagc_namespace, wagc_title, wagc_page, wagc_generation)
					VALUES (-2, '', 0, next_generation)
					ON DUPLICATE KEY UPDATE wagc_generation=VALUES(wagc_generation);
			END IF;
		END" );
	$connection->close();
}
