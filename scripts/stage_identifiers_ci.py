"""Exact 2.0.250 identity profile; every previous financial/native gate is retained."""
import argparse
import hashlib
import json
from pathlib import Path
import re

from package import committed_members
from risk_report import git
import invoice_merge_ci as prior
from gateway_manual_ci import completed

PROFILE = json.loads(Path(__file__).with_name('stage_identifiers_profile.json').read_text())
BASE = PROFILE['base']
VERSION = '2.0.250'
RUNTIME = {row['path']: row['sha256'] for row in PROFILE['runtime']}
# Independent pin to the already installed/tested ZIP payload; changing the profile
# alone cannot bless a different installation payload.
RUNTIME_SHA256 = '19cfc5666e388fc3898e01ee118b74a382df9a55906dd26682c90c82c1253630'
PACKAGE_SHA256 = '63646d81aceb57f6e413e6fad70236f908253a055ba3d265921a9e6cc50f7231'


def payload_matches_revision(revision):
    actual = {name.removeprefix('sales-network-v4/'): hashlib.sha256(body).hexdigest()
              for name, body in committed_members(Path.cwd(), revision).items()}
    return (PROFILE.get('package_sha256') == PACKAGE_SHA256 and len(actual) == 128 and actual == RUNTIME and
            hashlib.sha256(json.dumps(actual, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
            == RUNTIME_SHA256)


def scope(base, head, paths):
    return (base == BASE and set(paths) == set(PROFILE['changed_paths'])
            and payload_matches_revision(head)
            and all(hashlib.sha256(git('show', head + ':' + name)).hexdigest() == digest
                    for name, digest in PROFILE['validation_files'].items()))


def verify_identity_output(output):
    root = Path(output)
    unit = completed(root, 'stage-identifiers-unit.json', 31)
    native = completed(root, 'stage-identifiers-native.json', 29)
    browser = completed(root, 'stage-identifiers-browser.json', 20)
    for row in [unit, native, browser]:
        if row.get('version') != VERSION or row.get('production_touched') is not False:
            raise ValueError('Identity evidence version/isolation mismatch')
        if type(row.get('real_provider_calls')) is not int or row['real_provider_calls'] != 0:
            raise ValueError('Identity proof must use synthetic provider responses')
    for row in [unit, native]:
        if row.get('model_sha256') != RUNTIME['includes/class-sn-payment-transactions.php']:
            raise ValueError('Wrong payment identity model tested')
    if native.get('core_sha256') != RUNTIME['includes/class-sn-plugin.php']:
        raise ValueError('Wrong identity controller tested')
    for flag in ['real_wordpress_mysql', 'real_controllers', 'actual_csv_export',
                 'scope_nonce_negative', 'financial_rows_unchanged']:
        if native.get(flag) is not True:
            raise ValueError('Missing native identity proof: ' + flag)
    if (browser.get('component_browser') is not True or browser.get('desktop_mobile') is not True
            or browser.get('http_transport') != 'mocked synthetic DTO'):
        raise ValueError('Missing bounded synthetic identity component proof')
    for field, name in [('model_js_sha256', 'payment-transactions.js'),
                        ('review_js_sha256', 'receipt-review.js')]:
        if browser.get(field) != RUNTIME['assets/js/' + name]:
            raise ValueError('Wrong identity UI tested: ' + field)
    for width in [1440, 390]:
        picture = root / ('stage-identities-%d.png' % width)
        if not picture.is_file() or picture.stat().st_size < 1000 or picture.read_bytes()[:8] != b'\x89PNG\r\n\x1a\n':
            raise ValueError('Missing identity viewport proof')


def verify_hr_output(output, merge):
    # This includes all prior Finance, access, ledger, MIS, lifecycle, historical
    # merge and authenticated HTTP/browser checks. New evidence is additive.
    prior.verify_hr_output(output, merge, runtime=RUNTIME,
                           payload_verifier=payload_matches_revision, version=VERSION)
    verify_identity_output(output)
    if git('rev-parse', 'HEAD').decode().strip() != merge or not payload_matches_revision(merge):
        raise ValueError('Identity candidate changed after testing')
    (Path(output) / 'stage-identifiers-verified.json').write_text(json.dumps({
        'version': VERSION, 'merge': merge, 'runtime_sha256': RUNTIME_SHA256,
        'all_retained_gates': True, 'synthetic': True}) + '\n')


def write_unit_output(log, output):
    text = Path(log).read_text()
    if len(re.findall(r'^PASS ', text, re.M)) != 31 or 'STAGE_IDENTITY_TOTAL 31' not in text.splitlines():
        raise ValueError('Incomplete identifier unit log')
    model = Path('includes/class-sn-payment-transactions.php').read_bytes()
    digest = hashlib.sha256(model).hexdigest()
    if digest != RUNTIME['includes/class-sn-payment-transactions.php']:
        raise ValueError('Wrong unit source')
    Path(output).write_text(json.dumps({'passed': True, 'synthetic': True, 'assertions': 31,
        'version': VERSION, 'model_sha256': digest, 'production_touched': False,
        'real_provider_calls': 0}, indent=2) + '\n')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('mode', choices=['authorize', 'lifecycle-inputs', 'unit-output'])
    parser.add_argument('--revision')
    parser.add_argument('--output')
    parser.add_argument('--log')
    args = parser.parse_args()
    if args.mode == 'authorize':
        raise SystemExit(0 if args.revision and payload_matches_revision(args.revision) else 1)
    if not args.output:
        raise ValueError('Output required')
    if args.mode == 'unit-output':
        if not args.log:
            raise ValueError('Unit log required')
        write_unit_output(args.log, args.output)
    else:
        prior.lifecycle_inputs(args.output, version=VERSION)
