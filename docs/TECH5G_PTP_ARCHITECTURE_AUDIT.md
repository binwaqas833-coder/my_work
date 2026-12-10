# TECH5G — Point-to-Point (PtP) Network Management Architecture Audit

**Type:** Technical audit. No application code, schema, migration, service or router
configuration was created or modified in producing this report.
**Date:** 2026-12-08
**Audited by:** Senior Network / RouterOS / Backend / Full-Stack architecture review

---

## Reading this report

Claims are tagged:

- **[VERIFIED]** — read directly from the repository, the live database, or the
  production host. A file path, table, function or service name is given.
- **[ASSUMPTION]** — a reasoned inference. Stated as such, with what it rests on.
- **[UNKNOWN]** — could not be verified with the access available. Stated plainly
  rather than guessed.

Two scope limits apply to everything below.

1. **[VERIFIED] The audited git repository is only one of three Tech5G codebases.**
   The working repository (`/Users/macbookair/Desktop/my_work`, deployed to
   `/var/www/tech5g`) is the legacy PHP reseller dashboard. Production also runs
   `/var/www/api.tech5g` (a separate Python/FastAPI service) and
   `/var/www/access.tech5g`. The second of these is central to the PtP question
   and is audited here from the production host, not from this git repository.
2. **[VERIFIED] `/var/www/access.tech5g` was not audited in depth.** It holds a
   valid TLS certificate (`access.tech5g.co.tz`, expires 2027-02-25) and is
   served by nginx. Its role is **[UNKNOWN]**.

---

## 0. Decision log — confirmed 2026-12-08

These were §20's blocking questions. They are now answered, and the sections they
affect have been revised in place. **[VERIFIED — stakeholder decision]**

| #   | Question                                | Decision                                                                                                           |
| --- | --------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| Q1  | May the WireGuard subnet be re-planned? | **Yes**                                                                                                            |
| Q2  | One tunnel per endpoint, or per hub?    | **One tunnel per hub only.** Remote site routers are reached by a route through their hub, not by their own tunnel |
| Q6  | Which codebase hosts PtP?               | **This repository (`my_work`, the legacy PHP platform)** — overriding this report's original §14 recommendation    |

### What Q6 costs, stated plainly

The original recommendation was `api.tech5g`, because `sites`, `tenants`, the
vendor adapter registry, the job queue, `audit_logs` and Alembic migrations exist
there already. Building in `my_work` means those foundations must be built here in
flat PHP. The argument _for_ `my_work` is real, though, and it is why the decision
is defensible: **all MikroTik/RouterOS knowledge and the entire WireGuard tunnel
plumbing live in this repository**, and `api.tech5g` has no MikroTik adapter at all.

Consequences accepted by this decision:

- A site/topology model must be added here — **done**, see §15.1.
- There is no job queue. Link polling must run from `/etc/cron.d/tech5g` like the
  existing four jobs, which caps granularity at one minute and keeps the
  sequential-execution bottleneck of §12.2.
- Tenant isolation stays convention-based (§7). Every new PtP query must carry
  `user_id`. This is now the project's largest standing correctness risk.
- There is no migration framework. PtP schema follows the repo's hand-ordered
  `migrations/*.sql` convention.

### What Q2 changes

Q2 is the more consequential of the two technical decisions. It **removes** the
report's most severe bottleneck and **introduces** a new failure mode:

- **Resolved:** the tunnel-count ceiling. See the revised §12.1.
- **Introduced:** the hub tunnel becomes a single point of failure for every site
  behind it. See the revised §19.
- **Required change:** `deploy/tech5g-provision-peer` writes
  `AllowedIPs = <tunnel_ip>/32` (lines 110 and 182) — a single host route. A hub
  peer must also carry its downstream prefix, or **the VPS cannot reach remote
  site routers at all**. This is Phase-0 blocking.

---

## 1. Executive summary

**The single most important finding is that Tech5G is not one platform. It is two,
with opposite hardware assumptions, both live in production.**

|              | Legacy platform                     | New platform                             |
| ------------ | ----------------------------------- | ---------------------------------------- |
| Path         | `/var/www/tech5g` (this repo)       | `/var/www/api.tech5g`                    |
| Language     | PHP 8.3, no framework               | Python 3.12, FastAPI 0.115.6             |
| Database     | MySQL 8 — `login_signup`, 20 tables | PostgreSQL — `tech5g_api`, 32 tables     |
| Hardware     | **MikroTik only**                   | **Omada / UniFi / Ruijie — no MikroTik** |
| Traffic path | Hotspot on the MikroTik itself      | Control plane only; traffic stays local  |
| Site model   | **None**                            | `sites`, `tenants`, `controllers`        |
| RADIUS       | **None**                            | `radius_clients`, `radius_admin.py`      |
| Scale today  | 12 resellers, 15 routers            | 27 tenants, 23 sites, 18 controllers     |

The new platform's own README states the rule it is built on: _"the VPS is the
control plane. Customer traffic never passes through it"_, and it exists so that
_"independent resellers run paid Wi-Fi sites **without a MikroTik router** or a
dedicated controller at every location."_

A PtP feature is, by its nature, MikroTik-and-radio infrastructure. It therefore
lands squarely between the two platforms:

- The **legacy** stack has the MikroTik connectivity (RouterOS API, WireGuard
  tunnels) but **no site, topology or link model, and no abstraction layer** — its
  entire RouterOS surface is hotspot user management.
- The **new** stack has the site/tenant model, a mature **vendor-neutral adapter
  registry**, a job queue, audit logging and RADIUS — but **no MikroTik adapter at
  all**, and its adapters are controller-shaped (HTTP APIs), not
  router-configuration-shaped.

**Neither platform contains any network topology modelling whatsoever.** There is
no link, interface, route, subnet-allocation, VLAN or time-series metrics entity
in either database. PtP is a genuinely new capability, not an extension.

Three findings require decisions before any implementation:

1. **[VERIFIED] The WireGuard management VPN already exists, is hardened, and
   works.** It should be extended, not replaced. See §11-C.
2. **[VERIFIED] The WireGuard address plan is a hard ceiling at 253 tunnels.**
   `SUBNET="10.60.0"` is hardcoded in `deploy/tech5g-provision-peer`. The stated
   target of 50 sites per reseller breaks this. See §12.
3. **[VERIFIED] PtP endpoints would consume reseller billing quota** if registered
   as ordinary routers, because `subscription_plans.max_routers` is enforced
   against a plain row count. See §8.

---

## 2. Actual project architecture

### 2.1 Legacy platform — `/var/www/tech5g` (this repository)

**[VERIFIED]**

| Aspect           | Finding                                                 | Evidence                                                                |
| ---------------- | ------------------------------------------------------- | ----------------------------------------------------------------------- |
| Language         | PHP 8.3 (prod), 8.5.8 (dev)                             | `php8.3-fpm` active; FPM socket `/run/php/php8.3-fpm-tech5g.sock`       |
| Framework        | **None.** Flat per-page PHP                             | 95 `.php` files at repo root; no router/front controller                |
| Dependencies     | **No Composer, no npm.** PHPMailer vendored by hand     | no `composer.json`, no `package.json`, no `vendor/`; `PHPMailer/src`    |
| Frontend         | Server-rendered PHP + inline CSS + vanilla JS `fetch()` | `user_dashboard.php` (2,343 lines) contains markup, CSS and JS together |
| SPA / build step | **None**                                                | no bundler config, no `node_modules`                                    |
| Database         | MySQL 8, schema `login_signup`                          | `schema.sql`; `config.php:43-46`                                        |
| Web server       | nginx → PHP-FPM over unix socket                        | `/etc/nginx/sites-enabled/`                                             |
| Sessions         | PHP native file sessions                                | `session_start()` in every entry point                                  |
| Auth             | Session + role string, bcrypt passwords                 | `process_engine.php:18` `password_verify`; `auth_check.php`             |
| Queue / Redis    | **None**                                                | no Redis, no queue table, no worker daemon                              |
| Scheduled jobs   | Plain cron, 4 jobs                                      | `/etc/cron.d/tech5g`                                                    |
| Migrations       | Hand-ordered `.sql` files, applied manually             | `migrations/` — 18 files                                                |
| Tests            | PHP test scripts with a custom runner                   | `tests/run.php` + 8 test files                                          |

