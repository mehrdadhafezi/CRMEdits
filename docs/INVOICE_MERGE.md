# Canonical invoice overlay — 2.0.248

## Verified implementation scope

The owner supplied the complete installed 2.0.247 source. All 125 runtime files
match Git commit `23f2dd5c239da359f2cc34faac91beb454e19bf0`. This is the explicit
baseline for this local change, retaining the stage-display work in that revision.
It is not a claim that the older main branch already contains that work.

Check existing Dot stage continuation, payment receipts, approval events,
invoice-family display, financial projections, membership source references and
both commission engines first. The overlay extends those existing read paths;
it does not replace payment IDs, move receipts, renumber historical stages, or
reinterpret rejected bank requests as receipts. Private operational identities,
manifests, exports and backups are deliberately outside the repository.

## Invariants and storage

Only an authenticated existing administrator can inspect an operator manifest.
Writes additionally require `SN_INVOICE_MERGE_OPERATOR_ENABLED === true`;
activation also requires `activation_authorized: true` in the reviewed manifest.
The private delivery template explicitly sets that authorization to false.
There is no merge HTTP route, activation migration, automatic repair or SMS.
Ordinary installation leaves this feature inactive.

Explicit schema preparation creates four InnoDB tables:
`sn_invoice_merge_groups`, `sn_invoice_merge_sources`, `sn_invoice_merge_events`,
`sn_invoice_merge_audit`. Prefixes follow the installation's existing prefix.
Unique original invoice/event keys prevent overlap, cycles and duplicate imports.
The activation transaction changes only these four tables. All original invoice,
item, stage, receipt, approval, membership, Dot, Plus, wallet and distribution rows
stay byte-identical. An administrative stage approval without an accepted receipt
is a distinct `stage-approval:<original-stage-id>` event; it is never a fake bank
receipt. Rejected/failed/cancelled events are retained and never counted as money.

Preflight pins exact runtime version/hash, customer, canonical face, projected
receipts, administrative evidence and reviewed business field expectations.
Unresolved or changed financial events, missing protected rows, nontransactional
storage or missing receipt files stop activation. Backup includes complete scoped
rows, exact receipt bytes and SHA-256 manifests, including previous proof versions.
Only verified local upload paths are read; external receipts require a separately
reviewed archive rather than a network fetch. Backup has a bounded size.

Activation locks all payment-writer gates, original stage gates, invoice rows and
the scoped closure. A second locked preflight must match the private snapshot and
backup. An identical replay is read-only. Commission writers use the same barrier;
legacy posting/reversal/replay and sale fulfilment hooks are held for the group.
The original recipients, attribution and idempotency keys remain authoritative.
**Automatic commission posting for later payments is deliberately held too.**
Future allocation needs a separately reviewed business decision; this release
does not guess how a combined payment should be allocated across existing rights.

## Display, reporting and access

Current invoice/sales lists exclude merged sources before counts and pagination.
The canonical effective face is counted once; its paid total combines distinct
accepted original events and any later accepted receipts. Financial history shows
the original invoice/stage/payment identities. Method reports retain the recorded
transfer method; administrative approval is not automatically classified online.
Current list monetary values are projections; original historical audit queries
and operational source joins retain their original identities and values.

Finance/admin can inspect the consolidated authorized history. Each seller's
existing per-original authorization still filters proofs and history. Source
sellers retain their own history and the canonical code/status, without gaining
access to another seller's full invoice or tokens. Existing same-customer public
invoice tokens remain read-only for retired requests. Group annotations grant no
permission. Patra invoice records add merge/original identity metadata; order
records and existing operational references retain their own identities.

No source can request another payment. The rejected current canonical stage
stays rejected. A separate explicit operator `issue-stage` action can append the
next stage after a fresh preflight; it creates no link or SMS. A fresh stage grant
is required in addition to the existing public invoice token. Old URLs cannot
authorize it. Late verified bank results for retired requests are recorded as
uncounted observations and hold new payments pending separate reconciliation.

## Operator commands and reversal

This document is a runbook, not authorization to run against production.
Choose an existing administrator; never create a new account for this operation.
Keep the reviewed manifest and backup in an existing 0700 directory outside the
web root/shared temporary space; inputs and backup must be 0600. The CLI's
`fingerprint` and `dry-run` report structured summaries without raw proof/token
snapshots. Loading WordPress can itself invoke legacy init hooks; a future approved
production preflight must therefore use a DBA-reviewed read-only database account
and operational maintenance controls, not assume a CLI load is globally read-only.

```sh
wp sn invoice-merge fingerprint --user=<existing-admin>
wp sn invoice-merge dry-run --scope=<private-reviewed-manifest.json> --user=<existing-admin>
```

After separately approved execution: explicit `install`, fresh dry-run, `backup`
with `--snapshot` and `--destination`, then `apply` with `--scope`, `--snapshot`,
`--backup`, `--backup-sha256`, `--reason` and `--user`. Never apply stale totals.
No automatic UI or background activation is supplied.

```sh
wp sn invoice-merge rollback --canonical=<id> --snapshot=<original-snapshot-sha256> --reason=<reviewed-reason> --user=<existing-admin>
```

Reversal requires unchanged original state and no new legitimate activity/bank
observation. It retains all mapping/event/audit rows in `reversed_hold` and keeps
old payment links blocked. It does not DROP tables or restore entire shared
tables. If new activity exists, stop and prepare a forward correction. Do not
downgrade/remove the overlay while mappings exist: the older plugin does not know
about payment holds. Scoped private backup is for separately approved disaster
recovery; never overwrite another customer's or later legitimate rows.

## Verification

`tests/invoice-merge/projection.php` is a pure synthetic exact-money regression.
`native.php` requires a fresh local synthetic WordPress/MySQL target with explicit
sandbox guards and pinned 2.0.248 identity. It checks transactional activation,
scope projections, reports, receipt backups, immutable originals, replay, reversal,
fresh stage grants and late callback holds. `http-fixture.php` and `browser.cjs`
exercise real authenticated AJAX plus desktop/mobile history rendering, distinct
event keys and escaping. Never run these fixtures on production or a data clone.
Record exact runtime fingerprints and completed results in the private handoff.
Remote CI is a separate required gate, not implied by local results.

## CI delivery

The owner subsequently authorized commit, PR and Git merge, with production
execution still excluded. The candidate targets main at
`59e5ecd64de8855403d21c3bd5bc64d4e2a8bfdc` and retains the installed 247 ancestor
from PR 34. The exact 248 profile pins all 128 deployable members and the
validation inputs. Historical profiles remain unchanged; their unit tests read
the corresponding historical Git blobs.

The full four-entry Finance upgrade matrix and all existing HR, MIS, ledger,
gateway, reporting, tracking, invoice-edit and stage-display gates remain
required. The HR job additionally runs `scripts/test-invoice-merge.py` against
a freshly packaged ZIP in disposable Docker WordPress/MySQL containers, without
published ports or external container network access. The runtime mount is
read-only, all identities are synthetic, and only sanitized JSON/viewport proof
is uploaded. Native proof is bound to the exact tested Git merge revision and
the complete runtime fingerprint. No production manifest or export is published.

The implementation was checked against primary WordPress documentation for
[authentication cookies](https://developer.wordpress.org/reference/functions/wp_generate_auth_cookie/),
[session-bound nonces](https://developer.wordpress.org/reference/functions/wp_create_nonce/),
and [read-only upload-directory lookup](https://developer.wordpress.org/reference/functions/wp_upload_dir/).
