CREATE TABLE /*_*/wk_argument_graph_change (
	wagc_namespace INT NOT NULL,
	wagc_title VARBINARY(255) NOT NULL,
	wagc_page INT UNSIGNED NOT NULL,
	wagc_generation BIGINT UNSIGNED NOT NULL,
	wagc_checkpoint BIGINT UNSIGNED NULL,
	wagc_valid_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
	wagc_contract BINARY(64) NULL,
	wagc_token BINARY(16) NULL,
	PRIMARY KEY (wagc_namespace, wagc_title, wagc_page)
) /*$wgDBTableOptions*/;
