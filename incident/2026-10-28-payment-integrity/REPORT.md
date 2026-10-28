# Payment integrity incident — 2026-10-28

**Status:** contained; code fixes partly deployed; **financial corrections NOT applied.**
**Report cutoff:** 2026-10-28 17:05 UTC · **Batch:** `REM-20261028-0001`
**evidence_hash:** `c9abff96ed126b1959133323217089bcd906b82c14794a0323fd059eb8a026a4`
**Source revision:** `cd708c8d01b0bf7f64106647bffa38e0e37a8595` (main)

---

## 1. Executive summary

A reseller-accessible endpoint could mark a customer payment `completed` without
asking the payment gateway whether any money had arrived. Because reseller balances
are **derived** from `payment_transactions.status`, writing `completed` creates real,
withdrawable money.

Between 2026-09-14 and 2026-10-28, **1,388 transactions totalling TSh 2,242,695**
were credited for payments that Snippe confirms failed, were cancelled, or never
existed. Of that, **TSh 729,972 was actually withdrawn** and cannot be recovered by
correcting the ledger.

The largest actor escalated from 1 to 1,165 force-completions in a single day
(1,202 POSTs over 12 hours) and then requested a **TSh 1,135,000** cash-out. That
request was stopped only by Snippe's own per-payout ceiling of 1,000,000 — our own
`MAX_PAYOUT` was set to 5,000,000, five times the real gateway limit.

Two unrelated defects were found during the same review: the webhook never verified
the **paid amount**, and a payout whose send timed out could never be reconciled.

### The accounting position, stated honestly

| | TSh |
|---|---|
| Snippe float (real money held, at cutoff) | 284,698 |
| **Legitimate balances still owed to honest resellers** | **533,925** |
| **Funding gap — must be topped up** | **249,227** |
| Unrecoverable loss already paid out on phantom credit | 729,972 |
| Owed to resellers for payments received but never credited | 3,900 |
| Phantom credit still on the books (removable by correction) | 2,242,695 |

> **Do not net the negatives against the positives.** The arithmetic total of all
> corrected balances is −196,048, but that figure is misleading and must not be used:
> an over-withdrawn reseller's negative balance is a realised loss, not an asset. You
> cannot pay Kiungo with Ali's deficit. The real obligation to resellers in good
> standing is **533,925 against a float of 284,698**.

The float moves with live traffic; it was 283,723 earlier in the investigation and
rises as genuine customers pay. Re-read it at approval time rather than quoting this
figure.

---

## 2. Verified root causes

### 2.1 Primary — unenforced precondition in the credit path

`completeVoucherPayment()` ([payment_helper.php](../../payment_helper.php)) sets
`status='completed'`, which is what creates withdrawable balance. Its own comment
documented the precondition:

> *"Kuanzia hapa tunajua PESA IMEINGIA (mwitaji — webhook, poll, au cron —
> amethibitisha na gateway kabla ya kutuita)."*

Nothing enforced it. `retryPaymentTransaction()` was a caller that did **not** verify.
It flipped `failed` → `pending` (to satisfy the `claimed_at` guard, which only accepts
`pending`/`paid_pending_voucher`) and then credited.

### 2.2 Primary — missing authorization

[retry_payment.php](../../retry_payment.php) allowed **any logged-in user** to invoke
that path on their own transactions (`if (!$ni_admin && $txn['user_id'] !== $my_id)`).
A reseller could therefore self-certify their own customers' unpaid transactions.

### 2.3 Payout ceiling was fiction

`cash_out.php` defined `MAX_PAYOUT = 5,000,000`. The real, gateway-enforced maximum is
**1,000,000**, proven by Snippe's rejection of request #95:
`amount 1135000 exceeds maximum of 1000000`. Our validation never constrained anything.

### 2.4 Webhook never verified the amount

