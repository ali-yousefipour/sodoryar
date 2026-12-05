#!/usr/bin/env python3
"""Reject new Semgrep findings; accept reviewed legacy findings only on unchanged files."""

import hashlib
import json
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]


def source_digest(path):
    # Git checks out CRLF on Windows and LF in CI; compare canonical LF bytes.
    return hashlib.sha256(path.read_bytes().replace(b'\r\n', b'\n')).hexdigest()


def unreviewed_findings(report, baseline, root=ROOT):
    if report.get('errors'):
        raise ValueError('Security scan has errors; review the JSON report')
    remaining = []
    approved = {}
    for entry in baseline['reviewed']:
        path = root / entry['path']
        digest = source_digest(path)
        if digest == entry['sha256']:
            approved[(entry['path'], entry['rule'], entry['line'])] = entry['count']
    for finding in report['results']:
        key = (finding['path'].replace('\\', '/'), finding['check_id'], finding['start']['line'])
        if approved.get(key, 0) > 0:
            approved[key] -= 1
        else:
            remaining.append(finding)
    return remaining


def main():
    report = json.loads((ROOT / '.quality-reports/security.json').read_text(encoding='utf-8'))
    baseline = json.loads((ROOT / 'tools/quality/security-baseline.json').read_text(encoding='utf-8'))
    findings = unreviewed_findings(report, baseline)
    print(f"Security: {len(findings)} new/unreviewed findings; {len(report['results']) - len(findings)} reviewed legacy findings on unchanged files")
    for finding in findings:
        print(f"{finding['path']}:{finding['start']['line']} {finding['check_id']}")
    return 1 if findings else 0


if __name__ == '__main__':
    sys.exit(main())
