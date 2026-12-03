#!/usr/bin/env python3
"""Collect public structured bylines, offline from MediaWiki (no writes).

Only literal URLs from a reviewed author audit are requested. The collector
returns evidence, not an edit plan. No cookies, credentials, proxy, JavaScript,
paywall circumvention, private address or arbitrary network port is allowed.
"""
import argparse
import concurrent.futures
import fcntl
import hashlib
import http.client
import ipaddress
import json
import os
from pathlib import Path
import re
import socket
import ssl
import threading
import time
from html.parser import HTMLParser
from urllib.parse import quote, urljoin, urlsplit
from urllib.robotparser import RobotFileParser

AGENT = "WikidebatesBibliographyAudit/1.0"
MAX_HTML = 2 * 1024 * 1024
MAX_ROBOTS = 128 * 1024
MAX_CANDIDATES = 64
MAX_REDIRECTS = 4
TIMEOUT = 8.0
TLS = ssl.create_default_context()
DOCUMENT_TYPES = {
	"Article", "NewsArticle", "AnalysisNewsArticle", "OpinionNewsArticle",
	"ReportageNewsArticle", "ScholarlyArticle", "MedicalScholarlyArticle",
	"TechArticle", "BlogPosting", "Report", "Book", "Chapter",
	"ReviewNewsArticle", "BackgroundNewsArticle", "AdvertiserContentArticle",
}


class Unavailable(Exception):
	"""A bounded, non-retryable retrieval or metadata refusal."""


def parse_public_url(url):
	if not isinstance(url, str) or not url or len(url) > 4096 or any(
		ord(c) < 33 or ord(c) == 127 for c in url
	):
		raise Unavailable("invalid_url")
	try:
		parsed = urlsplit(url)
		if parsed.scheme not in ("http", "https") or not parsed.hostname or parsed.fragment:
			raise Unavailable("invalid_url")
		if parsed.username is not None or parsed.password is not None:
			raise Unavailable("credentials_in_url")
		port = 443 if parsed.scheme == "https" else 80
		if parsed.port not in (None, port):
			raise Unavailable("nonstandard_port")
		host = parsed.hostname.encode("idna").decode("ascii").lower().rstrip(".")
		if not host or "%" in host:
			raise Unavailable("invalid_host")
	except (ValueError, UnicodeError) as error:
		raise Unavailable("invalid_url") from error
	return parsed, host, port


def public_addresses(host, port):
	# Pin the socket to the address we validated, rather than asking the
	# HTTP client to resolve the name again (DNS rebinding protection).
	try:
		addresses = {
			entry[4][0] for entry in socket.getaddrinfo(
				host, port, type=socket.SOCK_STREAM
			)
		}
	except OSError as error:
		raise Unavailable("dns_unavailable") from error
	if not addresses:
		raise Unavailable("dns_unavailable")
	for address in addresses:
		ip = ipaddress.ip_address(address)
		mapped = ip.ipv4_mapped if ip.version == 6 else None
		if mapped is not None:
			ip = mapped
		if not ip.is_global or ip.is_multicast or ip.is_reserved or ip.is_unspecified:
			raise Unavailable("nonpublic_address")
		if ip.version == 6 and (
			ip.is_site_local or ip.sixtofour is not None or ip.teredo is not None
			or ip not in ipaddress.ip_network("2000::/3")
		):
			raise Unavailable("nonpublic_address")
	return sorted(addresses, key=lambda a: (":" in a, a))