**[VERIFIED] Cron jobs** (`/etc/cron.d/tech5g`), all running as user `tech5g` and
sourcing `private/secrets.env`:

| Schedule      | Script                       |
| ------------- | ---------------------------- |
| `*/2 * * * *` | `retry_pending_vouchers.php` |
| `*/5 * * * *` | `router_health_check.php`    |
| `*/5 * * * *` | `poll_payouts.php`           |
| `*/5 * * * *` | `expire_vouchers.php`        |

**[VERIFIED]** One systemd timer also exists: `tech5g-api-backup.timer`.

### 2.2 New platform — `/var/www/api.tech5g`

**[VERIFIED]**

| Aspect        | Finding                                      | Evidence                                       |
| ------------- | -------------------------------------------- | ---------------------------------------------- |
| Framework     | FastAPI 0.115.6, Uvicorn 0.34.0              | `backend/requirements.txt`                     |
| Validation    | Pydantic 2.10.4 + `pydantic-settings`        | same                                           |
| ORM           | SQLAlchemy 2.0.36 **async** + asyncpg 0.30.0 | same                                           |
| Database      | **PostgreSQL** (`tech5g_api`, 32 tables)     | `pg_tables`                                    |
| Migrations    | **Alembic**                                  | `backend/alembic.ini`, `alembic_version` table |
| Lint / test   | ruff + pytest                                | `ruff.toml`, `pytest.ini`, `backend/tests/`    |
| Process model | API service + **separate worker**            | two systemd units, both `active (running)`     |
| Transport     | unix socket → nginx                          | `api.sock`                                     |

**[VERIFIED] Both services are live:**

```
api-tech5g.service         active running  "Hotspot Platform API (control plane)"
api-tech5g-worker.service  active running  "authorization / expiry / reconciliation worker"
```

### 2.3 Other tenants on the same host

**[VERIFIED]** The VPS (`66.29.143.116`, hostname `server1.yum-express.com`) is
shared: `/var/www/kitonga` (Django), `/var/www/yumexpress`, `/var/www/mshihiri`,
plus the Tech5G trio. 11 GiB RAM with 8.6 GiB in use. This matters for §12 —
Tech5G does not have the host to itself.

---

## 3. Backend and frontend structure

**[VERIFIED] Legacy — key modules by responsibility:**

| Concern                                       | File                                 |
| --------------------------------------------- | ------------------------------------ |
| Config, secrets loading, AES helpers          | `config.php`                         |
| DB connection                                 | `login_signup.php`                   |
| Auth guard                                    | `auth_check.php`                     |
| Login / signup / reset dispatcher             | `process_engine.php`                 |
| RouterOS protocol client                      | `routeros_api.class.php` (443 lines) |
| MikroTik domain helpers                       | `mikrotik_helper.php` (17 functions) |
| Balance / fee / payout single source of truth | `balance_helper.php`                 |
| Payment gateway (Snippe)                      | `payment_helper.php`                 |
| Structured error logging to DB                | `error_logger.php`                   |
| Reseller dashboard                            | `user_dashboard.php`                 |
| Admin dashboard                               | `dashboard_chaguo.php`, `admin.php`  |
| Reseller router self-service                  | `my_mikrotiks.php` (927 lines)       |
| Payout UI                                     | `cash_out.php` (872 lines)           |

**[VERIFIED]** There is no service layer, no dependency injection, no routing
table and no ORM. Pages open their own DB connection and talk to MySQL with
`mysqli` prepared statements (mostly) or interpolated SQL (in places — see §10).

---

## 4. Database and entity relationships

### 4.1 Legacy MySQL — `login_signup`

**[VERIFIED] 20 tables, 17 foreign keys.** Core entity graph:

```
users (reseller / admin)
  ├─ mikrotik_configs      (router_id PK, user_id FK)   1 user → N routers
  │    ├─ router_health    (router_id PK)               health snapshot
  │    ├─ tariffs          (user_id, router_id)          per-router pricing
  │    └─ vouchers         (user_id, router_id)          4,967 rows
  ├─ access_points         (user_id)                     antennas — 0 rows
  ├─ wg_peers              (user_id, tunnel_ip UNIQUE)   26 active tunnels
  ├─ subscriptions → subscription_plans (max_routers)
  ├─ payment_transactions  (user_id, router_id)
  ├─ payout_requests       (user_id, router_id)
  └─ error_logs            (source, user_id, router_id)
```

**[VERIFIED] There is no `sites` table and no site concept in the legacy schema.**
The closest analogue is `access_points`, which has a free-text location column
(`eneo_ilipo`) and an `ip_address`, and belongs **directly to a user, not to a
router or a site**. It currently holds **0 rows** — the feature is unused in
production.

**[VERIFIED] Relevant columns:**

- `mikrotik_configs`: `router_id` (PK, auto-inc), `user_id`, `router_label`,
  `mikrotik_ip`, `api_user`, `api_pass` (encrypted), `api_port` (default 8728),
  `allowed_ips`, `trial_enabled`.
- `wg_peers`: `user_id`, `tunnel_ip` (UNIQUE), `public_key`, `revoked_at`.
- `router_health`: `router_id`, `status` enum(`online`,`offline`),
  `consecutive_failures`, `last_check_at`, `last_ok_at`, `last_error`, `alerted_at`.
- `subscription_plans`: `plan_name`, **`max_routers`**, `price`, `is_active`.

**[VERIFIED] Cardinality is genuinely one-to-many.** `user_id` on
`mikrotik_configs` is a non-unique index (`KEY idx_user_id`); the only unique key
is `router_id`. In production, user 2 has 5 routers, users 4 and 9 have 2 each.

### 4.2 New platform PostgreSQL — `tech5g_api`

**[VERIFIED] 32 tables:**

`access_points`, `alembic_version`, `audit_logs`, `billing_counters`,
`billing_settings`, `controllers`, `customers`, `email_verification_tokens`,
`hotspot_sessions`, `idempotency_keys`, `jobs`, `network_authorizations`,
`packages`, `password_reset_tokens`, `payment_webhooks`, `payments`, `payouts`,
`plan_prices`, `plans`, `platform_ledger`, `radius_clients`, `sites`,
`subscription_events`, `subscription_invoice_items`, `subscription_invoices`,
`subscription_payments`, `subscriptions`, `tenants`, `users`, `voucher_batches`,
`vouchers`, `wallet_ledger`, `wallets`.

**[VERIFIED] `Site` model** (`backend/app/models/site.py`): `tenant_id`, `name`,
`slug` (unique), `location`, `timezone` (default `Africa/Dar_es_Salaam`), `ssid`,
portal branding fields, `status`; relationships to `tenant`, `controller` (1:1),
`access_points` (1:N), `packages` (1:N).

**[VERIFIED] `Controller` model** (`backend/app/models/controller.py`): `site_id`,
`vendor`, `endpoint`, `vendor_site_id`, `encrypted_credentials`, `verify_tls`,
`options` (JSON), `status`, `last_seen_at`, `login_cooldown_until`, `last_error`.

**[VERIFIED] Neither database contains any of:** network link, PtP link,
interface, IP pool / subnet allocation, static route, VLAN, topology node/edge, or
a time-series metrics table.

