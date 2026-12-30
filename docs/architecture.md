# ELLSMS — Architecture

The architecture of ELLSMS **as it exists today**, from the outside in. It is a snapshot of the
code, not a target design. Each feature has its own page in `docs/`; this page shows how they fit
together. The step-by-step flows in `docs/flows/` were written earlier and are not kept in sync with
this page.

ELLSMS is a self-hosted, multi-customer SMS panel and API: one PHP 8.5 application (no framework),
one MySQL database, and a set of background workers that run the same code with different commands.
It shares its database with an older SMS platform (the **backend platform**), whose accounts it uses
for login. It sends messages itself through configured gateways (HTTP or SMPP), or through the
backend platform's API when the direct transport is switched off.

## Switches that change the picture

What a server actually does depends on its `.env`. The defaults are conservative:

| Setting | Default | Effect |
|---|---|---|
| `SMS_GATEWAY_TRANSPORT` | `0` | `1`: ELLSMS calls the gateways directly. `0`: every send goes to the backend platform's `POST /api/messages/send` |
| `API_ENABLED` | `0` | the public API `/api/v1/*` |
| `API_ASYNC_SMS` | `0` | `1`: `POST /api/v1/messages` is stored in a queue and answered at once; needs `API_DISPATCH_REPLICAS` ≥ 1 and the direct transport |
| `BULK_WORKER_REPLICAS` | `0` | extra bulk-only workers beside `worker` |
| `BILLING_ENABLED` | `0` | plans, subscriptions and message quotas |

## Overview

```mermaid
flowchart TB
    subgraph Outside["Outside"]
        BROWSER["Browsers<br/>customer, reseller, admin"]
        MOBILE["Android app"]
        SYSTEMS["Customer systems, SDKs,<br/>WooCommerce, WebEngage"]
        CDB["Customer's own database"]
    end

    subgraph Web["app container (Apache + PHP)"]
        PANEL["Panel and public site<br/>public/*.php"]
        API["Public API /api/v1<br/>Mobile API /api/mobile/v1"]
        CALLBACKS["Callbacks<br/>/mo, /delivery, payments, Telegram bot"]
    end

    CORE["Shared rules (app/)<br/>access, content policy, opt-outs,<br/>quota, pricing, wallet, gateway choice"]

    subgraph Workers["Background workers"]
        SEND["worker, bulk-worker,<br/>api-dispatch-worker, ai-worker"]
        DATA["import, export, remote-db"]
        NOTIFY["status, webhook, number-forward"]
        OPS["scheduler, report-summary,<br/>provider-health-checker, health-watchdog"]
    end

    DB[("MySQL<br/>ellsms_* and the backend<br/>platform's four tables")]

    subgraph Out["External services"]
        HTTPGW["HTTP SMS gateways"]
        SMSC["SMPP SMSCs"]
        LEGACY["Backend platform API"]
        OTHER["Bale, Telegram, ZarinCall,<br/>LBA, Vesal, AI providers"]
        BANK["ZarinPal, Saman"]
    end

    BROWSER --> PANEL
    MOBILE --> API
    SYSTEMS --> API
    PANEL --> CORE
    API --> CORE
    CORE -->|"state, queues, ledger"| DB
    DB -->|"claimed work"| Workers
    CDB <-->|"rows in, statuses out"| DATA
    SEND --> CORE
    CORE -->|"transport = 1"| HTTPGW
    CORE -->|"via smpp-bridge"| SMSC
    CORE -->|"transport = 0"| LEGACY
    CORE --> OTHER
    PANEL <-->|"redirect and verify"| BANK
    HTTPGW -->|"receipts, inbound"| CALLBACKS
    CALLBACKS --> DB
    NOTIFY -->|"poll status, pull inbound"| HTTPGW
    NOTIFY -->|"webhooks, forwards"| SYSTEMS
```

## Entrances

