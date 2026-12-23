#!/usr/bin/env python3
"""Review and execute a bounded manifest of native redundant-title batches.

No implicit approval, direct wiki writes, repeated edits or cache bypass.
The native PHP writer remains the only writer and owns its durable journal.
Optional single-page cache handoff uses only the existing queue dispatcher.
"""
import argparse
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import runpy
import signal
import stat
import subprocess
import sys
import threading

CONTRACT = "wikidebates-redundant-title-campaign-v1"
REVIEW = "wikidebates-redundant-displayed-titles-v1"
AUTO_POLICY = "redundant-literal-titles-v1"
MAX_BATCHES = 250
MAX_SCANNED = 250
MAX_BYTES = 16 * 1024 * 1024
MAX_CURSOR = 4294967295
QUEUE_MAX_PASSES = 5
QUEUE_RETRY_SECONDS = 30


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def integer(value, low, high):
    return type(value) is int and low <= value <= high


def digest(value):
    return isinstance(value, str) and re.fullmatch(r"[a-f0-9]{64}", value) is not None


def version(value):
    return isinstance(value, dict) and set(value) == {"farm", "core"} and all(
        isinstance(x, str) and re.fullmatch(r"[a-f0-9]{40}", x) for x in value.values()
    )


def validate_review(review, wiki, after, limit):
    require(isinstance(review, dict), "Invalid review")
    require(review.get("contract") == REVIEW and review.get("wiki") == wiki + "wikidebates",
            "Wrong review contract/wiki")
    actor = review.get("actor")
    require(isinstance(actor, dict) and actor.get("name") == "Wikirobot"
            and integer(actor.get("id"), 1, MAX_CURSOR), "Wrong native bot")
    require(review.get("start_after") == after and review.get("limit") == limit,
            "Wrong review cursor/limit")
    require(integer(review.get("scanned"), 0, limit)
            and integer(review.get("eligible"), 0, review["scanned"])
            and integer(review.get("candidate_removals"), 0, MAX_CURSOR)
            and type(review.get("end_reached")) is bool
            and review["end_reached"] == (review["scanned"] < limit)
            and digest(review.get("review_sha256")), "Malformed review counts/digest")
    pages = review.get("pages")
    require(isinstance(pages, list) and len(pages) == review["scanned"], "Incomplete review")
    previous = after
    eligible = removals = 0
    for page in pages:
        require(isinstance(page, dict) and integer(page.get("id"), previous + 1, MAX_CURSOR),
                "Nonmonotonic review pages")
        previous = page["id"]
        count = page.get("count", 0)
        require(integer(count, 0, MAX_CURSOR), "Invalid removal count")
        eligible += count > 0
        removals += count
    require(review.get("next_after") == previous and eligible == review["eligible"]
            and removals == review["candidate_removals"], "Review summary mismatch")
    return previous


def validate_manifest(plan):
    require(isinstance(plan, dict) and set(plan) == {
        "contract", "wiki", "version", "start_after", "limit", "reviews"
    }, "Malformed manifest")
    require(plan["contract"] == CONTRACT and plan["wiki"] in ("fr", "en")
            and version(plan["version"]) and integer(plan["start_after"], 0, MAX_CURSOR)
            and integer(plan["limit"], 1, 25), "Wrong manifest scope")
    reviews = plan["reviews"]
    require(isinstance(reviews, list) and 1 <= len(reviews) <= MAX_BATCHES
            and len(reviews) * plan['limit'] <= MAX_SCANNED, "Wrong batch count/budget")
    after = plan["start_after"]
    for index, review in enumerate(reviews):
        after = validate_review(review, plan["wiki"], after, plan["limit"])
        require(not review["end_reached"] or index == len(reviews) - 1, "Review after scan end")
    return plan