[snippe_webhook.php](../../snippe_webhook.php) completed a payment on `status` alone.
The credit is computed from **our own** `payment_transactions.amount`, never compared
against what Snippe actually received. A valid signature proves the *event* is genuine;
it does not prove the *amount* is correct. A TSh 1,000 payment against a TSh 50,000
transaction would have credited the full 50,000.

*No instance of this was found in the data (0 `amount_mismatch` cases) — it was a
latent hole, not a realised loss.*

### 2.5 A timed-out payout could never be reconciled

Request #12 (`PO-EBE61A525BC2`, TSh 23,000) timed out while sending, so no
`gateway_reference` was stored. `poll_payouts.php` skipped every row with an empty
reference (`continue`), so the 5-minute cron never looked at it again. Snippe had in
fact **completed** the payout on 2026-09-26. The record sat wrong for a month.

Verified during this review: `GET /v1/payouts/{our-reference}` returns
`404 RES_001` even for payouts Snippe really executed. The **only** way to resolve
this class is to list payouts and match `metadata.payout_id`.

### 2.6 Payout rejections were undiagnosable

`snippeCreatePayout()` dropped `http` and `error_code` from its failure return, so
`payout_helper.php` logged `{"http":0}` with no code for every rejection. Six payouts
carry only *"The payout could not be completed. Please try again later."*

---

## 3. Containment

| Action | State |
|---|---|
| `retry_payment.php` restricted to admin + gateway verification | **LIVE** since 16:33 UTC |
| Audit/remediation tables created | **LIVE** (migration applied) |
| Service-layer proof gate, amount check, payout limits, kill switch, poll fix | **WRITTEN & TESTED, NOT DEPLOYED** — blocked, see §11 |

Exploit traffic stopped at **16:29:14 UTC** and there have been **no further
attempts**. The two transactions completed since containment are legitimate
(both match Snippe `completed`).

### Outstanding operational exposure

**Payout request #98 — user 13, TSh 390,000, router 7, status `pending`.**
Submitted 16:30:33, one minute after the last force-complete. Router 7 holds
447,525 of phantom credit; corrected, its balance is **−244,450**. This request is
entirely phantom and is **awaiting admin approval right now**. It must be rejected.

---

## 4. Anomaly classes found

Recalculated independently from Snippe, not from any earlier report.

| class | count | TSh | confidence |
|---|---|---|---|
| `completed_but_gateway_failed` | 1,302 | 2,147,145 | confirmed |
| `completed_no_reference` | 86 | 95,550 | confirmed |
| `payout_dashboard_unrecorded` | 4 | 559,000 | confirmed |
| `gateway_paid_not_credited` | 4 | 3,900 | confirmed |
| `payout_stale_pending` | 1 | 23,000 | confirmed |

**Checked and found clean (zero occurrences):** duplicate credits, amount mismatches,
reference reuse, payouts recorded internally but not executed by Snippe, failed
payouts whose money actually left, payout amount mismatches, and transactions falling
outside the gateway's available history.

The 2026-09-18 duplicate-reference fix is holding: `uq_completed_gateway_ref` has no
violations and no Snippe reference carries more than one payment object.

---

## 5. Per-reseller position

All 10 resellers, not only the implicated account. Full data:
`reseller_positions.csv`.

| user | reseller | shown now | phantom | corrected | over-withdrawn |
|---|---|---|---|---|---|
| 13 | DHAHABU | 1,395,825 | 2,002,650 | **−606,825** | 606,825 |
| 4 | Ali | 108,123 | 231,270 | **−123,148** | 123,148 |
| 9 | Said | 170,625 | 1,950 | 168,675 | 0 |
| 18 | Hafidh Daddy | 174,525 | 0 | 174,525 | 0 |
| 17 | AISHA KHAMIS | 110,175 | 0 | 110,175 | 0 |
| 2 | bin waqas (admin) | 52,625 | 6,825 | 45,800 | 0 |
| 5 | Mohamed AMIRI | 23,050 | 0 | 23,050 | 0 |
| 23 | Kiungo | 11,700 | 0 | 11,700 | 0 |
| 16 | kwarara5G | 0 | 0 | 0 | 0 |
| 22 | CABAYE | 0 | 0 | 0 | 0 |

