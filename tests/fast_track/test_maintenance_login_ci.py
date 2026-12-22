"""The renamed-login fix retains every original maintenance and Finance gate."""
import hashlib,json,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
ROOT=Path(__file__).resolve().parents[2];sys.path.insert(0,str(ROOT/'scripts'))
import maintenance_login_ci as gate
import fast_track_ci as orchestrator
class RenamedLoginProofTests(unittest.TestCase):
 def members(self):return {'sales-network-v4/'+n:(ROOT/n).read_bytes() for n in gate.RUNTIME}
 def fixture(self,root):
  row=dict(passed=True,version='2.0.254',merge='a'*40,package_sha256=gate.PACKAGE_SHA256,assertions=54,unit_assertions=23,dependency_version='1.9.23',dependency_sha256=gate.DEPENDENCY_SHA256,real_gateway_calls=0,real_email_sms_sent=False,production_touched=False)
  for k in ['index_php_route','fresh_admin','fresh_selected','unlisted_denied','remove_revokes_session','logout_login_roundtrip','real_plugin','synthetic','baseline_reproduced_253_503','financial_state_unchanged']:row[k]=True
  (root/'renamed-result.json').write_text(json.dumps(row));(root/'renamed-baseline.json').write_text(json.dumps(dict(passed=True,version='2.0.253',status=503,index_php_route=True)))
  (root/'renamed-admin.png').write_bytes(b'\x89PNG\r\n\x1a\n'+b'x'*1200);return row
 def verify(self,root):
  with patch.object(gate.prior,'verify_output'):gate.verify_output(root,'a'*40)
 def test_exact_new_payload_and_unknown_missing_changed_members(self):
  source=self.members()
  with patch.object(gate,'committed_members',return_value=source):self.assertTrue(gate.payload_matches_revision('a'*40))
  for kind in ['changed','missing','extra']:
   bad=dict(source)
   if kind=='missing':bad.pop('sales-network-v4/includes/class-sn-maintenance.php')
   elif kind=='changed':bad['sales-network-v4/includes/class-sn-maintenance.php']+=b'changed'
   else:bad['sales-network-v4/includes/unknown.php']=b'<?php'
   with self.subTest(kind=kind),patch.object(gate,'committed_members',return_value=bad):self.assertFalse(gate.payload_matches_revision('a'*40))
 def test_profile_only_cannot_bless_different_bytes(self):
  source=self.members();source['sales-network-v4/sales-network.php']+=b'changed';forged={n.removeprefix('sales-network-v4/'):hashlib.sha256(b).hexdigest() for n,b in source.items()}
  with patch.object(gate,'committed_members',return_value=source),patch.object(gate,'RUNTIME',forged):self.assertFalse(gate.payload_matches_revision('a'*40))
 def test_base_paths_and_validation_bytes_are_bound(self):
  reader=lambda _,spec:(ROOT/spec.split(':',1)[1]).read_bytes();paths=set(gate.PROFILE['changed_paths'])
  with patch.object(gate,'git',side_effect=reader),patch.object(gate,'payload_matches_revision',return_value=True):
   self.assertTrue(gate.scope(gate.BASE,'a'*40,paths));self.assertFalse(gate.scope('b'*40,'a'*40,paths));self.assertFalse(gate.scope(gate.BASE,'a'*40,paths|{'unknown.php'}))
  with patch.object(gate,'git',return_value=b'wrong'),patch.object(gate,'payload_matches_revision',return_value=True):self.assertFalse(gate.scope(gate.BASE,'a'*40,paths))
 def test_original_maintenance_gate_is_mandatory(self):
  with tempfile.TemporaryDirectory() as folder:
   root=Path(folder);self.fixture(root)
   with patch.object(gate.prior,'verify_output') as previous:
    gate.verify_output(root,'a'*40);previous.assert_called_once_with(root,'a'*40,runtime=gate.RUNTIME,version='2.0.254',package_sha256=gate.PACKAGE_SHA256,payload_verifier=gate.payload_matches_revision)
   with patch.object(gate.prior,'verify_output',side_effect=ValueError('original access failed')):
    with self.assertRaisesRegex(ValueError,'original access failed'):gate.verify_output(root,'a'*40)
 def test_all_financial_hr_mis_history_export_mail_gates_retained(self):
  with patch.object(gate.prior,'verify_hr_output') as previous:
   gate.verify_hr_output('out','a'*40);previous.assert_called_once_with('out','a'*40,runtime=gate.RUNTIME,version='2.0.254',runtime_sha256=gate.RUNTIME_SHA256,package_sha256=gate.PACKAGE_SHA256,payload_verifier=gate.payload_matches_revision)
  with patch.object(gate.prior,'verify_hr_output',side_effect=ValueError('retained failure')):
   with self.assertRaisesRegex(ValueError,'retained failure'):gate.verify_hr_output('out','a'*40)
 def test_complete_extra_evidence(self):
  with tempfile.TemporaryDirectory() as folder:root=Path(folder);self.fixture(root);self.verify(root)
 def test_wrong_missing_or_incomplete_evidence_rejected(self):
  for key,value in [('passed',False),('version','2.0.253'),('merge','b'*40),('package_sha256','0'*64),('assertions',53),('unit_assertions',22),('dependency_version','unknown'),('dependency_sha256','0'*64),('real_gateway_calls',1),('real_email_sms_sent',True),('production_touched',True),('fresh_admin',False),('fresh_selected',False),('unlisted_denied',False),('remove_revokes_session',False),('logout_login_roundtrip',False),('real_plugin',False),('index_php_route',False),('financial_state_unchanged',False)]:
   with self.subTest(key=key),tempfile.TemporaryDirectory() as folder:
    root=Path(folder);row=self.fixture(root);row[key]=value;(root/'renamed-result.json').write_text(json.dumps(row))
    with self.assertRaises(ValueError):self.verify(root)
  for name in ['renamed-result.json','renamed-baseline.json','renamed-admin.png']:
   with self.subTest(name=name),tempfile.TemporaryDirectory() as folder:
    root=Path(folder);self.fixture(root);(root/name).unlink()
    with self.assertRaises((ValueError,FileNotFoundError)):self.verify(root)
 def test_old_lockout_must_be_reproduced(self):
  with tempfile.TemporaryDirectory() as folder:
   root=Path(folder);self.fixture(root);(root/'renamed-baseline.json').write_text(json.dumps(dict(passed=True,version='2.0.253',status=200,index_php_route=True)))
   with self.assertRaises(ValueError):self.verify(root)
 def test_nested_runners_and_ci_retain_existing_and_add_exact_new_gate(self):
  for n in ['scripts/test-invoice-reporting.sh','scripts/test-payment-tracking.sh','scripts/test-prepayment-edit.sh','scripts/test-hr-integration.sh']:
   text=(ROOT/n).read_text();self.assertIn('scripts/maintenance_login_ci.py authorize --revision "$GITHUB_SHA"',text);self.assertIn('scripts/maintenance_ci.py authorize --revision "$GITHUB_SHA"',text)
  text=(ROOT/'.github/workflows/ci.yml').read_text();self.assertIn('--renamed-login-zip "$RUNNER_TEMP/wps-hide-login.zip"',text);self.assertIn('scripts/maintenance_login_ci.py verify',text);self.assertIn('Verify exact maintenance evidence',text)
