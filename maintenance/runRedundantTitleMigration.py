#!/usr/bin/env python3
"""Permanent launcher for the native reviewed redundant-title migration.

Enable parser limit *reporting* for this CLI only, using the existing
reviewed graph settings wrapper. Do not change parser budgets or web config.
"""
import argparse
import os
from pathlib import Path
import re
import subprocess
import sys


def bounded_int(low, high):
    def parse(value):
        if not re.fullmatch(r"[0-9]+", value) or not low <= int(value) <= high:
            raise argparse.ArgumentTypeError(f"Expected integer {low}–{high}")
        return int(value)
    return parse


def approval(value):
    if not re.fullmatch(r"[a-f0-9]{64}", value):
        raise argparse.ArgumentTypeError("Expected exact lowercase review SHA256")
    return value


def parse_args(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("--wiki", choices=("fr", "en"), required=True)
    parser.add_argument("--after", type=bounded_int(0, 4294967295), default=0)
    parser.add_argument("--limit", type=bounded_int(1, 25), default=1)
    operation = parser.add_mutually_exclusive_group()
    operation.add_argument("--diagnose", action="store_true")
    operation.add_argument("--apply", type=approval)
    operation.add_argument("--recover", action="store_true")
    operation.add_argument("--restart-scan", action="store_true")
    parser.add_argument("--defer-cache", action="store_true",
                        help="Leave an exactly observed cache receipt for ordinary crons")
    args = parser.parse_args(argv)
    if args.defer_cache and not (args.apply or args.recover or args.diagnose):
        parser.error("--defer-cache requires --apply, --recover or --diagnose")
    return args


def build_invocation(farm, args):
    """Fixed native CLI, fixed reviewed config, exact wiki and deployment lock."""
    farm = Path(farm).resolve(strict=True)
    core = farm / "extensions/Wikidebates"
    base = (farm / "LocalSettings.php").resolve(strict=True)
    config = core / "maintenance/ArgumentGraphSettings.php"
    wrapper = farm / "maintenance/withFarmDeploymentLock.py"
    runner = farm / "maintenance/run.php"
    if not all(path.is_file() for path in (base, config, wrapper, runner)):
        raise ValueError("Missing installed Farm or graph settings wrapper")
    command = [sys.executable, str(wrapper), "--shared", "--wait", "0", "--",
               "php", str(runner), "Wikidebates:MigrateRedundantDisplayedTitles",
               "--conf=" + str(config), "--wiki=" + args.wiki,
               "--expected-wiki=" + args.wiki + "wikidebates",
               "--after=" + str(args.after), "--limit=" + str(args.limit)]
    if args.diagnose:
        command.append("--diagnose")
    elif args.apply is not None:
        command.append("--apply=" + args.apply)
    elif args.recover:
        command.append("--recover")
    elif args.restart_scan:
        command.append("--restart-scan")
    if args.defer_cache:
        command.append("--defer-cache")
    env = {"MW_INSTALL_PATH": str(farm), "WD_GRAPH_BASE_SETTINGS": str(base),
           "WD_GRAPH_SERVER": ""}
    return command, env


def main():
    args = parse_args()
    try:
        core = Path(__file__).resolve().parents[1]
        farm = core.parents[1]
        if core != farm / "extensions/Wikidebates":
            raise ValueError("Run from the installed Core checkout")
        if any(key in os.environ for key in ("WD_FARM_DEPLOY_LOCK_FD",
                                              "WD_FARM_DEPLOY_LOCK_MODE")):
            raise ValueError("Launcher acquires its own shared deployment lock")
        command, env = build_invocation(farm, args)
        # Native wrapper retains the real shared lock and requires webmaster;
        # native PHP retains all actor, cursor, approval and evidence checks.
        return subprocess.call(command, cwd=farm, env=os.environ | env)
    except (OSError, ValueError) as error:
        print("Migration launcher refused: " + type(error).__name__, file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