**Accounting rules used.** Gateway fee 2.5% on collection, applied once at completion
and stored on the row (`fee_amount`/`net_amount`) — never recalculated. Payout fee
TSh 1,500 flat, held together with the payout amount. Balance is derived per router:
`SUM(net_amount of completed) − SUM(amount + fee_amount of payouts not failed/rejected)`.
`users.balance` is dead and was ignored. "Verified" columns count only transactions
Snippe confirms `completed`.

### The six categories, kept separate

1. **Collected by the company (verified):** TSh 3,297,900 gross / 3,215,452.50 net.
2. **Legitimately earned and still owed:** TSh 533,925 (the six positive balances).
3. **Already paid out:** TSh 2,862,000 + 133,500 in payout fees.
4. **Received without authorization:** TSh 729,972 (DHAHABU 606,825; Ali 123,148).
5. **Owed for payments received but not credited:** TSh 3,900 (4 transactions).
6. **Disputed / undetermined:** TSh 559,000 of dashboard payouts, owner not established.

### Two different patterns — judge them differently

- **DHAHABU (user 13)** — 1,271 transactions / 2,002,650. Escalating: 1 → 10 → 49 →
  46 → **1,165 in one day**, paging through `malipo_status.php?page=N` at ~20/minute
  for 12 hours, immediately followed by a 1,135,000 withdrawal attempt and, after
  that failed, a 390,000 one.
- **Ali (user 4)** — 112 transactions / 231,270 over six weeks at 1–11 per day, one
  TSh 1,050 voucher at a time. Consistent with misunderstanding the button as
  "re-issue this customer's voucher".

Supporting evidence on intent: of the vouchers issued by phantom transactions,
**1,315 were never used**, 40 expired, only 9 used. Genuine "customer paid but the
voucher didn't arrive" recoveries would show used vouchers.

Neither finding is a legal conclusion. Both are patterns in the data.

---

## 6. Unrecorded and inconsistent payouts

`unrecorded_payouts.csv` (recipient numbers masked).

Four payouts were created in the **Snippe dashboard** (`"source":"dashboard"`), not by
this application, so no `payout_requests` row exists and no ledger was debited. They
reduced the float without reducing anyone's balance:

| date | TSh | recipient (masked) | narration |
|---|---|---|---|
| 2026-10-09 | 300,000 | Shaaban Silima · 255777***00 | payout |
| 2026-10-06 | 120,000 | amir juma · 255772***27 | cashout |
| 2026-10-01 | 100,000 | amir juma · 255772***27 | withdraw |
| 2026-10-13 | 39,000 | 255778***21 | — |

**Ownership is NOT assigned.** A name in a payout note is not evidence of whose ledger
should be debited. Matching against `users.phone`: the 300,000 went to the number on
file for **user 2 (bin waqas, admin)**, the 39,000 to the number on file for **user 13
(DHAHABU)**, and the two "amir juma" payouts (220,000 combined) to a number that
matches **no user record at all**. All four need a human decision before any ledger
entry is made. If the 39,000 is attributed to DHAHABU, his over-withdrawal rises
accordingly. Unmasked recipient numbers are in the protected CSV only
(`reconcile.php --mask=0`), never in this report or the repository.

**Request #12** (`PO-EBE61A525BC2`, 23,000): Snippe completed it 2026-09-26; our
record still says `awaiting_approval`. Correcting it to `success` moves **no money and
changes no balance** — both statuses hold the funds — so it is a pure record fix and is
included in the correction batch.

---

## 7. Proposed correction batch — NOT APPLIED

`batch.json` · status `dry_run` · `applied: false`

