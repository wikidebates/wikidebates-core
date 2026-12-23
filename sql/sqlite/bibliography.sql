CREATE TABLE /*_*/wk_bibliographic_reference (
	wbr_page INTEGER NOT NULL,
	wbr_revision INTEGER NOT NULL,
	wbr_hash TEXT NOT NULL,
	wbr_fields TEXT NOT NULL,
	wbr_search TEXT NOT NULL,
	PRIMARY KEY (wbr_page, wbr_hash)
);