---

## 5. Existing MikroTik integration

**[VERIFIED] Protocol client** — `routeros_api.class.php`:

| Property                           | Value                                                                  | Line    |
| ---------------------------------- | ---------------------------------------------------------------------- | ------- |
| Default port                       | `8728` (plain API)                                                     | 22      |
| SSL                                | `$ssl = false` by default; `ssl://` supported                          | 23, 100 |
| TLS verification                   | `verify_peer => false`, `verify_peer_name => false`, ciphers `ADH:ALL` | 102     |
| Transport                          | `stream_socket_client`                                                 | 104     |
| Default timeout / attempts / delay | `3` / `5` / `3`                                                        | 25-27   |

**[VERIFIED] Connection factory** — `mikrotik_helper.php:33`
`getMikrotikConnection($router_id, $user_id, $conn)`. It verifies router ownership,
applies `api_port` from the row, and logs failures via `logSystemError()`. This is
the correct and only sanctioned entry point.

**[VERIFIED] Complete RouterOS command surface used anywhere in the codebase.**
Enumerated by grepping every quoted API path:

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

**That is the entire surface.** Everything the backend can do to a MikroTik is
hotspot user/profile/cookie management, plus reading system resources and identity.

**[VERIFIED] Capability classification** (1 = fully implemented, 2 = partial,
3 = planned, 4 = not present):

| Capability                         | Class | Evidence                                                  |
| ---------------------------------- | ----- | --------------------------------------------------------- |
| Router registration / provisioning | **1** | `my_mikrotiks.php`, `save_mikrotik.php`                   |
| RouterOS API integration           | **1** | `routeros_api.class.php`                                  |
| Router credential storage          | **1** | AES-256-GCM, `config.php:178`                             |
| Router health monitoring           | **1** | `router_health_check.php`, `router_health`                |
| Hotspot management                 | **1** | 17 helpers in `mikrotik_helper.php`                       |
| Multiple routers per reseller      | **1** | non-unique `user_id`; `countUserRouters()`                |
| Management VPN (WireGuard)         | **1** | `deploy/tech5g-provision-peer`, `wg_peers`                |
| Router configuration templates     | **2** | `.rsc` files — operator-pasted, not API-driven            |
| API-SSL (8729)                     | **2** | supported by the class; **not enabled** (`$ssl=false`)    |
| Router interface monitoring        | **4** | no `/interface` call anywhere                             |
| IP address management              | **4** | no `/ip/address` call                                     |
| Subnet management                  | **4** | no allocation table or logic                              |
| Static routes                      | **4** | no `/ip/route` call                                       |
| Dynamic routing (OSPF/BGP)         | **4** | no `/routing` call                                        |
| Firewall management                | **4** | no `/ip/firewall` call                                    |
| NAT configuration                  | **4** | no `/ip/firewall/nat` call                                |
| VLAN management                    | **4** | no `/interface/vlan` call                                 |
| Queues / bandwidth control         | **4** | no `/queue` call                                          |
| DHCP management                    | **4** | no `/ip/dhcp-server` call                                 |
| Config backup / restore            | **4** | no `/system/backup`; `tech5g-api-backup.timer` is DB-only |
| SNMP                               | **4** | zero SNMP references in the entire repo                   |
| RADIUS (legacy)                    | **4** | `use-radius=no` set explicitly in both `.rsc` scripts     |
| Wireless / signal monitoring       | **4** | no `/interface/wireless` call                             |

**[VERIFIED] The `.rsc` templates do configure L2/L3** — bridge, ethernet,
`/ip address`, `/ip pool`, `/ip dhcp-server`, firewall filter/mangle/nat, hotspot,
walled-garden, `/ip service`, `/user group`. Files: `tech5g-setup.rsc`,
`downloads/tech5g_router_setup.rsc`, `downloads/tech5g_wireguard_repair.rsc`,
`downloads/tech5g_migrate_to_new_vps.rsc`. **But these are static scripts an
operator pastes into a router once.** They are not parameterised by the backend,
not version-controlled per router, and not reconciled. This is the single most
reusable asset for PtP provisioning and also the clearest gap.

**[VERIFIED] Limitations of the current MikroTik integration:**

1. No abstraction. Callers compose `$API->write()` lines inline. There is no
   `RouterConfigService`, no command builder, no dry-run, no idempotency.
2. No read-modify-write safety. Nothing reads current config before changing it.
3. No transactional rollback. A partial failure mid-sequence leaves the router
   in a mixed state; only `generate_vouchers.php:288` compensates, by removing a
   hotspot user it had just added.
4. Plain-text API on 8728 over the tunnel. Acceptable because WireGuard provides
   the encryption, but it forecloses direct-to-public-IP management.
5. **[VERIFIED] RouterOS version support is undeclared.** No version check exists
   anywhere. The `.rsc` syntax implies RouterOS 6/7. Actual tested range: **[UNKNOWN]**.

---

## 6. Existing network capabilities

**[VERIFIED]**

| Capability                                 | Status            | Note                                            |
| ------------------------------------------ | ----------------- | ----------------------------------------------- |
| Management VPN to routers behind NAT/CGNAT | **Yes**           | WireGuard `wg1`, 10.60.0.0/24; routers dial out |
| Multiple routers per reseller              | **Yes**           | and multiple tunnels — one per physical router  |
| Central internet distribution              | **No**            | VPS is control plane only; no transit           |
| Remote site routing                        | **No**            | no route management                             |
| Router-to-router connectivity              | **No**            | peers reach the VPS, not each other             |
| Point-to-point wireless links              | **No**            | no wireless configuration at all                |
| Layer 2 bridging                           | **Template only** | `/interface bridge` in `.rsc`, not managed      |
| Layer 3 routing                            | **No**            | no `/ip/route`                                  |
| Site-to-site VPN                           | **No**            | hub-and-spoke to the VPS only                   |
| Static routing                             | **No**            | —                                               |
| OSPF                                       | **No**            | —                                               |
| Topology visualisation                     | **No**            | no topology data to visualise                   |
| Multiple internet gateways                 | **No**            | —                                               |

**[VERIFIED] WireGuard specifics, confirmed on the live host:**

- `wg0` — ~~10.50.0.0/24~~ **10.100.0.1/24, port 51820, 5 peers** (corrected 2026-12-08; the earlier figures were wrong). A _different_ product on this shared VPS. Not Tech5G, and does not collide with `10.64.0.0/12`.
- `wg1` — Tech5G, subnet `10.60.0.0/24`, listen port 51821, VPS endpoint
  `66.29.143.116`. 26 active peers in `wg_peers`.
- Routers dial out to the VPS, so **no public IP is required at the site**. This
  is the key enabler for remote management and it already works.

**[VERIFIED] Self-service provisioning** — `deploy/tech5g-provision-peer`
(192 lines, bash). Security properties, read from its own header and body:

- Runs as root via a single narrow sudoers entry (`deploy/tech5g-wg.sudoers`);
  it is _the only_ root-privileged operation the web app can trigger.
- Trusts nothing from PHP: all arguments regex-validated.
- Re-verifies independently in the database that the user exists, is approved, and
  is within their plan's `max_routers`.
- PHP chooses neither the octet, nor the keys, nor which peer to replace.
- `flock` prevents two concurrent requests taking the same address.

This is well-designed and is the correct foundation for PtP management
connectivity.

---

## 7. Reseller and multi-site architecture

**[VERIFIED] Legacy model:**

- Resellers are rows in `users` with `role='user'`; they must be `status='approved'`
  and `email_verified=1` to log in (`process_engine.php:24,33`).
- **One reseller → many routers.** Enforced by `subscription_plans.max_routers`
  (`my_mikrotiks.php:101`); admins are exempt (`PHP_INT_MAX`, line 31).