class PublicFetcher:
	def __init__(self):
		self.guard = threading.Lock()
		self.locks = {}
		self.last = {}
		self.blocked = set()
		self.robots = {}

	def lock_for(self, host):
		with self.guard:
			return self.locks.setdefault(host, threading.Lock())

	def request(self, url, *, limit, accept):
		parsed, host, port = parse_public_url(url)
		with self.lock_for(host):
			if host in self.blocked:
				raise Unavailable("host_rate_limited")
			wait = self.last.get(host, 0) + 1.0 - time.monotonic()
			if wait > 0:
				time.sleep(wait)
			try:
				result = self._request(url, parsed, host, port, limit, accept)
				if result[0] == 429:
					self.blocked.add(host)
				return result
			finally:
				self.last[host] = time.monotonic()

	@staticmethod
	def _request(url, parsed, host, port, limit, accept):
		deadline = time.monotonic() + TIMEOUT
		addresses = public_addresses(host, port)

		def remaining():
			value = deadline - time.monotonic()
			if value <= 0:
				raise Unavailable("timeout")
			return value

		sock = None
		# DNS has already been checked. Prefer IPv4 where available and
		# try at most two validated addresses on a connection failure.
		for address in addresses[:2]:
			try:
				sock = socket.create_connection((address, port), timeout=remaining())
				break
			except OSError:
				continue
		if sock is None:
			raise Unavailable("connection_unavailable")
		conn = http.client.HTTPConnection(host, port, timeout=remaining())
		try:
			sock.settimeout(remaining())
			if parsed.scheme == "https":
				sock = TLS.wrap_socket(sock, server_hostname=host)
			conn.sock = sock
			path = quote(parsed.path or "/", safe="/%:@!$&'()*+,;=-._~")
			if parsed.query:
				path += "?" + quote(parsed.query, safe="/%?:@!$&'()*+,;=-._~")
			sock.settimeout(remaining())
			conn.request("GET", path, headers={
				"User-Agent": AGENT, "Accept": accept,
				"Accept-Encoding": "identity", "Connection": "close",
			})
			response = conn.getresponse()
			status = response.status
			if status in (301, 302, 303, 307, 308):
				return status, response.getheader("Location"), b"", ""
			if status != 200:
				return status, None, b"", ""
			content_type = response.getheader("Content-Type", "").lower()
			encoding = response.getheader("Content-Encoding", "identity").lower()
			if encoding not in ("", "identity"):
				raise Unavailable("unsupported_encoding")
			if not any(content_type.startswith(kind) for kind in accept.split(", ")):
				raise Unavailable("unsupported_content_type")
			length = response.getheader("Content-Length")
			if length is not None:
				try:
					if int(length) > limit or int(length) < 0:
						raise Unavailable("response_too_large")
				except ValueError as error:
					raise Unavailable("invalid_content_length") from error
			chunks = []
			size = 0
			while not response.isclosed():
				sock.settimeout(remaining())
				chunk = response.read1(min(65536, limit + 1 - size))
				if not chunk:
					break
				chunks.append(chunk)
				size += len(chunk)
				if size > limit:
					raise Unavailable("response_too_large")
			return status, None, b"".join(chunks), content_type
		except (OSError, http.client.HTTPException, ssl.SSLError) as error:
			raise Unavailable("http_unavailable") from error
		finally:
			conn.close()
			if sock is not None:
				sock.close()

	def robots_allows(self, url):
		parsed, host, port = parse_public_url(url)
		origin = (parsed.scheme, host, port)
		# Separate lock for policy initialization; HTTP uses the host lock.
		with self.lock_for(("robots", origin)):
			if origin not in self.robots:
				host_header = f"[{host}]" if ":" in host else host
				robot_url = f"{parsed.scheme}://{host_header}/robots.txt"
				try:
					for _ in range(MAX_REDIRECTS + 1):
						status, location, content, _ = self.request(
							robot_url, limit=MAX_ROBOTS, accept="text/plain, text/html"
						)
						if status not in (301, 302, 303, 307, 308):
							break
						if not location:
							raise Unavailable("invalid_robots_redirect")
						target = urljoin(robot_url, location)
						next_parsed, _, _ = parse_public_url(target)
						if urlsplit(robot_url).scheme == "https" and next_parsed.scheme != "https":
							raise Unavailable("insecure_robots_redirect")
						robot_url = target
					if status == 404 or status == 410:
						self.robots[origin] = True
					elif status == 200:
						body = content.decode("utf-8-sig", "replace")
						if body.lstrip().startswith("<"):
							raise Unavailable("invalid_robots_response")
						policy = RobotFileParser()
						policy.parse(body.splitlines())
						self.robots[origin] = policy
					else:
						# An unresolved redirect, unavailable or forbidden
						# policy is not permission to crawl. Fail closed.
						self.robots[origin] = False
				except Unavailable:
					self.robots[origin] = False
			policy = self.robots[origin]
			if isinstance(policy, bool):
				return policy
			delay = policy.crawl_delay(AGENT)
			rate = policy.request_rate(AGENT)
			# Do not violate a stricter publisher rate instruction.
			if (delay is not None and delay > 1) or (
				rate is not None and rate.seconds > rate.requests
			):
				return False
			return policy.can_fetch(AGENT, url)

	def fetch(self, url):
		seen = set()
		for _ in range(MAX_REDIRECTS + 1):
			if url in seen:
				raise Unavailable("redirect_loop")
			seen.add(url)
			parsed, _, _ = parse_public_url(url)
			if not self.robots_allows(url):
				raise Unavailable("robots_not_permitted")
			status, location, content, content_type = self.request(
				url, limit=MAX_HTML, accept="text/html, application/xhtml+xml"
			)
			if status in (301, 302, 303, 307, 308):
				if not location:
					raise Unavailable("invalid_redirect")
				target = urljoin(url, location)
				next_parsed, _, _ = parse_public_url(target)
				if parsed.scheme == "https" and next_parsed.scheme != "https":
					raise Unavailable("insecure_redirect")
				url = target
				continue
			if status != 200:
				raise Unavailable(f"http_{status}")
			return url, decode_html(content, content_type)
		raise Unavailable("too_many_redirects")


