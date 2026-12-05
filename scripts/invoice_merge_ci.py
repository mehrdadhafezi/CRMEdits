"""Exact canonical-merge candidate; retain every prior native gate."""
import argparse
import hashlib
import json
from pathlib import Path
from package import committed_members
from risk_report import git
import stage_case_ci as prior

PROFILE = json.loads(Path(__file__).with_name('invoice_merge_profile.json').read_text())
BASE = PROFILE['base']
VERSION = '2.0.249'
RUNTIME = {row['path']: row['sha256'] for row in PROFILE['runtime']}


def payload_matches_revision(revision):
    actual = committed_members(Path.cwd(), revision)
    return (len(actual) == 128 and {n.removeprefix('sales-network-v4/'): hashlib.sha256(b).hexdigest()
                                  for n, b in actual.items()} == RUNTIME)


def scope(base, head, paths):
    return (base == BASE and set(paths) == set(PROFILE['changed_paths'])
            and payload_matches_revision(head)
            and all(hashlib.sha256(git('show', head + ':' + name)).hexdigest() == digest
                    for name, digest in PROFILE['validation_files'].items()))


def verify_hr_output(output, merge, *, runtime=None, payload_verifier=None, version=VERSION):
    # Later exact profiles retain this complete gate with their own immutable payload.
    RUNTIME = runtime or globals()['RUNTIME']
    VERSION = version
    payload_verifier = payload_verifier or payload_matches_revision
    prior.verify_hr_output(output, merge, runtime=RUNTIME,
                           payload_verifier=payload_verifier, version=VERSION)
    root = Path(output) / 'invoice-merge'
    native = json.loads((root / 'merge-native.json').read_text())
    browser = json.loads((root / 'merge-browser.json').read_text())
    isolation = json.loads((root / 'isolation.json').read_text())
    revision = json.loads((root / 'revision.json').read_text())
    digest = hashlib.sha256(json.dumps(RUNTIME, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
    if (native.get('passed') is not True or native.get('assertions', 0) < 72
            or native.get('real_wordpress_mysql') is not True or native.get('synthetic') is not True
            or native.get('production_touched') is not False or native.get('version') != VERSION
            or native.get('runtime_sha256') != digest):
        raise ValueError('Canonical merge native proof missing or wrong runtime')
    if (browser.get('passed') is not True or browser.get('assertions', 0) < 34
            or browser.get('http') is not True or browser.get('desktop_mobile') is not True
            or browser.get('synthetic') is not True or browser.get('production_touched') is not False):
        raise ValueError('Canonical merge authenticated HTTP/browser proof missing')
    if not all(isolation.get(k) is True for k in ['synthetic', 'network_internal', 'readonly_source', 'installed_from_candidate_zip']):
        raise ValueError('Canonical merge isolation proof missing')
    if isolation.get('published_ports') is not False or revision != {'merge': merge, 'runtime_sha256': digest}:
        raise ValueError('Canonical merge revision or network isolation mismatch')
    for width in [1440, 390]:
        if (root / f'merge-history-{width}.png').stat().st_size < 1000:
            raise ValueError('Missing canonical merge viewport proof')
    if git('rev-parse', 'HEAD').decode().strip() != merge or not payload_verifier(merge):
        raise ValueError('Canonical merge source changed after testing')
    (root / 'verified.json').write_text(json.dumps({'merge': merge, 'version': VERSION,
        'runtime_sha256': digest, 'all_retained_gates': True, 'synthetic': True}) + '\n')


def lifecycle_inputs(output, version=VERSION):
    prior.prior.gateway.finance.trace.lifecycle_inputs(output, version=version)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('mode', choices=['authorize', 'lifecycle-inputs'])
    parser.add_argument('--revision')
    parser.add_argument('--output')
    args = parser.parse_args()
    if args.mode == 'authorize':
        raise SystemExit(0 if args.revision and payload_matches_revision(args.revision) else 1)
    if not args.output:
        raise ValueError('Output required')
    lifecycle_inputs(args.output)
