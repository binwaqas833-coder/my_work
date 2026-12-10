# TECH5G — PHP Project Verification & MikroTik PtP Final Architecture

**Date:** 2026-12-08
**Status:** Verification and architecture. Awaiting approval before implementation.
**Companion document:** [`TECH5G_PTP_ARCHITECTURE_AUDIT.md`](TECH5G_PTP_ARCHITECTURE_AUDIT.md)
— the deep evidence audit. This document answers the verification questions and
fixes the architecture; it cites that one rather than repeating it.

Claims are tagged **[VERIFIED]**, **[ASSUMPTION]** or **[UNKNOWN]**.

> **Answering the premise directly:** yes — **your project is PHP.** The
> production WiFi billing and *all* MikroTik management run on plain PHP 8.3 in
> this repository. No framework. The FastAPI application found earlier is real and
> live, but it does **not** manage a single MikroTik router. Detail in §1 and §3.

---

## 1. Verified project architecture

**[VERIFIED]** Inspected from this repository and the production host. Nothing was
assumed.

| Aspect | Finding |
|---|---|
| Backend language | **PHP** — 8.3 in production (`php8.3-fpm`), 8.5.8 on the dev machine |
| Framework | **None — plain PHP.** No `composer.json`, no `composer.lock`, no `vendor/`, no front controller. 95 `.php` files at repository root, each its own entry point |
| Dependencies | PHPMailer only, vendored by hand into `PHPMailer/src` |
| Frontend | **Server-rendered PHP.** Inline `<style>` and vanilla-JS `fetch()` in the same file as the markup — `user_dashboard.php` is 2,343 lines of all three. No SPA, no bundler, no `package.json` |
| Database | **MySQL 8**, schema `login_signup` |
| Schema source | `schema.sql` + 18 hand-ordered files in `migrations/` |
| API architecture | **No REST API in this repository.** Browser-facing endpoints return JSON to `fetch()` (`delete_voucher.php`, `generate_vouchers.php`, `check_payment_status.php`) but there is no versioned API, no router, no token auth |
| Auth | PHP file sessions + `users.role`; bcrypt (`process_engine.php:18`) |
| Deployment | nginx → PHP-FPM unix socket `/run/php/php8.3-fpm-tech5g.sock`; docroot **`/var/www/tech5g/app`** (`nginx root`, verified 2026-12-08 — the repository root maps to `app/`, not to `/var/www/tech5g` itself) |
| Background work | **Plain cron only** — 4 jobs in `/etc/cron.d/tech5g`. No Redis, no queue, no worker daemon |
| Tests | `tests/run.php` + 8 PHP test scripts |

**[VERIFIED] Reseller / router / site relationships:**

```
users (role='user' = reseller)
  └─ mikrotik_configs   router_id PK, user_id non-unique index
        ├─ tariffs      per user_id + router_id
        ├─ vouchers     per user_id + router_id   (4,967 rows)
        └─ router_health
  ├─ wg_peers           26 active tunnels
  └─ subscriptions → subscription_plans.max_routers
```

- **One reseller → many routers.** `user_id` is `KEY idx_user_id`, not unique. In
  production user 2 has 5 routers, users 4 and 9 have 2 each.
- **There is no site entity in the legacy schema.** A router *is* a site today.
  `access_points` is the nearest analogue and holds **0 rows** — unused.
- Routers cannot be shared between resellers and there is no mechanism to do so.

---

## 2. The separate Python application — verified and resolved

**[VERIFIED]** `/var/www/api.tech5g` is a real, live, **separate** application. It
is not part of this repository and shares no code with it.

| | This repo (`/var/www/tech5g`) | `/var/www/api.tech5g` |
|---|---|---|
| Stack | PHP 8.3, no framework | FastAPI 0.115.6, Uvicorn, SQLAlchemy 2 async |
| Database | MySQL `login_signup` (20 tables) | **PostgreSQL** `tech5g_api` (32 tables) |
| Migrations | hand-ordered `.sql` | Alembic |
| Services | php-fpm | `api-tech5g.service` + `api-tech5g-worker.service`, both `active (running)` |
| Vendors | **MikroTik only** | Omada, UniFi, Ruijie, simulator — **no MikroTik** |

### Answers to the specific questions

**Are both actively used? [VERIFIED] Yes — both are processing money right now.**
This is the most consequential finding in this document:

| Platform | Latest payment |
|---|---|
| `api.tech5g` | **2026-12-08 07:38:39** |
| this repo | **2026-12-08 07:35:54** |

Three minutes apart, on the morning of this audit.

**Which handles reseller registration? [VERIFIED] Both.** This repo via
`process_engine.php` (12 resellers, `role='user'`). The Python app via
`app/api/v1/auth.py` with `users` (29) and `tenants` (27).

**Which handles WiFi billing? [VERIFIED] Both, in parallel.**