| Entrance | Code | Authentication |
|---|---|---|
| Panel and public site | `public/*.php`; each page validates, queries through `db()` and renders its own HTML. Menu: `app/PanelNav.php` | session cookie, CSRF token, optional second factor (SMS or TOTP) |
| Public API `/api/v1/*` | `public/api/index.php`, `app/Api/` | API key with scopes, rate limit, optional IP allow-list |
| Mobile API `/api/mobile/v1/*` | `public/api/mobile.php`, `app/MobileApi.php` | the app's own login tokens |
| Legacy URL send `/sms/url_send` | `public/sms/url_send.html` | account username and password |
| Gateway callbacks `/mo`, `/delivery` (alias `/dlr`) | `public/mo.php`, `public/delivery.php`, `app/Sms/GatewayCallbacks.php` | callback authorization, see `docs/sms-callbacks.md` |
| Payment callbacks | `public/zarinpal-callback.php`, `public/sep-callback.php` | every payment is verified with the bank |
| Telegram bot | `public/telegram-webhook.php` | `docs/telegram-invoice-bot.md` |
| Customer database | `cron/remote-db-worker.php`, `app/RemoteDb/` | ELLSMS connects out to the customer's database |

## How a message is sent

Single sends (panel, synchronous API, schedules, auto-replies, WebEngage, mobile) end in
`dispatch_message()` in `app/backend.php`:

1. Refuse a suspended or expired account, and a reseller's support session.
2. Refuse prohibited words (`app/ContentPolicy.php`).
3. Reserve the organization's message quota, when billing is on.
4. Price every recipient by operator and route (`app/Sms/Pricing.php`).
5. Reserve the worst-case cost in the wallet and write the price snapshot.
6. Check the line, drop opted-out recipients, and resolve each recipient's gateway.
7. Send, and record each recipient's outcome in `ellsms_message_attempts`.
8. Charge what was accepted, release the rest of the money and quota.

A refusal before step 7 costs nothing. The API queue and the bulk pipeline have their own code for
these steps because they work in batches, and apply the same rules.

| Kind of send | Queue table | Sent by |
|---|---|---|
| API message, `API_ASYNC_SMS=1` | `ellsms_api_dispatch` | `api-dispatch-worker` (a supervisor and a pool of processes) |
| API message, `API_ASYNC_SMS=0` | none | the web request |
| Panel, immediate | `ellsms_direct_send_queue` | `worker` |
| Bulk: p2p, smart, gradual, one-to-many, customer database | `ellsms_bulk_jobs`, `ellsms_bulk_items` | `worker` and `bulk-worker` |
| Postal-code bulk | `ellsms_aimed_bulk_requests`, then the bulk queue | `worker` and `bulk-worker` |
| Scheduled and recurring | `ellsms_schedule` | `worker` |
| Auto-reply (keyword / AI) | `ellsms_autoreply_log` / `ellsms_ai_jobs` | `worker` / `ai-worker` |
| Shared OTP | none | the web request |
| Shared-line service | `ellsms_shared_messages` | the request, or the `shared-service` scheduler job |
| Voice | `ellsms_voice_messages` | the request, or the `voice-worker` scheduler job |
| Telegram | `ellsms_tg_messages` | `tg-worker`; money settled by `worker` |
| WhatsApp (own, or the copy of an SMS / OTP) | `ellsms_wa_messages` | `wa-worker`; money settled by `worker` |
| Regional bulk (Vesal), LBA | `ellsms_regional_bulk_requests`, `ellsms_lba_requests` | the provider; polled by `worker` and the `lba-worker` job |

Uploaded files are first read, validated and priced by `import-worker`; the bulk job is created only
after the whole cost is reserved (`docs/large-import-architecture.md`).

### API queue

`api_dispatch_admit()` stores the message, its attempts, the money and quota reservations and the
queue row in one transaction, then the customer gets the answer. All customers share one queue. The
pool claims rows in turn per organization, applies the gateway's own connection and messages-per-second
limits (`app/Sms/GatewayLimits.php`), sends, stores the receipt and settles. A send whose outcome is
unknown stays charged, is never sent again, and waits for reconciliation. See
`docs/api-async-send.fa.md`.

### Choosing the gateway (transport = 1)

The recipient's operator comes from its number prefix. If the operator has a dedicated gateway for
this line, or for every line, it is used; otherwise the line's own gateway or route decides. A line
pinned to a gateway that cannot send now is refused as retryable; it never moves to another gateway.
There is no automatic failover, price comparison or health-based routing. HTTP gateways are described
by data entered in the panel; SMPP gateways are served by `smpp-bridge` over an internal HTTP API.

