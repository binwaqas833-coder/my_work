# Tech5G — UI Audit & Proposed Redesign Structure

**Stage 1 deliverable.** Audit of the existing frontend, and a navigation
structure proposed against *verified* backend capability.

Nothing in this document has been implemented. No production service has been
changed.

Audited at commit `754b822`, against production `66.29.143.116` (37 tables).

---

## 1. What exists

| | |
|---|---|
| PHP files | 91 (29,189 lines) |
| UI pages (emit HTML) | 22 |
| Backend helpers | 69 |
| Shared stylesheet | `responsive.css` — 192 lines, used by 15 of 22 pages |
| Inline `<style>` blocks | **23** |
| CSS lines embedded in PHP | **3,121** |
| Duplicated `:root` token blocks | **16** |
| Framework | None (plain PHP, no build step) |

---

## 2. Findings, worst first

### F1 — There is no design system; there are 16 copies of one

The colour tokens are copy-pasted into 16 files. The accent colour `#07f793`
appears hard-coded in **17 files, 29 times**. Changing the brand today means
editing 16 files and hoping none is missed.

This is the single thing that makes the redesign expensive, and the single
thing that makes it cheap once fixed.

### F2 — Two parallel UI systems already exist

| System | Pages | Head | `responsive.css` |
|---|---|---|---|
| **A** (older) | 16 | own `<style>` + own `:root` | yes |
| **B** (newer) | 6 | shared `pppHead()` in `ppp_ui.php` | **no** |

System B (`ppp_customers`, `ppp_customer`, `ppp_profiles`, `ppp_lipia`,
`sms_campaigns`, `sms_wallet`) is the better pattern and is the right thing to
generalise — but it does not pull in `responsive.css`, so those six pages have
had *no* responsive rules at all.

### F3 — `user_dashboard.php` is a 2,354-line single-page app

Four sections (`dashboard`, `vocha`, `voucher-used`, `mipangilio`) are switched
by JavaScript inside one file, with 2 `<style>` blocks and 3 `<script>` blocks.
It is the most-used page in the product and the hardest to change safely.

Note: production carries a hand-added nav block, so this file **must be patched
in place, never overwritten**.

### F4 — The brand is the opposite of the brief

Current: dark glass-morphism, near-black greens (`#04231a`, `#0d1b17`), neon
green accent `#07f793`.

Brief: deep blue primary, clean light background.

This is a full identity inversion — dark→light, green→blue — not a palette
tweak. Every one of the 3,121 embedded CSS lines assumes a dark surface.

### F5 — Only Swahili exists; EN/SW is net-new work

The brief says "preserve and improve the English and Swahili experience". In
fact:

- All 24 `<html>` tags are hard-coded `lang="sw"`.
- The main nav mixes languages **in the same menu**: `Dashboard`, `Cash Out`,
  `My Mikrotiks`, `MikroTik Setup`, `Admin Panel`, `Logout` (English) sit
  beside `Wateja wa PPPoE`, `Vocha Zilizotumika`, `Hali za Malipo`,
  `Mipangilio`, `Pochi ya SMS` (Swahili).
- There is no translation layer anywhere in the reseller application.

**Two usable foundations do exist**, and should be built on rather than
replaced:

1. `unganisha_vocha.php` has a real server-side pattern:
   `$lang = $_SESSION['lang'] ?? 'sw'` with a `['sw' => [...], 'en' => [...]]`
   dictionary. This is the mechanism the brief means by "preserve existing
   language preferences".
2. `welcome.php` has a working EN/SW toggle, but client-side only and confined
   to the landing page.

Generalising (1) into `lang/sw.php` + `lang/en.php` with a `t()` helper is the
correct route. Expect this to be the largest single slice of work, because
every visible string in 22 pages must be extracted.

### F6 — Dead and unreachable code in the docroot

| File | Lines | Status |
|---|---|---|
| `voucher_list.php` | 346 | **Zero references anywhere.** Unreachable. **DELETED** 2026-12-09. |

### ⚠️ CORRECTION — `index_backup.php` is NOT dead code