| | This repo | `api.tech5g` |
|---|---|---|
| Vouchers | 4,967 | 886 |
| Payments | `payment_transactions` | 1,231 |
| Payouts | `payout_requests` | 5 |
| Customers | — (phone on voucher) | 364 |
| Wallets | derived per router | 27 |

**Which manages MikroTik routers? [VERIFIED] This repository, exclusively.**
`MikroTik` and `RouterOS` are **not referenced anywhere** in the Python app's
source, and its `Vendor` enum (`app/models/enums.py:25`) contains only
`omada | unifi | ruijie | simulator`.

**Do they share a database or API? [VERIFIED] No.** Different engines (MySQL vs
PostgreSQL), different hosts within the box, no foreign keys, no shared tables, no
cross-calls found. Whether any synchronisation job exists is **[UNKNOWN]** — none
was found.

**Do responsibilities overlap? [VERIFIED] Yes, substantially** — resellers/tenants,
vouchers, payments and payouts are implemented twice, and both are live. The
non-overlapping parts are: MikroTik management (this repo only) and
sites/tenants/vendor-adapters/RADIUS-model (Python only).

> **[ASSUMPTION] Strategic risk, flagged not resolved.** Two live systems taking
> payments for Wi-Fi with no shared ledger is a reconciliation hazard independent
> of PtP. This document does not attempt to resolve it, and PtP does not depend on
> resolving it — but it should not stay unexamined. Added to §18.

**Which should own PtP? [VERIFIED — your decision, 2026-12-08] This repository.**

The evidence pointed to `api.tech5g` (it has `sites`, `tenants`, a vendor-adapter
registry, a job queue and `audit_logs`). You chose this repo, and the
counter-argument is sound: **every line of MikroTik and WireGuard code in the
entire estate lives here**, and `api.tech5g` has no MikroTik adapter at all. PtP is
MikroTik work. Costs accepted: no job queue (cron only), convention-based tenant
isolation, no migration framework. Recorded in `TECH5G_PTP_ARCHITECTURE_AUDIT.md`
§0.

---

## 3. Existing MikroTik capabilities

**[VERIFIED]** The complete RouterOS API surface used anywhere in the codebase,
enumerated by extracting every quoted command path:

```
/ip/hotspot/user/{add,remove,set,print,reset-counters}
/ip/hotspot/user/profile/{add,print}
/ip/hotspot/{print,active/print,active/login,active/remove}
/ip/hotspot/{cookie/print,cookie/remove,host/print}
/ip/hotspot/profile/{print,set}
/ip/hotspot/walled-garden/{add,print}, /ip/hotspot/walled-garden/ip/{add,print}
/system/resource/print
/system/identity/print
```

**That is everything.** Hotspot users, profiles, cookies, plus reading resources
and identity.

| Capability | State | Evidence |
|---|---|---|
| Router registration | **Works** | `my_mikrotiks.php`, `save_mikrotik.php` |
| RouterOS API connectivity | **Works** | `routeros_api.class.php` (443 lines), port 8728 |
| Router authentication | **Works** | AES-256-GCM at rest, `config.php:178` |
| Hotspot management | **Works** | 17 helpers, `mikrotik_helper.php` |
| Router monitoring | **Works** | `router_health_check.php` + `router_health` |
| WireGuard integration | **Works** | §4 |
| Interface management | **Absent** | no `/interface` call |
| IP address management | **Absent** | no `/ip/address` call |
| Static routing | **Absent** | no `/ip/route` call |
| VLAN management | **Absent** | no `/interface/vlan` call |
| Firewall / NAT | **Absent** | no `/ip/firewall` call |
| DHCP | **Absent** | no `/ip/dhcp-server` call |
| Bandwidth management | **Absent** | no `/queue` call |
| Configuration backups | **Absent** | no `/system/backup` call |

**[VERIFIED] Important nuance — L2/L3 config exists as templates, not code.**
`tech5g-setup.rsc` and `downloads/tech5g_router_setup.rsc` *do* configure
`/interface bridge`, `/ip address`, `/ip pool`, `/ip dhcp-server`,
`/ip firewall {filter,mangle,nat}`, hotspot and walled-garden. But an operator
pastes them into a router once. They are not parameterised, rendered, versioned or
reconciled by the backend. **This is simultaneously the best starting asset for
PtP provisioning and the clearest gap.**

**[VERIFIED] RADIUS is absent here and inactive there.** Both `.rsc` scripts set
`use-radius=no` explicitly. The Python app models it (`radius_clients`), but that
table holds **0 rows** — modelled, not operational. Hotspot auth is local RouterOS
users created per voucher over the API.

**[VERIFIED] RouterOS version support is undeclared.** No version check exists
anywhere in the codebase. The `.rsc` syntax implies RouterOS 6/7. The actual
tested range is **[UNKNOWN]** and should be established before provisioning writes.

---

## 4. Existing WireGuard architecture