def read_approved(path, approved):
    require(digest(approved), "Exact manifest SHA256 required")
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as f:
        info = os.fstat(f.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_uid == os.geteuid()
                and stat.S_IMODE(info.st_mode) == 0o600 and info.st_nlink == 1
                and 0 < info.st_size <= MAX_BYTES, "Manifest must be a private regular file (0600)")
        raw = f.read(MAX_BYTES + 1)
    require(len(raw) <= MAX_BYTES and hashlib.sha256(raw).hexdigest() == approved,
            "Manifest SHA256 mismatch")
    return validate_manifest(json.loads(raw))


def native_cli(farm, wiki, name, options):
    """Same private reporting configuration as the permanent single-lot launcher."""
    base = (farm / "LocalSettings.php").resolve(strict=True)
    config = farm / "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php"
    require(base.is_file() and config.is_file(), "Missing installed graph settings")
    args = ["php", str(farm / "maintenance/run.php"), "Wikidebates:" + name,
            "--conf=" + str(config), "--wiki=" + wiki,
            "--expected-wiki=" + wiki + "wikidebates", *options]
    return args, {"MW_INSTALL_PATH": str(farm), "WD_GRAPH_BASE_SETTINGS": str(base),
                  "WD_GRAPH_SERVER": ""}


class Native:
    isolate_children = False

    def __init__(self):
        self.core = Path(__file__).resolve().parents[1]
        self.farm = self.core.parents[1]
        require(self.core == self.farm / "extensions/Wikidebates", "Use installed Core checkout")
        self.lock = runpy.run_path(str(self.farm / "maintenance/withFarmDeploymentLock.py"))
        require(pwd.getpwuid(os.geteuid()).pw_name == "webmaster", "Run under webmaster")
        require(not any(k in os.environ for k in ("WD_FARM_DEPLOY_LOCK_FD", "WD_FARM_DEPLOY_LOCK_MODE")),
                "Do not wrap the whole campaign in a deployment lock")
        self.lock["require_private_directory"](self.lock["CACHE"])

    def require_no_deployment(self):
        # Same durable pending journal as the optional Core backfill yield.
        # This is an advisory stop at safe boundaries, never an authorization.
        directory = Path.home() / "files/wikidebates-updates"
        require(directory.is_dir() and not directory.is_symlink()
                and os.access(directory, os.R_OK | os.X_OK)
                and not os.path.lexists(directory / "pending.json"),
                "Deployment pending or journal unavailable; replan from durable cursor")

    @contextmanager
    def transaction(self):
        # The exact same shared lock protocol as the native wrapper; release
        # between batches, never hold across operator review or the full campaign.
        self.require_no_deployment()
        fd = self.lock["acquire_lock"](self.lock["LOCK_DIR"], shared=True, wait_seconds=0)
        try:
            self.require_no_deployment()
            self.fd = fd
            yield self
        finally:
            os.close(fd)

    def pins(self):
        result = {key: subprocess.check_output(
            ["git", "-C", str(root), "rev-parse", "HEAD"], text=True).strip()
            for key, root in (("farm", self.farm), ("core", self.core))}
        require(version(result), "Invalid installed Git pins")
        return result

    def call(self, wiki, name, options=(), stream=False, cache_page=None):
        args, graph_env = native_cli(self.farm, wiki, name, options)
        env = os.environ | graph_env | {"WD_FARM_DEPLOY_LOCK_FD": str(self.fd),
                                        "WD_FARM_DEPLOY_LOCK_MODE": "shared"}
        if stream:
            # Never kill a native write because of a diagnostic timeout. Its
            # own gates and journal bound work; pass output through live.
            process = subprocess.Popen(args, cwd=self.farm, pass_fds=(self.fd,), env=env,
                                       stdout=subprocess.PIPE, text=True,
                                       start_new_session=self.isolate_children)
            result = worker = None
            queue_started = False
            stop_queue = threading.Event()
            try:
                for line in process.stdout:
                    print(line, end="", flush=True)
                    try:
                        event = json.loads(line)
                    except ValueError:
                        continue
                    if not isinstance(event, dict):
                        continue
                    if event.get("type") == "batch-result":
                        result = event
                    elif (event.get("type") == "result" and event.get("status") == "saved"
                          and cache_page is not None and event.get("id") == cache_page
                          and integer(event.get("new_revision"), 1, MAX_CURSOR)
                          and not queue_started):
                        # Native PHP has already emitted the durable save
                        # receipt and observed its queue record. Only the
                        # ordinary queue worker can acknowledge that record.
                        # It has its own per-wiki and shared deployment locks.
                        queue_started = True
                        worker = threading.Thread(target=self.supervise_queue,
                            args=(wiki, process, stop_queue))
                        worker.start()
            finally:
                process.stdout.close()
                code = process.wait()
                stop_queue.set()
                if worker is not None:
                    worker.join()
            require(code == 0 and result is not None and result.get("status") == "complete",
                    "Native batch stopped; inspect durable status")
            return result
        raw = subprocess.check_output(args, cwd=self.farm, pass_fds=(self.fd,), env=env,
                                      start_new_session=self.isolate_children)
        require(len(raw) <= MAX_BYTES, "Oversized native observation")
        return json.loads(raw)

    def start_queue(self, wiki):
        # The dispatcher acquires its own shared deployment lock; our parent
        # shared lock still pins the code and excludes a mid-proof deployment.
        # It also owns load limits, per-wiki locks and cache preparation.
        return subprocess.Popen([sys.executable, str(self.farm / "maintenance/runCacheMaintenance.py"),
                                 "queue", wiki], cwd=self.farm, env=os.environ.copy(),
                                stdout=subprocess.PIPE, text=True,
                                start_new_session=self.isolate_children)

    def supervise_queue(self, wiki, native, stop):
        # A save can invalidate the graph fence before the ordinary cron
        # renews it. Retry ONLY the cache dispatcher on its explicit
        # graph-deferred result; never retry the native edit or its approval.
        deferred = re.compile(r"CACHE_QUEUE_END wiki=" + wiki +
            r" reason=graph-deferred processed=[0-9]+ acknowledged=[0-9]+"
            r" discarded=[0-9]+ deferred=[0-9]+")
        for attempt in range(QUEUE_MAX_PASSES):
            if stop.is_set() or native.poll() is not None:
                return
            try:
                worker = self.start_queue(wiki)
                output, _ = worker.communicate()
            except OSError:
                print("CACHE_QUEUE_START_FAILED", file=sys.stderr, flush=True)
                return
            if output:
                print(output, end="", flush=True)
            if worker.returncode != 0 or not deferred.fullmatch(output.strip()):
                return
            if attempt + 1 == QUEUE_MAX_PASSES or stop.wait(QUEUE_RETRY_SECONDS):
                return

    def ledger(self, wiki):
        status = self.call(wiki, "MigrateRedundantDisplayedTitles")
        require(status.get("wiki") == wiki + "wikidebates" and status.get("actor") == "Wikirobot",
                "Wrong native ledger identity")
        state = status["state"]
        require(isinstance(state, dict) and integer(state.get("cursor"), 0, MAX_CURSOR)
                and type(state.get("end_reached")) is bool and "pending" in state,
                "Invalid native state")
        return state

    def status(self, wiki):
        state = self.ledger(wiki)
        require(state.get("pending") is None and state.get("end_reached") is False
                and integer(state.get("cursor"), 0, MAX_CURSOR), "Ledger pending or scan finished")
        return state["cursor"]

    def preview(self, wiki, after, limit):
        result = self.call(wiki, "PreviewRedundantDisplayedTitles",
                           ("--actor=Wikirobot", f"--after={after}", f"--limit={limit}"))
        require(result.get("read_only") is True and result.get("authorization") is False,
                "Invalid read-only preview")
        return result["review"]

    def apply(self, wiki, after, limit, sha, cache_page=None, defer_cache=False):
        require(not defer_cache or cache_page is None, "Choose one cache mode")
        options = [f"--after={after}", f"--limit={limit}", f"--apply={sha}"]
        if cache_page is not None:
            options.append("--post-save-wait=900")
        if defer_cache:
            options.append("--defer-cache")
        return self.call(wiki, "MigrateRedundantDisplayedTitles",
                         options, stream=True, cache_page=cache_page)