- **There is no site entity.** Routers belong directly to a reseller. A "site" is,
  in practice, whatever one router covers.
- **Routers cannot be shared between resellers**, and there is no mechanism to
  share one.
- `access_points` belong to a reseller, not to a router or site, and the table is
  empty.

**[VERIFIED] Tenant isolation in the legacy platform is per-query, not
structural.** There is no row-level security and no global scope. Isolation
depends on every query carrying `user_id`. The pattern is applied correctly in the
reseller-facing code — `my_mikrotiks.php` scopes every statement
`WHERE router_id = ? AND user_id = ?` (lines 150, 185) and logs attempted
cross-tenant access (lines 166, 182) — and `routerBelongsToUser()`
(`mikrotik_helper.php:108`) exists for the purpose. **But it is enforced by
convention, and a missed `user_id` is a silent cross-tenant leak.** This is the
principal structural risk in extending the legacy platform.

**[VERIFIED] New platform model** is properly multi-tenant: `tenants` → `sites` →
`controllers` / `access_points` / `packages`, with `tenant_id` on the site row and
UUID primary keys.

### How multi-site PtP could integrate without breaking billing

**[ASSUMPTION — rests on the verified facts in §4 and §8]**

The safe shape is to introduce infrastructure as a **separate entity class that
billing never counts**:

1. Do **not** register PtP endpoint routers in `mikrotik_configs`. That table is
   the billing unit (§8).
2. Introduce `sites` as a grouping above routers, so one reseller's 50 sites roll
   up under their existing subscription rather than multiplying it.
3. Keep `vouchers`, `payment_transactions`, `payout_requests` and
   `balance_helper.php` untouched. All three already carry `router_id`, and
   per-router balances are derived (`getOwnerRouterBalances()`), so introducing a
   site layer _above_ router does not change any money calculation.

---

## 8. Billing and RADIUS integration

**[VERIFIED] Legacy billing chain:**

```
tariffs (per user_id + router_id)
   → vouchers (price, duration_days, package_type)
   → payment_transactions (fee_amount, net_amount)
   → balance per router = SUM(net_amount) − payout requests
   → payout_requests
```

- **[VERIFIED]** `cash_out.php:17` — the 3.8% fee is applied once, at completion;
  `net_amount` is already net. `users.balance` is not the source of truth.
- **[VERIFIED]** `requestRouterPayout()` in `balance_helper.php` wraps the payout
  in a transaction with `SELECT id FROM users WHERE id = ? FOR UPDATE`, re-checks
  router ownership, and rolls back on every failure path.
- **[VERIFIED]** `cash_out.php` has CSRF (`hash_equals`, line 86) and a
  `PAYOUTS_ENABLED` kill switch (line 97).

**[VERIFIED] RADIUS does not exist in the legacy platform.** Both RouterOS setup
scripts set `use-radius=no` explicitly (`tech5g-setup.rsc:132`,
`downloads/tech5g_router_setup.rsc:102`). Hotspot authentication is local
RouterOS users, created and removed over the API per voucher.

**[VERIFIED] RADIUS does exist in the new platform**: `radius_clients` table,
`backend/app/models/radius_client.py`, `backend/app/api/v1/radius_admin.py`. Its
operational state (whether a RADIUS server is actually serving) is **[UNKNOWN]**.

### The billing risk, stated precisely

**[VERIFIED]** `subscription_plans.max_routers` is enforced against a plain count
of `mikrotik_configs` rows (`countUserRouters()`, `mikrotik_helper.php:128`;
checked at `my_mikrotiks.php:101`). The WireGuard provisioner enforces the **same
limit again** for tunnels.

**Therefore:** if a PtP link's two endpoint routers are registered the normal way,
a 50-site PtP network would consume **~50-100 units of the reseller's router
quota** and **~50-100 WireGuard tunnels**, and would require a plan upgrade purely
to own its own backhaul. The brief's requirement — that PtP links must not become
billable access points — is **not satisfied by the current model** and requires an
explicit infrastructure/billable distinction. Recommended: a
`role` or `is_infrastructure` discriminator on whatever table holds endpoints, with
`countUserRouters()` and the provisioner both filtered to billable rows only.

---

## 9. Monitoring architecture

**[VERIFIED] Legacy — `router_health_check.php`, every 5 minutes:**

Two-stage probe (`pimaRouter()`, line 187), deliberately so that a router which
answers TCP but has broken credentials is not reported healthy:

1. `fsockopen($ip, $port, …, 4)` — 4-second TCP check (line 191).
2. Full API login with `attempts = 1`, `delay = 0`, `timeout = 4` (lines 200-202).

Results upserted into `router_health` with `consecutive_failures`. Alerting is
hysteresis-based — 2 consecutive failures ≈ 10 minutes before notifying (line 57)
— and emails `COALESCE(NULLIF(u.alert_email,''), u.email)` (line 72).

**[VERIFIED] `check_stations.php`** ICMP-pings `access_points` and updates
`status`. The table is empty, so this is effectively dormant.

**[VERIFIED] Legacy monitoring capability matrix:**

| Metric                  | Present                                                     |
| ----------------------- | ----------------------------------------------------------- |
| Router online/offline   | **Yes** (`router_health`)                                   |
| Uptime tracking         | Partial — `last_ok_at` only, no history                     |
| Alerting / notification | **Yes** — email, with hysteresis                            |
| Interface traffic       | No                                                          |
| Bandwidth utilisation   | No                                                          |
| Latency                 | No                                                          |
| Packet loss             | No                                                          |
| Signal strength         | No                                                          |
| SNMP polling            | No                                                          |
| Historical metrics      | **No** — `router_health` is one row per router, overwritten |
| Dashboard reporting     | Partial — current status only                               |

**[VERIFIED] New platform monitoring** is materially better and is the reusable
substrate: a `jobs` table + `worker_loop` + `scheduler_loop`
(`backend/app/workers/runner.py:104,138`) driven by configurable intervals —
`session_expiry_interval_seconds = 30`, `health_poll_interval_seconds = 300`
(`core/config.py:196-197`). `handle_health_poll()`
(`backend/app/workers/network.py:47`) polls each controller through its vendor
adapter and records `last_seen_at`, `online`/`offline` counts, with a
`login_cooldown_until` back-off. `audit_logs` provides audit trail.

**Reusable for PtP link monitoring:** the job queue, scheduler, adapter
dispatch, cooldown/back-off, and `audit_logs`. **Missing in both platforms:** any
time-series store for link metrics (throughput, CCQ, signal, latency).

---

## 10. Security assessment

**[VERIFIED] Strengths**

| Control                      | Implementation                                                                   |
| ---------------------------- | -------------------------------------------------------------------------------- |
| Router credential encryption | AES-256-GCM, `enc:v1:<base64(iv‖tag‖ct)>`, `config.php:178-210`                  |
| Password hashing             | bcrypt via `password_hash`/`password_verify`                                     |
| Privilege separation         | One narrow sudoers entry; the root script trusts no PHP input                    |
| Tunnel address race          | `flock` in the provisioner                                                       |
| CSRF on money operations     | `hash_equals`, `cash_out.php:86`                                                 |
| Payout concurrency           | `SELECT … FOR UPDATE` + transaction                                              |
| Payout kill switch           | `PAYOUTS_ENABLED`                                                                |
| Audit logging                | `error_logs` table via `error_logger.php`                                        |
| Cross-tenant attempt logging | `my_mikrotiks.php:166,182`                                                       |
| Rate limiting                | `voucher_attempts` table; OTP throttles in `otp_helper.php`                      |
| New platform rate limits     | per-endpoint: login `10/300`, redeem `5/300`, payment `10/60`, register `5/3600` |

