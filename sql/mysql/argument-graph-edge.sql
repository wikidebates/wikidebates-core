CREATE TABLE /*_*/wk_argument_graph_edge (
	wage_parent INT UNSIGNED NOT NULL,
	wage_type TINYINT UNSIGNED NOT NULL,
	wage_position INT UNSIGNED NOT NULL,
	wage_target_raw BLOB NOT NULL,
	wage_target_title VARBINARY(255) NULL,
	wage_target_page INT UNSIGNED NULL,
	wage_target_revision INT UNSIGNED NULL,
	wage_child INT UNSIGNED NULL,
	wage_resolution VARBINARY(40) NOT NULL,
	wage_trace MEDIUMBLOB NULL,
	PRIMARY KEY (wage_parent, wage_type, wage_position),
	KEY /*i*/wage_child_parent (wage_child, wage_parent, wage_type),
	KEY /*i*/wage_target_parent (wage_target_title, wage_parent)
) /*$wgDBTableOptions*/;
