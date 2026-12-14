CREATE TABLE /*_*/wd_lab_graph_dependency_build (
	wdb_id INT UNSIGNED NOT NULL,
	wdb_epoch BIGINT UNSIGNED NOT NULL,
	wdb_phase VARBINARY(16) NOT NULL,
	wdb_after INT UNSIGNED NOT NULL,
	wdb_through INT UNSIGNED NOT NULL,
	wdb_rows INT UNSIGNED NOT NULL,
	wdb_checked INT UNSIGNED NOT NULL,
	PRIMARY KEY (wdb_id)
) /*$wgDBTableOptions*/;