## After the send

- **Delivery status** arrives two ways: `status-worker` polls gateways that have a status connector,
  and gateways may push to `/delivery`. SMPP receipts come through `ellsms_smpp_events`. A final state
  never changes (`docs/delivery-states.md`).
- **Refunds:** `failed`, `rejected` and `expired` are refunded in full after the free-failed-messages
  cutoff; `undelivered` stays charged. `delivery-refunds` catches what the status path missed.
- **Notifications:** `webhook-worker` delivers signed events; `number-forward-worker` calls the URL
  set on a line.
- **Reports:** `report-summary-worker` maintains daily totals; `export-worker` builds files.

**Inbound messages** come from `/mo`, a gateway's receive connector, SMPP, or the backend platform's
`inbound_message`. `worker` first handles opt-out and opt-in («۱۱» / «۱۲»), then keyword rules, then
hands the message to the AI secretary when it is on.

## Containers

`docker-compose.yml` defines 22 services. The PHP ones share one image. MySQL is not among them.

| Service | Job | If it stops |
|---|---|---|
| `app` | panel, site, APIs, callbacks | nothing can be opened or accepted |
| `worker` | schedules, panel queue, auto-reply, bulk, Telegram settlement, regional bulk polling — one after another in one loop | those queues wait |
| `api-dispatch-worker` | API queue | accepted API messages wait |
| `bulk-worker` | more bulk capacity | `worker` still sends bulk |
| `ai-worker` | AI secretary answers and outreach | AI answers wait |
| `import-worker` | reads uploaded files | uploads stay in analysis |
| `status-worker` | polls delivery status, pulls inbound messages, applies SMPP events | statuses and refunds are late |
| `webhook-worker`, `number-forward-worker` | calls to customers | their calls wait |
| `remote-db-worker` | customer database sync | rows wait on the customer's side |
| `export-worker`, `report-summary-worker` | export files, daily totals | reports are late |
| `scheduler` | periodic jobs, one active copy (`docs/scheduler.md`) | no backups, reconciliation or voice/LBA/shared-line processing |
| `provider-health-checker`, `health-watchdog` | gateway and infrastructure health | no alerts; the scheduler alerts on a silent watchdog |
| `smpp-bridge` | SMPP sessions (Java) | SMPP gateways cannot send or receive |
| `tg-worker` | customers' Telegram accounts (Python); exactly one instance | Telegram sends wait |
| `wa-worker` | customers' WhatsApp numbers (Node.js); one instance works at a time | WhatsApp sends wait |
| `mock-sms-gateway` | fake gateway for tests and staging | — |
| `prometheus`, `grafana`, `node-exporter`, `cadvisor` | optional, compose profile `observability` | no charts |

Queues live in MySQL. A worker claims rows with an atomic update and a lease, so several copies can run
at once and another worker takes over when one dies (`docs/job-queue-architecture.md`).

## Modules

Paths are relative to `app/`.

| Area | Main files |
|---|---|
| Sending | `backend.php`, `ApiDispatch.php`, `ApiDispatchWorker.php`, `DirectSendQueue.php`, `BulkFastWorker.php`, `QueueFairness.php`, `import*.php` |
| Gateways | `Sms/GatewayConnector.php`, `Sms/GatewayTransport.php`, `Sms/Smpp.php`, `Sms/GatewayLimits.php`, `Sms/GatewayStatus.php`, `Sms/GatewayCallbacks.php`, `Sms/GatewayReceive.php`, `Sms/OperatorGateways.php` |
| Other channels | `BaleGateways.php` (`bale-worker`), `BaleChannel.php`, `TelegramUser.php`, `WhatsApp.php`, `VoiceMessages.php`, `Lba.php`, `RegionalBulk.php`, `AimedBulk.php`, `SharedOtp.php`, `SharedService.php` |
| AI | `Ai/` |
| Money | `wallet.php`, `Sms/Pricing.php`, `GatewayPrices.php`, `PriceChanges.php`, `CreditPurchase.php`, `Payment/`, `zarinpal.php`, `ManualPayments.php`, `DeliveryRefunds.php`, `Billing.php`, `Entitlements.php` |
| Customers and access | `tenant.php`, `rbac.php`, `authorization.php`, `MenuAccess.php`, `CustomerHierarchy.php`, `Reseller*.php`, `Registration.php`, `Kyc.php`, `Profile.php`, `TotpMfa.php`, `impersonation.php` |
| Lines and recipients | `NumberDetails.php`, `NumberShop.php`, `Contacts.php`, `LineOptouts.php`, `ContentPolicy.php`, `SmsPartLimits.php` |
| Integrations | `Api/`, `ApiKeys.php`, `Idempotency.php`, `Webhooks.php`, `NumberForwarding.php`, `RemoteDb/`, `WebEngage.php`, `MobileApi.php` |
| Reports | `Dashboard.php`, `Reports/`, `DailyReport.php`, `BulkArchive.php` |
| Operations | `Scheduler.php`, `HealthWatchdog.php`, `ServiceStatus.php`, `LoginAlerts.php`, `Alerting/AlertManager.php`, `QueueMonitor.php`, `SendMeter.php`, `StateMeter.php`, `Observability/`, `Backup.php`, `maintenance.php`, `Support/` |

