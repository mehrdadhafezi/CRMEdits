"""Exact maintenance release; additive proof over every retained 252 gate."""
import argparse
import hashlib
import json
from pathlib import Path
from package import committed_members
from risk_report import git
import invoice_export_ci as prior

PROFILE = json.loads(Path(__file__).with_name('maintenance_profile.json').read_text())
BASE = PROFILE['base']
VALIDATION = {row['path']:row['sha256'] for row in PROFILE['validation_files']}
VERSION = '2.0.253'
RUNTIME = {r['path']: r['sha256'] for r in PROFILE['runtime']}
RUNTIME_SHA256 = 'e91ebe0573a96a9906a8870c7d134520ad14382c96a2f79fa6db53035ebcdd76'
PACKAGE_SHA256 = '3d4cf1f1011605860ebf2e2b032df1a8e16ab18309eee6160fcc05d17e7016a2'


def payload_matches_revision(revision):
    actual = {n.removeprefix('sales-network-v4/'): hashlib.sha256(b).hexdigest()
              for n, b in committed_members(Path.cwd(), revision).items()}
    return (len(actual) == 130 and actual == RUNTIME
            and PROFILE.get('package_sha256') == PACKAGE_SHA256
            and hashlib.sha256(json.dumps(actual, sort_keys=True, separators=(',', ':')).encode()).hexdigest() == RUNTIME_SHA256)


def scope(base, head, paths):
    return (base == BASE and set(paths) == set(PROFILE['changed_paths'])
            and payload_matches_revision(head)
            and all(hashlib.sha256(git('show', head + ':' + name)).hexdigest() == digest
                    for name, digest in VALIDATION.items()))


def verify_output(output, revision, *, runtime=None, version=VERSION, package_sha256=None, payload_verifier=None):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
    PACKAGE_SHA256 = package_sha256 or globals()['PACKAGE_SHA256']
    payload_verifier = payload_verifier or payload_matches_revision
    root = Path(output)
    row = json.loads((root / 'access.json').read_text())
    if (row.get('passed') is not True or row.get('synthetic') is not True
            or row.get('version') != VERSION or row.get('merge') != revision
            or row.get('package_sha256') != PACKAGE_SHA256
            or row.get('unit_assertions') != 64 or row.get('http_ui_assertions') != 78
            or type(row.get('real_gateway_calls')) is not int or row['real_gateway_calls'] != 0 or row.get('real_email_sms_sent') is not False
            or row.get('production_touched') is not False or row.get('callback_receipts') != 1):
        raise ValueError('Missing, stale or incomplete maintenance access proof')
    for flag in ['network_internal','readonly_source','role_caps_preserved','installed_from_candidate_zip','upgrade_rollback_verified']:
        if row.get(flag) is not True:raise ValueError('Missing maintenance isolation/lifecycle proof: '+flag)
    if row.get('published_ports') is not False:
        raise ValueError('Maintenance harness must not expose a host port')
    expected={n:RUNTIME[n] for n in ['sales-network.php','includes/class-sn-maintenance.php','includes/class-sn-plugin.php','includes/class-sn-customer-portal.php']}
    if row.get('source_sha256') != expected:raise ValueError('Wrong maintenance sources tested')
    for name in ['maintenance-admin.png','maintenance-mobile.png']:
        picture=root/name
        if not picture.is_file() or picture.stat().st_size<1000 or picture.read_bytes()[:8]!=b'\x89PNG\r\n\x1a\n':
            raise ValueError('Missing maintenance UI proof')
    if git('rev-parse','HEAD').decode().strip()!=revision or not payload_verifier(revision):
        raise ValueError('Maintenance installation differs from checkout')


export_unit_assertions = prior.export_unit_assertions

def verify_hr_output(output, revision, *, runtime=None, version=VERSION, runtime_sha256=None, package_sha256=None, payload_verifier=None):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
    RUNTIME_SHA256 = runtime_sha256 or globals()['RUNTIME_SHA256']
    PACKAGE_SHA256 = package_sha256 or globals()['PACKAGE_SHA256']
    payload_verifier = payload_verifier or payload_matches_revision
    prior.verify_hr_output(output, revision, runtime=RUNTIME, payload_verifier=payload_verifier,
                           version=VERSION, runtime_sha256=RUNTIME_SHA256, package_sha256=PACKAGE_SHA256)


if __name__ == '__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('mode',choices=['authorize','unit-output','lifecycle-inputs','verify'])
    parser.add_argument('--revision');parser.add_argument('--output');parser.add_argument('--log')
    args=parser.parse_args()
    if args.mode=='authorize':raise SystemExit(0 if args.revision and payload_matches_revision(args.revision) else 1)
    if args.mode=='unit-output':prior.write_unit_output(args.log,args.output,runtime=RUNTIME,version=VERSION)
    elif args.mode=='lifecycle-inputs':prior.prior.lifecycle_inputs(args.output,version=VERSION)
    else:verify_output(args.output,args.revision)