**[VERIFIED] from the live host.** This section was first written from a read-only
inspection; it has since been re-verified against the live host on 2026-12-08 after
the approved `AllowedIPs` change was applied (§11).

> **Correction (2026-12-08).** An earlier revision of this document, and the
> companion audit, stated that `wg0` was `10.50.0.0/24` with no peers. That was
> **wrong on both counts**: `wg0` is `10.100.0.1/24` with **5 peers**. The
> conclusion is unaffected — `wg0` still belongs to another product, and
> `10.100.0.0/24` still does not collide with the `10.64.0.0/12` downstream space
> — but the figures were wrong and are corrected here.

| Property | Value |
|---|---|
| Interface | `wg1` (note: `wg0` is `10.100.0.1/24`, port 51820, 5 peers — a different product on this shared VPS, not Tech5G) |
| Subnet | `10.60.0.0/24` |
| Listen port | 51821 |
| VPS endpoint | `66.29.143.116` |
| Peers in `wg1.conf` | 26 |
| Active rows in `wg_peers` | 26, octets `.2`–`.27` contiguous |
| `wg1.conf` last modified | 2026-12-08 08:02:45 — **changed by this work, with your approval; see §11** |
| `[Interface] Table` | **`off`** — so `AllowedIPs` creates **no** kernel routes on this host |

**Peer allocation mechanism — [VERIFIED]** `deploy/tech5g-provision-peer`
(192 lines, bash), reachable from PHP through one narrow sudoers entry
(`deploy/tech5g-wg.sudoers`). It is the only root-privileged operation the web app
can trigger, and it is well built: every argument regex-validated; it re-verifies
independently in the database that the user exists, is approved and is within
`max_routers`; PHP chooses neither octet nor keys; `flock` prevents two requests
taking the same address; the private key is shown once and never stored.

**`Table = off` — [VERIFIED], and decisive.** Because the interface suppresses
automatic route creation, adding a subnet to `AllowedIPs` makes the kernel *accept*
traffic from it but gives the VPS **no route back**. Any downstream space therefore
needs an explicit `ip route`. This single setting is the difference between PtP
routing working and failing silently, and it is why the applied change (§11) adds
both a route and a `PostUp`/`PostDown` pair rather than only widening `AllowedIPs`.

**CGNAT — [VERIFIED] already solved.** Routers dial *out* to the VPS, so no public
IP is needed at any site. This is the single most valuable asset for PtP.

**Capacity — [VERIFIED]** 253 addresses (`.2`–`.254`), 26 used, **227 free**.

**Does every remote router need its own tunnel? [VERIFIED answer: no]** — and this
is now the adopted design. See §6-C and §11.

**Can remote routers be managed through a routed gateway? [VERIFIED: yes, with one
change]** — made in this repository and described in §11.

---

## 5. Multi-site architecture

**[VERIFIED]** The legacy platform has no site concept; this is what PtP adds.
Phase 1 schema is applied — see §8.

```
users (reseller)
  └─ sites                      NEW — physical location, lat/long, status
       ├─ network_nodes         NEW — hub | relay | edge
       │     ├─ wg_peer_id      → wg_peers   (HUBS ONLY)
       │     └─ reached_via_node_id → the hub that routes to it
       ├─ router_endpoints      NEW — infrastructure routers (NOT billable)
       └─ (existing) mikrotik_configs — unchanged, still the billing unit
```

---

## 6. Three architectural recommendations

### A. Wireless equipment — MikroTik-only, as specified

**[VERIFIED supporting evidence]** All 15 production routers are MikroTik. All PtP
knowledge in the project (`.rsc` templates) is MikroTik-specific. The RouterOS API
client and all 17 helpers are MikroTik. The one vendor-neutral abstraction in the
estate (`api.tech5g/backend/app/adapters/`) is now out of scope by your §2 decision
and has no MikroTik adapter anyway.

**Recommendation: MikroTik-only, and do not build a vendor abstraction yet.** A
vendor-neutral layer with exactly one vendor behind it is cost without benefit.
**[ASSUMPTION]** Keep the door open cheaply instead: put RouterOS command
construction behind one module (e.g. `ptp_router_helper.php`) rather than inlining
`$API->write()` at call sites, as `generate_vouchers.php:207-211` does today. A
second vendor then means a second module, not a refactor of everything.

### B. Internet routing — hybrid: central gateway at the hub, local backup optional

**[VERIFIED constraint]** The platform has no transit capability today: no route
management, no multiple gateways.

**Recommendation: central internet gateway at the reseller's hub site, with
optional local backup internet per remote site. The gateway must not be the VPS.**

Reasons: routing customer traffic through the VPS would contradict the control-plane
separation the estate already follows, make Tech5G a transit provider with those
costs and liabilities, place customer traffic on a host shared with five unrelated
applications (`kitonga`, `yumexpress`, `mshihiri`, `access.tech5g`, `html`), and
turn one VPS into the outage domain for every site.

