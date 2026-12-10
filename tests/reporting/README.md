# Invoice reporting regression

`invoice-financial.php` runs entirely in SQLite memory. It never boots WordPress,
uses a customer database, calls a provider, or writes operational data. Windows:

```powershell
php -n -d extension_dir=C:\php-8.4.4\ext -d extension=sqlite3 tests/reporting/invoice-financial.php
php -n -d extension_dir=C:\php-8.4.4\ext -d extension=sqlite3 tests/reporting/date-filters.php
php -n -d extension_dir=C:\php-8.4.4\ext -d extension=sqlite3 tests/payments/approval-visibility.php
node tests/reporting/manager-refresh.cjs
node tests/payments/approval-visibility-ui.cjs
```

Use the installed PHP extension directory on another machine. The new standalone
suite covers NULL statuses, partial receipts during follow-up, multiple/mixed
payments, unfinished gateway requests, reconciliation discrepancies, normalized
customer groups, more than 5000 invoices, prepared filters, selected ownership,
date rejection/Tehran conversion, export formula safety, numeric XLS cells,
permission/nonce rejection, SQL failure and unchanged financial fixture rows.

## Disposable native site only

`invoice-financial-native.php` is a **fixture installer** when explicitly passed
`setup`. It refuses environments without `SN_REPORTING_TEST_SANDBOX=true`,
`WP_ENVIRONMENT_TYPE=local`, and a DB matching `sn_reporting_<random>_test`.
These flags must only be defined in a newly allocated disposable synthetic site.
Never add them to an existing site, staging owner's database or customer clone.

The local verified runner uses existing Docker images, an internal network with
no published ports, a fresh temporary MySQL data filesystem and a new WordPress
volume. The candidate source and test code are mounted read-only. A test-only MU
plugin rejects WordPress HTTP and mail; Cron/updaters are disabled before plugin
activation. No credentials, configs, downloads or generated financial rows enter
the repository. `/evidence` is a private external scratch mount.

The image versions actually executed for this task are WordPress 7.1.4 / PHP
8.3.36 / MySQL 8.0.46. Browser: Playwright 1.56.1, matching the preinstalled
`mcr.microsoft.com/playwright:v1.56.1-noble` image. This separate local regression
does not change the pinned versions or guards of the existing Finance CI runner.

After fresh core installation, plugin activation, Tehran timezone selection and
admin bootstrap, run inside that new WordPress container:

```bash
php /tools/wp-cli.phar eval 'do_action("admin_init");' --user=synthetic_admin --path=/var/www/html --allow-root
php /tools/wp-cli.phar eval-file /var/www/html/wp-content/plugins/sales-network-v4/tests/reporting/invoice-financial-native.php setup --path=/var/www/html --allow-root
```

The source includes no WordPress/database installer. The operator must create the
guarded environment first. Admin bootstrap belongs before fixture creation:
legacy activation/init/admin-init may provision schema or normalize old data;
those lifecycle operations are not the report's read-only contract.

Run `invoice-financial-browser.cjs` using Node from an isolated browser container
on the **same internal network**, where `report-web` resolves only to this new
synthetic WordPress service. Mount Playwright at `/tooling/node_modules/playwright`,
tests read-only at `/tests`, and the same private scratch at `/evidence`:

```bash
node /tests/reporting/invoice-financial-browser.cjs /tooling/node_modules/playwright
```

The private scratch must have `private-state.json` with the synthetic admin's
`admin_password`; `setup` generates `private-reader.json` and `fixture.json`.
The browser logs in with actual WordPress cookies and exercises the actual admin
page, all four CSV/XLS handlers, page/export filter parity, formula and markup
escaping, numeric amount cells, anonymous/unrelated roles and copied/invalid
nonces. It captures synthetic desktop/mobile screenshots and a sanitized summary.
It never clicks payment approval, rejection or invoice mutation controls.

After browser execution, run the same native command with `verify` instead of
`setup`. It compares full invoice, payment, stage and wallet snapshots; on failure
only changed table/row/column names are printed. Raw snapshots and generated
credentials remain private and outside Git. Only sanitized evidence may be shared.

Clean up only the newly created, task-labelled containers, volume and network.
Do not prune Docker or touch containers belonging to another project.


