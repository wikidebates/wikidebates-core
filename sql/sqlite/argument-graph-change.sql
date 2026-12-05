CREATE TABLE /*_*/wk_argument_graph_change (
	wagc_namespace INTEGER NOT NULL,
	wagc_title BLOB NOT NULL,
	wagc_page INTEGER NOT NULL,
	wagc_generation INTEGER NOT NULL,
	wagc_checkpoint INTEGER NULL,
	wagc_valid_until INTEGER NOT NULL DEFAULT 0,
	wagc_contract TEXT NULL,
	wagc_token BLOB NULL,
	PRIMARY KEY (wagc_namespace, wagc_title, wagc_page)
);
