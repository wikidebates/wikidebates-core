CREATE TABLE /*_*/wk_page_metadata (
	wpm_page INTEGER NOT NULL,
	wpm_revision INTEGER NOT NULL,
	wpm_version INTEGER NOT NULL,
	wpm_field INTEGER NOT NULL,
	wpm_hash TEXT NOT NULL,
	wpm_value TEXT NOT NULL,
	wpm_fold TEXT NOT NULL,
	PRIMARY KEY (wpm_page, wpm_field, wpm_hash)
);
CREATE INDEX /*i*/wpm_exact ON /*_*/wk_page_metadata (wpm_version, wpm_field, wpm_hash, wpm_page);
CREATE INDEX /*i*/wpm_prefix ON /*_*/wk_page_metadata (wpm_version, wpm_field, wpm_fold COLLATE NOCASE, wpm_page);
