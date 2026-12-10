"""Fail closed for identity payload, complete retained gates and new evidence."""
import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
import subprocess
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts'))
import stage_identifiers_ci as gate
import fast_track_ci
from package import committed_members


class StageIdentityEvidenceTests(unittest.TestCase):
    def test_tested_zip_payload_is_still_the_only_authorized_runtime(self):
        self.assertTrue(gate.payload_matches_revision('a1ee93f7011c73db9bb4dedd551afbc725f6b133'))
        self.assertFalse(gate.payload_matches_revision(gate.BASE))

    def test_changed_missing_and_extra_runtime_members_are_rejected(self):
        members = committed_members(ROOT, 'a1ee93f7011c73db9bb4dedd551afbc725f6b133')
        for kind in ['changed', 'missing', 'extra']:
            after = dict(members)
            if kind == 'changed': after['sales-network-v4/sales-network.php'] += b'changed'
            if kind == 'missing': after.pop('sales-network-v4/sales-network.php')
            if kind == 'extra': after['sales-network-v4/includes/unknown.php'] = b'<?php'
            with self.subTest(kind=kind), patch.object(gate, 'committed_members', return_value=after):
                self.assertFalse(gate.payload_matches_revision('a' * 40))

    def test_profile_alone_cannot_bless_changed_installation_bytes(self):
        members = committed_members(ROOT, 'a1ee93f7011c73db9bb4dedd551afbc725f6b133')
        members['sales-network-v4/sales-network.php'] += b'changed'
        forged = {n.removeprefix('sales-network-v4/'): hashlib.sha256(b).hexdigest() for n, b in members.items()}
        with patch.object(gate, 'committed_members', return_value=members), patch.object(gate, 'RUNTIME', forged):
            self.assertFalse(gate.payload_matches_revision('a' * 40))

    def test_profile_cannot_change_the_tested_zip_digest(self):
        with patch.dict(gate.PROFILE, {'package_sha256': '0' * 64}):
            self.assertFalse(gate.payload_matches_revision('a1ee93f7011c73db9bb4dedd551afbc725f6b133'))

    def test_exact_base_paths_and_validation_files_are_required(self):
        reader = lambda _, spec: subprocess.check_output(['git', 'show', '5b3cd841b8f00233d7ede48f1d3e344d8598b875:'+spec.split(':', 1)[1]], cwd=ROOT)
        paths = set(gate.PROFILE['changed_paths'])
        with patch.object(gate, 'payload_matches_revision', return_value=True), patch.object(gate, 'git', side_effect=reader):
            self.assertTrue(gate.scope(gate.BASE, 'a' * 40, paths))
            self.assertFalse(gate.scope('b' * 40, 'a' * 40, paths))
            self.assertFalse(gate.scope(gate.BASE, 'a' * 40, paths | {'unknown.php'}))
            self.assertFalse(gate.scope(gate.BASE, 'a' * 40, paths - {'sales-network.php'}))
        with patch.object(gate, 'payload_matches_revision', return_value=True), patch.object(gate, 'git', return_value=b'changed'):
            self.assertFalse(gate.scope(gate.BASE, 'a' * 40, paths))

    def fixture(self, root):
        common = dict(passed=True, synthetic=True, production_touched=False, version=gate.VERSION, real_provider_calls=0)
        rows = {
            'stage-identifiers-unit.json': dict(common, assertions=31, model_sha256=gate.RUNTIME['includes/class-sn-payment-transactions.php']),
            'stage-identifiers-native.json': dict(common, assertions=29, model_sha256=gate.RUNTIME['includes/class-sn-payment-transactions.php'],
                core_sha256=gate.RUNTIME['includes/class-sn-plugin.php'], real_wordpress_mysql=True, real_controllers=True,
                actual_csv_export=True, scope_nonce_negative=True, financial_rows_unchanged=True),
            'stage-identifiers-browser.json': dict(common, assertions=20, component_browser=True, desktop_mobile=True,
                http_transport='mocked synthetic DTO', model_js_sha256=gate.RUNTIME['assets/js/payment-transactions.js'],
                review_js_sha256=gate.RUNTIME['assets/js/receipt-review.js']),
        }
        for name, row in rows.items(): (root / name).write_text(json.dumps(row))
        for width in [1440, 390]: (root / ('stage-identities-%d.png' % width)).write_bytes(b'\x89PNG\r\n\x1a\n' + b'x' * 1100)
        return rows

    def test_complete_new_evidence_passes(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); self.fixture(root); gate.verify_identity_output(root)

    def test_unit_log_writer_rejects_an_incomplete_run(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); log = root / 'unit.log'; output = root / 'unit.json'
            log.write_text('PASS synthetic\n' * 31 + 'STAGE_IDENTITY_TOTAL 31\n')
            gate.write_unit_output(log, output)
            self.assertEqual(json.loads(output.read_text())['assertions'], 31)
            log.write_text('PASS synthetic\n' * 30 + 'STAGE_IDENTITY_TOTAL 31\n')
            with self.assertRaises(ValueError): gate.write_unit_output(log, output)

    def test_each_new_evidence_file_is_mandatory(self):
        for name in ['unit', 'native', 'browser']:
            with self.subTest(name=name), tempfile.TemporaryDirectory() as folder:
                root = Path(folder); self.fixture(root); (root / ('stage-identifiers-%s.json' % name)).unlink()
                with self.assertRaises((ValueError, FileNotFoundError)): gate.verify_identity_output(root)

    def test_negative_or_insufficient_identity_evidence_is_rejected(self):
        cases = [('unit', 'assertions', 30), ('native', 'assertions', 28), ('browser', 'assertions', 19),
                 ('native', 'core_sha256', '0' * 64), ('unit', 'model_sha256', '0' * 64),
                 ('browser', 'model_js_sha256', '0' * 64), ('browser', 'review_js_sha256', '0' * 64),
                 ('browser', 'http_transport', 'live'), ('native', 'actual_csv_export', False),
                 ('native', 'scope_nonce_negative', False), ('native', 'financial_rows_unchanged', False),
                 ('native', 'real_controllers', False), ('native', 'real_wordpress_mysql', False)]
        cases += [(name, field, value) for name in ['unit', 'native', 'browser']
                  for field, value in [('passed', False), ('synthetic', False), ('version', '2.0.249'),
                                       ('production_touched', True), ('real_provider_calls', 1)]]
        for name, field, value in cases:
            with self.subTest(name=name, field=field), tempfile.TemporaryDirectory() as folder:
                root = Path(folder); rows = self.fixture(root); file = 'stage-identifiers-%s.json' % name
                rows[file][field] = value; (root / file).write_text(json.dumps(rows[file]))
                with self.assertRaises(ValueError): gate.verify_identity_output(root)

    def test_missing_or_invalid_viewport_is_rejected(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); self.fixture(root); (root / 'stage-identities-390.png').write_bytes(b'x' * 1100)
            with self.assertRaises(ValueError): gate.verify_identity_output(root)

    def test_retained_finance_access_ledger_history_gates_are_always_called(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); self.fixture(root)
            with patch.object(gate.prior, 'verify_hr_output') as retained, patch.object(gate, 'git', return_value=b'a'*40), patch.object(gate, 'payload_matches_revision', return_value=True):
                gate.verify_hr_output(root, 'a' * 40)
                retained.assert_called_once_with(root, 'a' * 40, runtime=gate.RUNTIME,
                    payload_verifier=gate.payload_matches_revision, version='2.0.250')

    def test_retained_failure_cannot_be_overridden_by_new_green_evidence(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); self.fixture(root)
            with patch.object(gate.prior, 'verify_hr_output', side_effect=ValueError('retained failure')):
                with self.assertRaisesRegex(ValueError, 'retained failure'): gate.verify_hr_output(root, 'a' * 40)
            self.assertFalse((root / 'stage-identifiers-verified.json').exists())

    def test_high_financial_identity_change_selects_both_full_native_and_finance(self):
        paths = [{'path': n} for n in gate.PROFILE['changed_paths']]
        selection = dict(risk='HIGH', base_sha=gate.BASE, head_sha='a'*40, target='main',
                         affected_domains=['shared', 'finance', 'reporting', 'access', 'ledger', 'schema', 'mis', 'ui'],
                         changed_files=[dict(row, reason='identity correction') for row in paths],
                         tests=[{'id': name, 'applicability': 'REQUIRED'} for name in fast_track_ci.SUITES])
        pr = dict(base=gate.BASE, head='a'*40, target='main')
        with patch.object(gate, 'scope', return_value=True):
            plan = fast_track_ci.make_plan(pr, 'c' * 40, selection)
        self.assertTrue(plan['finance'] and plan['hr_native'] and plan['finance_review'])
        self.assertFalse(plan['tooling_only'])
        for name in ['finance', 'reporting', 'access', 'ledger', 'schema', 'mis', 'ui']:
            self.assertEqual(plan['suites'][name], 'REQUIRED')

    def test_native_test_retains_both_strict_namespaces_without_fixed_source_path(self):
        source = (ROOT / 'tests/payments/stage-identifiers-native.php').read_text()
        self.assertNotIn("require '/test-source/tests/hr/native-support.php'", source)
        for token in ['github-hosted', 'realpath($identity250Root)', 'hr239_bootstrap(false)', '$identity250Local===$identity250CI']:
            self.assertIn(token, source)

    def test_workflow_and_shell_retain_prior_calls_and_add_all_three_tests(self):
        workflow = (ROOT / '.github/workflows/ci.yml').read_text()
        shell = (ROOT / 'scripts/test-hr-integration.sh').read_text()
        for token in ['scripts/stage_identifiers_ci.py authorize', 'scripts/invoice_merge_ci.py authorize', 'scripts/test-invoice-merge.py']:
            self.assertIn(token, workflow)
        for token in ['phase staged-gateway-races', 'phase traceability-security', 'phase traceability-upgrade-restore',
                      'phase payment-tracking', 'phase prepayment-editor', 'phase mis-ten-script-regression',
                      'phase stage-identifiers-unit', 'phase stage-identifiers-native', 'phase stage-identifiers-browser']:
            self.assertIn(token, shell)

    def test_nested_runners_accept_exact_identity_payload_and_retain_all_other_checks(self):
        suffix = ' || python3 -B scripts/stage_identifiers_ci.py authorize --revision "$GITHUB_SHA"'
        for name in ['scripts/test-invoice-reporting.sh', 'scripts/test-payment-tracking.sh',
                     'scripts/test-prepayment-edit.sh']:
            with self.subTest(runner=name):
                before = subprocess.check_output(['git', 'show', 'a54a7a47bf2f7a0b12e784b202d48b5e61f6c3fa:' + name], cwd=ROOT).decode().splitlines()
                after = subprocess.check_output(['git', 'show', '5b3cd841b8f00233d7ede48f1d3e344d8598b875:' + name], cwd=ROOT).decode().splitlines()
                self.assertEqual(len(before), len(after))
                changed = [(old, new) for old, new in zip(before, after) if old != new]
                self.assertEqual(len(changed), 1)
                self.assertTrue(changed[0][0].startswith('python3 -B scripts/'))
                self.assertEqual(changed[0][1], changed[0][0] + suffix)
                self.assertIn(name, gate.PROFILE['changed_paths'])
                self.assertEqual(gate.PROFILE['validation_files'][name], hashlib.sha256(subprocess.check_output(['git', 'show', '5b3cd841b8f00233d7ede48f1d3e344d8598b875:' + name], cwd=ROOT)).hexdigest())

    def test_all_existing_phase_commands_and_finance_matrix_are_unchanged(self):
        before = subprocess.check_output(['git', 'show', 'a1ee93f7011c73db9bb4dedd551afbc725f6b133:scripts/test-hr-integration.sh'], cwd=ROOT).decode()
        after = (ROOT / 'scripts/test-hr-integration.sh').read_text()
        old_phases = [line.strip() for line in before.splitlines() if line.lstrip().startswith('phase ')]
        new_phases = [line.strip() for line in after.splitlines() if line.lstrip().startswith('phase ')]
        self.assertEqual([line for line in new_phases if line in old_phases], old_phases)
        for name in ['scripts/test-finance-integration.sh', '.github/workflows/finance-integration.yml']:
            old = subprocess.check_output(['git', 'show', 'a1ee93f7011c73db9bb4dedd551afbc725f6b133:' + name], cwd=ROOT)
            self.assertEqual((ROOT / name).read_bytes(), old)


if __name__ == '__main__': unittest.main()
