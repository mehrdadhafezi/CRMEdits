"""Exact export candidate: fail closed and retain the complete financial gate."""
import hashlib,json,subprocess,sys,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
ROOT=Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'scripts'))
import invoice_export_ci as gate
import fast_track_ci

BASE_252='4d74b01e2dd421d74d849e080cae33ec0da13c50'
def historical(name):return subprocess.check_output(['git','show',BASE_252+':'+name],cwd=ROOT)

class InvoiceExportProofTests(unittest.TestCase):
    def members(self):return {'sales-network-v4/'+n:historical(n) for n in gate.RUNTIME}
    def test_unit_summary_is_not_an_additional_assertion(self):
        text='PASS synthetic\n'*96+'PASS 63 invoice financial reporting checks\nEXPORT_BATCH_TOTAL 33\n'
        self.assertEqual(gate.export_unit_assertions(text),96)
        for bad in [text.replace('PASS synthetic\n','',1),text.replace('EXPORT_BATCH_TOTAL 33','EXPORT_BATCH_TOTAL 32'),text+'PASS 63 invoice financial reporting checks\n']:
            with self.assertRaises(ValueError):gate.export_unit_assertions(bad)
    def test_exact_payload_and_missing_extra_changed_members(self):
        members=self.members()
        with patch.object(gate,'committed_members',return_value=members):self.assertTrue(gate.payload_matches_revision('a'*40))
        for kind in ['changed','missing','extra']:
            bad=dict(members)
            if kind=='changed':bad['sales-network-v4/sales-network.php']+=b'changed'
            if kind=='missing':bad.pop('sales-network-v4/sales-network.php')
            if kind=='extra':bad['sales-network-v4/includes/unknown.php']=b'<?php'
            with self.subTest(kind=kind),patch.object(gate,'committed_members',return_value=bad):self.assertFalse(gate.payload_matches_revision('a'*40))
    def test_profile_only_cannot_bless_new_bytes_or_archive(self):
        members=self.members();members['sales-network-v4/sales-network.php']+=b'changed'
        forged={n.removeprefix('sales-network-v4/'):hashlib.sha256(b).hexdigest() for n,b in members.items()}
        with patch.object(gate,'committed_members',return_value=members),patch.object(gate,'RUNTIME',forged):self.assertFalse(gate.payload_matches_revision('a'*40))
        with patch.dict(gate.PROFILE,{'package_sha256':'0'*64}),patch.object(gate,'committed_members',return_value=self.members()):self.assertFalse(gate.payload_matches_revision('a'*40))
    def test_scope_pins_base_full_paths_and_validation_bytes(self):
        paths=set(gate.PROFILE['changed_paths'])
        reader=lambda _,spec:historical(spec.split(':',1)[1])
        with patch.object(gate,'payload_matches_revision',return_value=True),patch.object(gate,'git',side_effect=reader):
            self.assertTrue(gate.scope(gate.BASE,'a'*40,paths))
            self.assertFalse(gate.scope('b'*40,'a'*40,paths))
            self.assertFalse(gate.scope(gate.BASE,'a'*40,paths|{'unknown.php'}))
            self.assertFalse(gate.scope(gate.BASE,'a'*40,paths-{'sales-network.php'}))
        with patch.object(gate,'payload_matches_revision',return_value=True),patch.object(gate,'git',return_value=b'changed'):self.assertFalse(gate.scope(gate.BASE,'a'*40,paths))
    def fixture(self,root):
        common=dict(passed=True,synthetic=True,production_touched=False,version=gate.VERSION)
        rows={
          'invoice-export/export.json':dict(common,assertions=96,added_assertions=33,merge='a'*40,runtime_sha256=gate.RUNTIME_SHA256,package_sha256=gate.PACKAGE_SHA256,rows=6006,columns=37,byte_identical_csv=True,full_row_count=True,unique_invoice_ids=True,bounded_ledger=True,external_network_blocked=True),
          'invoice-export/mail.json':dict(common,assertions=46,unit_assertions=27,real_mail_sent=False,network_internal=True,published_ports=False,readonly_source=True,source_sha256={n:gate.RUNTIME[n] for n in ['sales-network.php','includes/class-sn-placeholder-email-guard.php']}),
          'invoice-merge/merge-native.json':dict(common,assertions=89,export_batch_assertions=17),
        }
        for name,value in rows.items():
            p=root/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(json.dumps(value))
        return rows
    def test_complete_extra_evidence_is_required(self):
        with tempfile.TemporaryDirectory() as folder:root=Path(folder);self.fixture(root);gate.verify_export_output(root,'a'*40)
        for name in ['invoice-export/export.json','invoice-export/mail.json','invoice-merge/merge-native.json']:
            with self.subTest(name=name),tempfile.TemporaryDirectory() as folder:
                root=Path(folder);self.fixture(root);(root/name).unlink()
                with self.assertRaises((ValueError,FileNotFoundError)):gate.verify_export_output(root,'a'*40)
    def test_forged_incomplete_or_unsafe_evidence_is_rejected(self):
        changes=[('invoice-export/export.json',k,v) for k,v in [('assertions',95),('added_assertions',32),('version','2.0.250'),('merge','b'*40),('runtime_sha256','0'*64),('package_sha256','0'*64),('rows',6005),('columns',36),('production_touched',True),('byte_identical_csv',False),('unique_invoice_ids',False),('bounded_ledger',False),('full_row_count',False),('external_network_blocked',False)]]
        changes += [('invoice-export/mail.json',k,v) for k,v in [('assertions',45),('unit_assertions',26),('real_mail_sent',True),('network_internal',False),('published_ports',True),('readonly_source',False),('source_sha256',{})]]
        changes += [('invoice-merge/merge-native.json','export_batch_assertions',16)]
        for name,key,value in changes:
            with self.subTest(name=name,key=key),tempfile.TemporaryDirectory() as folder:
                root=Path(folder);rows=self.fixture(root);rows[name][key]=value;(root/name).write_text(json.dumps(rows[name]))
                with self.assertRaises(ValueError):gate.verify_export_output(root,'a'*40)
    def test_prior_financial_access_and_merge_gate_is_called_and_cannot_be_overridden(self):
        with tempfile.TemporaryDirectory() as folder:
            root=Path(folder)
            with patch.object(gate.prior,'verify_hr_output') as prior,patch.object(gate,'verify_identity_output'),patch.object(gate,'verify_export_output'),patch.object(gate,'git',return_value=b'a'*40),patch.object(gate,'payload_matches_revision',return_value=True):
                gate.verify_hr_output(root,'a'*40)
                prior.assert_called_once_with(root,'a'*40,runtime=gate.RUNTIME,payload_verifier=gate.payload_matches_revision,version='2.0.252')
            with patch.object(gate.prior,'verify_hr_output',side_effect=ValueError('retained failure')):
                with self.assertRaisesRegex(ValueError,'retained failure'):gate.verify_hr_output(root,'a'*40)
    def test_high_change_requires_all_financial_domains_and_native_gate(self):
        paths=[dict(path=n,reason='export correction') for n in gate.PROFILE['changed_paths']]
        selection=dict(risk='HIGH',base_sha=gate.BASE,head_sha='a'*40,target='main',affected_domains=['shared','finance','reporting','access','ledger','schema','mis','ui'],changed_files=paths,tests=[dict(id=n,applicability='REQUIRED') for n in fast_track_ci.SUITES])
        with patch.object(gate,'scope',return_value=True):plan=fast_track_ci.make_plan(dict(base=gate.BASE,head='a'*40,target='main'),'c'*40,selection)
        self.assertTrue(plan['finance'] and plan['hr_native'] and plan['finance_review']);self.assertFalse(plan['tooling_only'])
        for n in ['finance','reporting','access','ledger','schema','mis','ui']:self.assertEqual(plan['suites'][n],'REQUIRED')
    def test_all_previous_phase_commands_and_finance_matrix_are_preserved(self):
        old=subprocess.check_output(['git','show','2154925384cbaf8a56d1e3525c419d1998b56d98:scripts/test-hr-integration.sh'],cwd=ROOT).decode()
        now=(ROOT/'scripts/test-hr-integration.sh').read_text(encoding='utf-8')
        before=[x.strip() for x in old.splitlines() if x.lstrip().startswith('phase ')]
        after=[x.strip() for x in now.splitlines() if x.lstrip().startswith('phase ')]
        self.assertEqual([x for x in after if x in before],before)
        for name in ['scripts/test-finance-integration.sh','.github/workflows/finance-integration.yml']:
            self.assertEqual((ROOT/name).read_bytes(),subprocess.check_output(['git','show','2154925384cbaf8a56d1e3525c419d1998b56d98:'+name],cwd=ROOT))
    def test_runtime_equals_previously_tested_payload(self):
        self.assertEqual(len(gate.RUNTIME),129)
        self.assertEqual(gate.RUNTIME_SHA256,'e6f714f7d690289e8220babf106f0394fd58990f0b3961ec0c70dc42eba4fe59')
        self.assertEqual(gate.PACKAGE_SHA256,'3251e5caee62960c3a38034bdd0579035900759a674bc3391e57a718d06df474')

if __name__=='__main__':unittest.main()