Phasing: static routes to the hub gateway first — sufficient and debuggable at 50
sites; local backup second, since it needs route preference and health-triggered
failover; OSPF only if the topology stops being a tree.

### C. Remote management — existing WireGuard, extended. Hub-routed.

**Recommendation: use what you already have.** A hardened, working management VPN
exists (§4). Introducing a second mechanism would add risk and no capability.

**Adopted design — one tunnel per hub:**

```
VPS ──WireGuard (one tunnel)──► HUB router
                                  │ PtP wireless
                   ┌──────────────┼──────────────┐
                 Site A         Site B         Site N
            (no tunnel — reached by route through the hub)
```

**[VERIFIED] consequences:** tunnel demand follows hub count, not site count —
**12-24 tunnels for 12 resellers**, against 227 free. The `/24` never needs
widening and the 26 live peers are never disturbed.

**[VERIFIED] the cost:** the hub tunnel becomes a single point of failure for
management of every site behind it. Customers stay online (the data plane is
local), but no voucher can be pushed and no expiry enforced on those routers until
it returns. This is the same signature already seen in production, where
`expire_vouchers.php` correctly refused to expire 37 vouchers it could not remove
from four unreachable routers — under PtP that blast radius becomes a hub's whole
subtree. Mitigations, cheapest first: alert loudly on hub-down (already `critical`
in `network_events`); give one remote site per hub a secondary tunnel as a back
door; keep `max_routers` headroom so a hub can be promoted.

---

## 7. Proposed PtP network topology

**[ASSUMPTION] — proposed.**

```
                         INTERNET
                            │
              ┌─────────────┴─────────────┐
              │ VPS 66.29.143.116         │
              │ CONTROL PLANE ONLY        │
              │ PHP + MySQL + wg1         │
              └─────────────┬─────────────┘
                            │ WireGuard: ONE tunnel per hub
                            │ AllowedIPs = 10.60.0.N/32, 10.64.X.0/22
              ┌─────────────┴─────────────┐
              │ HUB SITE                  │
              │ MikroTik + internet uplink│  ← gateway lives HERE
              │ tunnel 10.60.0.N          │
              │ downstream 10.64.X.0/22   │
              └──┬──────────┬──────────┬──┘
          PtP    │   PtP    │   PtP    │     wireless backhaul
                 │          │          │     (data plane — local)
            ┌────┴───┐ ┌────┴───┐ ┌────┴───┐
            │ Site 1 │ │ Site 2 │ │ Site N │
            │hotspot │ │hotspot │ │hotspot │
            └────────┘ └────────┘ └────────┘
            mgmt 10.64.X.0/24 · transit 10.64.X+1.0/24 in /30s
```

---

## 8. Database models — Phase 1 applied

**[VERIFIED]** `migrations/2026-12-08_ptp_network_foundation.sql` (239 lines) was
written and applied **before** the strict-instruction brief in this document's
request; it is modelling only and writes to no router. It follows the repo's
conventions (dated name, Swahili *why* header, `CREATE TABLE IF NOT EXISTS`,
`INSERT IGNORE`) and **applied twice with no error** — idempotent, which
`schema.sql` itself is not.

It deliberately contains **no `CREATE TRIGGER`** (the production DB user lacks the
privilege, ERROR 1419, and a migration that stops at a trigger silently skips the
rest) and **no `ADD COLUMN IF NOT EXISTS`** (MariaDB-only; MySQL 8 rejects it).
Both have broken migrations in this project before.

Nine tables: `sites`, `router_endpoints`, `network_nodes`, `ptp_links`, `ip_pools`,
`ip_allocations`, `transit_networks`, `link_metrics`, `network_events`. Local DB:
20 → **29 tables, 36 foreign keys**.

Still to come (Phase 3, **not written**): `config_templates`, `config_revisions`,
`config_backups`, `static_routes`, `vlans`, `bandwidth_policies`.

---

## 9. Proposed API endpoints

**[ASSUMPTION] — proposed.** This repo has no REST API (§1), so PtP follows the
existing pattern: one PHP file per action, session-authenticated, JSON to `fetch()`.
A versioned API is **not** recommended here — it would be the only one in the
codebase.

```
ptp_sites.php          GET list / POST create, update
ptp_nodes.php          assign node role, bind endpoint, set reached_via
ptp_links.php          CRUD for links
ptp_link_status.php    current status + recent metrics (JSON for charts)
ptp_topology.php       graph JSON for visualisation
ptp_ipam.php           allocate / release from ip_pools
ptp_provision.php      render config; dry_run=1 returns WITHOUT applying
ptp_backup.php         take / list / download router backups
ptp_rollback.php       revert to previous config_revision
ptp_events.php         list / acknowledge network_events
```

**Every one must scope on `user_id` server-side from `$_SESSION`, never from a
request parameter.** Legacy isolation is per-query (§13), so this is the rule that
keeping resellers separate depends on.

---

## 10. Proposed dashboard modules

