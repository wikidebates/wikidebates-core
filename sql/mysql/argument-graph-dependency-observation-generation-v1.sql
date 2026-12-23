CREATE TABLE /*_*/wd_lab_graph_dependency_generation (
	wdg_id INT UNSIGNED NOT NULL,
	wdg_epoch BIGINT UNSIGNED NOT NULL,
	wdg_rows INT UNSIGNED NOT NULL,
	PRIMARY KEY (wdg_id)
) /*$wgDBTableOptions*/;