## Data and ownership

- **ELLSMS owns** every `ellsms_*` table (218 are created by the files in `db/`), defined in
  `db/ellsms_extra.sql` and `db/migrations/`. There are no foreign keys to backend-owned tables.
- **The backend platform owns** `user_`, `domain`, `outbound_message` and `inbound_message`. ELLSMS
  reads them and writes only `user_.currentcredit` and the user's password. Schema changes there must be
  agreed with that platform's operator.
- **The wallet is the balance.** `ellsms_wallet_accounts` and the append-only
  `ellsms_wallet_transactions` are the source of truth, in Rial; `user_.currentcredit` is a copy written
  in the same transaction (`docs/wallet-architecture.md`, `docs/rial-currency.md`).
- Access to those four tables is meant to go only through `app/Backend/*`
  (`docs/service-boundaries.md`). `make backend-boundary-check` currently **fails**: several report,
  shared-service and statement files read them directly.
- Panel settings in `ellsms_settings` override `.env` where both exist.

## Payments

ZarinPal (`app/zarinpal.php`) and Saman (`app/Payment/`) are hosted checkouts; transfers and card
payments are approved by an admin (`app/ManualPayments.php`). A purchase creates a `pending`
`ellsms_payments` row, the callback verifies it with the bank, and one conditional update to `paid`
credits the wallet exactly once. `payments-reconcile` asks again about payments whose callback never
came.

## Deployment

`main` is production, deployed by running `./deploy.sh` on the server: it applies migrations, pulls and
rebuilds or restarts only what changed, one web container at a time (`docs/zero-downtime-deploy.md`). The `staging` branch deploys itself to the staging server about
a minute after a push, with its own sanitized database and the mock gateway (`docs/staging.md`).

## Known weak points

- **One MySQL** holds queues, money, reports and login; when it stops, everything stops.
- **One customer's sends settle one after another** on that customer's wallet row, which caps
  single-recipient API traffic; requests with several recipients are far faster.
- **`worker` runs its passes in sequence**, so a slow pass delays panel sends and auto-replies.
- **Webhooks are delivered one at a time**, so a slow customer URL delays the others.
- **A file analysis cut off by a worker restart is not resumed**; the file has to be uploaded again
  (`docs/large-import-architecture.md`).
- **`app/backend.php` is over 3,000 lines** and mixes sending, schedules, auto-reply and bulk.

## Production hardening (Phase 10)

Trusted-proxy configuration (`TRUSTED_PROXY_IPS`), production configuration validation
(`make config-check`), and the full pre-deploy/smoke-test/release-check/production-integrity-check
operational command set live in `docs/production-hardening.md` — including the honest, still-PARTIAL
status of the backend HMAC verifier (client-side signing exists in this repo; no backend-side
verifier does). See `docs/phase-10-final-report.md` for the production-readiness decision.

## Backup, restore & disaster recovery (Phase 11)

