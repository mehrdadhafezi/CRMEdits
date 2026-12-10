# Bounded invoice export — 2.0.252

Task: fix the existing complete invoice CSV timing out, retaining all financial
values, filters, columns, original histories and permissions. Installed version
reported by the owner: 2.0.251; exact live filesystem parity is unverified.

Stable target is main at `2154925384cbaf8a56d1e3525c419d1998b56d98`; the local
base additionally includes the previously tested 2.0.251 notification guard.
The owner requested official CI and a standard installable 2.0.252 ZIP after all
required checks pass. This authorizes the task commit/branch/Draft PR needed for
CI. No merge, installation, service access or operational-data change is included.

The invoice exporter already used batches, but its payment aggregate read the
whole ledger before each outer limit. It also calculated an unused full seller
financial summary. Select the keyset first, aggregate its complete canonical
families, reapply the same filters, and obtain seller IDs without that summary.
Use the already joined ledger counts for the review flag. Keep the existing
atomic temporary-file download and failure handling.

Only four runtime files differ from 2.0.251: the entry point, main controller,
financial report model and canonical merge read model. Version/build:
2.0.252 / `2026-12-10-invoice-export-batching`. No schema, index, state, role,
callback or persisted identifier change. The optional read-model argument
preserves every existing caller when omitted. Source receipts, independently
approved stages and rejected historical events retain their financial rules.

The exact profile pins all 129 installable files, their independent combined
runtime hash and deterministic package hash. It adds full-export and notification
proof to all retained gates. Historical profiles remain unchanged. Candidate
fixture expectations advance from 2.0.250 to 2.0.252; baseline lifecycle versions,
namespace/egress guards and every previous assertion are preserved. The historical
250 selector tests read their pinned original validation blobs; new tests
verify the current full gate, mutation rejection and unchanged Finance matrix.
The notification guard is mapped explicitly to HIGH shared risk.

Regression: 63 existing report checks + 33 bounded/export checks; the complete
report native/browser suite; 72 existing merge checks + 17 family/export checks
and 34 authenticated browser checks; 27 PHPMailer and 46 WordPress/WooCommerce
notification checks; full Finance matrix and the existing HR/product/access,
ledger, schema, MIS, gateway, traceability, tracking and editor gates.

A large test uses only 6006 synthetic invoices and 24006 synthetic payments.
All 37 columns, IDs, totals and CSV bytes must be equal across before/after and
both merge-schema modes. Timings are local/CI measurements, not live guarantees.
The active merged family is tested separately. The test-only measurement timeout
and SQL probes are not part of the installed runtime.

Initial local review: functional, security and regression checks passed; exact
runtime and full CSV byte equality recorded in the private local handover.
Current workflow stage: CI preparation / Draft. Official CI is NOT_RUN until the
exact published head/base run succeeds. Full Test | Status | Evidence and the
final package checksum are delivered after that run; old green evidence is not
reused as proof of this revision.

Runtime rollback restores the exact 2.0.251 plugin ZIP. No report schema/data
migration needs reversal. Retain the pre-install plugin and full database backup;
code rollback does not reverse unrelated activation or business operations.
The owner performs the eventual site installation.

BLOCKED — MISSING REQUIRED TEST
