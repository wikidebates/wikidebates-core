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
CREATE TABLE /*_*/wd_lab_graph_scope_publication (
	wsp_id INT UNSIGNED NOT NULL,
	wsp_nonce VARBINARY(32) NOT NULL,
	wsp_digest VARBINARY(64) NOT NULL,
	wsp_until BIGINT UNSIGNED NOT NULL,
	wsp_payload MEDIUMBLOB NOT NULL,
	PRIMARY KEY (wsp_id)
) /*$wgDBTableOptions*/;
