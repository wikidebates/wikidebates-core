CREATE TABLE /*_*/wk_bibliographic_reference (
	wbr_page INTEGER NOT NULL,
	wbr_revision INTEGER NOT NULL,
	wbr_hash CHAR(64) NOT NULL,
	wbr_fields TEXT NOT NULL,
	wbr_search TEXT NOT NULL,
	PRIMARY KEY (wbr_page, wbr_hash)
);