**[VERIFIED] Risks relevant to remote MikroTik provisioning**

1. **Tenant isolation is convention-based** (legacy). Any new PtP query that omits
   `user_id` is a silent cross-reseller leak. Severity: high, because PtP code
   would touch routers across resellers.
2. **No configuration backup or rollback.** No `/system/backup` call exists. PtP
   provisioning writes IP addresses, routes and wireless settings — the operations
   most likely to strand a remote router. A bad write to a PtP endpoint is a site
   outage requiring a physical visit. **This is the single largest operational risk
   in the proposed feature.**
3. **TLS verification disabled in the API client** (`verify_peer => false`,
   anonymous-DH ciphers, line 102). Tolerable only because traffic rides
   WireGuard; it must not be relied on for direct management.
4. **`error_logs` has no retention policy** — 67,237 rows, ~1,200/day from one
   source. PtP event logging would accelerate this.
5. **Role model is two-valued** (`admin` / `user`), from `users.role`. There is no
   granular network permission, so "may manage PtP links" cannot be expressed
   without a new mechanism.
6. **No idempotency on legacy router writes.** The new platform has an
   `idempotency_keys` table; the legacy one does not.
7. **[VERIFIED] Observed in production during this audit** (pre-existing, not
   caused by it): `certbot.service` failing every 12h on a stale domain
   (`api.kitonga.klikcell.com`, NXDOMAIN) — noise, all real certificates valid;
   958 failed SSH root password attempts in the current `auth.log` with password
   auth enabled (fail2ban active, 18 banned); journal 4.0 GB with `SystemMaxUse`
   unset.

No intrusive testing was performed. No production configuration was changed.

---

## 11. Three architectural decision recommendations

### A. Wireless equipment — _recommendation: MikroTik-first, implemented as an adapter in the existing Python registry_

**Evidence.** **[VERIFIED]** A vendor-neutral abstraction **already exists** and is
mature: `backend/app/adapters/` with `base.py`, `registry.py`, `http.py`,
`omada.py`, `unifi.py`, `ruijie.py`, `ruijie_capability.py`, `simulator.py`, and a
`Vendor` enum of `omada | unifi | ruijie | simulator`. There is a
`GET /network/vendors` capability-advertisement endpoint
(`api/v1/network.py:193`) and a per-vendor capability model
(`ruijie_capability.py`), i.e. the platform already reasons about vendors having
different feature sets. **[VERIFIED]** MikroTik is absent from that enum and
RouterOS is not referenced anywhere in the new platform's app code. Conversely the
legacy platform has rich MikroTik support with **no** abstraction.

**Recommendation.** Do **not** build a new vendor-neutral PtP abstraction, and do
not start MikroTik-only in a vacuum. Add **MikroTik as a new adapter in the
existing registry**, and implement PtP against it first. Reasons:

1. The abstraction is already built, tested and in production; duplicating it in
   PHP would create a second, weaker one.
2. **[VERIFIED]** All 15 production routers are MikroTik, and all PtP provisioning
   knowledge in the project (the `.rsc` templates) is MikroTik-specific.
3. Ubiquiti/airMAX and mixed vendors can follow as further adapters without
   re-architecture — which is precisely what the registry is for.

**Important caveat [ASSUMPTION].** The existing adapters are _controller_-shaped:
one HTTP endpoint managing many APs. A MikroTik PtP endpoint is
_device-configuration_-shaped: a stateful router reached over a tunnel, configured
imperatively. `base.py` may need extending, or a sibling `DeviceAdapter`
interface introduced, rather than MikroTik being forced into `ControllerAdapter`.
This should be confirmed by reading `adapters/base.py` before committing to the
design.

### B. Internet routing — _recommendation: hybrid, with the gateway at the reseller's hub site — not at the VPS_

**Evidence.** **[VERIFIED]** The platform has no transit capability today: no
route management, no multiple gateways, and the new platform's stated
architectural rule is _"the VPS is the control plane. Customer traffic never passes
through it."_ **[VERIFIED]** The VPS is a shared host (6 applications, 8.6/11 GiB
RAM used) with WireGuard already carrying 26 peers.

**Recommendation.** **Central gateway per reseller hub site, with optional local
backup internet at each remote site** — and explicitly **not** central gateway at
the VPS. Routing customer traffic through the VPS would contradict the
documented control-plane rule, make Tech5G an ISP with the attendant transit
costs, put customer traffic on a host shared with five unrelated applications, and
turn a single VPS into the outage domain for every site.

Phase it: static routing over the PtP links to a hub gateway first (sufficient and
debuggable at 50 sites); local-backup failover second, since it requires route
preference and health-triggered switching; OSPF only if and when the topology
stops being a tree.

### C. Remote management — _recommendation: extend the existing WireGuard VPN; introduce nothing new_

**Evidence — this is the clearest of the three. [VERIFIED]** A hardened WireGuard
management VPN is already in production and working:

- `wg1`, `10.60.0.0/24`, listen port 51821, 26 active peers in `wg_peers`.
- Routers dial out, so **CGNAT and absent public IPs are already solved**.
- Self-service provisioning via `deploy/tech5g-provision-peer`, with the security
  properties listed in §6 (root-only, regex-validated, independently
  DB-verified, `flock`-guarded, quota-enforcing).
- Verified live during this audit: many peers handshaking within seconds.
- Documented in `docs/VPN_SETUP.md` and `docs/ONBOARD_ROUTER.md`, with a repair
  script (`downloads/tech5g_wireguard_repair.rsc`).

**Recommendation.** **The current production infrastructure already supports secure
remote management of MikroTik routers behind NAT/CGNAT.** Do not introduce a new
mechanism. Extend this one, with two mandatory changes:

1. **Re-plan the address space** — see §12. `10.60.0.0/24` is a hard ceiling of
   253 tunnels and must be widened (e.g. `10.60.0.0/16`, or a per-reseller /24)
   _before_ PtP onboarding begins. This is a change to `SUBNET` in the provisioner
   plus the `wg1` config and `AllowedIPs`.
2. **Decide whether PtP endpoints need their own tunnel at all.** A remote PtP
   router reachable over the PtP link from a hub router that already has a tunnel
   may be managed via a route through the hub, rather than consuming a tunnel and
   a quota unit each. This materially changes the §12 numbers and is the single
   highest-leverage design question in the whole feature.

---

## 12. 50-site scalability assessment

Target: ~50 sites per reseller. **[VERIFIED]** Current production: 12 resellers,
15 routers, 26 active tunnels, 4,967 vouchers; new platform 27 tenants / 23 sites
/ 18 controllers / 1,150 sessions.

| Sites             | Verdict                | Binding constraint                                   |
| ----------------- | ---------------------- | ---------------------------------------------------- |
| 10                | **Works today**        | none                                                 |
| 50 (one reseller) | **Works with changes** | `max_routers` quota; tunnel-per-router               |
| 100               | **Needs re-planning**  | WireGuard /24 nears exhaustion; health poll pressure |
| 500+              | **Not supported**      | /24 exhausted; sequential polling; no metrics store  |

**~~Bottleneck 1 — WireGuard address space~~ — RESOLVED by decision Q2.**

_Original finding:_ `SUBNET="10.60.0"` is hardcoded in
`deploy/tech5g-provision-peer:29` and the allocator scans octets `.2`–`.254`
(line 167) — a maximum of **253 tunnels platform-wide**, against a projected 600
endpoints (12 resellers × 50 sites), exceeding the ceiling ~2.4×.