def decode_html(content, content_type):
	# Respect explicit encodings; do not invoke arbitrary Python codecs.
	match = re.search(r"charset\s*=\s*['\"]?([a-z0-9._-]+)", content_type, re.I)
	if not match:
		match = re.search(
			r"charset\s*=\s*['\"]?\s*([a-z0-9._-]+)",
			content[:8192].decode("ascii", "ignore"), re.I
		)
	enc = match.group(1).lower() if match else "utf-8"
	if enc in ("iso-8859-1", "latin1", "latin-1", "windows-1252", "cp1252"):
		return content.decode("cp1252", "strict")
	if enc in ("utf-8", "utf8", "us-ascii", "ascii"):
		return content.decode("utf-8-sig", "strict")
	raise Unavailable("unsupported_charset")


def clean_string(value, maximum=1000):
	if not isinstance(value, str):
		return ""
	value = " ".join(value.split())
	if not value or len(value) > maximum or "\ufffd" in value or any(
		c in value for c in "{}<>|[]"
	) or "''" in value or "~~~" in value:
		return ""
	return value


def schema_type(node):
	values = node.get("@type", [])
	if isinstance(values, str):
		values = [values]
	if not isinstance(values, list):
		return set()
	return {
		value.rsplit("/", 1)[-1].rsplit(":", 1)[-1]
		for value in values if isinstance(value, str)
	}


def name_of(value, ids=None):
	if isinstance(value, str):
		return clean_string(value)
	if not isinstance(value, dict):
		return ""
	if ids is not None and not value.get("name") and isinstance(value.get("@id"), str):
		resolved = ids.get(value["@id"])
		if resolved is not None:
			value = resolved
	types = schema_type(value)
	if types and not types.intersection({"Person", "Organization", "Corporation",
		"NewsMediaOrganization", "EducationalOrganization", "GovernmentOrganization"}):
		return ""
	return clean_string(value.get("name")) or clean_string(
		" ".join(part for part in (
			clean_string(value.get("givenName")), clean_string(value.get("familyName"))
		) if part)
	)


def author_value(value, ids=None):
	if not isinstance(value, list):
		value = [value]
	if not value or len(value) > 128:
		return ""
	names = []
	for item in value:
		name = name_of(item, ids)
		if not name or re.search(r"(?:[a-z][a-z0-9+.-]*://|www\.|mailto:|//)", name, re.I):
			# Never silently truncate a partially parsed author list.
			return ""
		if name not in names:
			names.append(name)
	return clean_string(", ".join(names))


def publication_of(node):
	# isPartOf may identify the actual periodical, not the publisher.
	# Follow only its bounded containment chain, not related article nodes.
	value = node.get("isPartOf")
	for _ in range(4):
		if not isinstance(value, dict):
			break
		types = schema_type(value)
		if types.intersection({"Periodical", "Book", "CreativeWorkSeries"}):
			return clean_string(value.get("name"))
		value = value.get("isPartOf")
	return ""


def iso_date(value):
	value = clean_string(value, 80)
	if re.match(r"^\d{4}-\d{2}-\d{2}(?:$|T|\s)", value):
		return value[:10]
	if re.fullmatch(r"[1-9]\d{3}", value):
		return value
	# Preserve other literal dates for human review and PHP's FR/EN parser.
	return value