**[ASSUMPTION] — proposed.** Added to the existing sidebar in `user_dashboard.php`
alongside Vocha Mfumo / Cash Out / My Mikrotiks:

```
Mtandao (Network)
 ├─ Topology       graph; node colour = status
 ├─ PtP Links      table + link detail (metrics, events, revisions)
 ├─ Sites          site CRUD, hub/edge role
 ├─ Endpoints      infrastructure routers; provision / backup / rollback
 ├─ IP Management  pools, allocations, utilisation
 └─ Matukio        network events, acknowledge
```

Infrastructure must be visually separate from the billable hotspot views so an
operator cannot mistake a PtP endpoint for a revenue site.

---

## 11. RouterOS provisioning strategy

**[VERIFIED] The `AllowedIPs` fix is done in this repository.**

`deploy/tech5g-provision-peer` wrote `AllowedIPs = <tunnel_ip>/32` — a single host
route — at two places (the new-tunnel path and the `--regenerate` path). With
hub-routed management, **the VPS could not reach any remote site router at all.**

The peer line now carries the hub's downstream prefix as well:

```
AllowedIPs = 10.60.0.N/32, 10.64.X.0/22
```

The `/22` is derived **arithmetically** from the tunnel octet, not allocated from a
table:

```
i = octet - 2;  10.(64 + (i*4)/256).((i*4) % 256).0/22
```

No stored state, no allocation race, and regenerating a peer returns the same
prefix. Every peer gets one (not only hubs), because the arithmetic guarantees no
collision and any router may later be promoted to hub without a WireGuard change.

**[VERIFIED by test]** across all 253 octets: **253 unique /22s, 0 duplicates**,
all inside `10.64.0.0/12` (`10.64.0.0/22` … `10.67.240.0/22`), every boundary
correctly aligned.

A subtle trap was found and handled: the octet allocator decides "address in use"
by grepping the `AllowedIPs` line (line 202). Changing the line's format without
updating that pattern would have made it **hand out addresses already in use.**
The pattern now matches the `/32` token precisely, with literal dots. Verified:

| Test | Result |
|---|---|
| Used octets detected in new `x/32, y/22` format | pass |
| Free octets correctly reported free | pass |
| Octet `5` does not match `50` | pass |
| **Legacy `/32`-only lines still detected** | **pass** — critical at rollout time, when all 26 live peers were still in the old format |
| Used octets detected against the **live converted** config | **pass** — all of `.2`–`.27`, next free correctly `.28` |

### Applied to production — 2026-12-08, on your explicit approval

The in-place option was taken ("apply it in place, don't rotate keys"), so no
reseller had to re-paste a router configuration. Rollout script:
`deploy/tech5g-wg-add-downstream` (`--dry-run` by default, `--apply` to execute).
It refuses to run unless it is root and `wg1` exists, aborts if any interface or
other `.conf` already uses `10.64`–`10.79`, backs the config up, rewrites only the
`AllowedIPs` lines, and applies with `wg syncconf` so the interface never drops.

**[VERIFIED] after the change:**

| Check | Result |
|---|---|
| Peers before / after | 26 / 26 |
| `AllowedIPs` lines converted | 26 of 26; **0** `/32`-only remaining |
| Keys changed | **0** — diff of every `PublicKey`/`PrivateKey`/`PresharedKey` is empty |
| Handshakes | 15 before, 15 after |
| `[Interface]` otherwise | unchanged |
| `ip route get 10.64.0.1` / `10.79.255.254` | both `dev wg1` |
| Reboot persistence | `PostUp`/`PostDown` present |

Backup: `/etc/wireguard/wg1.conf.bak-20261208-080245`. Rollback is
`cp -a <backup> /etc/wireguard/wg1.conf && wg syncconf wg1 <(wg-quick strip wg1)`
plus `ip route del 10.64.0.0/12 dev wg1`.

The provisioner was deployed in the same window, to
`/usr/local/sbin/tech5g-provision-peer` (750 `root:root`) and the reference copy at
`/var/www/tech5g/private/deploy/` (644 `tech5g:tech5g`). Both were byte-identical to
the repository baseline beforehand, so no production drift was overwritten. Without
this second step existing peers would have been correct while every **new** tunnel
reverted to `/32`-only. Verified afterwards through the real `sudo -u tech5g` path:
invalid input is still rejected with clean JSON, and `wg1` was left untouched.

**Provisioning sequence for a PtP link — [ASSUMPTION], not implemented:**
backup both endpoints → render from template → `dry_run` and present the diff →
apply A, verify reachability, apply B → verify link → record revision; roll back
on any failure. **No write may be enabled before backup and rollback exist** (§12).

---

## 12. Backup and rollback strategy

**[VERIFIED] Nothing exists today.** No `/system/backup` call anywhere;
`tech5g-api-backup.timer` backs up a database, not routers.