`cron/backup.php` (`mysqldump --single-transaction`, optional gpg encryption, checksummed JSON
manifest) backs up the whole shared database, not just `ellsms_*` tables; the large message
tables are saved as structure only, without their rows (`docs/backup-and-disaster-recovery.md` §1). Restore
(`cron/restore.php`/`cron/restore-test.php`) is safe-by-default (always creates a fresh database
unless explicitly told to overwrite one, which additionally requires `ALLOW_DESTRUCTIVE_RESTORE=1`
+ an exact-name confirmation) and **CLI-only** — there is no web-reachable restore action anywhere
in `public/`, enforced by a static test. `cron/dr-drill.php` composes the whole toolchain into one
timed real disaster-recovery rehearsal (backup → simulated total loss → restore → integrity checks
→ a live throwaway app server + smoke test → a real worker pass), guarded so it can never target a
non-test-named database by default.

Operator-controlled maintenance mode (`app/maintenance.php`) is a plain file flag under `storage/`
— `app` and `worker` already bind-mount the same host directory, so toggling it takes effect in
both containers instantly with no restart. Health/readiness, the payment callbacks and the gateway callbacks stay
reachable during maintenance by explicit design; every CLI operational command in this phase is
entirely unaffected by it (checked via `PHP_SAPI !== 'cli'`), since an operator needs those tools to
keep working DURING the exact maintenance window they exist for.

`cron/release.php` composes the existing validation tools (predeploy-check, backup, backup-verify,
production-integrity-check) into a three-mode release helper (`--check`/`--plan`/`--apply`) and
records release metadata — it does not deploy code or apply migrations itself, since this repo has
no CI/CD pipeline for it to hand either off to. See `docs/production-runbook.md` for the full
15-step release sequence and the per-migration rollback classification for every migration this
project has ever shipped. See `docs/backup-and-disaster-recovery.md` for the full backup/restore/
DR reference and `docs/phase-11-final-report.md` for the production-readiness decision.

## Public API & webhooks (Phase 12)

A versioned public API (`public/api/index.php`, `/api/v1/*`) sits beside the existing web-session
panel and the internal backend-platform HMAC scheme — three completely independent authentication
layers, sharing no key material (Invariant L). `app/ApiKeys.php` owns key generation/hashing/
lifecycle (SHA-256 verifier, never Argon2id — see its own docblock for why that's the deliberate,
correct tradeoff for a high-entropy machine secret rather than a human password);
`app/Support/ApiScopes.php` is the scope catalog; `app/Idempotency.php` implements the
Idempotency-Key lock/replay primitive on a real `UNIQUE` DB constraint (not an in-process cache);
`app/Webhooks.php` owns endpoint CRUD, fail-closed SSRF URL validation, AES-256-GCM secret envelope
encryption, event outbox/fan-out, and HMAC-SHA256 signing. Every API write endpoint reuses the
EXACT existing domain services (`dispatch_message()`, `bulk_queue_job()`, `wallet_balance()`) —
Phase 12 adds no parallel financial or messaging logic (Invariant K).

`cron/webhook-worker.php` is a dedicated worker/container, deliberately separate from
`cron/worker.php` (a slow customer endpoint must never delay an SMS send), reusing the exact same
atomic claim/lease/retry shape Phase 4 established for bulk items. The public API and webhook
system are both **off by default** (`API_ENABLED=0`) — see `docs/public-api.md`,
`docs/webhooks.md`, and `docs/phase-12-final-report.md` for the full reference and
production-readiness decision.

## Plans, subscriptions & entitlements (Phase 13)

A SaaS control plane sits beside — never inside — the existing authorization layers. Phase 7's RBAC
answers "may this USER act?", Phase 12's API scopes answer "may this KEY call this?", and Phase 13's
entitlements answer "does this ORGANIZATION'S SUBSCRIPTION include this at all?" All three are
evaluated independently and all three must pass: an owner cannot bypass a plan limit, a paid plan
grants no permission, and platform administration (`ellsms_meta.is_admin`) is never governed by any
customer's plan.

`app/Support/Entitlements.php` and `app/Support/Limits.php` are the central catalogs (same
fail-closed discipline as `Permissions`/`ApiScopes` — an unknown key always denies). `app/Billing.php`
owns the plan catalog and the subscription state machine; `app/Entitlements.php` is the single
decision service the web UI, the public API, and the workers all call — there is no second copy of
any rule anywhere.

