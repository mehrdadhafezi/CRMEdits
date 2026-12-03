import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'scripts'))
import invoice_merge_ci as ci


class CanonicalMergeEvidenceTests(unittest.TestCase):
    def test_exact_payload_and_changed_member(self):
        members = {'sales-network-v4/f%d.php' % n: b'synthetic' for n in range(128)}
        runtime = {k.removeprefix('sales-network-v4/'): hashlib.sha256(v).hexdigest() for k, v in members.items()}
        with patch.object(ci, 'committed_members', return_value=members), patch.object(ci, 'RUNTIME', runtime):
            self.assertTrue(ci.payload_matches_revision('a' * 40))
            members['sales-network-v4/f0.php'] = b'changed'
            self.assertFalse(ci.payload_matches_revision('a' * 40))

    def test_missing_or_additional_member_rejected(self):
        for count in [127, 129]:
            with self.subTest(count=count), patch.object(ci, 'committed_members', return_value={str(n): b'x' for n in range(count)}):
                self.assertFalse(ci.payload_matches_revision('a' * 40))

    def evidence(self, mutate=None):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder) / 'invoice-merge';root.mkdir()
            runtime = hashlib.sha256(json.dumps(ci.RUNTIME, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
            data = {
                'merge-native.json': {'passed': True, 'assertions': 72, 'real_wordpress_mysql': True,
                    'synthetic': True, 'production_touched': False, 'version': ci.VERSION, 'runtime_sha256': runtime},
                'merge-browser.json': {'passed': True, 'assertions': 34, 'http': True, 'desktop_mobile': True,
                    'synthetic': True, 'production_touched': False},
                'isolation.json': dict(synthetic=True, network_internal=True, readonly_source=True,
                    installed_from_candidate_zip=True, published_ports=False),
                'revision.json': {'merge': 'a' * 40, 'runtime_sha256': runtime},
            }
            if mutate:mutate(data)
            for name, value in data.items():(root / name).write_text(json.dumps(value))
            for width in [1440,390]:(root / f'merge-history-{width}.png').write_bytes(b'x' * 1001)
            with patch.object(ci.prior, 'verify_hr_output'), patch.object(ci, 'git', return_value=b'a'*40), patch.object(ci, 'payload_matches_revision', return_value=True):
                ci.verify_hr_output(folder, 'a' * 40)
            self.assertTrue((root / 'verified.json').is_file())

    def test_complete_native_http_and_isolation_required(self):self.evidence()
    def test_wrong_runtime_rejected(self):
        with self.assertRaises(ValueError):self.evidence(lambda d:d['merge-native.json'].update(runtime_sha256='0'*64))
    def test_insufficient_assertions_rejected(self):
        with self.assertRaises(ValueError):self.evidence(lambda d:d['merge-native.json'].update(assertions=71))
    def test_missing_http_proof_rejected(self):
        with self.assertRaises(ValueError):self.evidence(lambda d:d['merge-browser.json'].update(http=False))
    def test_public_port_rejected(self):
        with self.assertRaises(ValueError):self.evidence(lambda d:d['isolation.json'].update(published_ports=True))
    def test_wrong_revision_rejected(self):
        with self.assertRaises(ValueError):self.evidence(lambda d:d['revision.json'].update(merge='b'*40))