**[ASSUMPTION] Requirement, stated as a gate:** PtP provisioning writes IP
addresses, routes and wireless settings — precisely the operations that strand a
remote router. A bad write to a remote PtP endpoint is a site outage needing a
physical visit, and under hub-routed management a bad write to a *hub* is an outage
for its whole subtree.

**Therefore: `config_backups` and rollback must ship before the first router write
is enabled.** Proposed: `/system/backup` plus an `/export compact` text copy per
endpoint before every change; `config_revisions` chained by
`previous_revision_id`; rollback re-applies the previous export; a scheduled
pre-change backup verified by checksum.

> **[CORRECTION — 2026-12-08, from implementing Phase 3]** Two parts of that
> proposal did not survive contact with RouterOS and were **not** built as written:
>
> 1. **"Rollback re-applies the previous export" is unsafe.** An `/export` is full of
>    `add` lines. Re-applying it to a router that still holds those items produces
>    *duplicates*, not the previous state. The only true whole-config restore is
>    `/system/reset-configuration` followed by import — which drops the link by
>    definition, i.e. the exact outcome rollback exists to prevent. Shipped instead:
>    an exact line **diff** (`ptpConfigDiff()`, which ignores the per-export
>    timestamp), manual targeted revert, and `ptpSafetyNetScript()` — a
>    *commit-confirmed* scheduler that undoes a change after N minutes unless
>    cancelled. There is deliberately no "restore everything" button.
> 2. **`/system/backup` is not used.** It writes a file onto the router, which is
>    itself a write and can fill a small hAP/RB's disk. Backups use `/export` only,
>    which returns text and creates nothing. `show-sensitive` is never passed.
>
> Also note: comparing a stored backup to the live config by raw `sha256` cannot
> work — RouterOS restamps every export — so the write gate compares via the diff.
> `config_revisions` was not needed; `config_backups` + the diff covers it.

> **[CORRECTION — 2026-12-09, from first contact with a live router]** Point 2 above
> is now wrong in its second half, and it had been wrong since Phase 3b was written.
>
> **RouterOS does not return `/export` output over the API at all.** Verified against
> a production router (10.60.0.3, RouterOS **7.23.2**, board L009UiGS-2HaxD):
> `$API->comm('/export')` returns an **empty array**, with `error_no = 0` — no error,
> simply nothing. `/export` is a console command; its output never reaches the API
> protocol. So `ptpExportConfig()` could never have produced a backup, and the three
> reply shapes it carefully handles do not occur. Nothing had caught this because
> every test fed it a stub.
>
> Since backup is the **gate for every router write** (§12), this meant the gate was
> resting on a mechanism that returns nothing. Shipped instead: `ptpConfigSnapshot()`,
> which builds the snapshot from the read-only `/print` whitelist, covering exactly
> the sections the system writes to — addresses, routes, interfaces, queues and OSPF.
> It is **not** a full-config backup, and that limit is deliberate and documented:
> it answers "is what we are about to change still what we last saw?", which is what
> the gate needs.
>
> Two further facts from the live router:
> - **Volatile fields must be stripped or the gate shuts forever.** Traffic counters
>   (`fp-rx-byte`, `tx-byte`, packet counts) change every second, so two snapshots of
>   an unchanged router differ. This is the same failure as the raw-`sha256` trap,
>   in a new disguise. With `PTP_SNAPSHOT_IGNORE` applied, two snapshots taken 6
>   seconds apart under live traffic are byte-identical.
> - **A true `/export` is still reachable over SSH** — port 22 is open on the router
>   (`SSH-2.0-ROSSSH`). That would give a genuine whole-config backup, but needs SSH
>   credentials, which are not stored anywhere today. `ptpExportConfig()` is kept
>   solely as the parser for that path if it is ever built.

---

## 13. Security requirements

**[VERIFIED] Already in place:** AES-256-GCM router credentials
(`config.php:178`); bcrypt passwords; a single narrow sudoers entry with a root
script that trusts nothing from PHP; `flock` against allocation races; CSRF via
`hash_equals` on money operations; `SELECT … FOR UPDATE` on payouts;
`PAYOUTS_ENABLED` kill switch; `error_logs` audit trail; cross-tenant attempt
logging (`my_mikrotiks.php:166,182`).

**[VERIFIED] Requirements for PtP:**

1. **Tenant isolation is convention-based.** No row-level security exists. Every
   PtP query must carry `user_id`; every table in §8 has the column so it can.
   This is the project's largest standing correctness risk.
2. **Dry-run before every write**, with the rendered config shown.
3. **Backup before every write** (§12).
4. **Role model is two-valued** (`admin`/`user`), so "may manage PtP" cannot be
   expressed today. Needed before resellers self-provision links.
5. **TLS verification is disabled** in the API client (`verify_peer => false`,
   `ADH:ALL` ciphers, `routeros_api.class.php:102`). Acceptable only because
   traffic rides WireGuard; it must never be relied on for direct management.