My first pass called this a "backup file in the web root" because of its name
and because it returned HTTP 400. **That was wrong, and the name is
dangerously misleading.** It is the **live hotspot captive portal**:

- Every router's `login.html` redirects to
  `index_backup.php?router_id=N&mac=...` (`mikrotik_setup.php`).
- It is registered in the walled garden as *"Portal yenyewe"*
  (`walled_garden_sync.php`).
- `lipia.php` receives its payment form.
- `unganisha_vocha.php` receives its voucher-redemption form.
- `trial_handler.php` redirects back to it on error.

The HTTP 400 was it correctly rejecting a request with no `router_id`/`mac`.

**It must not be deleted or renamed.** Renaming would require reflashing
`login.html` on every router, and the apex URL is baked into each one.

It does need the redesign — it is the page every paying customer sees — and it
should be **renamed last, if ever**, as a coordinated router-config change.

`generate_vouchers.php` (301 lines) is referenced only inside log strings and
comments — it appears to be reachable by direct URL only. **Needs your
confirmation** before it is placed in, or omitted from, the new navigation.

`setup_tariffs.php` is reachable, but only via a `header("Location: …")`
redirect from `my_mikrotiks.php` — never a link.

### F7 — Dependency inconsistency

Font Awesome is loaded at **two different versions** (6.5.0 in 13 files, 6.5.2
in 3). Google Fonts is requested from 13 separate pages. Chart.js is pulled in
by one page. No page preconnects consistently.

### F8 — Nothing is server-side paginated

`vouchers` holds 4,245 rows, `payment_transactions` 5,442, `error_logs`
58,100. Any table view over these needs server-side paging, filtering and
sorting; adding it client-side later is a rewrite.

---

## 3. Proposed navigation, checked against reality

The brief says: *"Only include pages and features that exist or are approved
for implementation. Do not create nonfunctional navigation links."*

Here is the brief's proposed nav, audited item by item.

### Builds on what exists

| Nav item | Backs onto | Status |
|---|---|---|
| Dashboard | `user_dashboard.php` | exists |
| Routers | `my_mikrotiks.php`, `mikrotik_configs` (13) | exists |
| Network status | `router_health` (21) + `router_health_check.php` | **data exists, no UI** |
| PPPoE subscribers | `ppp_customers.php`, `ppp_customers` (0) | exists, unused |
| PPP profiles | `ppp_profiles.php`, `ppp_profiles` (0) | exists, unused |
| Vouchers | `vouchers` (4,245) | **data exists, UI orphaned** (F6) |
| Voucher generation | `generate_vouchers.php` | exists, reachability unclear |
| Subscription plans | `subscribe.php`, `subscription_plans` (3) | exists |
| Payments / Transactions | `payment_transactions` (5,442), `malipo_status.php` | exists |
| Cash-out | `cash_out.php`, `payout_requests` (29) | exists (missing from brief) |
| SMS | `sms_campaigns.php`, `sms_wallet.php` | exists (missing from brief) |
| Activity logs | `admin_error_logs.php`, `error_logs` (58,100) | exists |
| Resellers | `admin.php`, `users` (14) | exists |

### Does NOT exist — must not become a nav link yet

| Nav item | Why |
|---|---|
| **IP pools** | No table, no page. `ip_pools` was **dropped** when PtP was removed. Nothing backs this. |
| **Active PPPoE sessions** | No table. RouterOS `/ppp/active` is live-only — needs a per-view API call against the router. Not implemented. |
| **Active hotspot sessions** | `active_users` table exists but holds **0 rows**; live sessions are on the router, not in MySQL. Not implemented. |
| **Hotspot subscribers** | No such entity. Would have to be *derived* from `vouchers` / `payment_transactions` by phone number. A product decision, not a UI one. |
| **Reports** | No page, no aggregation layer. Net-new. |
| **Users and permissions** | Only `users.role` (`admin` / `user`). There is no permission system to administer. |
| **Billing** | No billing entity distinct from `subscriptions` + `payment_transactions`. Needs definition. |

### Proposed structure (only what is real)

