# Mobile placeholder email delivery guard — 2.0.251

Activity: local implementation only. Branch: `codex/mobile-placeholder-email-guard`.
Approved stable source: `2154925384cbaf8a56d1e3525c419d1998b56d98` (`main`, 2.0.250).
Version header / SN_VERSION: 2.0.251. Build: `2026-12-07-placeholder-email-guard`.
Phase 1 was uncommitted local implementation. Phase 2 prepares a local package
from a reviewed local commit, as required by the standard builder. No push, PR,
public release, merge or online installation is authorized.
This document contains only source analysis and synthetic test scenarios.

## Existing behavior and source trace

No existing runtime mail-recipient guard or direct `wp_mail()` call was found in
the Sales Network source. `get_or_create_customer_account()` in
`includes/class-sn-plugin.php` creates a phone-login customer with a placeholder
email on `sn-customer.local` and retains Digits phone metadata.
`sn_create_wc_order_for_invoice()` associates the customer, calls
`payment_complete()` and changes the order to completed. These are potential
WooCommerce notification entry points. The existing billing-email fields remain
untouched. No particular operational notification incident is attributed here.

WooCommerce 10.4.3's completed-order email reads the order's billing email and
calls `WC_Email::send()`. Its default mail callback is WordPress `wp_mail()`.
WordPress new-user and password-reset notifications also call `wp_mail()`.
The implementation uses the parsed-recipient `phpmailer_init` boundary shared
by these default paths, rather than rewriting account or billing addresses.

## Narrow delivery contract

`SN_Placeholder_Email_Guard` registers at `PHP_INT_MAX`, before the plugin's
lightweight MIS early return. It removes only recipients whose parsed domain is
exactly `sn-customer.local`, case-insensitively, in To, Cc and Bcc.

Normal recipient lists are not rebuilt. Mixed lists preserve each real address,
display name and recipient type. Similar domains, local parts, From, Reply-To,
subject, body and attachments are not filtered. There is no data query, write,
logging, role change, migration, transport configuration or network call in the
new runtime class. Existing revision constants that control migrations remain.

If no recipient remains, PHPMailer `preSend()` rejects the message before its
SMTP/transport stage. WordPress returns false through its existing
`wp_mail_failed` handling. This is not reported as a successful delivery.

Custom plugins that replace `wp_mail()` or the WooCommerce mail callback, or
send from `pre_wp_mail` before PHPMailer, bypass this boundary. Their behavior
requires separate source inspection. No live mail-provider or production claim
is made; this change does not identify a live notification initiator.

## Reproducible, synthetic tests

The tests use real PHPMailer, WordPress 7.1.4 and cached WooCommerce 10.4.3.
SMTP transport is replaced by an in-memory capture. Only transport is simulated;
recipient parsing, `preSend()`, WordPress hooks, account creation and notification
entry points are real. No email is transmitted. The native runner requires
cached, digest-pinned images and the public dependency ZIP, creates a fresh
random database on an internal network, publishes no ports and mounts source
read-only. A strict sandbox constant, environment, database-name pattern and DB
host guard refuse other targets. It cleans only its randomly labeled resources.
Private evidence, random credentials and unpacked dependencies stay in OS temp.

```powershell
docker run --rm --network none -e SN_MAIL_WP_CORE=/usr/src/wordpress --mount "type=bind,source=${PWD},target=/source,readonly" --entrypoint php wordpress:php8.3-apache -n /source/tests/mail/placeholder-recipients.php
python -B scripts/test-placeholder-email.py --woocommerce-zip <cached-woocommerce-10.4.3.zip>
python -B scripts/check.py all
```

The pure test checks ordinary, placeholder-only, mixed, uppercase and lookalike
recipients across To/Cc/Bcc, names, preserved headers and rejection before
transport. Native tests exercise strings, arrays, headers, WordPress new-user
and reset notifications, WooCommerce completed-order triggers and mixed email.
They compare account login/password/roles and Digits/billing metadata, order
fields and CRM invoice/payment/stage/wallet/commission rows before and after.
Direct guarded mail checks every customer metadata row. The wider notification
sequence allows only WooCommerce's existing `last_update` / `wc_last_active`
activity timestamps and WordPress's normal reset-key generation; login, password,
roles and every other metadata row (including Digits and billing) must remain.
The third-party Digits plugin itself is not installed or runtime-certified.

Official CI, production, real SMTP and online installation: NOT_RUN, as outside
the authorized local-only task. No historical financial CI profile is changed
or weakened to approve this new runtime.

## Local results

| Test | Status | Evidence |
| --- | --- | --- |
| Syntax | PASS | 149 PHP / 34 JavaScript files; Python runner parsed |
| Secret Scan | PASS | Gitleaks 8.24.3 source scan; local packaging commit is checked separately |
| Security | PASS | Exact-domain and lookalike negatives; real parsed To/Cc/Bcc; zero transport calls for placeholder-only delivery |
| Functional | PASS | 27 real-PHPMailer assertions; 46 native WordPress/WooCommerce assertions |
| Regression | PASS | New-user/reset/order notifications, mixed recipients, phone-username password authentication, unchanged Digits/billing/order data; nonempty synthetic invoice/payment/stage controls |
| Scope/Diff | PASS | Eight task files; account creator, invoice implementation, activation code and CI workflows unchanged |
| API/DB/Role Compatibility | PASS | No endpoint, schema, role or persisted-state change in runtime guard; native data invariants pass |
| Documentation/Hygiene | PASS | Repository check.py all; no output, private logs, operational data or dependency cache in checkout |
| Official CI | NOT_RUN | Local-only scope; no push or PR authorized for this change |

Runtime observed in native test: WordPress 7.1.4, WooCommerce 10.4.3, PHP 8.3.36.
SMTP transport is an in-memory capture; no live email delivery is certified.
Authentication/nonce/CSRF/SQL/upload endpoint changes are N/A because no endpoint
or handler is added or edited. Actual phone-username WordPress authentication is
included as a regression; Digits OTP runtime remains unverified.

Workflow stage: local implementation complete; local packaging preparation. Official CI and the
full pre-release checks for a future approved revision are still required.
Readiness: **BLOCKED — MISSING REQUIRED TEST**.

## Rollback

There is no schema change or data conversion to reverse. Locally, discard only
this task's reviewed diff or use the unchanged base checkout; preserve other
worktrees. If separately approved for installation later, retain the exact
pre-install plugin package and restore that package to remove the new hook.
Existing account/billing values require no backfill or restoration. No mail
queue, MTA setting, DNS or external service is modified or rolled back here.

## Primary references consulted

- [WordPress wp_mail and its parsed-recipient hook](https://developer.wordpress.org/reference/functions/wp_mail/)
- [WordPress phpmailer_init contract](https://developer.wordpress.org/reference/hooks/phpmailer_init/)
- [WooCommerce email sender and default callback](https://woocommerce.github.io/code-reference/files/woocommerce-includes-emails-class-wc-email.html)
- The cached 10.4.3 source was read directly for the tested WooCommerce behavior.
