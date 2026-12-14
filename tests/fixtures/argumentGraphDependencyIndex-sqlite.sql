CREATE TABLE /*_*/wd_lab_graph_dependency_index (
	wdi_source INTEGER NOT NULL,
	wdi_namespace INTEGER NOT NULL,
	wdi_title TEXT NOT NULL,
	wdi_page INTEGER NOT NULL,
	wdi_reason TEXT NOT NULL,
	PRIMARY KEY (wdi_source, wdi_namespace, wdi_title, wdi_page, wdi_reason)
);
CREATE INDEX /*i*/wdi_name ON /*_*/wd_lab_graph_dependency_index (wdi_namespace, wdi_title, wdi_source);
CREATE INDEX /*i*/wdi_id ON /*_*/wd_lab_graph_dependency_index (wdi_page, wdi_source);
CREATE TABLE /*_*/wd_lab_graph_dependency_generation (
	wdg_id INTEGER NOT NULL,
	wdg_epoch INTEGER NOT NULL,
	wdg_rows INTEGER NOT NULL,
	PRIMARY KEY (wdg_id)
);
CREATE TABLE /*_*/wd_lab_graph_dependency_build (
	wdb_id INTEGER NOT NULL,
	wdb_epoch INTEGER NOT NULL,
	wdb_phase TEXT NOT NULL,
	wdb_after INTEGER NOT NULL,
	wdb_through INTEGER NOT NULL,
	wdb_rows INTEGER NOT NULL,
	wdb_checked INTEGER NOT NULL,
	PRIMARY KEY (wdb_id)
);
CREATE TABLE /*_*/wd_lab_graph_scope_publication (
	wsp_id INTEGER NOT NULL,
	wsp_nonce TEXT NOT NULL,
	wsp_digest TEXT NOT NULL,
	wsp_until INTEGER NOT NULL,
	wsp_payload TEXT NOT NULL,
	PRIMARY KEY (wsp_id)
);