def prepare(native, wiki, limit, batches):
    require(wiki in ("fr", "en") and integer(limit, 1, 25)
            and integer(batches, 1, MAX_BATCHES) and batches * limit <= MAX_SCANNED,
            "Invalid campaign limits")
    with native.transaction():
        pins = native.pins()
        start = native.status(wiki)
    reviews = []
    after = start
    for _ in range(batches):
        with native.transaction():
            require(native.pins() == pins and native.status(wiki) == start,
                    "Installed release or cursor changed during planning")
            review = native.preview(wiki, after, limit)
        after = validate_review(review, wiki, after, limit)
        reviews.append(review)
        if review["end_reached"]:
            break
    return validate_manifest({"contract": CONTRACT, "wiki": wiki, "version": pins,
                              "start_after": start, "limit": limit, "reviews": reviews})


def execute(native, plan, auto_cache=False):
    validate_manifest(plan)
    wiki, limit = plan["wiki"], plan["limit"]
    require(not auto_cache or limit == 1, "Automatic cache handoff requires single-page lots")
    after = plan["start_after"]
    for review in plan["reviews"]:
        with native.transaction():
            require(native.pins() == plan["version"] and native.status(wiki) == after,
                    "Installed release or durable cursor changed; replan")
            # A changed target revision, source, actor or byte hash is not
            # reapproved. Native writer independently rechecks again.
            require(native.preview(wiki, after, limit) == review, "Review changed; replan")
            apply_review(native, wiki, after, limit, review, auto_cache)
        after = review["next_after"]
    return after


