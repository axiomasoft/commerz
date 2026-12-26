#!/usr/bin/env python3
"""Enforce GitHub Actions security & policy rules for Commerz.

Checks every workflow and composite action under `.github/`:
- Third-party `uses:` references are pinned to full 40-char commit SHAs.
- Top-level `permissions: {}` on every workflow and read-only least-privilege job permissions.
- Every job defines positive `timeout-minutes`.
- NO `schedule:` (nightly/cron) triggers anywhere.
- NO `.github/dependabot.yml` / `.github/dependabot.yaml` anywhere.
"""
from __future__ import annotations

from pathlib import Path
import re
import sys

import yaml

ROOT = Path(__file__).resolve().parents[1]
SHA_RE = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*@[0-9a-f]{40}$")
USES_RE = re.compile(r"^\s*(?:-\s*)?uses:\s*(\S+)")


def check_file_pins(path: Path, errors: list[str]) -> None:
    rel = path.relative_to(ROOT).as_posix()
    for lineno, line in enumerate(path.read_text(encoding="utf-8").splitlines(), start=1):
        match = USES_RE.match(line)
        if not match:
            continue
        target = match.group(1)
        if target.startswith("./") or target.startswith("docker://"):
            continue
        if not SHA_RE.match(target):
            errors.append(f"{rel}:{lineno}: unpinned action reference '{target}'")


def main() -> int:
    errors: list[str] = []

    for name in ("dependabot.yml", "dependabot.yaml"):
        candidate = ROOT / ".github" / name
        if candidate.exists():
            errors.append(f".github/{name}: Dependabot is intentionally forbidden in this repository")

    workflows = sorted((ROOT / ".github" / "workflows").glob("*.y*ml"))
    actions = sorted((ROOT / ".github" / "actions").glob("*/action.y*ml"))

    if not workflows:
        errors.append("No workflow files found under .github/workflows/")

    for path in [*workflows, *actions]:
        check_file_pins(path, errors)

    for path in workflows:
        rel = path.relative_to(ROOT).as_posix()
        data = yaml.safe_load(path.read_text(encoding="utf-8"))
        if not isinstance(data, dict):
            errors.append(f"{rel}: workflow root must be a mapping")
            continue

        triggers = data.get("on", data.get(True))
        if isinstance(triggers, dict) and "schedule" in triggers:
            errors.append(f"{rel}: scheduled/nightly triggers are forbidden")

        if data.get("permissions") != {}:
            errors.append(f"{rel}: top-level permissions must be '{{}}' (least privilege)")

        jobs = data.get("jobs", {})
        if not isinstance(jobs, dict) or not jobs:
            errors.append(f"{rel}: workflow has no jobs")
            continue

        for job_name, job in jobs.items():
            if not isinstance(job, dict):
                errors.append(f"{rel}: job '{job_name}' must be a mapping")
                continue
            timeout = job.get("timeout-minutes")
            if not isinstance(timeout, int) or timeout <= 0:
                errors.append(f"{rel}: job '{job_name}' must declare positive integer timeout-minutes")
            perms = job.get("permissions")
            if not isinstance(perms, dict):
                errors.append(f"{rel}: job '{job_name}' must declare explicit permissions")
                continue
            for scope, level in perms.items():
                if level != "read":
                    errors.append(f"{rel}: job '{job_name}' grants '{scope}: {level}' (only 'read' is allowed)")

    if errors:
        print("[workflow-pins] FAIL:", file=sys.stderr)
        for error in errors:
            print(f"  - {error}", file=sys.stderr)
        return 1

    print(f"[workflow-pins] OK — {len(workflows)} workflows and {len(actions)} composite actions verified.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