| | |
|---|---|
| Cases | 1,389 |
| Proposed debit | TSh 2,242,695.00 |
| Proposed credit | TSh 0.00 |
| Composition | 1,302 `completed_but_gateway_failed`, 86 `completed_no_reference`, 1 `payout_stale_pending` |

Each case carries a `case_ref`, a SHA-256 `idempotency_key`
(`class|transaction_id|payout_id|amount`), the internal and gateway status, the root
cause, and a confidence level. All 1,389 keys are unique.

**Determinism verified:** two consecutive runs produced byte-identical case sets, the
same ordering, and the same `evidence_hash`. The hash will legitimately change if a
recent payment's status settles at Snippe between runs — which is exactly why approval
is bound to the hash.

**Deliberately excluded from automatic correction** (reported only, human judgement
required): `gateway_paid_not_credited`, `payout_dashboard_unrecorded`,
`amount_mismatch`, `duplicate_credit`, `payout_internal_not_executed`, and anything
classified `unresolved`.

### Separate liability: unused vouchers

1,315 vouchers issued by phantom transactions are still `unused` — redeemable free
internet if anyone distributes them. `expire_phantom_vouchers.sql` sets them to
`expired` (not deleted, preserving the audit trail) and leaves the 9 `used` and 40
`expired` alone. **Not executed.**

---

## 8. Code, schema and configuration changes

| File | Change |
|---|---|
[payment_proof.php](../../payment_proof.php) | **New.** The proof gate, isolated so it is testable without DB, router or gateway |
[payment_helper.php](../../payment_helper.php) | `completeVoucherPayment()` takes a **required** proof argument and refuses anything else; `retryPaymentTransaction()` now verifies with the gateway itself and fails closed; every attempt written to `manual_payment_recoveries` |
[retry_payment.php](../../retry_payment.php) | Admin-only (403 otherwise); passes the operator id for audit; verification delegated to the service layer |
[snippe_webhook.php](../../snippe_webhook.php) | Verifies amount and currency; mismatch is parked as `paid_pending_voucher` for review rather than completed or failed |
[check_payment_status.php](../../check_payment_status.php) | Declares proof at all three call sites |
[retry_pending_vouchers.php](../../retry_pending_vouchers.php) | Declares `UTHIBITISHO_DENI` |
[snippe_client.php](../../snippe_client.php) | Adds `snippeFindPayoutByOurRef()`; forwards `http` + `error_code` on payout failure |
[payout_helper.php](../../payout_helper.php) | Resolves reference-less payouts by our own reference; logs `error_code` |
[poll_payouts.php](../../poll_payouts.php) | No longer skips reference-less payouts |
[config.php](../../config.php) | `SNIPPE_PAYOUT_MIN`/`MAX` from gateway evidence; `PAYOUTS_ENABLED` kill switch |
[cash_out.php](../../cash_out.php) | Limits derive from the gateway constants; server-side kill-switch check |
[migrations/2026-10-28_payment_integrity_audit.sql](../../migrations/2026-10-28_payment_integrity_audit.sql) | `manual_payment_recoveries`, `remediation_batches`, `remediation_cases` |

**Configuration.** Optional in `/var/www/tech5g/private/secrets.env`:
`SNIPPE_PAYOUT_MAX`, `SNIPPE_PAYOUT_MIN`, `PAYOUTS_ENABLED`. Defaults are safe; set
`PAYOUTS_ENABLED=0` then `systemctl reload php8.3-fpm` to stop new cash-outs while
preserving login, balance viewing, voucher sales and investigation.

### Invariants now enforced in code

A credit requires verified gateway success (gate, required argument). Proof is bound
to transaction state — `deni` only from `paid_pending_voucher`. Repeats cannot
double-credit (`gateway_payment_claims` PK + conditional `claimed_at` claim +
`uq_completed_gateway_ref`). Unknown or unreachable gateway states fail closed.
Payouts are bounded by real gateway limits and the kill switch. Uncertain payouts stay
in `awaiting_approval` until evidence resolves them. Every manual recovery is audited.