```
Overview
  Dashboard

Network
  Routers                 my_mikrotiks.php
  Network status          NEW — reads router_health
  PPPoE subscribers       ppp_customers.php
  PPP profiles            ppp_profiles.php

Hotspot
  Vouchers                NEW UI over vouchers (4,245)
  Generate vouchers       generate_vouchers.php
  Tariffs                 setup_tariffs.php

Business
  Payments                malipo_status.php + payment_transactions
  Cash-out                cash_out.php
  Subscription            subscribe.php

Communication
  SMS campaigns           sms_campaigns.php   (admin only)
  SMS usage               sms_wallet.php

Admin   (role = admin)
  Resellers               admin.php
  Activity logs           admin_error_logs.php
  Recoveries              admin_recoveries.php
  Payout holds            admin_payout_holds.php
```

Items from the brief that do not exist are held in a **"Proposed — needs
backend"** appendix rather than rendered as links.

PPPoE and Hotspot stay separate sections, as instructed. No PtP anywhere.

---

## 4. Proposed approach

### Stage 2 — Design system (no page changes)

Create `assets/tech5g.css` with one token block: deep-blue primary, light
surface, blue-grey secondary, and green/amber/red reserved **only** for status.
Build the component layer (sidebar, topbar, card, table, form, badge, modal,
toast, pagination, empty state, skeleton).

Delivered as a single static reference page so the system can be reviewed
before any production page is touched.

### Stage 3 — Shared layout

Promote `ppp_ui.php`'s `pppHead()` into a real layout: `layout_head.php`,
`layout_nav.php`, `layout_foot.php`. Migrate the 6 System-B pages first —
they already use a shared head, so they are the cheapest and lowest-risk
proof.

### Stage 4 — Dashboard

Rebuild `user_dashboard.php` on the layout. **Patched in place**, because
production holds a hand-added nav block.

Every metric sourced from a real table: router counts from `mikrotik_configs`
+ `router_health`; voucher and revenue figures from `vouchers` and
`payment_transactions`; subscription figures from `subscriptions`. PPPoE tiles
will legitimately read **0** — that is the true value and will be shown as an
empty state, not hidden.

### Stage 5 — Core modules, then PPPoE

Routers, vouchers, payments, cash-out, admin. Server-side paging from the
start (F8).

### Stage 6 — i18n

Extract strings to `lang/{sw,en}.php`, add `t()`, keep `$_SESSION['lang']`.
Largest slice; deliberately last so it extracts from finished markup once
rather than twice.

### Stage 7 — QA

Route-by-route check that every form action, POST handler, redirect, session
check and reseller-isolation filter behaves as before.

---

## 5. Constraints I will hold to

- No new frontend framework. Plain PHP + one CSS file + minimal vanilla JS.
- Every existing URL, form action and POST parameter preserved.
- `auth_check.php`, sessions and the `$is_admin` scoping untouched.
- All output escaped with the existing `h()` helper.
- No secrets in frontend code.
- No production deployment without separate approval.

---

## 6. Decisions I need from you before Stage 2

1. **`voucher_list.php`** (346 lines, unreachable) — rebuild it as the
   Vouchers page, or delete it and start fresh?
2. **`index_backup.php`** (664 lines in the web root) — may I remove it?
3. **`generate_vouchers.php`** — is it in daily use via direct URL, or
   superseded?
4. ~~**Default language**~~ — **DECIDED: Swahili default.** `$_SESSION['lang']`
   defaults to `sw`; EN is opt-in via the switcher.
5. ~~**Dark mode**~~ — **DECIDED: light only.** No dark theme. The token block
   carries a single light surface set, which removes a whole class of
   contrast testing.
6. **"Hotspot subscribers"** — still open. Do you want a customer entity
   derived from phone numbers across `vouchers` / `payment_transactions`?
   A product decision with backend work behind it.

### Decisions recorded 2026-12-09

| Decision | Answer |
|---|---|
| `voucher_list.php` | **Delete** — done |
| `index_backup.php` | **Keep** — it is the live portal (see correction above) |
| Default language | **Swahili** |
| Theme | **Light only** |
| `generate_vouchers.php` | still open |
| Hotspot subscribers | still open |