Two structurally different enforcement mechanisms, both genuine database guarantees rather than
application conventions: usage meters (messages) use a single atomic conditional UPDATE
(`SET reserved = reserved + N WHERE ... AND (used + reserved + N) <= limit`), and resource counts
(API keys, contacts, members, ...) use `entitlement_with_resource_slot()`, which holds a row lock on
the organization across the count and the caller's INSERT. "At most one effective subscription per
organization" is likewise enforced by the database itself, via a generated column plus a UNIQUE index
— a raw INSERT bypassing the application cannot violate it.

Quota reservation mirrors the Phase 3 wallet reservation exactly, keyed on the same
`(reference_type, reference_id)`, so worker retries replay rather than double-consume. Subscription
payments reuse the Phase 3 payment machinery through a `purpose` discriminator on `ellsms_payments`,
never crediting the wallet, with the amount always derived server-side into an immutable
`ellsms_billing_records` snapshot.

The whole subsystem is **off by default** (`BILLING_ENABLED=0`) and writes no rows in that state —
see `docs/plans-and-entitlements.md`, `docs/billing-operations.md`, and
`docs/phase-13-final-report.md`.

## Pre-send cost preview

`app/Cost/MessageCostEstimator.php` is the single estimator behind every cost preview surface (the
direct-send page, the combined send panel, and `POST /api/v1/messages/preview` /
`POST /api/v1/bulk-jobs/preview`). It is read-only by construction: it calls `sms_parts()`,
`normalize_msisdn()`, `filter_blacklist()`, `can_use_originator()`, `wallet_balance()` and
`organization_usage()` — every one of them the same function the real send path already uses, and
none of them a writer. That is what makes "the preview and the charge can never disagree" true by
construction rather than by convention; a unit test additionally asserts the estimator's segment
count is always identical to `sms_parts()`.

Pricing itself is no longer the estimator's own rule — it delegates to the SMS pricing engine below.

A preview is an estimate, never a reservation: it holds nothing, so a balance or quota consumed
between preview and confirmation is caught by the send path's existing atomic re-check rather than
by the preview. See `docs/cost-preview.md`.

## SMS pricing (operators, providers, routes, tariffs)

`app/Sms/Pricing.php` is the ONE pricing engine. It replaced a literal `sms_parts($content) *
$count` — "1 credit per segment" — that had been duplicated across `dispatch_message()`,
`dispatch_message_retryable()`, `bulk_queue_job()` and the cost estimator with no way for an operator
to change it. All four now call `sms_pricing_price_messages()`, which is what keeps preview and
charge identical by construction.

Resolution is a chain of lookups, never a comparison:

```
phone -> normalize -> longest configured prefix -> OPERATOR
sender + server-decided message type -> explicit assignment or the single default -> ROUTE -> PROVIDER
(route, operator) + UTC instant -> effective-dated TARIFF -> unit price -> cost
```

Seven ELLSMS-owned tables hold the catalog (`ellsms_sms_operators`, `..._operator_prefixes`,
`..._providers`, `..._routes`, `ellsms_sender_routes`, `..._route_prices`, `..._price_snapshots`),
all admin-managed from **مدیریت → تعرفه‌ی پیامک** behind the platform-admin guard — never an
organization permission, because these are global rates.

Load-bearing properties:

- **No smart routing, no failover, no health/price comparison.** Route selection is explicit and
  deterministic; ambiguity is prevented by unique indexes and reported by the integrity check.
- **Money is integer.** Prices are thousandths of a Rial (columns still named `millicredits`), rounded
  to whole Rial once per message; the wallet is in Rial. No float participates in a cost computation.
- **Fails closed.** An unpriceable recipient refuses the send rather than being charged a guessed
  rate — with one explicit, admin-visible, admin-disableable legacy fallback (`sms_default_price_rial` per segment) that
  exists so applying the migration to an existing install cannot cause an outage.
- **Configuring a provider changes no transport.** This catalog is pricing metadata only; where a
  message physically goes is decided by the gateway connector on the route (below), and provider
  credentials never live in the pricing tables.
- **Accepted prices are immutable.** Each acceptance writes `ellsms_sms_price_snapshots` rows (one
  per route/operator/rate group); settlement updates only the settled columns. Historical cost
  reporting reads snapshots and never recomputes from the current tariff tables, so an admin rate
  change cannot rewrite history. Bulk rows additionally carry their frozen price, so retries never
  re-price.

