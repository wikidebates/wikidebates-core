CREATE TABLE /*_*/wk_argument_graph_page (
	wagp_page INT UNSIGNED NOT NULL,
	wagp_revision INT UNSIGNED NOT NULL,
	wagp_title VARBINARY(255) NOT NULL,
	wagp_touched BINARY(14) NOT NULL,
	wagp_fingerprint BINARY(64) NOT NULL,
	wagp_kind TINYINT UNSIGNED NOT NULL,
	wagp_language VARBINARY(16) NOT NULL,
	wagp_status VARBINARY(40) NOT NULL,
	wagp_format VARBINARY(64) NOT NULL,
	wagp_valid_until BIGINT UNSIGNED NOT NULL,
	wagp_dependencies MEDIUMBLOB NOT NULL,
	wagp_edges_hash BINARY(64) NOT NULL,
	PRIMARY KEY (wagp_page)
) /*$wgDBTableOptions*/;
