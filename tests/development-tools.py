"""Behavioral checks for fail-closed deployment scope; never connects to FTP."""

import importlib.util
import copy
from pathlib import Path
import tempfile
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("scope", ROOT / "scripts/deployment-scope.py")
scope = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(scope)
SECURITY_SPEC = importlib.util.spec_from_file_location("security_gate", ROOT / "scripts/security-gate.py")
security_gate = importlib.util.module_from_spec(SECURITY_SPEC)
SECURITY_SPEC.loader.exec_module(security_gate)


class DeploymentScopeTests(unittest.TestCase):
    def test_development_only_does_not_deploy(self):
        self.assertFalse(scope.requires_deployment(["AGENTS.md", ".agents/skills/sodoryar-security/SKILL.md", "tools/quality/composer.lock", ".github/workflows/deploy-shared-host.yml", "scripts/check-quality", "tests/financial.php", "package-lock.json"]))

    def test_each_runtime_input_deploys(self):
        for path in ("public/index.php", "src/invoice_payments.php", "database/migrations/036_next.sql", "deploy/private.htaccess", "composer.lock", "composer.json", ".env.example", "new-runtime-file.php"):
            with self.subTest(path=path):
                self.assertTrue(scope.requires_deployment(["AGENTS.md", path]))

    def test_missing_base_is_fail_closed(self):
        self.assertIsNone(scope.changed_paths("", "HEAD"))
        self.assertIsNone(scope.changed_paths("0" * 40, "HEAD"))

    def test_current_workflow_passes_offline_checks(self):
        scope.check_workflow()

    def test_unsafe_workflow_changes_are_rejected(self):
        original = yaml.safe_load((ROOT / '.github/workflows/deploy-shared-host.yml').read_text(encoding='utf-8'))
        def wrong_root(workflow):
            workflow['jobs']['deploy']['steps'].append({'env': {'FTP_REMOTE_DIR': '../other-app'}, 'run': 'upload'})
        def destructive_mirror(workflow):
            workflow['jobs']['deploy']['steps'].append({'run': 'mirror -R --delete payload .'})
        def missing_database_gate(workflow):
            workflow['jobs']['deploy']['needs'] = ['source-validation']
        def bypass_runtime_gate(workflow):
            workflow['jobs']['deploy']['if'] = "github.ref == 'refs/heads/main'"
        for mutation in (wrong_root, destructive_mirror, missing_database_gate, bypass_runtime_gate):
            with self.subTest(mutation=mutation.__name__), tempfile.TemporaryDirectory() as temporary:
                workflow = copy.deepcopy(original)
                mutation(workflow)
                fixture = Path(temporary) / 'workflow.yml'
                fixture.write_text(yaml.safe_dump(workflow), encoding='utf-8')
                with self.assertRaises(AssertionError):
                    scope.check_workflow(fixture)


class SecurityGateTests(unittest.TestCase):
    def test_only_exact_reviewed_findings_on_unchanged_files_are_accepted(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            source = root / 'source.php'
            source.write_bytes(b'<?php\nquery($sql);\n')
            finding = {'path': 'source.php', 'check_id': 'sql', 'start': {'line': 2}}
            baseline = {'reviewed': [{'path': 'source.php', 'rule': 'sql', 'line': 2, 'count': 1, 'sha256': security_gate.source_digest(source)}]}
            self.assertEqual(security_gate.unreviewed_findings({'results': [finding]}, baseline, root), [])
            self.assertEqual(len(security_gate.unreviewed_findings({'results': [finding, finding]}, baseline, root)), 1)
            source.write_bytes(b'<?php\nquery($changed);\n')
            self.assertEqual(len(security_gate.unreviewed_findings({'results': [finding]}, baseline, root)), 1)

    def test_scan_errors_are_never_accepted(self):
        with self.assertRaises(ValueError):
            security_gate.unreviewed_findings({'results': [], 'errors': [{'message': 'parse error'}]}, {'reviewed': []})

    def test_line_endings_do_not_hide_source_changes(self):
        with tempfile.TemporaryDirectory() as temporary:
            source = Path(temporary) / 'source.php'
            source.write_bytes(b'<?php\nquery($sql);\n')
            original = security_gate.source_digest(source)
            source.write_bytes(b'<?php\r\nquery($sql);\r\n')
            self.assertEqual(original, security_gate.source_digest(source))


if __name__ == "__main__":
    unittest.main()
