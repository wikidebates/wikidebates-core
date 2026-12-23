#!/usr/bin/env python3
"""Compare exact PHP releases on the real CLI and FPM SAPIs.

Uses no production settings, real wiki data or services. PHP containers have
no network, and the repository is mounted read-only with no checkout token.
This covers the compatibility derivation, not cross-release graph maintenance.
"""
import argparse
import json
from pathlib import Path
import re
import socket
import struct
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
PROBE = "/repo/tests/argumentGraphPhpPatchProbe.php"
FLOOR = (8, 4, 29)
SHA = re.compile(r"[0-9a-f]{64}\Z")


def require(ok, message):
	if not ok:
		raise RuntimeError(message)


def release(value):
	require(re.fullmatch(r"8\.4\.(?:0|[1-9][0-9]*)", value), "Expected an exact stable PHP 8.4 release")
	return tuple(int(x) for x in value.split("."))


def docker(*args, timeout=120):
	return subprocess.check_output(["docker", *args], text=True, timeout=timeout).strip()


def image(version):
	# Both registries publish the Docker official PHP image. Verify the
	# interpreter's exact version inside it; never use a floating 8.4 tag.
	for registry in ("public.ecr.aws/docker/library/php", "docker.io/library/php"):
		tag = registry + ":" + version + "-fpm"
		try:
			docker("pull", tag, timeout=180)
			return docker("image", "inspect", "--format", "{{.Id}}", tag)
		except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
			continue
	raise RuntimeError("Cannot obtain official PHP FPM image for " + version)


def record(kind, data=b""):
	return struct.pack("!BBHHBB", 1, kind, 1, len(data), 0, 0) + data


def param_length(length):
	return bytes([length]) if length < 128 else struct.pack("!I", length | 0x80000000)


def read_exact(connection, count):
	result = bytearray()
	while len(result) < count:
		block = connection.recv(count - len(result))
		require(block, "Truncated FastCGI response")
		result.extend(block)
	return bytes(result)


def fastcgi(path):
	params = bytearray()
	for key, value in {
		"SCRIPT_FILENAME": PROBE, "SCRIPT_NAME": "/argumentGraphPhpPatchProbe.php",
		"REQUEST_METHOD": "GET", "SERVER_PROTOCOL": "HTTP/1.1",
		"DOCUMENT_ROOT": "/repo", "REDIRECT_STATUS": "200",
		"SERVER_NAME": "localhost", "QUERY_STRING": "",
	}.items():
		k, v = key.encode(), value.encode()
		params.extend(param_length(len(k)) + param_length(len(v)) + k + v)
	with socket.socket(socket.AF_UNIX) as connection:
		connection.settimeout(20)
		connection.connect(str(path))
		# FCGI_RESPONDER, flags=0; finish PARAMS and STDIN.
		connection.sendall(record(1, struct.pack("!HB5x", 1, 0)) +
			record(4, bytes(params)) + record(4) + record(5))
		stdout, stderr = bytearray(), bytearray()
		while True:
			version, kind, request_id, length, padding, _ = struct.unpack("!BBHHBB", read_exact(connection, 8))
			require(version == 1 and request_id == 1, "Invalid FastCGI response")
			data = read_exact(connection, length)
			read_exact(connection, padding)
			if kind == 6:
				stdout.extend(data)
			elif kind == 7:
				stderr.extend(data)
			elif kind == 3:
				require(len(data) == 8 and struct.unpack("!IB3x", data) == (0, 0),
					"FPM request failed")
				break
			require(len(stdout) + len(stderr) <= 65536, "Oversized FastCGI response")
	require(not stderr, "FPM emitted an error")
	headers, separator, body = bytes(stdout).partition(b"\r\n\r\n")
	require(separator and (b"Status:" not in headers or b"Status: 200" in headers),
		"FPM returned non-success status")
	return json.loads(body)


def observe(version):
	container_image = image(version)
	common = ["--network", "none", "--mount", "type=bind,source=" + str(ROOT) + ",target=/repo,readonly"]
	cli = json.loads(docker("run", "--rm", *common, container_image, "php", PROBE))
	with tempfile.TemporaryDirectory(prefix="wd-php-patch-") as directory:
		path = Path(directory)
		(path / "fpm.conf").write_text(
			"[global]\ndaemonize = no\nerror_log = /proc/self/fd/2\n"
			"[probe]\nuser = www-data\ngroup = www-data\n"
			"listen = /probe/runtime.sock\nlisten.mode = 0666\n"
			"pm = static\npm.max_children = 1\nclear_env = yes\n")
		container = docker("run", "--rm", "--detach", *common,
			"--mount", "type=bind,source=" + str(path) + ",target=/probe",
			container_image, "php-fpm", "-F", "-y", "/probe/fpm.conf")
		try:
			deadline = time.monotonic() + 30
			while not (path / "runtime.sock").is_socket():
				require(time.monotonic() < deadline, "FPM did not create its private socket")
				time.sleep(.25)
			fpm = fastcgi(path / "runtime.sock")
		finally:
			subprocess.run(["docker", "logs", container], check=False, timeout=15)
			# The rootless host user may not own socket/pid files created
			# by the FPM master, but owns their private parent directory.
			subprocess.run(["docker", "rm", "-f", container], check=False, timeout=15)
	require(cli.pop("sapi") == "cli" and fpm.pop("sapi") == "fpm-fcgi", "Actual PHP SAPIs required")
	require(cli == fpm and cli["php"] == version, "CLI/FPM evidence differs or PHP version is not exact")
	require(set(cli["wikis"]) == {"fr", "en"}, "Missing bilingual evidence")
	for row in cli["wikis"].values():
		require(all(isinstance(row[k], str) and SHA.fullmatch(row[k]) for k in (
			"exact", "compatibility", "no_manifest")), "Missing runtime digest")
	require(cli["wikis"]["fr"]["compatibility"] != cli["wikis"]["en"]["compatibility"],
		"Language must remain bound")
	return cli


def compare(first, second):
	compatible = release(first["php"]) >= FLOOR and release(second["php"]) >= FLOOR
	for lang in ("fr", "en"):
		before, after = first["wikis"][lang], second["wikis"][lang]
		require(before["exact"] != after["exact"], "Exact PHP patch runtime must differ")
		require(before["parts"].keys() == after["parts"].keys() and [
			key for key in before["parts"] if before["parts"][key] != after["parts"][key]
		] == ["versions_sha256"], "Unexpected change in fixture inputs")
		for field in ("compatibility", "no_manifest"):
			require((before[field] == after[field]) == compatible,
				"Unexpected PHP patch compatibility for " + lang + " / " + field)
	return compatible


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("baseline")
	parser.add_argument("candidate")
	args = parser.parse_args()
	require(release(args.baseline) < release(args.candidate), "Use two distinct ascending PHP releases")
	require(release(args.candidate) >= FLOOR, "Candidate must meet the approved security floor")
	first, second = observe(args.baseline), observe(args.candidate)
	print(json.dumps({
		"baseline": first["php"], "candidate": second["php"],
		"actual_sapis": ["cli", "fpm-fcgi"], "languages": ["fr", "en"],
		"fixture_compatibility": compare(first, second),
		"scope": "real PHP binaries, isolated compatibility input; not live MediaWiki maintenance",
	}, sort_keys=True))


if __name__ == "__main__":
	main()