See `docs/sms-pricing.md`.

## SMS gateway connectors

`app/Sms/Gateway*.php` turns "which provider API do we call, and how" from code into configuration.
An administrator defines an endpoint, its parameters, an authentication scheme and a mapping for
reading the answer; `ellsms_sms_routes.gateway_id` says which gateway carries a route, so pricing and
transport resolve from the same route decision.

Two properties define the design:

- **Configuration is data, never code.** No expression language, no scripting hook, no `eval()`, no
  shell. A parameter value is one of seven bounded kinds; a response path is a restricted dot-path;
  a success rule has three operators; an error mapping may only select from the finite `BackendError`
  set. `make sms-gateway-integrity-check` tokenises the engine files and fails if a dynamic-execution
  construct ever appears.
- **Everything expensive happens once per `(gateway, config_version)` per process.** Reading five
  tables, decrypting secrets, validating placeholders, compiling mappings — all at compile time. The
  per-message path picks precompiled parameters out of memory and writes a socket. The performance
  test asserts 1000 sends produce exactly one compile and one decrypt.

Secrets live in their own AES-256-GCM vault keyed from `SMS_GATEWAY_MASTER_KEY`, which is never
stored in the database and therefore never in a backup. Delivery status is polled or pushed to
`/delivery`, and terminal states are never downgraded.

**The legacy REST client remains the default.** `SMS_GATEWAY_TRANSPORT=0` (the default) keeps every
send on it; with `1` it is not used unless the temporary migration fallback is switched on; the migrated `legacy_rest` gateway reproduces its request byte for byte, which is
asserted against a real socket in `tests/Integration/GatewayParityTest.php`. There is deliberately no
smart routing, cheapest-gateway selection, health-based switching, or failover.

See `docs/sms-gateway-connectors.md`.

## Support impersonation

`app/impersonation.php` lets a platform administrator open a customer's panel for support, without
their password. Its whole design is one decision: **while impersonating, `$_SESSION['uid']` is the
TARGET's id**, so `current_user()`, `current_organization()` and every RBAC primitive resolve exactly
as they would in the customer's own session. There is no hybrid identity, and therefore no
platform-admin bypass to leak into a customer page — `is_admin()` is false and the admin area returns
403 until the operator exits.

The real actor is preserved beside it in the session and used for exactly three things: the banner
rendered on every authenticated page, the audit trail
(`ellsms_audit_log.impersonator_user_id`, populated automatically by `audit()`), and the exit control.

A platform admin's support session is unrestricted inside the customer's panel. A reseller /
parent session is read-mostly: one central deny-list blocks sending, credential changes, integration
secrets, billing/wallet mutations and destructive deletions, enforced server-side at the existing
choke points. Cost preview and all reading stay available. The feature lives entirely in `$_SESSION`,
so the public API and the workers are structurally unaffected by it.

See `docs/admin-impersonation.md`.

## Customer / organization profile

`app/Profile.php` owns the extended profile model, built on one rule: **personal identity belongs to
the user, company and legal data belongs to the organization.** Company data keyed by `user_id` would
make a second member of an organization unable to see the same company profile, and a user in two
organizations unable to see two different ones — so every company read/write takes an
`organization_id` and every personal one takes a `user_id`.

Five ELLSMS-owned tables: `ellsms_user_profiles`, `ellsms_organization_profiles`,
`ellsms_organization_addresses`, `ellsms_organization_notification_preferences`, and
`ellsms_profile_documents`. The backend platform stays authoritative for identity (username, name,
email, mobile, balance); none of it is copied and `app/Profile.php` contains no `user_` SQL at all.

Documents live outside the web root with opaque random names, are validated by real content
inspection, carry a database `CHECK` guaranteeing exactly one owner, and are reachable only through
`public/profile-document.php`, which authorizes every read and 404s on refusal. Replacement archives
rather than overwrites. Uploaded FILES are not part of the database backup — see TD-071.

Editing reuses `settings.manage` rather than minting new permissions. A platform-admin support session may
read and change a profile; a reseller/parent support session may only read it.

See `docs/customer-profile.md`.
