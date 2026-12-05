# Invoice, payment-stage and Zibal order identity — local 2.0.250

Owner scope: local implementation and synthetic tests only. No raw customer CSV/XLSX is used. No installation, historical repair, live provider call, server access, push or merge is authorized.

## Observed cause

`SN_Invoice::stage_order_reference()` already creates new Zibal order IDs as the registered invoice code followed by the payment-stage number, including `/1` for the first stage. `zibal_request_unlocked()` stores that exact value in the existing payment proof metadata. Legacy requests may have used an unsuffixed invoice code. The request, stored-order inquiry validation and callback code are unchanged by this task.

Callbacks resolve the existing payment using its gateway authority, validate its invoice, and take the payment stage from that record. They do not need a rewritten invoice code. A payment from stage one and an invoice currently at stage three are different facts; their differing stage numbers alone do not prove corrupt data.

Two display/report defects were observed in the actual source: the Zibal report builder enriched unmatched provider rows using an invoice-code prefix, and receipt review could fall back to the invoice/case current stage for a selected historical payment. Some invoice UI preferred the shared Dot purchase reference over the registered invoice identity.

## Read-only correction

- Registered invoice code remains the primary invoice identifier. Current issued stage and shared purchase reference have separately named labels. No invoice or payment row is renumbered.
- `stage_code()` is a display formatter used only with independently issued stage evidence. `trace_reference()` uses the stage of that payment. An unknown stage remains unknown rather than becoming stage one.
- Exact stored gateway-order metadata is projected separately. Missing, invalid and not-loaded evidence remain distinct. The projection never builds an exact historical gateway order from today's invoice stage.
- Zibal report enrichment requires one exact local track, matching exact order and amount. Prefixes and shared purchase references do not establish a match. The provider extractor retains duplicate records until validation. Conflicting duplicate provider identities stop the report instead of silently choosing another order. Order strings are preserved even during payload normalization; malformed identity types cannot become valid strings. Ambiguous local tracks remain unmatched. Provider order strings remain unchanged.
- Existing CSV columns retain their order and values. Invoice CSV appends native current-stage number and display alias; payment CSV appends the payment-stage alias, recorded gateway order and evidence label. Zibal CSV appends registered invoice code and the matched payment-stage alias. The old invoice CSV stage column can represent a legacy Dot case stage; the new current-invoice columns make that distinction explicit.
- Gateway metadata for the structured payment export is read in bounded batches of already-authorized physical payment IDs. Raw proofs remain absent from report output; aggregate financial queries do not gain proof blobs or new matching rules.

## Synthetic example

For invoice `12345678`, a stage-one payment retains display alias `12345678/1` while the invoice is now on issued stage three (`12345678/3`). Its recorded provider order may remain the legacy plain `12345678`; a second attempt may have the recorded order `12345678/1`. Neither string is normalized into the other. The actual payment IDs distinguish attempts. A shared purchase reference is not a payment key.

## Contracts and boundaries

No database schema, permission, token, amount, ledger calculation, approval, commission or provider-request/callback contract is changed. New identifier fields are read projections. Existing scope and nonce/capability gates remain. Version header and SN_VERSION are 2.0.250; build is `2026-12-05-stage-identifiers`; legacy migration revision constants are unchanged.

Test-only HR bootstrap adds a separate local Docker namespace guarded by an explicit sandbox constant, CLI-only entry, fresh database-name pattern, fixed internal DB host, config hash and database identity. Existing hosted-CI and private-runtime guards are retained. The local harness uses an internal network, no published ports, a fresh volume/tmpfs database, read-only frozen source, blocked external HTTP/mail and synthetic provider responses. It cleans only resources carrying its own random task label.

## Verification limits

See the local handoff for exact executed tests, source fingerprints and results. Pure/SQLite tests and browser components use synthetic fixtures. Native controller, gateway/callback, ledger and authorization regressions use disposable WordPress/MySQL; gateway HTTP responses are simulated. Component browser transport is mocked and is not a live site or real provider test. The official provider documentation could not be retrieved with the available web tool; no current live-provider behavior is certified.

CI definitions and historical hash-bound profiles are not relaxed. The existing published profile certifies 2.0.249, not this new local revision. A separately reviewed exact-revision CI/evidence update and all required checks remain necessary before any future publication. Nothing here authorizes changing a historical order ID or automatically reconciling/approving a payment.

## Local CI-definition follow-up

The additive `scripts/stage_identifiers_ci.py` profile binds the unchanged 128-file
2.0.250 payload and all validation inputs. It delegates the complete canonical-merge
proof chain and adds identifier unit, native CSV/access and component-browser evidence.
The native fixture now supports the existing guarded GitHub-hosted sandbox as well as
the original strict local namespace; ambiguous or other targets remain rejected.
The old 2.0.249 profile stays historical. Official execution still needs the exact
revision on GitHub and all retained Finance/HR gates; no push is authorized here.