def apply_review(native, wiki, after, limit, review, auto_cache, defer_cache=False):
    cache_page = review["pages"][0]["id"] if auto_cache and review["eligible"] == 1 else None
    require(not (auto_cache and defer_cache), "Choose one cache mode")
    result = native.apply(wiki, after, limit, review["review_sha256"], cache_page=cache_page,
                          defer_cache=defer_cache)
    require(result.get("status") == "complete"
            and result.get("review_sha256") == review["review_sha256"]
            and result.get("saved") == review["eligible"]
            and result.get("removals") == review["candidate_removals"]
            and result.get("resume_after") == review["next_after"]
            and result.get("end_reached") is review["end_reached"],
            "Native result not complete; stop without replay")


def progress(event, **fields):
    print(json.dumps({"type": event, **fields}, ensure_ascii=False), flush=True)


def run_all(native, wiki, stop, defer_cache=False):
    """Explicit policy approval; fresh exact native digest per lot, never replay."""
    require(wiki in ("fr", "en"), "Wrong scan scope")
    with native.transaction():
        pins = native.pins()
        state = native.ledger(wiki)
        require(state["pending"] is None, "Unresolved attempt; use native recovery")
        after = state["cursor"]
    progress("scan-start", wiki=wiki, cursor=after, policy=AUTO_POLICY, version=pins,
             cache_mode="deferred" if defer_cache else "automatic")
    if state["end_reached"]:
        progress("scan-complete", wiki=wiki, cursor=after, scanned=0)
        return
    actor = None
    total = 0
    while not stop.is_set():
        start = after
        scanned = saved = removals = 0
        for _ in range(MAX_SCANNED):
            if stop.is_set():
                break
            with native.transaction():
                require(native.pins() == pins and native.status(wiki) == after,
                        "Installed release or durable cursor changed; stop")
                # Just-in-time: do not approve a stale 250-page snapshot, and
                # do not automatically reapprove a native refusal. The PHP
                # writer independently verifies this exact review SHA256.
                review = native.preview(wiki, after, 1)
                next_after = validate_review(review, wiki, after, 1)
                if actor is None:
                    actor = review["actor"]["id"]
                require(review["actor"]["id"] == actor, "Native bot changed; stop")
                if stop.is_set():
                    break
                apply_review(native, wiki, after, 1, review, not defer_cache, defer_cache)
                after = next_after
                scanned += review["scanned"]
                saved += review["eligible"]
                removals += review["candidate_removals"]
                state = native.ledger(wiki)
                require(state["pending"] is None and state["cursor"] == after
                        and state["end_reached"] is review["end_reached"],
                        "Native ledger differs from completed receipt; stop")
            if review["end_reached"]:
                break
        total += scanned
        progress("campaign-complete" if scanned == MAX_SCANNED or state["end_reached"]
                 else "campaign-stopped", wiki=wiki, start_after=start, cursor=after,
                 scanned=scanned, saved=saved, removals=removals)
        if state["end_reached"]:
            progress("scan-complete", wiki=wiki, cursor=after, scanned=total)
            return
    progress("scan-stopped", wiki=wiki, cursor=after, scanned=total)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--prepare", choices=["fr", "en"])
    mode.add_argument("--apply", type=Path, help="Private manifest file (0600)")
    mode.add_argument("--run-all", choices=["fr", "en"], help="Run successive 250-page groups to scan end")
    parser.add_argument("--limit", type=int, default=25)
    parser.add_argument("--batches", type=int, default=10)
    parser.add_argument("--sha256")
    parser.add_argument("--approve-policy", choices=[AUTO_POLICY],
                        help="Explicitly authorize fresh exact native reviews for redundant literal titles only")
    cache_mode = parser.add_mutually_exclusive_group()
    cache_mode.add_argument("--auto-cache", action="store_true",
                        help="After each single-page save, run the ordinary queue worker and wait up to 900 seconds for native proof")
    cache_mode.add_argument("--defer-cache", action="store_true",
                            help="Run-all only: prove native edit, graph and exact queue receipt; let the cache crons drain it")
    parser.add_argument("--pilot-verified", action="store_true",
                        help="Operator attests the real native pilot and public views were verified")
    args = parser.parse_args()
    try:
        native = Native()
        if args.prepare:
            require(not args.sha256 and not args.approve_policy and not args.pilot_verified and not args.auto_cache and not args.defer_cache, "Preparation grants no approval")
            result = prepare(native, args.prepare, args.limit, args.batches)
            raw = (json.dumps(result, ensure_ascii=False, indent=2) + "\n").encode()
            require(len(raw) <= MAX_BYTES, "Manifest exceeds budget; reduce batches")
            sys.stdout.buffer.write(raw)
            print("MANIFEST_SHA256=" + hashlib.sha256(raw).hexdigest(), file=sys.stderr)
        elif args.run_all:
            require(args.approve_policy == AUTO_POLICY and args.pilot_verified and (args.auto_cache or args.defer_cache)
                    and not args.sha256 and args.limit == 25 and args.batches == 10,
                    "Run-all requires explicit policy, verified pilot and a cache mode; fixed group size")
            stop = threading.Event()
            def finish_lot(signum, frame):
                # Only request shutdown; never interrupt the native writer.
                stop.set()
            signal.signal(signal.SIGINT, finish_lot)
            signal.signal(signal.SIGTERM, finish_lot)
            native.isolate_children = True
            run_all(native, args.run_all, stop, defer_cache=args.defer_cache)
        else:
            require(args.pilot_verified, "Verify real pilot and public views before a campaign")
            require(not args.approve_policy and not args.defer_cache and args.limit == 25 and args.batches == 10, "Apply uses only reviewed manifest limits")
            plan = read_approved(args.apply, args.sha256)
            cursor = execute(native, plan, args.auto_cache)
            print(json.dumps({"type": "campaign-complete", "wiki": plan["wiki"], "cursor": cursor}))
        return 0
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
        # Keep raw source/manifest contents out of exception output.
        print("Campaign stopped: " + (str(error) if type(error) is ValueError
              and not isinstance(error, json.JSONDecodeError) else type(error).__name__)
              + "; inspect native status, do not replay automatically.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