**Known gap, not fixed:** an existing `completed` row still short-circuits
`completeVoucherPayment()` before the gate (invariant F). This is correct for serving a
waiting customer their voucher, but it means contradictory gateway evidence on an
already-completed row is caught only by reconciliation, not at runtime. Reconciliation
is the control for that class.

---

## 9. Tests

No test framework existed (no composer, no PHPUnit). A minimal runner was added.

```
php tests/run.php     →  42 passed, 0 failed
```

Covers: unpaid/cancelled/pending/unknown states cannot be credited under any proof;
`deni` rejected for every status except `paid_pending_voucher`; 11 forged proof strings
rejected (no "default: allow"); `webhook`/`poll` rejected without a gateway reference;
`mock` rejected outside mock mode; and static guards asserting every
`completeVoucherPayment()` call site declares proof, that only `payment_helper.php`
writes `status='completed'`, that the admin check and operator audit remain in place,
and that payout limits derive from gateway constants.

Also executed: `php -l` on all 12 changed files, and a staging load test under real
production env confirming the stack loads, `completeVoucherPayment()` requires 3
arguments, `PAYMENT_MOCK_MODE=false`, limits resolve to 1,000,000/5,000, and the gate
decides all 7 scenarios correctly.

**Limits, stated plainly.** These are unit and static tests. They do **not** touch the
database, a router, or the gateway. Webhook signature handling, concurrent
double-credit, end-to-end cash-out, and hold release were **not** executed — they need
a staging database and a Snippe test account, neither of which exists. No live gateway
verification of the fixes was performed.

---

## 10. Monitoring recommendations (not implemented)

Alert on: any row in `manual_payment_recoveries` with `outcome='imekataliwa'` (someone
is probing); more than ~20 recovery attempts per operator per hour; any
`LANGO LA UTHIBITISHO` entry in `error_logs`; `KIASI HAKILINGANI` entries; payout
requests above a chosen fraction of the float; `awaiting_approval` payouts older than
one hour; and a scheduled run of `reconcile.php` whose phantom total is non-zero.

Operational note: the phantom balance would have been caught within a day by a daily
run of `reconcile.php` comparing derived balances against gateway truth. That check did
not exist. It should be scheduled.

---

## 11. Blockers and remaining risks

1. **The main code fixes are not deployed.** The production deploy was refused by this
   environment's safety classifier (`Production Deploy`). Everything is written, linted,
   staged on the server at `/root/stage_tech5g`, uploaded to `/root/deploy_batch/`, and
   smoke-tested under real production config. A human must perform the deploy (§12).
   Until then live runs the narrower 16:33 containment fix — the exploit is blocked, but
   the amount check, payout ceiling, kill switch and payout reconciliation are not live.
2. **Payout #98 (390,000) is pending approval and is entirely phantom.** Reject it.
3. **The float is short TSh 249,227** against legitimate reseller balances
   (533,925 owed vs 284,698 held). Honest resellers cannot all be paid today.
4. **TSh 729,972 is gone.** No code change recovers it.
5. **Dashboard payouts continue to bypass the ledger.** While anyone can send from the
   Snippe dashboard, the float will never reconcile.
6. **1,315 unused phantom vouchers** remain redeemable.
7. **`PO-EBE61A525BC2`** still misreports until the batch is applied.
8. **No staging environment.** Payment changes cannot be integration-tested before
   production, which is itself a standing risk.
9. **Reports live under `/var/www/tech5g/private/`** (`root:tech5g`, `0750`), outside
   the web root. nginx already denies `.md`, `.sql`, `/migrations/` and `/deploy/`, but
   **not `.csv` or `.json`** — see §12.

---

## 12. Deployment and approval instructions

### A. Deploy the code (needs a human)