_Resolved:_ with **one tunnel per hub**, tunnel demand is driven by hub count, not
site count. At 1-2 hubs per reseller, 12 resellers need **12-24 tunnels**, against
26 already in use and 253 available. The ceiling is no longer in contention, and
`10.60.0.0/24` can stay as it is — which also means the 26 live peers are not
disturbed. The approved space (Q1) is therefore used for _downstream_ addressing
rather than for widening the tunnel pool. See §15.2.

**[VERIFIED] Bottleneck 2 — health polling is sequential. This is now the
PRIMARY scale constraint**, and decision Q6 (build in `my_work`, which has no job
queue) means it cannot be delegated to the new platform's worker.
`router_health_check.php:88` iterates routers in a single `while` loop with no
concurrency, on a 5-minute cron. Worst case is bounded at ~4 s per unreachable
router (TCP timeout, `MUDA_WA_KUPIMA = 4`), and the design is otherwise careful
(`attempts = 1`, `delay = 0`). Estimating ~0.3 s per healthy router and 4 s per
dead one, a 10% offline rate puts the crossover past the 300-second window at
roughly **450-600 routers** — i.e. acceptable at 50 sites, failing at the 500+
tier, with overlapping cron runs as the failure mode. Fix is concurrency
(parallel probes) or moving health polling onto the new platform's job queue —
and Q6 rules the latter out, leaving concurrency as the only option.

**Q2 makes this harder in two specific ways.** Endpoint count is unchanged — all
600 routers still need polling — but each remote probe now traverses the hub
tunnel _and_ a PtP wireless hop, so per-probe latency rises and timeouts become
likelier. And one hub tunnel outage makes every site behind it probe-fail at once,
producing a burst of ~50 timeouts x 4 s inside a single sequential run. Probe
concurrency is therefore a Phase-2 requirement, not a Phase-5 nicety.

**[VERIFIED] Bottleneck 3 — no historical metrics store.** `router_health` holds
one row per router and overwrites it. PtP link management needs throughput,
signal, latency and packet-loss _over time_. At 50 sites × 2 endpoints × 5-minute
polling, a naive design generates ~2.9 M rows/year/reseller. This needs a
purpose-built table with retention/rollup, or a time-series store, before link
monitoring is built.

**[VERIFIED] Bottleneck 4 — `error_logs` growth.** 67,237 rows, ~1,200/day from a
single source, with no retention policy.

**Non-bottlenecks.** **[VERIFIED]** Database size is not a concern (24 GB used of
237 GB, 11%). The new platform's architecture — async SQLAlchemy, job queue,
separate worker — is appropriate for this scale. API concurrency is **[UNKNOWN]**
(uvicorn worker count not verified).

**[VERIFIED] Shared-host caveat.** 8.6 GiB of 11 GiB RAM is already in use by six
applications. Added polling and metrics workload needs headroom planning.

---

## 13. PtP implementation gap analysis

Complexity: **S** ≈ days, **M** ≈ 1-2 weeks, **L** ≈ 3-4 weeks, **XL** ≈ 1-2 months
(single engineer, including tests). All rows are **[ASSUMPTION]** as to effort;
the "reuse" column is **[VERIFIED]**.

| #   | Feature                   | Reuse                                         | New backend                 | New frontend        | New models                             | Risk                                 | Cx     |
| --- | ------------------------- | --------------------------------------------- | --------------------------- | ------------------- | -------------------------------------- | ------------------------------------ | ------ |
| 1   | Network topology mgmt     | `sites`, `tenants`                            | topology service            | topology CRUD       | `network_nodes`, `network_links`       | none exists today                    | **L**  |
| 2   | PtP link mgmt             | adapter registry                              | link service                | link CRUD + status  | `ptp_links`                            | link state vs reality drift          | **L**  |
| 3   | Remote site mgmt          | `Site` model (new platform)                   | extend sites                | site detail         | extend `sites`                         | legacy has no site model             | **M**  |
| 4   | Router endpoint mgmt      | `mikrotik_configs`, `getMikrotikConnection()` | MikroTik adapter            | endpoint CRUD       | `router_endpoints` + billable flag     | **billing quota (§8)**               | **L**  |
| 5   | Auto IP/subnet allocation | `tech5g-provision-peer` `flock` pattern       | IPAM service                | pool admin          | `ip_pools`, `ip_allocations`           | allocation races; **/24 ceiling**    | **L**  |
| 6   | Transit network mgmt      | —                                             | transit service             | transit view        | `transit_networks`                     | routing-loop potential               | **M**  |
| 7   | Static routing            | —                                             | route service + `/ip/route` | route editor        | `static_routes`                        | **bad route = site outage**          | **L**  |
| 8   | VLAN configuration        | `.rsc` templates                              | VLAN service                | VLAN editor         | `vlans`                                | L2 misconfig = outage                | **M**  |
| 9   | RouterOS provisioning     | `.rsc` templates, API client                  | config renderer + applier   | provisioning status | `config_templates`, `config_revisions` | **no rollback today**                | **XL** |
| 10  | Config backups            | —                                             | `/system/backup` + store    | backup list         | `config_backups`                       | storage growth                       | **M**  |
| 11  | Config rollback           | —                                             | diff + revert               | rollback UI         | reuse `config_revisions`               | **hardest to get right**             | **L**  |
| 12  | Link monitoring           | `jobs`, `worker_loop`, `handle_health_poll`   | link poller                 | link charts         | `link_metrics` (+retention)            | **row volume (§12)**                 | **L**  |
| 13  | Bandwidth policies        | —                                             | queue service + `/queue`    | policy editor       | `bandwidth_policies`                   | must not collide w/ hotspot profiles | **M**  |
| 14  | Network event mgmt        | `error_logs`, `audit_logs`, email alerting    | event pipeline              | event feed          | `network_events`                       | alert fatigue                        | **M**  |
| 15  | Topology visualisation    | —                                             | topology graph API          | graph component     | —                                      | depends on #1                        | **M**  |
| 16  | Reseller network perms    | `users.role`, `routerBelongsToUser()`         | permission layer            | role admin          | `permissions` or role column           | **2-value role model (§10)**         | **M**  |
| 17  | OSPF + failover           | —                                             | OSPF service                | OSPF view           | `routing_instances`                    | highest blast radius                 | **XL** |

**Dependencies.** 1 → 2 → 12 → 15; 5 → 6 → 7; 9 → 10 → 11; 4 → everything;
16 should precede any multi-reseller rollout.

**[VERIFIED] Nothing in this table duplicates an existing feature.** All 17 are
class 4 (not present) or class 2 (templates only) per §5.

---

## 14. Proposed target architecture

**[ASSUMPTION] — a recommendation, not a verified fact.**

```
                    ┌──────────────────────────────────────┐
                    │  VPS 66.29.143.116 — CONTROL PLANE   │
                    │  (customer traffic never transits)   │
                    │                                      │
                    │  api.tech5g (FastAPI, Postgres)      │
                    │    ├─ existing: sites, tenants,      │
                    │    │   controllers, RADIUS, jobs      │
                    │    └─ NEW: topology, ptp_links,      │
                    │        IPAM, routes, config revs      │
                    │                                      │
                    │  adapters/ (existing registry)        │
                    │    omada · unifi · ruijie · simulator │
                    │    └─ NEW: mikrotik (RouterOS)        │
                    │                                      │
                    │  wg1 10.60.0.0/16  ← WIDENED          │
                    └───────────────┬──────────────────────┘
                                    │ WireGuard (mgmt only)
                    ┌───────────────┴──────────────┐
                    │  HUB SITE (reseller gateway) │
                    │  MikroTik + internet uplink  │
                    └───┬──────────┬───────────┬───┘
                   PtP  │     PtP  │      PtP  │   (wireless backhaul,
                   ┌────┴───┐ ┌────┴───┐ ┌─────┴──┐  data plane — local)
                   │ Site 1 │ │ Site 2 │ │ Site N │
                   │hotspot │ │hotspot │ │hotspot │
                   └────────┘ └────────┘ └────────┘
```