class MetadataParser(HTMLParser):
	def __init__(self):
		super().__init__(convert_charrefs=True)
		self.meta = {}
		self.jsonld = []
		self.script = None
		self.script_size = 0
		self.in_head = False

	def handle_starttag(self, tag, attrs):
		attrs = dict(attrs)
		if tag == "head":
			self.in_head = True
		if tag == "meta" and self.in_head:
			key = (attrs.get("name") or attrs.get("property") or "").lower()
			value = clean_string(attrs.get("content"))
			if key and value:
				values = self.meta.setdefault(key, [])
				if value not in values and len(values) < 128:
					values.append(value)
		if tag == "script" and (attrs.get("type") or "").strip().lower() == "application/ld+json":
			self.script = []
			self.script_size = 0

	def handle_data(self, data):
		if self.script is not None:
			self.script_size += len(data)
			if self.script_size <= 512 * 1024:
				self.script.append(data)

	def handle_endtag(self, tag):
		if tag == "head":
			self.in_head = False
		if tag == "script" and self.script is not None:
			if self.script_size <= 512 * 1024 and len(self.jsonld) < 64:
				try:
					self.jsonld.append(json.loads("".join(self.script)))
				except (ValueError, RecursionError):
					pass
			self.script = None


def document_nodes(root, depth=0):
	if depth > 4:
		return
	if isinstance(root, list):
		for child in root[:128]:
			yield from document_nodes(child, depth + 1)
	elif isinstance(root, dict):
		if schema_type(root) & DOCUMENT_TYPES:
			yield root
		# Only top-level graph members and explicit main entities, not
		# arbitrary nested recommendations, reviewers or related content.
		for key in ("@graph", "mainEntity"):
			if key in root:
				yield from document_nodes(root[key], depth + 1)


def metadata(html):
	parser = MetadataParser()
	parser.feed(html)
	parser.close()
	candidates = []

	def append(method, title, authors, publication="", date="", publisher="", kind=""):
		title = clean_string(title)
		if title and authors:
			row = {
				"method": method, "title": title, "authors": authors,
				"publication": publication, "date": date, "publisher": publisher,
				"document_kind": kind,
			}
			if row not in candidates:
				candidates.append(row)

	# Resolve explicit local graph references only; never fetch @id or
	# infer an author from the graph's unrelated site/owner nodes.
	ids = {}
	conflicting = set()
	for root in parser.jsonld:
		nodes = root if isinstance(root, list) else (
			root.get("@graph", [root]) if isinstance(root, dict) else []
		)
		if not isinstance(nodes, list):
			continue
		for node in nodes[:128]:
			if not isinstance(node, dict) or not isinstance(node.get("@id"), str) or not name_of(node):
				continue
			key = node["@id"]
			if key in ids and name_of(ids[key]) != name_of(node):
				conflicting.add(key)
			ids[key] = node
	for key in conflicting:
		ids.pop(key, None)
	for root in parser.jsonld:
		for node in document_nodes(root):
			append(
				"jsonld", node.get("headline") or node.get("name"),
				author_value(node.get("author"), ids), publication_of(node),
				iso_date(node.get("datePublished")), name_of(node.get("publisher"), ids),
				",".join(sorted(schema_type(node) & DOCUMENT_TYPES))
			)

	def one(*keys):
		for key in keys:
			values = parser.meta.get(key, [])
			if len(values) == 1:
				return values[0]
			if len(values) > 1:
				return ""
		return ""

	append(
		"highwire", one("citation_title"),
		author_value(parser.meta.get("citation_author", [])),
		one("citation_journal_title", "citation_book_title"),
		iso_date(one("citation_publication_date", "citation_date")),
		one("citation_publisher"), "citation"
	)
	# Generic meta author plus OpenGraph article title is a useful review
	# lead, never sufficient on its own for automatic bulk proposals.
	if one("og:type").lower() == "article":
		append(
			"og_byline", one("og:title"),
			author_value(parser.meta.get("author", [])), "",
			iso_date(one("article:published_time")), "", "article"
		)
	if len(candidates) > MAX_CANDIDATES:
		raise Unavailable("too_many_metadata_candidates")
	return candidates


