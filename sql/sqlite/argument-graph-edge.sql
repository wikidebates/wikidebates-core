CREATE TABLE /*_*/wk_argument_graph_edge (
	wage_parent INTEGER NOT NULL,
	wage_type INTEGER NOT NULL,
	wage_position INTEGER NOT NULL,
	wage_target_raw TEXT NOT NULL,
	wage_target_title TEXT NULL,
	wage_target_page INTEGER NULL,
	wage_target_revision INTEGER NULL,
	wage_child INTEGER NULL,
	wage_resolution TEXT NOT NULL,
	wage_trace TEXT NULL,
	PRIMARY KEY (wage_parent, wage_type, wage_position)
);
CREATE INDEX /*i*/wage_child_parent ON /*_*/wk_argument_graph_edge (wage_child, wage_parent, wage_type);
CREATE INDEX /*i*/wage_target_parent ON /*_*/wk_argument_graph_edge (wage_target_title, wage_parent);
