CREATE TABLE /*_*/wk_bibliographic_reference (
	wbr_page INT UNSIGNED NOT NULL,
	wbr_revision INT UNSIGNED NOT NULL,
	wbr_hash BINARY(64) NOT NULL,
	wbr_fields MEDIUMBLOB NOT NULL,
	wbr_search BLOB NOT NULL,
	PRIMARY KEY (wbr_page, wbr_hash)
) /*$wgDBTableOptions*/;