def collect_one(url, fetcher, cache_dir):
	key = hashlib.sha256(url.encode("utf-8")).hexdigest()
	cache = cache_dir / (key + ".json")
	if cache.is_file():
		try:
			data = json.loads(cache.read_text(encoding="utf-8"))
			if (data.get("requested_url") == url and data.get("version") == 1
				and isinstance(data.get("status"), str) and "final_url" in data
				and isinstance(data.get("candidates"), list)
				and len(data["candidates"]) <= MAX_CANDIDATES):
				return data
		except (OSError, ValueError):
			raise Unavailable("invalid_cache")
		raise Unavailable("invalid_cache")
	result = {"version": 1, "requested_url": url, "final_url": None, "candidates": []}
	try:
		final_url, html = fetcher.fetch(url)
		result["final_url"] = final_url
		result["candidates"] = metadata(html)
		result["status"] = "metadata" if result["candidates"] else "no_structured_byline"
	except Unavailable as error:
		result["status"] = str(error)
	except (UnicodeError, RecursionError, ValueError, OSError):
		result["status"] = "unreadable_metadata"
	# Cache parsed evidence only, not the publication's HTML. Keep failures
	# too, to resume the same batch without hammering blocked sites.
	temporary = cache.with_suffix(".tmp")
	# A previous interrupted run may have left an incomplete temp file.
	# It is never treated as evidence. Use an exclusive per-attempt name.
	temporary = temporary.with_name(temporary.name + "." + str(os.getpid()))
	with temporary.open("x", encoding="utf-8") as handle:
		json.dump(result, handle, ensure_ascii=False, allow_nan=False)
		handle.write("\n")
		handle.flush()
		os.fsync(handle.fileno())
	os.replace(temporary, cache)
	return result


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("audit", type=Path)
	parser.add_argument("output", type=Path)
	parser.add_argument("--fetch-public-metadata", action="store_true", required=True)
	parser.add_argument("--workers", type=int, default=4, choices=range(1, 9))
	parser.add_argument("--limit", type=int, default=0, help="Optional test limit on distinct URLs")
	args = parser.parse_args()
	if args.limit < 0 or args.output.exists():
		parser.error("Use a nonnegative limit and a new output file.")
	os.umask(0o077)
	with args.audit.open(encoding="utf-8") as handle:
		audit = json.load(handle)
	if audit.get("version") != 1 or audit.get("type") != "bibliography-author-audit":
		parser.error("Expected a complete bibliography author audit.")
	digests = audit.get("source_sha256", {})
	if set(digests) != {"fr", "en"} or any(
		not isinstance(v, str) or not re.fullmatch("[a-f0-9]{64}", v)
		for v in digests.values()
	):
		parser.error("Missing export digests.")
	by_url = {}
	seen = set()
	for row in audit["findings"]:
		if row.get("proposed_authors") is not None:
			continue
		url = row.get("fields", {}).get("link")
		if not isinstance(url, str) or not url:
			continue
		key = (row["language"], row["hash"])
		if key in seen or key[0] not in digests or not re.fullmatch("[a-f0-9]{64}", key[1]):
			parser.error("Invalid or repeated authorless identity.")
		seen.add(key)
		by_url.setdefault(url, []).append({
			"language": row["language"], "wiki": row["wiki"], "hash": row["hash"],
		})
	urls = list(by_url)
	if args.limit:
		urls = urls[:args.limit]
	cache = args.output.with_name(args.output.name + ".cache")
	cache.mkdir(mode=0o700, exist_ok=True)
	# Prevent duplicate concurrent runs sharing the same resume cache.
	# Keep the descriptor open for the entire collection.
	lock = (cache / ".lock").open("a")
	try:
		fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
	except BlockingIOError:
		parser.error("Another collector is using this cache.")
	if args.output.exists():
		parser.error("Output already exists.")
	fetcher = PublicFetcher()
	results = []
	counts = {}
	with concurrent.futures.ThreadPoolExecutor(max_workers=args.workers) as pool:
		futures = {pool.submit(collect_one, url, fetcher, cache): url for url in urls}
		for done, future in enumerate(concurrent.futures.as_completed(futures), 1):
			url = futures[future]
			try:
				evidence = future.result()
			except (Unavailable, OSError):
				evidence = {
					"requested_url": url, "final_url": None,
					"status": "cache_error", "candidates": [],
				}
			status = evidence["status"]
			counts[status] = counts.get(status, 0) + 1
			for source in by_url[url]:
				results.append(source | {
					"requested_url": url, "final_url": evidence["final_url"],
					"status": status, "candidates": evidence["candidates"],
				})
			if done % 25 == 0 or done == len(urls):
				print(f"{done}/{len(urls)} URLs: {json.dumps(counts, sort_keys=True)}", flush=True)
	results.sort(key=lambda row: (row["language"], row["hash"]))
	with args.output.open("x", encoding="utf-8") as handle:
		json.dump({
			"version": 1, "type": "bibliography-author-evidence",
			"source_sha256": digests, "sample": bool(args.limit),
			"distinct_urls": len(urls), "url_statuses": counts, "results": results,
		}, handle, ensure_ascii=False, indent=2, allow_nan=False)
		handle.write("\n")
	print(f"{len(results)} reference evidence records; no wiki edits.", flush=True)
	lock.close()


if __name__ == "__main__":
	main()
