CREATE TABLE /*_*/wk_page_metadata (
	wpm_page INT UNSIGNED NOT NULL,
	wpm_revision INT UNSIGNED NOT NULL,
	wpm_version SMALLINT UNSIGNED NOT NULL,
	wpm_field TINYINT UNSIGNED NOT NULL,
	wpm_hash BINARY(64) NOT NULL,
	wpm_value VARBINARY(4096) NOT NULL,
	wpm_fold VARBINARY(12000) NOT NULL,
	PRIMARY KEY (wpm_page, wpm_field, wpm_hash),
	KEY /*i*/wpm_exact (wpm_version, wpm_field, wpm_hash, wpm_page),
	KEY /*i*/wpm_prefix (wpm_version, wpm_field, wpm_fold(191), wpm_page)
) /*$wgDBTableOptions*/;