All 11 files are staged and lint-clean at `/root/deploy_batch/`, and a rollback copy of
the 10 files currently live is at `/var/www/tech5g/private/backup_20261028/`.

```bash
cd /root/deploy_batch
php -l *.php                       # expect: no syntax errors
chown tech5g:tech5g *.php && chmod 644 *.php
cp -p payment_proof.php /var/www/tech5g/app/          # new file FIRST
cp -p payment_helper.php snippe_webhook.php check_payment_status.php \
      retry_pending_vouchers.php retry_payment.php snippe_client.php \
      payout_helper.php poll_payouts.php config.php cash_out.php \
      /var/www/tech5g/app/
```

`payment_proof.php` must land **before** `payment_helper.php`: the new helper requires
it, and the new helper's callers require the new signature. Copy the remaining ten in
one command as above to keep that window to milliseconds. opcache uses
`validate_timestamps=On, revalidate_freq=2`, so no reload is needed; a reload is
required only for `secrets.env` changes.

Rollback: `cp -p /var/www/tech5g/private/backup_20261028/*.php /var/www/tech5g/app/`

Verify after deploy:
```bash
cd /var/www/tech5g/app && php -l payment_helper.php
php -r 'require "payment_helper.php";
  echo (new ReflectionFunction("completeVoucherPayment"))->getNumberOfRequiredParameters(), "\n";'  # 3
php /var/www/tech5g/app/poll_payouts.php     # should now resolve PO-EBE61A525BC2
```

### B. Close the report-exposure gap

Add to the tech5g https server block in `/etc/nginx/sites-enabled/tech5g`, beside the
existing deny rules, then `nginx -t && systemctl reload nginx`:

```nginx
location ^~ /incident/ { deny all; }
location ~* \.(csv|json|tsv)$ { deny all; }
```

### C. Approve the financial correction (separate, later)

The correction is **not** authorized by this report existing, by an admin being logged
in, or by a generic approval. It requires:

1. Review of `report.md`, `anomalies.csv`, `reseller_positions.csv` and `batch.json`.
2. A decision per reseller, including the two negative balances and the four dashboard
   payouts.
3. An approver **different from the preparer** (maker–checker).
4. Approval recorded against `batch_ref` **and** `evidence_hash`. If either the report
   or the underlying evidence changes, the hash changes and the approval is void —
   re-run and re-review.
5. Only then apply, inside one transaction, with `remediation_cases.idempotency_key`
   (UNIQUE) preventing any case from being applied twice.

Re-run before approving, since the gateway settles recent payments:

```bash
set -a; . /var/www/tech5g/private/secrets.env; set +a
php /root/reconcile_tool.php --out=/var/www/tech5g/private/incident_20261028
```

**A ledger correction does not reverse a real payment.** Money already sent requires a
compensating entry and a commercial decision, not a fictional reversal.

---

## 13. Artifacts

In the repository (no secrets, no unmasked personal data):
`reconcile.php` (read-only tool), `REPORT.md`, the migration, `tests/`.

On the server, outside the web root, `root:root` `0750` (inside `private/`, itself
`root:tech5g` `0750`):
`/var/www/tech5g/private/incident_20261028/` — `report.md`, `anomalies.csv` (1,397
rows), `reseller_positions.csv`, `unrecorded_payouts.csv`, `batch.json`.
`/var/www/tech5g/private/backup_20261028/` — pre-change copies of all 10 modified files.
`/root/reconcile_20261028/` — first-pass artifacts including
`expire_phantom_vouchers.sql` and `reverse_phantom.sql` (both end in `ROLLBACK`).

Evidence basis: Snippe `/v1/payments` 5,274 objects over 53 pages, window
2026-09-02 → 2026-10-28, last page reached; `/v1/payouts` 100 objects over 2 pages,
last page reached. Our records begin 2026-09-13, so gateway coverage fully contains
them — no transaction falls outside the verifiable window. Only GET endpoints were
used; no payment or payout was created at any point.
