"""Maintenance publication gate: exact bytes, all retained gates and negative proof."""
import hashlib,json,subprocess,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
ROOT=Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'scripts'))
import maintenance_ci as gate
import fast_track_ci as orchestrator

BASE_253='ff58009432cd7b50341c65268d49a18cd853fd8a'
def historical(name):return subprocess.check_output(['git','show',BASE_253+':'+name],cwd=ROOT)

class MaintenanceProofTests(unittest.TestCase):
    def members(self):return {'sales-network-v4/'+n:historical(n) for n in gate.RUNTIME}
    def fixture(self,root):
        data=dict(passed=True,synthetic=True,version='2.0.253',merge='a'*40,package_sha256=gate.PACKAGE_SHA256,
                  unit_assertions=64,http_ui_assertions=78,real_gateway_calls=0,real_email_sms_sent=False,
                  production_touched=False,callback_receipts=1,network_internal=True,readonly_source=True,
                  role_caps_preserved=True,installed_from_candidate_zip=True,upgrade_rollback_verified=True,
                  published_ports=False,source_sha256={n:gate.RUNTIME[n] for n in ['sales-network.php','includes/class-sn-maintenance.php','includes/class-sn-plugin.php','includes/class-sn-customer-portal.php']})
        (root/'access.json').write_text(json.dumps(data))
        for name in ['maintenance-admin.png','maintenance-mobile.png']:(root/name).write_bytes(b'\x89PNG\r\n\x1a\n'+b'x'*1200)
        return data
    def verify(self,root):
        with patch.object(gate,'git',return_value=b'a'*40),patch.object(gate,'payload_matches_revision',return_value=True):gate.verify_output(root,'a'*40)
    def test_exact_runtime_and_changed_missing_extra_rejected(self):
        members=self.members()
        with patch.object(gate,'committed_members',return_value=members):self.assertTrue(gate.payload_matches_revision('a'*40))
        for name,kind in [('sales-network-v4/includes/class-sn-maintenance.php','changed'),('sales-network-v4/includes/class-sn-plugin.php','missing'),('sales-network-v4/includes/unknown.php','extra')]:
            bad=dict(members)
            if kind=='missing':bad.pop(name)
            else:bad[name]=b'<?php changed'
            with self.subTest(kind=kind),patch.object(gate,'committed_members',return_value=bad):self.assertFalse(gate.payload_matches_revision('a'*40))
    def test_profile_only_cannot_bless_new_runtime(self):
        members=self.members();members['sales-network-v4/includes/class-sn-maintenance.php']+=b'changed'
        forged={n.removeprefix('sales-network-v4/'):hashlib.sha256(b).hexdigest() for n,b in members.items()}
        with patch.object(gate,'RUNTIME',forged),patch.object(gate,'committed_members',return_value=members):self.assertFalse(gate.payload_matches_revision('a'*40))
    def test_scope_base_paths_and_validation_bytes_bound(self):
        paths=set(gate.PROFILE['changed_paths']);reader=lambda _,spec:historical(spec.split(':',1)[1])
        with patch.object(gate,'git',side_effect=reader),patch.object(gate,'payload_matches_revision',return_value=True):
            self.assertTrue(gate.scope(gate.BASE,'a'*40,paths))
            self.assertFalse(gate.scope('b'*40,'a'*40,paths));self.assertFalse(gate.scope(gate.BASE,'a'*40,paths|{'unknown.php'}))
        with patch.object(gate,'git',return_value=b'wrong'),patch.object(gate,'payload_matches_revision',return_value=True):self.assertFalse(gate.scope(gate.BASE,'a'*40,paths))
    def test_complete_native_proof(self):
        with tempfile.TemporaryDirectory() as folder:root=Path(folder);self.fixture(root);self.verify(root)
    def test_missing_stale_incomplete_unsafe_native_proof_rejected(self):
        for key,value in [('passed',False),('synthetic',False),('version','2.0.252'),('merge','b'*40),('package_sha256','0'*64),('unit_assertions',63),('http_ui_assertions',77),('real_gateway_calls',1),('real_gateway_calls',False),('real_email_sms_sent',True),('production_touched',True),('callback_receipts',2),('network_internal',False),('readonly_source',False),('role_caps_preserved',False),('installed_from_candidate_zip',False),('upgrade_rollback_verified',False),('published_ports',True),('source_sha256',{})]:
            with self.subTest(key=key),tempfile.TemporaryDirectory() as folder:
                root=Path(folder);row=self.fixture(root);row[key]=value;(root/'access.json').write_text(json.dumps(row))
                with self.assertRaises(ValueError):self.verify(root)
        for name in ['access.json','maintenance-admin.png','maintenance-mobile.png']:
            with self.subTest(name=name),tempfile.TemporaryDirectory() as folder:
                root=Path(folder);self.fixture(root);(root/name).unlink()
                with self.assertRaises((ValueError,FileNotFoundError)):self.verify(root)
    def test_every_prior_finance_hr_ledger_access_merge_export_gate_retained(self):
        with patch.object(gate.prior,'verify_hr_output') as previous:
            gate.verify_hr_output('test-output','a'*40)
            previous.assert_called_once_with('test-output','a'*40,runtime=gate.RUNTIME,payload_verifier=gate.payload_matches_revision,version='2.0.253',runtime_sha256=gate.RUNTIME_SHA256,package_sha256=gate.PACKAGE_SHA256)
        with patch.object(gate.prior,'verify_hr_output',side_effect=ValueError('retained failure')):
            with self.assertRaisesRegex(ValueError,'retained failure'):gate.verify_hr_output('test-output','a'*40)
    def test_maintenance_job_requires_actual_test_and_verification_steps(self):
        names=['Verify exact candidate before provisioning','Install exact ZIP, test access and rehearse rollback without external network','Verify exact maintenance evidence']
        job=dict(name='Maintenance access and installation regression',conclusion='success',steps=[dict(name=n,conclusion='success') for n in names])
        self.assertTrue(orchestrator.maintenance_job_passed([job]))
        self.assertFalse(orchestrator.maintenance_job_passed([job,job]))
        for i in range(len(names)):
            bad=json.loads(json.dumps(job));bad['steps'][i]['conclusion']='skipped';self.assertFalse(orchestrator.maintenance_job_passed([bad]))
    def test_maintenance_summary_cannot_ignore_failed_job(self):
        self.assertEqual(orchestrator.JOBS['maintenance-access'],'maintenance')
        text=(ROOT/'.github/workflows/ci.yml').read_text()
        self.assertIn('finance, campaign-ui, hr-native, maintenance]',text)
        self.assertIn("needs.plan.outputs.maintenance == 'true'",text)
        self.assertIn('scripts/maintenance_ci.py verify',text)

    def test_summary_requires_maintenance_success_for_the_current_revision(self):
        expected=dict(pr=5,target='main',base='b'*40,head='c'*40,merge='a'*40)
        plan=dict(**expected,risk='HIGH',reasons=[],domains=[],maintenance=True,finance=True,hr_native=True,campaign_ui=False,
                  suites={**{key:'REQUIRED' for key in orchestrator.SUITES},'maintenance-access':'REQUIRED'})
        jobs={n:'success' for n in ['syntax','documentation','secrets','stable-pr-boundary','plan','finance','hr-native','maintenance']}
        def result():return orchestrator.outcome(plan,expected,expected,jobs,'https://github.com/example/repo/actions/runs/1',matrix_verified=True,hr_verified=True)
        self.assertEqual(result()['status'],'READY FOR MERGE CHECK')
        for state in ['failure','skipped','cancelled',None]:
            jobs['maintenance']=state;self.assertEqual(result()['status'],'BLOCKED')
        jobs['maintenance']='success';plan['suites'].pop('maintenance-access');self.assertEqual(result()['status'],'BLOCKED')

    def test_nested_report_tracking_and_editor_runners_require_exact_maintenance_payload(self):
        for name in ['scripts/test-invoice-reporting.sh','scripts/test-payment-tracking.sh','scripts/test-prepayment-edit.sh']:
            text=(ROOT/name).read_text();authorization=text.splitlines()[8]
            self.assertIn('scripts/maintenance_ci.py authorize --revision "$GITHUB_SHA"',authorization)
            self.assertIn('scripts/invoice_export_ci.py authorize --revision "$GITHUB_SHA"',authorization)
            self.assertIn('test "$(git rev-parse HEAD)" = "$GITHUB_SHA"',text)
            self.assertLess(text.index('scripts/maintenance_ci.py'),text.index('mktemp -d'))
