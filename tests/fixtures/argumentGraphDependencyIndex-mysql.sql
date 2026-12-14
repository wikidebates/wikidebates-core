CREATE TABLE /*_*/wd_lab_graph_dependency_index (
	wdi_source INT UNSIGNED NOT NULL,
	wdi_namespace INT NOT NULL,
	wdi_title VARBINARY(255) NOT NULL,
	wdi_page INT UNSIGNED NOT NULL,
	wdi_reason VARBINARY(32) NOT NULL,
	PRIMARY KEY (wdi_source, wdi_namespace, wdi_title, wdi_page, wdi_reason),
	KEY /*i*/wdi_name (wdi_namespace, wdi_title, wdi_source),
	KEY /*i*/wdi_id (wdi_page, wdi_source)
) /*$wgDBTableOptions*/;
CREATE TABLE /*_*/wd_lab_graph_dependency_generation (
	wdg_id INT UNSIGNED NOT NULL,
	wdg_epoch BIGINT UNSIGNED NOT NULL,
	wdg_rows INT UNSIGNED NOT NULL,
	PRIMARY KEY (wdg_id)
) /*$wgDBTableOptions*/;