## GitHub CI runner

For PR #25, `scripts/test-invoice-reporting.sh` provisions the above fixture only
on a GitHub-hosted runner after verifying the exact committed reporting payload.
It pins image digests, creates its own internal Docker network/volume/containers,
publishes no ports and mounts plugin source read-only. It runs the 63 memory,
85 browser/HTTP and 15 native snapshot checks, then copies only sanitized JSON
and desktop/mobile/financial-column PNGs into `test-results/hr/invoice-report`.
Private synthetic passwords, env config, raw snapshots and container inspection
never enter uploaded artifacts. Cleanup checks ownership labels before removal.

This suite runs after the complete existing HR/product/ledger/schema/MIS and
traceability/lifecycle regressions; all four Finance matrix entries remain
mandatory. `scripts/invoice_reporting_ci.py` accepts only the reviewed runtime
hashes/member set and task paths, checks current merge identity and requires all
older native evidence plus report evidence. Its six regression proof tests run
with the Fast-Track orchestration suite. It is not an operator for an existing
WordPress site and accepts no target host/database parameter.


## Local 2.0.252 bounded invoice export

The existing invoice CSV/XLS handler, columns, filters, authorization and atomic
`tmpfile()` download are preserved. Invoice pages first select a keyset of at
most 200 IDs (public report method ceiling 500), then aggregate only those
canonical invoice families. Source invoices and independent administrative
approvals remain part of the selected canonical family's financial history.
The report rechecks the original filter during projection and fills the page
if a row leaves that filter between reads. This is not a transaction snapshot
of the entire export; concurrent changes retain the existing export limitations.

The standalone regression includes the existing 63 reporting checks, compares
all columns against the exact trusted 2.0.251 report source for 12 filter cases,
checks bounded queries, traverses more than 5000 rows, and simulates a row leaving
its ownership filter. The old report stays in a private temporary file, outside
the runtime package; the test verifies its SHA-256 before loading it. Windows:

```powershell
$exportOracle = Join-Path $env:TEMP 'sn-invoice-report-251-oracle.php'
python -B -c "import pathlib,subprocess,sys; pathlib.Path(sys.argv[1]).write_bytes(subprocess.check_output(['git','show','9a2cb256c00bd764ebc8edf865c1f511dca5376f:includes/reports/class-sn-invoice-financial-report.php']))" $exportOracle
$env:SN_INVOICE_EXPORT_ORACLE = $exportOracle
php -n -d extension_dir=C:\php-8.4.4\ext -d extension=sqlite3 tests/reporting/invoice-export-batching.php
```

`invoice-export-merge-batching.php` is an additional assertion file for the
**active** synthetic merge fixture, immediately before its rollback step. It
requires that fixture's full native sandbox guards, the current 2.0.252 version,
and the same pinned oracle. The guarded native merge fixture includes this file
immediately before its first rollback. Its exact version expectation is 2.0.252;
every earlier fixture assertion and sandbox guard remains in place. It compares all projected rows, includes
source receipts and administrative approvals exactly once, retains rejected
transactions, and checks the immutable original snapshot. Do not alter historical
CI profile hashes or weaken their applicability checks to run a new candidate.

A large synthetic benchmark must compare the exact old and new runtime on the
same disposable site, with identical settings, sellers, invoices and payment
rows. Verify full row count, unique IDs, totals and byte-identical CSV before
using a timing as evidence. Run with both absent and installed merge schemas.
SQL timing probes and larger execution budgets belong only to that private
benchmark environment; no timeout, buffering or server configuration change is
part of this fix. Local timing does not establish a production gateway timeout
or certify a Production installation. The existing required CI suites remain
required for the exact release revision.


The 2.0.252 profile adds `scripts/test-invoice-export.py` after all retained HR
and canonical-merge tests. It verifies the 96 memory assertions, downloads the
full 6006-row CSV before/after both merge-schema modes, and runs all 27 PHPMailer
and 46 native notification assertions. The four-entry Finance matrix is
unchanged. All profiles through 2.0.250 remain immutable; their historical tests
read their original Git blobs when candidate validation inputs have advanced.
The current profile pins all 129 runtime files and the validation inputs. Local
success is distinct from exact-head GitHub Actions evidence.