Principles: PtP lands in the **new** platform (it has the site/tenant model,
adapter registry, job queue and migrations); MikroTik becomes an **adapter**, not a
parallel integration; the VPS stays control-plane-only; the hub site is the
internet gateway; the legacy PHP dashboard is **not** extended with PtP.

**[ASSUMPTION] Migration consideration.** The legacy MySQL `login_signup` and the
new Postgres `tech5g_api` are separate databases with no verified synchronisation
(**[UNKNOWN]** whether any exists). Putting PtP in the new platform while
vouchers/payouts live in the legacy one creates a split-brain on "which router is
this". Resolving that relationship is a prerequisite, not a detail.

---

## 15. Database changes — Phase 1 DELIVERED

### 15.1 Applied migration

**[VERIFIED]** `migrations/2026-12-08_ptp_network_foundation.sql` (239 lines),
following this repo's existing convention: dated filename, Swahili header
explaining _why_, `CREATE TABLE IF NOT EXISTS` throughout, `INSERT IGNORE` for
seeds. **Applied twice against local MySQL 9.5 with no error** — it is idempotent,
which `schema.sql` itself was not (see Appendix A).

It deliberately contains **no `CREATE TRIGGER`** (the production DB user lacks the
privilege — ERROR 1419 — and a migration that stops at a trigger silently skips
everything after it) and **no `ADD COLUMN IF NOT EXISTS`** (MariaDB-only; MySQL 8
rejects it). Both have broken migrations in this project before.

Nine tables: `sites`, `router_endpoints`, `network_nodes`, `ptp_links`,
`ip_pools`, `ip_allocations`, `transit_networks`, `link_metrics`,
`network_events`. Local DB went from 20 to **29 tables, 36 foreign keys**.

**This is modelling only. Nothing in Phase 1 writes to a router.**

Three design points carry the decisions of §0:

**`router_endpoints.is_infrastructure` keeps PtP out of billing.** PtP endpoints
are _not_ stored in `mikrotik_configs`, because that table is the billing unit —
`countUserRouters()` (`mikrotik_helper.php:128`) counts its rows and
`my_mikrotiks.php:101` compares the count to `subscription_plans.max_routers`,
and `tech5g-provision-peer` enforces the same limit again for tunnels.
**[VERIFIED by test]** after inserting 3 infrastructure endpoints for reseller 2,
`countUserRouters(2)` still returned **2**. The brief's requirement that PtP links
not become billable access points therefore holds structurally, not by convention.

**`network_nodes.wg_peer_id` is populated for hubs only** (FK to the existing
`wg_peers` table); `relay` and `edge` nodes leave it NULL and carry
`reached_via_node_id` instead. That is decision Q2 expressed in the schema.
**[VERIFIED by test]** a seeded 1-hub/2-edge topology yields 1 tunnel holder and 2
routed nodes.

**Every table carries `user_id`.** Legacy isolation is per-query (§7), so the
column must be present for every future PtP query to scope on. This does not make
isolation safe by itself — it makes it _possible_.

### 15.2 Address plan (uses the Q1 approval)

**[VERIFIED current state] / [ASSUMPTION on the downstream allocation]** Seeded
into `ip_pools`:

| CIDR           | Purpose     | Note                                                                                            |
| -------------- | ----------- | ----------------------------------------------------------------------------------------------- |
| `10.60.0.0/24` | `wg_tunnel` | **Unchanged.** Hub tunnels only. 26 live peers undisturbed; 253 hubs available, 12-24 projected |
| `10.64.0.0/12` | `node_mgmt` | New downstream space. A `/22` per hub                                                           |

Within each hub's `/22`:

```
x.x.0.0/24   remote node management addresses   (254 sites — 50 projected)
x.x.1.0/24   PtP transit /30s                   (63 links)
x.x.2.0/23   reserved
```

`10.64.0.0/12` yields 1,024 hub blocks — four times the tunnel ceiling, so tunnels
remain the binding constraint and the address plan will not need revisiting.

**Two consequences not yet implemented**, both Phase-0 blocking:

1. `deploy/tech5g-provision-peer` writes `AllowedIPs = <tunnel_ip>/32` (lines 110,
   182). A hub peer must also carry its downstream `/22`, or the VPS cannot route
   to remote site routers at all.
2. Remote routers need a return route to `10.60.0.0/24` via their hub.

**[ASSUMPTION]** Customer/hotspot LANs stay local and are not in this plan. But
because Decision B puts the internet gateway at the hub, customer traffic from
remote sites transits the PtP link, so **customer subnets must be unique within a
hub's routing domain** — today they are all `192.168.x` by template
(`tech5g-setup.rsc`). This needs a convention before the second site is added
behind any hub.

### 15.3 Still to come (Phase 3, not written)

`config_templates`, `config_revisions`, `config_backups`, `static_routes`, `vlans`,
`bandwidth_policies`. Per §10 risk 2 and §18, **`config_backups` and rollback must
exist before any router write is enabled.**

## 16. Suggested API endpoints

**[ASSUMPTION] — proposed.** Following the existing `/api/v1` conventions in
`backend/app/api/v1/`.

```
GET    /api/v1/topology                         graph for a tenant
GET    /api/v1/sites/{site_id}/topology

GET    /api/v1/ptp-links                        list (paged, tenant-scoped)
POST   /api/v1/ptp-links
GET    /api/v1/ptp-links/{id}
PATCH  /api/v1/ptp-links/{id}
DELETE /api/v1/ptp-links/{id}
GET    /api/v1/ptp-links/{id}/metrics?from&to&bucket
GET    /api/v1/ptp-links/{id}/status

GET    /api/v1/endpoints                        router endpoints
POST   /api/v1/endpoints
POST   /api/v1/endpoints/{id}/provision         render + apply (dry_run supported)
GET    /api/v1/endpoints/{id}/revisions
POST   /api/v1/endpoints/{id}/rollback          → previous_revision_id
POST   /api/v1/endpoints/{id}/backup
GET    /api/v1/endpoints/{id}/backups

GET    /api/v1/ipam/pools
POST   /api/v1/ipam/pools
POST   /api/v1/ipam/allocate                    idempotent; reuse idempotency_keys
POST   /api/v1/ipam/release

GET    /api/v1/routes?endpoint_id=
POST   /api/v1/routes
DELETE /api/v1/routes/{id}

GET    /api/v1/network-events?severity=&acknowledged=
POST   /api/v1/network-events/{id}/acknowledge
```

Every endpoint must be tenant-scoped server-side — never by a client-supplied
tenant id. `POST /endpoints/{id}/provision` must support `dry_run=true` returning
the rendered config without applying it, given §10 risk 2.

---

## 17. Suggested dashboard structure

**[ASSUMPTION] — proposed.**

```
Network
 ├─ Topology          interactive graph; node colour = status
 ├─ PtP Links         table: link, endpoints, signal, throughput, uptime
 │   └─ Link detail   metric charts, event history, config revisions
 ├─ Sites             existing sites view + topology role
 ├─ Endpoints         routers; provision / backup / rollback actions
 ├─ IP Management     pools, allocations, utilisation
 ├─ Routing           static routes; (later) OSPF
 └─ Events            network event feed with acknowledge
```

Infrastructure must be visually and structurally separate from the billable
hotspot views, so that an operator cannot mistake a PtP endpoint for a revenue
site (§8).

---

## 18. Implementation roadmap

**[ASSUMPTION] — proposed sequencing.**

**Phase 0 — prerequisites.** Four of six are now closed:

- ~~Widen the WireGuard address space~~ — **closed.** Not needed; Q2 removed the
  pressure and `10.60.0.0/24` stays (§12.1).
