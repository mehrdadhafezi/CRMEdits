"""Exact 2.0.252 invoice-export profile; every prior financial/native gate is retained."""
import argparse
import hashlib
import json
from pathlib import Path
import re

from package import committed_members
from risk_report import git
import invoice_merge_ci as prior
from gateway_manual_ci import completed

PROFILE = json.loads(Path(__file__).with_name('invoice_export_profile.json').read_text())
BASE = PROFILE['base']
VERSION = '2.0.252'
RUNTIME = {row['path']: row['sha256'] for row in PROFILE['runtime']}
# Independent pin to the already installed/tested ZIP payload; changing the profile
# alone cannot bless a different installation payload.
RUNTIME_SHA256 = 'e6f714f7d690289e8220babf106f0394fd58990f0b3961ec0c70dc42eba4fe59'
PACKAGE_SHA256 = '3251e5caee62960c3a38034bdd0579035900759a674bc3391e57a718d06df474'


def payload_matches_revision(revision):
    actual = {name.removeprefix('sales-network-v4/'): hashlib.sha256(body).hexdigest()
              for name, body in committed_members(Path.cwd(), revision).items()}
    return (PROFILE.get('package_sha256') == PACKAGE_SHA256 and len(actual) == 129 and actual == RUNTIME and
            hashlib.sha256(json.dumps(actual, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
            == RUNTIME_SHA256)


def scope(base, head, paths):
    return (base == BASE and set(paths) == set(PROFILE['changed_paths'])
            and payload_matches_revision(head)
            and all(hashlib.sha256(git('show', head + ':' + name)).hexdigest() == digest
                    for name, digest in PROFILE['validation_files'].items()))


def verify_identity_output(output, *, runtime=None, version=VERSION):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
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


def verify_hr_output(output, merge, *, runtime=None, payload_verifier=None, version=VERSION, runtime_sha256=None, package_sha256=None):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
    RUNTIME_SHA256 = runtime_sha256 or globals()['RUNTIME_SHA256']
    payload_verifier = payload_verifier or payload_matches_revision
    # This includes all prior Finance, access, ledger, MIS, lifecycle, historical
    # merge and authenticated HTTP/browser checks. New evidence is additive.
    prior.verify_hr_output(output, merge, runtime=RUNTIME,
                           payload_verifier=payload_verifier, version=VERSION)
    verify_identity_output(output, runtime=RUNTIME, version=VERSION)
    verify_export_output(output, merge, runtime=RUNTIME, version=VERSION, runtime_sha256=RUNTIME_SHA256, package_sha256=package_sha256)
    if git('rev-parse', 'HEAD').decode().strip() != merge or not payload_verifier(merge):
        raise ValueError('Identity candidate changed after testing')
    (Path(output) / 'invoice-export-verified.json').write_text(json.dumps({
        'version': VERSION, 'merge': merge, 'runtime_sha256': RUNTIME_SHA256,
        'all_retained_gates': True, 'synthetic': True}) + '\n')


def export_unit_assertions(text):
    lines = text.splitlines()
    # The existing suite prints its 63-check summary with a PASS prefix too.
    if (lines.count('PASS 63 invoice financial reporting checks') != 1
            or lines.count('EXPORT_BATCH_TOTAL 33') != 1
            or sum(line.startswith('PASS ') for line in lines) != 97):
        raise ValueError('Incomplete bounded export unit log')
    return 96


def verify_export_output(output, merge, *, runtime=None, version=VERSION, runtime_sha256=None, package_sha256=None):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
    RUNTIME_SHA256 = runtime_sha256 or globals()['RUNTIME_SHA256']
    PACKAGE_SHA256 = package_sha256 or globals()['PACKAGE_SHA256']
    root = Path(output)
    row = completed(root / 'invoice-export', 'export.json', 96)
    mail = completed(root / 'invoice-export', 'mail.json', 46)
    historical = completed(root / 'invoice-merge', 'merge-native.json', 89)
    for flag in ['byte_identical_csv', 'full_row_count', 'unique_invoice_ids', 'bounded_ledger', 'external_network_blocked']:
        if row.get(flag) is not True:
            raise ValueError('Missing bounded export proof: ' + flag)
    if (row.get('version') != VERSION or row.get('merge') != merge
            or row.get('runtime_sha256') != RUNTIME_SHA256 or row.get('package_sha256') != PACKAGE_SHA256
            or row.get('added_assertions') != 33 or row.get('rows') != 6006
            or row.get('columns') != 37 or row.get('production_touched') is not False):
        raise ValueError('Wrong export payload or incomplete full CSV proof')
    if historical.get('export_batch_assertions') != 17:
        raise ValueError('Merged-family export assertions required')
    if (mail.get('version') != VERSION or mail.get('real_mail_sent') is not False
            or mail.get('unit_assertions') != 27 or mail.get('network_internal') is not True
            or mail.get('published_ports') is not False or mail.get('readonly_source') is not True
            or mail.get('source_sha256') != {n: RUNTIME[n] for n in ['sales-network.php', 'includes/class-sn-placeholder-email-guard.php']}):
        raise ValueError('Current notification guard proof required')


def write_unit_output(log, output, *, runtime=None, version=VERSION):
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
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
