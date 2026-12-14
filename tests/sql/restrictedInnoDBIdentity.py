#!/usr/bin/env python3
"""Disposable-only experiment for #403; not a deployment or grant script."""
import re
import subprocess
import time

IMAGE = "mariadb:11.8"
TABLES = tuple("wd_fixture_table_%d" % i for i in range(6))
WIKIS = ("fr", "en")


def run(args, *, check=True, timeout=30):
	return subprocess.run(args, text=True, capture_output=True, check=check, timeout=timeout)


def require(condition, label):
	if not condition:
		raise RuntimeError(label)
	print("PASS " + label, flush=True)


def main():
	container = run([
		"docker", "run", "--detach", "--rm", "--network", "none",
		"-e", "MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1", IMAGE,
		"--skip-networking",
	], timeout=180).stdout.strip()
	if not re.fullmatch(r"[a-f0-9]{64}", container):
		raise RuntimeError("Unexpected disposable container ID")

	def query(sql, user="root", *, check=True):
		return run([
			"docker", "exec", container, "mariadb", "--protocol=socket",
			"--batch", "--skip-column-names", "--user=" + user,
			"--execute=" + sql,
		], check=check)

	def scalar(sql, user="root"):
		return query(sql, user).stdout.strip()

	def deny(sql, user, label, codes=None):
		result = query(sql, user, check=False)
		require(result.returncode != 0 and (
			codes is None or any(("ERROR %d " % code) in result.stderr for code in codes)
		), label)

	try:
		for _ in range(120):
			log = run(["docker", "logs", container], check=False)
			if ("MariaDB init process done" in log.stdout + log.stderr and
				query("SELECT 1", check=False).returncode == 0):
				break
			time.sleep(1)
		else:
			raise RuntimeError("Disposable MariaDB did not start")

		print("MariaDB " + scalar("SELECT VERSION()"), flush=True)
		query("CREATE DATABASE wd_fixture_guard; CREATE DATABASE wd_fixture_other;"
			"CREATE TABLE wd_fixture_other.unrelated (id INT PRIMARY KEY) ENGINE=InnoDB;"
			"CREATE USER 'wd_fixture_definer'@'localhost' ACCOUNT LOCK;"
			"GRANT PROCESS ON *.* TO 'wd_fixture_definer'@'localhost';")
		deny("SELECT 1", "wd_fixture_definer", "locked definer cannot log in")

		for lang in WIKIS:
			db = "wd_fixture_" + lang
			user = "wd_fixture_app_" + lang
			view = "wd_fixture_guard.identity_" + lang
			query("CREATE DATABASE " + db + ";"
				"CREATE USER '" + user + "'@'localhost';"
				"GRANT ALL PRIVILEGES ON " + db + ".* TO '" + user + "'@'localhost';")
			for table in TABLES:
				query("CREATE TABLE " + db + "." + table +
					" (id INT PRIMARY KEY) ENGINE=InnoDB;"
					"INSERT INTO " + db + "." + table + " VALUES (1)")
			names = ",".join("'" + db + "/" + table + "'" for table in TABLES)
			deny("SELECT COUNT(*) FROM information_schema.INNODB_SYS_TABLES WHERE NAME IN (" +
				names + ")", user, lang + " direct dictionary denied", (1227,))
			query("CREATE ALGORITHM=TEMPTABLE DEFINER='wd_fixture_definer'@'localhost'"
				" SQL SECURITY DEFINER VIEW " + view +
				" AS SELECT NAME,TABLE_ID,SPACE FROM information_schema.INNODB_SYS_TABLES"
				" WHERE NAME IN (" + names + ");"
				"GRANT SELECT, SHOW VIEW ON " + view + " TO '" + user + "'@'localhost';")
			expected = scalar("SELECT NAME,TABLE_ID,SPACE FROM information_schema.INNODB_SYS_TABLES"
				" WHERE NAME IN (" + names + ") ORDER BY NAME")
			actual = scalar("SELECT NAME,TABLE_ID,SPACE FROM " + view + " ORDER BY NAME", user)
			require(actual == expected and len(actual.splitlines()) == len(TABLES),
				lang + " exact bounded live identities")
			require(scalar("SELECT COUNT(*) FROM " + view +
				" WHERE NAME NOT IN (" + names + ")", user) == "0",
				lang + " no unrelated identities")
			require(scalar("SELECT SECURITY_TYPE,IS_UPDATABLE FROM information_schema.VIEWS"
				" WHERE TABLE_SCHEMA='wd_fixture_guard' AND TABLE_NAME='identity_" +
				lang + "'", user) == "DEFINER\tNO", lang + " non-updatable definer metadata visible")
			deny("DROP VIEW " + view, user, lang + " app cannot replace admin view")
			deny("DELETE FROM " + view, user, lang + " app cannot mutate admin view")

			table = db + "." + TABLES[0]
			name = db + "/" + TABLES[0]
			witness = scalar("SELECT TABLE_ID,SPACE FROM " + view + " WHERE NAME='" + name + "'", user)
			parts = witness.split("\t")
			require(len(parts) == 2 and all(p.isascii() and p.isdigit() for p in parts),
				lang + " numeric witness")
			predicate = ("SELECT COUNT(*) FROM " + table +
				" WHERE id=1 AND EXISTS (SELECT 1 FROM " + view +
				" WHERE NAME='" + name + "' AND TABLE_ID=" + parts[0] +
				" AND SPACE=" + parts[1] + ")")
			require(scalar(predicate, user) == "1", lang + " same-statement witness initially matches")
			query("TRUNCATE TABLE " + table + "; INSERT INTO " + table + " VALUES (1)")
			require(scalar("SELECT COUNT(*) FROM " + table, user) == "1" and
				scalar(predicate, user) == "0", lang + " equal-count TRUNCATE revokes witness")
			require(scalar("SELECT TABLE_ID,SPACE FROM " + view + " WHERE NAME='" + name + "'", user)
				!= witness, lang + " live identity changed")

		for lang in WIKIS:
			other = "en" if lang == "fr" else "fr"
			user = "wd_fixture_app_" + lang
			view = "wd_fixture_guard.identity_" + lang
			deny("SELECT * FROM wd_fixture_guard.identity_" + other, user,
				lang + " other wiki view inaccessible")
			deny("SELECT * FROM information_schema.INNODB_SYS_TABLES", user,
				lang + " direct dictionary still denied", (1227,))
			query("REVOKE SELECT ON " + view + " FROM '" + user + "'@'localhost'")
			deny("SELECT * FROM " + view, user, lang + " explicit grant revocation closes view")

		print("WD_RESTRICTED_INNODB_IDENTITIES=PASS", flush=True)
	finally:
		run(["docker", "rm", "--force", container], check=False)


if __name__ == "__main__":
	main()