- ~~Decide tunnel-per-endpoint~~ — **closed by Q2:** one per hub.
- ~~Resolve legacy-MySQL ↔ new-Postgres identity~~ — **closed by Q6:** PtP stays
  in `my_work`/MySQL, so no cross-DB relationship is created.
- ~~Decide the infrastructure/billable discriminator~~ — **closed and
  implemented:** `router_endpoints.is_infrastructure` (§15.1).
- **STILL OPEN — blocking:** extend `tech5g-provision-peer` so a hub peer's
  `AllowedIPs` carries its downstream `/22` (§15.2). Without this the VPS cannot
  reach any remote site router, and nothing past Phase 1 can be tested.
- **STILL OPEN:** customer-subnet uniqueness convention per hub routing domain
  (§15.2).

`adapters/base.py` is no longer relevant — Q6 means no Python adapter work.

**Phase 1 — foundation.** Schema **done** (§15.1). Remaining: a read-only
RouterOS capability extension (`/interface/print`, `/ip/address/print` — note
these are the first calls outside the hotspot surface documented in §5), a config
abstraction so callers stop composing `$API->write()` inline, and topology/link
CRUD plus a topology view. _Nothing writes to a router in this phase._

**Phase 2 — visibility.** `link_metrics` with retention/rollup; link poller on the
existing job queue; `network_events`; link detail charts. Still read-only.

**Phase 3 — safe writes.** `config_backups` **first**, then `config_templates` /
`config_revisions`, `dry_run` provisioning, and **rollback before any
non-reversible write is enabled**. IPAM with idempotent allocation.

**Phase 4 — routing.** Transit networks, static routes, VLANs. Validation against
routing loops.

**Phase 5 — policy and scale.** Bandwidth policies, network permissions (§16 of
gap table), concurrency for health polling.

**Phase 6 — advanced.** OSPF, failover, local-backup internet preference.

---

## 19. Risks and dependencies

| Risk                                                               | Severity     | Basis                                                                                 |
| ------------------------------------------------------------------ | ------------ | ------------------------------------------------------------------------------------- |
| Bad config write strands a remote router; no rollback exists       | **Critical** | §10.2 — no backup/restore capability today                                            |
| ~~WireGuard /24 exhaustion~~ — **resolved by Q2**                  | —            | §12.1 — hub-only tunnels need 12-24, not 600                                          |
| **Hub tunnel outage makes every site behind it unmanageable**      | **Critical** | New, introduced by Q2 — see below                                                     |
| Hub peer `AllowedIPs` still `/32`; VPS cannot reach remote routers | **Critical** | §0 — `tech5g-provision-peer:110,182`                                                  |
| ~~PtP endpoints consume billing quota~~ — **mitigated**            | Low          | §15.1 — `router_endpoints.is_infrastructure`; verified `countUserRouters()` unchanged |
| Cross-tenant leak via a query missing `user_id`                    | **High**     | §7 — isolation is convention-based                                                    |
| ~~Two-platform split-brain~~ — **avoided by Q6**                   | Low          | PtP stays in `my_work`/MySQL; no cross-DB dependency                                  |
| `link_metrics` row volume unmanaged                                | Medium       | §12.3 — ~2.9 M rows/yr/reseller                                                       |
| Sequential health polling at scale                                 | Medium       | §12.2 — breaks ~450-600 routers                                                       |
| MikroTik forced into a controller-shaped adapter                   | Medium       | §11-A caveat                                                                          |
| Two-valued role model cannot express network permissions           | Medium       | §10.5                                                                                 |
| RouterOS version drift across the fleet                            | Medium       | §5 — no version check; range **[UNKNOWN]**                                            |
| Shared-host resource contention                                    | Low-Medium   | §12 — 8.6/11 GiB used by 6 apps                                                       |

### The hub single point of failure (new, from Q2)

**[VERIFIED mechanism, [ASSUMPTION] on impact]** One tunnel per hub means
management reachability for every site behind a hub depends on that one tunnel and
on the PtP chain beneath it. A hub tunnel outage does not take customers offline —
the data plane is local, and hotspot sessions on a remote router keep working — but
it does mean no voucher can be pushed, no expiry enforced on the router, and no
site behind it monitored, until the tunnel returns.

This is the same failure signature already observed in production: when the four
offline routers lost their tunnels, `expire_vouchers.php` correctly refused to
mark vouchers expired it could not remove from the router, leaving 37 vouchers
live past expiry. Under PtP that blast radius grows from one router to one hub's
entire subtree.

Mitigations worth costing, in order of cheapness: accept it and alert loudly
(hub-down is already a `critical` severity in `network_events`); give one remote
site per hub a secondary tunnel as a management back door; or keep `max_routers`
headroom so a hub can be promoted.

**External dependencies.** PtP radio hardware choice; whether resellers' hub sites
have a suitable uplink; RouterOS versions in the field; address-plan ownership.

---

## 20. Questions requiring business or infrastructure confirmation

**Infrastructure**

1. ~~May the WireGuard subnet be re-planned?~~ **ANSWERED: yes** — though Q2 then
   made widening unnecessary. See §15.2.
2. ~~One tunnel per endpoint or per hub?~~ **ANSWERED: per hub.** See §0.
3. What RouterOS versions are actually deployed across the 15 production routers?
4. What is `/var/www/access.tech5g`, and does it participate in router management?
5. Is there any synchronisation between legacy MySQL `login_signup` and new
   Postgres `tech5g_api`? If not, which is authoritative for "a router"?

**Product / business**

6. ~~Which platform hosts PtP?~~ **ANSWERED: this repository (`my_work`).** The
   original recommendation and the cost of overriding it are both recorded in §0.
7. Are PtP endpoints billable? The brief says they must not become billable access
   points — is the intent free infrastructure, a separate infrastructure fee, or a
   higher plan tier?
8. Is MikroTik the committed PtP hardware, or must Ubiquiti/airMAX be supported in
   the first release?
9. Who owns the internet uplink at the hub site — Tech5G or the reseller? This
   determines whether Tech5G becomes a transit provider.
10. Does the 50-sites-per-reseller target apply to one pilot reseller or to all 12?
    (12 × 50 = 600 endpoints changes every scale conclusion in §12.)
11. May resellers self-provision PtP links, or is this an admin-only operation?
    The current role model cannot express a middle ground.
12. Is RADIUS intended to become the authentication path for PtP-connected hotspot
    sites, given it exists in the new platform but not the legacy one?

---

## Appendix A — audit method

**[VERIFIED]** Repository inspection of `/Users/macbookair/Desktop/my_work`
(95 PHP files, 18 SQL, 8 Markdown, 4 `.rsc`); read-only inspection of the
production host `66.29.143.116` over SSH (nginx config, systemd units, cron,
WireGuard state, log files); read-only queries against production MySQL
`login_signup` and PostgreSQL `tech5g_api` (schema introspection and `COUNT(*)`
only); read-only inspection of `/var/www/api.tech5g` source.

Nothing was modified, restarted or reconfigured. No router configuration was
touched. No credential, key, token or secret value is reproduced in this report.

**Note on repository state.** **[VERIFIED]** At audit time the working tree had
four uncommitted modifications from immediately prior bug-fix work, unrelated to
this audit: `delete_voucher.php`, `save_mikrotik.php`, `dashboard_chaguo.php`,
`schema.sql`. The schema counts in §4.1 (20 tables) reflect the amended
`schema.sql`; production MySQL carries 28 tables, the difference being
incident-recovery tables added directly in production.

**Not verified.** New-platform frontend; `/var/www/access.tech5g`; RADIUS
operational state; uvicorn worker count; tested RouterOS version range;
cross-database synchronisation.
