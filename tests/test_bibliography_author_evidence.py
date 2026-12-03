"""Network-free tests of the public bibliography metadata collector."""
import importlib.util
from pathlib import Path
import socket
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location(
	"collector", Path(__file__).resolve().parents[1] / "maintenance" / "CollectBibliographyAuthorEvidence.py"
)
collector = importlib.util.module_from_spec(spec)
spec.loader.exec_module(collector)


class EvidenceTests(unittest.TestCase):
	def test_jsonld_and_highwire(self):
		html = """<html><head>
		<script type="application/ld+json">{"@graph":[
			{"@type":"WebSite","author":{"name":"Site Owner"}},
			{"@type":"NewsArticle","headline":"Exact title",
			 "author":[{"@type":"Person","name":"Ada Test"},{"@type":"Organization","name":"News Agency"}],
			 "datePublished":"2023-08-10T12:00:00Z",
			 "isPartOf":{"@type":"Periodical","name":"Journal"},
			 "relatedLink":{"@type":"Article","headline":"Unrelated","author":"Wrong"}}
		]}</script>
		<meta name="citation_title" content="Exact title">
		<meta name="citation_author" content="Ada Test">
		<meta name="citation_author" content="News Agency">
		<meta name="citation_journal_title" content="Journal">
		<meta name="citation_date" content="2023-08-10">
		</head></html>"""
		rows = collector.metadata(html)
		self.assertEqual(["jsonld", "highwire"], [row["method"] for row in rows])
		for row in rows:
			self.assertEqual("Ada Test, News Agency", row["authors"])
			self.assertEqual("Journal", row["publication"])
			self.assertEqual("2023-08-10", row["date"])

	def test_incomplete_authors_and_publisher_not_author(self):
		html = """<head><script type="application/ld+json">[
			{"@type":"Article","headline":"A","author":[{"name":"Ada"},{"@id":"#missing"}]},
			{"@type":"Article","headline":"B","publisher":{"name":"Publisher"}},
			{"@type":"Article","headline":"C","author":"https://example.test/author"}
		]</script></head>"""
		self.assertEqual([], collector.metadata(html))

	def test_local_author_graph_reference(self):
		html = """<head><script type="application/ld+json">{"@graph":[
			{"@type":"Person","@id":"#person","name":"Ada Test"},
			{"@type":"NewsArticle","headline":"Title","author":{"@id":"#person"}}
		]}</script></head>"""
		self.assertEqual("Ada Test", collector.metadata(html)[0]["authors"])
		conflict = html.replace('{"@type":"NewsArticle"', '{"@type":"Person","@id":"#person","name":"Wrong"}, {"@type":"NewsArticle"')
		self.assertEqual([], collector.metadata(conflict))

	def test_generic_byline_is_review_only(self):
		html = """<head><meta property="og:type" content="article">
		<meta property="og:title" content="Title">
		<meta name="author" content="Ada Test"></head>"""
		self.assertEqual("og_byline", collector.metadata(html)[0]["method"])
		self.assertEqual([], collector.metadata(html.replace('content="article"', 'content="website"')))
		self.assertEqual([], collector.metadata(html.replace("<head>", "<body>").replace("</head>", "</body>")))

	def test_bad_urls_and_public_resolution(self):
		for url in (
			"file:///tmp/secret", "http://user:pass@example.com/",
			"http://example.com:8080/", "http://example.com/#fragment",
			"http://example.com/\nheader", "http://example.com/a b",
		):
			with self.assertRaises(collector.Unavailable):
				collector.parse_public_url(url)
		for ip in ("127.0.0.1", "10.0.0.1", "169.254.169.254", "::1", "::ffff:127.0.0.1", "224.0.0.1",
			"fec0::1", "64:ff9b::a00:1", "2002:a00:1::"):
			with patch.object(socket, "getaddrinfo", return_value=[
				(socket.AF_INET, socket.SOCK_STREAM, 0, "", ("8.8.8.8", 443)),
				(socket.AF_INET, socket.SOCK_STREAM, 0, "", (ip, 443))
			]):
				with self.assertRaises(collector.Unavailable):
					collector.public_addresses("example.test", 443)
		with patch.object(socket, "getaddrinfo", return_value=[
			(socket.AF_INET, socket.SOCK_STREAM, 0, "", ("8.8.8.8", 443))
		]):
			self.assertEqual(["8.8.8.8"], collector.public_addresses("example.test", 443))

	def test_redirect_and_robots(self):
		fetcher = collector.PublicFetcher()
		with patch.object(fetcher, "request", return_value=(403, None, b"", "")):
			with self.assertRaisesRegex(collector.Unavailable, "robots_not_permitted"):
				fetcher.fetch("https://example.test/a")
		with patch.object(fetcher, "robots_allows", return_value=True), patch.object(
			fetcher, "request", return_value=(302, "http://example.test/other", b"", "")
		):
			with self.assertRaisesRegex(collector.Unavailable, "insecure_redirect"):
				fetcher.fetch("https://example.test/a")
		with patch.object(fetcher, "robots_allows", return_value=True), patch.object(
			fetcher, "request", return_value=(302, "file:///tmp/secret", b"", "")
		):
			with self.assertRaises(collector.Unavailable):
				fetcher.fetch("https://example.test/a")

	def test_resume_caches_parsed_metadata_only(self):
		html = '<head><meta name="citation_title" content="Title"><meta name="citation_author" content="Ada"></head>SECRET'
		fetcher = collector.PublicFetcher()
		with tempfile.TemporaryDirectory() as work:
			url = "https://example.test/doc"
			with patch.object(fetcher, "fetch", return_value=(url, html)) as fetch:
				one = collector.collect_one(url, fetcher, Path(work))
				two = collector.collect_one(url, fetcher, Path(work))
				self.assertEqual(one, two)
				self.assertEqual(1, fetch.call_count)
			self.assertNotIn("SECRET", next(Path(work).glob("*.json")).read_text())

	def test_http_transport_with_complete_response(self):
		# Use a socket pair; never open a network connection in CI.
		client, server = socket.socketpair()
		server.sendall(b"HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Type: text/html\r\nContent-Length: 3\r\n\r\nabc")
		try:
			parsed, host, port = collector.parse_public_url("http://example.test/a")
			with patch.object(collector, "public_addresses", return_value=["8.8.8.8"]), patch.object(
				socket, "create_connection", return_value=client
			):
				status, _, body, kind = collector.PublicFetcher._request(
					"http://example.test/a", parsed, host, port, 100, "text/html"
				)
			self.assertEqual((200, b"abc", "text/html"), (status, body, kind))
			self.assertIn(b"GET /a HTTP/1.1", server.recv(4096))
		finally:
			client.close()
			server.close()

	def test_charset(self):
		self.assertEqual("é", collector.decode_html(b"\xe9", "text/html; charset=iso-8859-1"))
		with self.assertRaises(collector.Unavailable):
			collector.decode_html(b"text", "text/html; charset=utf-16")


if __name__ == "__main__":
	unittest.main()
