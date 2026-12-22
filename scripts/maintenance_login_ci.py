"""Exact renamed-login fix; original maintenance and financial gates stay mandatory."""
import argparse,hashlib,json
from pathlib import Path
from package import committed_members
from risk_report import git
import maintenance_ci as prior
import invoice_merge_ci
PROFILE=json.loads(Path(__file__).with_name('maintenance_login_profile.json').read_text())
BASE=PROFILE['base'];VERSION='2.0.254'
RUNTIME={r['path']:r['sha256'] for r in PROFILE['runtime']}
VALIDATION={r['path']:r['sha256'] for r in PROFILE['validation_files']}
RUNTIME_SHA256='4e6cb167ab7baf62933af56a647cbfb3c0645be6b68530623ee1816ffdd5748c'
PACKAGE_SHA256='564b3f8440267402a99c28312578799a279a259dd6a54c7245840ac31ead0e36'
DEPENDENCY_SHA256='7b1bd2ed0012b564141e91ca7cab95b673a12e15fb1648013b0a231ebdea8009'

def payload_matches_revision(revision):
    actual={n.removeprefix('sales-network-v4/'):hashlib.sha256(b).hexdigest() for n,b in committed_members(Path.cwd(),revision).items()}
    return (len(actual)==130 and actual==RUNTIME and PROFILE.get('package_sha256')==PACKAGE_SHA256
            and hashlib.sha256(json.dumps(actual,sort_keys=True,separators=(',',':')).encode()).hexdigest()==RUNTIME_SHA256)

def scope(base,head,paths):
    return (base==BASE and set(paths)==set(PROFILE['changed_paths']) and payload_matches_revision(head)
            and all(hashlib.sha256(git('show',head+':'+n)).hexdigest()==v for n,v in VALIDATION.items()))

def verify_output(output,revision):
    prior.verify_output(output,revision,runtime=RUNTIME,version=VERSION,package_sha256=PACKAGE_SHA256,payload_verifier=payload_matches_revision)
    root=Path(output);row=json.loads((root/'renamed-result.json').read_text());baseline=json.loads((root/'renamed-baseline.json').read_text())
    if (row.get('passed') is not True or row.get('version')!=VERSION or row.get('merge')!=revision
        or row.get('package_sha256')!=PACKAGE_SHA256 or row.get('assertions')!=54 or row.get('unit_assertions')!=23
        or row.get('dependency_version')!='1.9.23' or row.get('dependency_sha256')!=DEPENDENCY_SHA256
        or type(row.get('real_gateway_calls')) is not int or row['real_gateway_calls']!=0
        or row.get('real_email_sms_sent') is not False or row.get('production_touched') is not False):raise ValueError('Incomplete or wrong renamed-login proof')
    for key in ['index_php_route','fresh_admin','fresh_selected','unlisted_denied','remove_revokes_session','logout_login_roundtrip','real_plugin','synthetic','baseline_reproduced_253_503','financial_state_unchanged']:
        if row.get(key) is not True:raise ValueError('Missing renamed-login proof: '+key)
    if (baseline.get('passed') is not True or baseline.get('version')!='2.0.253' or baseline.get('status')!=503 or baseline.get('index_php_route') is not True):raise ValueError('Original lockout not reproduced')
    picture=root/'renamed-admin.png'
    if not picture.is_file() or picture.stat().st_size<1000 or picture.read_bytes()[:8]!=b'\x89PNG\r\n\x1a\n':raise ValueError('Missing actual administrator settings proof')

def verify_hr_output(output,revision):
    prior.verify_hr_output(output,revision,runtime=RUNTIME,version=VERSION,runtime_sha256=RUNTIME_SHA256,package_sha256=PACKAGE_SHA256,payload_verifier=payload_matches_revision)

export_unit_assertions=prior.export_unit_assertions
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('mode',choices=['authorize','verify','unit-output','lifecycle-inputs']);p.add_argument('--revision');p.add_argument('--output');p.add_argument('--log');a=p.parse_args()
    if a.mode=='authorize':raise SystemExit(0 if a.revision and payload_matches_revision(a.revision) else 1)
    if a.mode=='verify':verify_output(a.output,a.revision)
    elif a.mode=='unit-output':prior.prior.write_unit_output(a.log,a.output,runtime=RUNTIME,version=VERSION)
    else:invoice_merge_ci.lifecycle_inputs(a.output,version=VERSION)