6. **`error_logs` has no retention policy** — 67,237 rows, ~1,200/day.
7. No secret, key or credential is reproduced in this document.

---

## 14. Billing integration strategy

The brief's constraints and how each is met:

| Must not | Status | Mechanism |
|---|---|---|
| Break existing reseller accounts | **Met** | No change to `users`, auth or roles |
| Change WiFi subscription pricing | **Met** | `tariffs`, `subscription_plans` untouched |
| Change payment integrations | **Met** | No change to `payment_helper.php`, `balance_helper.php`, Snippe |
| Count PtP links as billable access points | **Met — verified** | below |
| Count PtP endpoints as WiFi subscribers | **Met** | Endpoints are not `customers`/`vouchers` rows; no subscriber record is created |
| Duplicate existing router records | **Met** | `router_endpoints` is a separate table; `billable_router_id` *references* `mikrotik_configs` rather than copying it |
| Break hotspot authentication | **Met** | No change to `unganisha_vocha.php`, `mikrotik_helper.php` or hotspot profiles |

**[VERIFIED] How infrastructure is separated from billable resources.**
`mikrotik_configs` is the billing unit: `countUserRouters()`
(`mikrotik_helper.php:128`) counts its rows, `my_mikrotiks.php:101` compares that
to `subscription_plans.max_routers`, and `tech5g-provision-peer` applies the same
limit again to tunnels. Had PtP endpoints been stored there, a 50-site network
would have consumed ~50-100 quota units and forced a plan upgrade purely to own its
own backhaul — exactly what the brief forbids.

PtP endpoints therefore live in `router_endpoints` with
`is_infrastructure = 1`. **[VERIFIED by test]** after inserting 3 infrastructure
endpoints for reseller 2, `countUserRouters(2)` still returned **2**. The guarantee
is structural, not conventional.

**[VERIFIED] Hub-only tunnels also decouple tunnel quota from site count**, so
adding sites behind a hub consumes neither router quota nor tunnel quota.

---

## 15. Scalability — 50 and 500+ sites

| Scale | Verdict | Binding constraint |
|---|---|---|
| 10 sites | Works today | none |
| **50 per reseller** | **Supported** | needs the §11 production rollout + probe concurrency |
| 100 | Supported | metrics retention required |
| **500+** | **Needs work** | sequential polling; `link_metrics` volume |

**[VERIFIED] Tunnel capacity — no longer a constraint.** Hub-only tunnels mean
12-24 tunnels for 12 resellers against 227 free. The former hard ceiling (253
tunnels vs 600 endpoints) is gone.

**[VERIFIED] The primary constraint is now sequential health polling.**
`router_health_check.php:88` iterates routers in a single `while` loop on a 5-minute
cron with no concurrency. The probe itself is well built — `pimaRouter()` bails on
a 4-second TCP check and overrides the client's expensive defaults
(`attempts = 1`, `delay = 0`) — so worst case is ~4 s per unreachable router.
Estimating ~0.3 s healthy and 4 s dead at a 10% offline rate, the 300-second window
is exceeded at roughly **450-600 routers**: fine at 50 sites, failing at 500+.

Hub-routing makes this harder in two specific ways: each remote probe now crosses
the hub tunnel *and* a wireless hop, raising latency and timeout likelihood; and one
hub outage makes ~50 sites probe-fail at once, bursting ~50 × 4 s into a single
sequential run. **Probe concurrency is a Phase-2 requirement**, and because this
repo has no job queue it cannot be delegated — it must be built here.

**[VERIFIED] Metrics volume.** `router_health` keeps one row per router and
overwrites it; there is no history anywhere. At 50 sites × 2 endpoints × 5-minute
polling, a naive design produces ~2.9 M rows/year **per reseller**. `link_metrics`
is keyed `(link_id, bucket_start)` with no surrogate id to keep it compact, but
**retention/rollup must exist before polling is enabled at scale.**

**[VERIFIED] Shared host.** 8.6 GiB of 11 GiB RAM is in use by six applications.
Database size is not a concern (24 GB of 237 GB, 11%).

---

## 16. Implementation roadmap

