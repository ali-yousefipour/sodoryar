#!/usr/bin/env python3
"""Fail-closed deployment classification and offline shared-host guard checks."""

import argparse
import os
from pathlib import Path
import subprocess

import yaml

ROOT = Path(__file__).resolve().parents[1]
DEVELOPMENT_DIRS = (".agents/", ".codex/", ".github/", "docs/", "tests/", "integration/", "scripts/", "tools/")
DEVELOPMENT_FILES = {
    "AGENTS.md", "README.md", ".gitignore", ".gitattributes", "package.json", "package-lock.json",
    "eslint.config.mjs", ".prettierrc.json", ".php-cs-fixer.dist.php", "phpstan.neon",
    "phpstan-baseline.neon", ".sqlfluff", ".semgrep.yml",
}


def requires_deployment(paths):
    # Unknown paths deploy: an incomplete allowlist must not hide runtime changes.
    # A host/workflow correction must retry deployment even when app code is unchanged.
    return any(path == '.github/workflows/deploy-shared-host.yml' or
               (path not in DEVELOPMENT_FILES and not path.startswith(DEVELOPMENT_DIRS)) for path in paths)


def changed_paths(base, head):
    if not base or set(base) == {"0"}:
        return None
    result = subprocess.run(
        ["git", "diff", "--name-only", "--no-renames", "-z", base, head, "--"],
        cwd=ROOT, capture_output=True, check=True,
    )
    return [os.fsdecode(path) for path in result.stdout.split(b"\0") if path]


def check_workflow(path=None):
    workflow = yaml.safe_load((path or ROOT / ".github/workflows/deploy-shared-host.yml").read_text(encoding="utf-8"))
    jobs = workflow["jobs"]
    deploy = jobs["deploy"]
    assert set(deploy["needs"]) == {"source-validation", "database-integration"}, "Missing release gate"
    condition = deploy["if"]
    for required in ("refs/heads/main", "github.event_name != 'pull_request'", "needs.source-validation.result == 'success'", "needs.database-integration.result == 'success'", "needs.source-validation.outputs.runtime == 'true'"):
        assert required in condition, f"Missing deployment condition: {required}"
    assert jobs["source-validation"]["outputs"]["runtime"] == "${{ steps.scope.outputs.runtime }}", "Missing runtime output"
    assert deploy.get('env', {}).get('FTP_HOST') == '2193182083.cloudylink.com', 'Unexpected production FTP host'
    assert requires_deployment(['.github/workflows/deploy-shared-host.yml']), 'Host correction must trigger deployment'
    assert not requires_deployment(['.github/workflows/php-check.yml', 'docs/readme.md']), 'Unrelated development changes must not deploy'
    steps = deploy["steps"]
    names = [step.get("name", "") for step in steps]
    ownership = names.index("Verify FTP destination belongs to Sodoryar before changing files")
    upload = names.index("Upload through dedicated FTP account")
    assert ownership < upload, "Ownership must be verified before upload"
    for step in steps:
        env = step.get("env", {})
        assert 'FTP_HOST' not in env, 'All FTP steps must inherit the one deployment host'
        if "FTP_REMOTE_DIR" in env:
            assert env["FTP_REMOTE_DIR"] == "${{ vars.SODORYAR_FTP_REMOTE_DIR || '.' }}", "Unsafe FTP root"
            assert 'if [[ "$FTP_REMOTE_DIR" != "." ]]' in step.get("run", ""), "FTP root needs validation"
        if "SODORYAR_PUBLIC_BASE_URL" in env:
            assert env["SODORYAR_PUBLIC_BASE_URL"] == "https://taxiranico.ir", "Wrong production origin"
        run = step.get("run", "")
        assert "--delete" not in run and "--delete-excluded" not in run, "Destructive FTP mirror"
    payload = steps[names.index("Build isolated host payload")]["run"]
    assert "tools/" not in payload and ".agents/" not in payload, "Development files in release payload"
    for item in ("public/.", "src/.", "vendor", "deploy/private.htaccess"):
        assert item in payload, f"Missing payload input: {item}"
    print("Deployment scope, origin, ownership order and non-destructive payload checks passed")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--base", default="")
    parser.add_argument("--head", default="HEAD")
    parser.add_argument("--event", default="push")
    parser.add_argument("--github-output")
    args = parser.parse_args()
    if args.check:
        check_workflow()
        return
    paths = changed_paths(args.base, args.head)
    runtime = args.event == "workflow_dispatch" or paths is None or requires_deployment(paths)
    value = f"runtime={'true' if runtime else 'false'}\n"
    if args.github_output:
        with open(args.github_output, "a", encoding="utf-8") as output:
            output.write(value)
    print(value.strip())


if __name__ == "__main__":
    main()
