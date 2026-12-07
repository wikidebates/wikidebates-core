CREATE TABLE /*_*/wk_argument_graph_page (
	wagp_page INTEGER NOT NULL,
	wagp_revision INTEGER NOT NULL,
	wagp_title TEXT NOT NULL,
	wagp_touched TEXT NOT NULL,
	wagp_fingerprint TEXT NOT NULL,
	wagp_kind INTEGER NOT NULL,
	wagp_language TEXT NOT NULL,
	wagp_status TEXT NOT NULL,
	wagp_format TEXT NOT NULL,
	wagp_valid_until INTEGER NOT NULL,
	wagp_dependencies TEXT NOT NULL,
	wagp_edges_hash TEXT NOT NULL,
	PRIMARY KEY (wagp_page)
);