**Phase 0 — prerequisites.** `AllowedIPs` fix **done in repo** (§11); production
rollout **awaiting approval**. Still open: customer-subnet uniqueness convention per
hub routing domain (customer LANs are all `192.168.x` by template today, and with
the hub as gateway they must be unique within a hub's routing domain).

**Phase 1 — foundation.** Schema **done** (§8). Remaining: read-only RouterOS
extension (`/interface/print`, `/ip/address/print` — the first calls outside the
hotspot surface), a `ptp_router_helper.php` so commands stop being inlined,
topology/link CRUD, topology view. *No router writes.*

**Phase 2 — visibility.** `link_metrics` with retention; link poller on cron;
**probe concurrency**; `network_events`; link charts. Still read-only.

**Phase 3 — safe writes.** `config_backups` **first**, then templates/revisions,
`dry_run`, and **rollback before any non-reversible write is enabled.** IPAM.

**Phase 4 — routing.** Transit networks, static routes, VLANs, loop validation.

**Phase 5 — policy.** Bandwidth queues, network permissions (§13.4).

**Phase 6 — advanced.** OSPF, failover, local-backup internet preference.

---

## 17. Risks

| Risk | Severity | Basis |
|---|---|---|
| Router write strands a remote site; no rollback exists | **Critical** | §12 |
| Hub tunnel outage = no management for its whole subtree | **Critical** | §6-C, new from hub-routing |
| Production `AllowedIPs` not yet rolled out → VPS cannot reach remote routers | **High** | §11, awaiting approval |
| Cross-tenant leak via a query missing `user_id` | **High** | §13.1 |
| **Two live platforms both taking payments, no shared ledger** | **High** | §2 — pre-existing, independent of PtP |
| Sequential polling at 500+ sites | Medium | §15 |
| `link_metrics` volume unmanaged | Medium | §15 |
| Customer subnets not unique per hub domain | Medium | §16 Phase 0 |
| Two-valued role model | Medium | §13.4 |
| RouterOS version drift; tested range unknown | Medium | §3 |
| ~~Tunnel address exhaustion~~ | Resolved | hub-only tunnels |
| ~~PtP consuming billing quota~~ | Resolved — verified | §14 |

---

## 18. Outstanding questions

**Infrastructure**

1. **Approve the production `AllowedIPs` rollout?** Repo is fixed; the VPS is not.
   Nothing past Phase 1 is testable until this lands.
2. For the 26 existing peers: append the `/22` in place (no key rotation,
   resellers unaffected) or `--regenerate` each (rotates keys, every reseller must
   re-paste their router config)? **[ASSUMPTION]** in-place is better.
3. ~~What RouterOS versions are deployed across the 15 production routers?~~
   **Partly answered 2026-12-09:** 10.60.0.3 runs **7.23.2** (L009UiGS-2HaxD), so the
   v7 OSPF syntax built in Phase 6 is correct for it. The other 14 are still unread —
   8 of 26 wg1 peers are reachable, so the rest can be sampled when authorized.
4. Convention for customer-LAN uniqueness within a hub routing domain?
5. What is `/var/www/access.tech5g`? Still **[UNKNOWN]**; it holds a valid
   certificate and is served by nginx.

**Product / business**

6. **Two live platforms are both taking payments** (§2). Is this intentional
   transition, and which is authoritative? This is the largest open question in
   the estate and it is not a PtP problem.
7. Who owns the hub internet uplink — Tech5G or the reseller? Determines whether
   Tech5G becomes a transit provider.
8. Does 50 sites/reseller apply to one pilot or all 12? (12 × 50 = 600 endpoints
   changes §15's conclusions.)
9. May resellers self-provision PtP links, or admin-only? The role model cannot
   express a middle ground today.
10. Is local backup internet per remote site in scope for v1, or hub-only?

---

## Appendix — what this exercise changed

**[VERIFIED]** In the repository:

| File | Change |
|---|---|
| `docs/TECH5G_PTP_FINAL_ARCHITECTURE.md` | this document (new) |
| `docs/TECH5G_PTP_ARCHITECTURE_AUDIT.md` | companion audit, revised with decisions |
| `deploy/tech5g-provision-peer` | `AllowedIPs` widened + allocator pattern hardened (§11) |
| `migrations/2026-12-08_ptp_network_foundation.sql` | Phase 1 schema (new) |

**[VERIFIED]** Applied to production afterwards, on explicit approval
(commit `d820920`):

| Target | Change |
|---|---|
| `/etc/wireguard/wg1.conf` | 26 `AllowedIPs` lines widened in place; route + `PostUp`/`PostDown` added. No keys rotated, no handshake lost (§11) |
| `/usr/local/sbin/tech5g-provision-peer` | updated so new tunnels get the `/32, /22` format |
| `/var/www/tech5g/app/delete_voucher.php` | `affected_rows` read before `close()` — removes the only 5xx on the platform |
| `/var/www/tech5g/app/save_mikrotik.php` | `UPDATE … WHERE router_id AND user_id`, ending router duplication and credential mixing |
| `/var/www/tech5g/app/dashboard_chaguo.php` | renders every router instead of an arbitrary `LIMIT 1`; affects 3 live multi-router resellers |

**Still not changed:** any router configuration; any billing, pricing or payment
logic; the Python application; the PtP migration (applied locally only, **never to
production**). No production service was restarted — the PHP fixes needed no reload
because the pool runs with `opcache.validate_timestamps=1`.

**Caveat on the `delete_voucher.php` fatal.** It is proven by local A/B test and by
the code being unambiguously wrong under PHP 8, **not** by a production log entry:
the tech5g pool's configured error log did not exist, so PHP-level errors were being
discarded. That file has since been created, and logging verified end to end.
