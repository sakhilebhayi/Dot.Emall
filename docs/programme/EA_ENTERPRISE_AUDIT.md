# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Emall)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26), run on Dot.Emall on 2026-12-01.

The structure is copied from InfoDot R-72 and from the Dot.Files and Dot.Design EA runs. Every finding was measured afresh.

The brief's extra weight for a marketplace falls on five areas:
- the integrity of checkout, orders and payments;
- seller and buyer isolation;
- buyer personal data under POPIA;
- fraud and abuse;
- audit trails on orders and payouts.

**What was audited:** `main` at `03ee94b`.
- `gh repo view` confirms `main` is the default branch.
- Production runs the same commit: deploy run 46033003933 on 2026-11-27 logged `Deployed: 03ee94b`.
- Live site: `https://emall.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch` with `confirm=deploy`), so merging does not deploy.

**Production facts established for this audit:**
- **The database is SQLite**, about 2.2 MB. Source: the InfoDot `backups.yml` inventory line `emall … sqlite 2.2M`.
- A nightly encrypted backup exists (newest `20261201-024026`).
- Three documents still say production is PostgreSQL: `R43_BACKEND_AUDIT.md`, `.env.example` and parts of `deployment.md`. They are wrong (Q-01).
- On SQLite the app uses the portable search fallback, not the PostgreSQL full-text engine.

**Method:**
- Three read-only code audits ran in parallel:
  - security, tenancy, payments and privacy;
  - functional correctness, performance, code quality and CI;
  - email, notifications, cron, operations and accessibility.
- Two scratch PHPUnit reproductions were run outside the repository, one for each reproduced High.
- Tooling: the full PHPUnit suite on SQLite and PostgreSQL, the signed-in smoke script, PHPStan, Pint, `composer audit`, `composer validate`, `npm audit` and the frontend build.
- Live checks came from an ordinary client: headers, cookies, status codes, the SSO path, exposure probes, legal pages, the empty-shop state, the unsigned webhook and mail DNS. The output of the last production deploy was read too.
- Every High finding was re-checked against the code.
- **No rendered browser pass was made in EA-0.** The UX and accessibility scores are from the code and the live HTML only, and are marked "partially verified". A rendered axe sweep is part of EA-5.

Nothing in production was changed and no real data was touched. The repository is public, so exploit detail for the reproduced findings is kept in the owner's private folder (`~/Dot/emall-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 404 PHP files in `app/`, 193 PHP test files, 300 routes, one Livewire component (the notification bell) | file counts, `route:list` |
| PHP tests (SQLite) | **1,949 tests: 1,907 pass, 0 fail, 42 skipped**, 12,616 assertions, 106 s. Needs `memory_limit` above 128M: at PHP's default limit `php artisan test` crashes part-way (Q-03) | `phpunit` |
| PHP tests (PostgreSQL 16) | **1,817 tests: 1,810 pass, 7 skipped**, 430 s | `phpunit -c phpunit.pgsql.xml` |
| Signed-in smoke | 153 pages, 0 failed, 0 unlisted authenticated routes, with production caches on | `tests/Support/signed-in-smoke.sh` |
| Static analysis | Runs, but **477 level-5 errors**, mostly untyped relations. One is real: an invalid return type in `StoreOnboarding.php:193`. Not run in CI | `phpstan analyse` |
| Style | `pint --test` passes | `pint` |
| Dependencies | `composer audit`: **6 advisories in 4 packages** (symfony/routing ×2, symfony/mailer ×2, symfony/http-kernel, laravel/framework low). `composer validate` is clean. `npm audit --omit=dev`: 0. Full `npm audit`: 2 moderate, in build-time tools only | audits |
| Build | `npm run build` succeeds: app.js 8.7 kB gzip, app.css 32.2 kB gzip | build |
| Live headers | Nonce CSP **enforced**, but with `'unsafe-eval'` (needed by Alpine) and `frame-ancestors 'self'`. HSTS 180 days, without `includeSubDomains`. `X-Frame-Options: SAMEORIGIN`, nosniff, Referrer-Policy, Permissions-Policy | `curl -I` |
| Live cookies | `dotemall-session`: secure, httponly, `samesite=lax`, 2 hours. `XSRF-TOKEN`: secure, lax | `curl -I` |
| Live sign-in | `/login` and `/forgot-password` → `/sso/login`. `/register` → `/sso/login?screen=register`. `/sso/login` → InfoDot authorize, with state, nonce and PKCE S256 | `curl` |
| Live exposure | `.env`, `.git/config` and `storage/logs/laravel.log` return 403. `vendor/*`, `composer.json`, `phpinfo.php`, `/telescope` and `/dev` return 404. Unknown routes get a branded 404. `/api/user` returns 401. An unsigned `POST /webhooks/paystack` returns 401. **`/.well-known/security.txt` returns 404** | `curl` |
| Live shop | **Empty.** `/categories` says "No categories with products yet". `/stores` says "No stores match". The home page shows only the hero and the assistant | live HTML |
| Legal pages | `/privacy-policy`, `/terms-of-service`, `/cookies` and `/help/contact` all return 200. The privacy policy is "Last updated: 6 August 2026", which is before the R-43 rebuild | live HTML |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none`, with no reporting address | `dig` |
| Host leftovers (deploy log) | `.env.bak-secrets`, `.env.before-dotsso.*` and two `*.cynet` test files sit in the app folder. They are not served, because the docroot is `public/` | deploy run 46033003933 |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **7.0** | **Strong core:**<br>• the Paystack webhook is an HMAC-SHA512 over the raw body, compared with `hash_equals`;<br>• one idempotent `applyCharge`, which locks the payment and order rows and checks amount, currency and replay;<br>• server-side prices, promos and shipping;<br>• stock taken with a conditional `UPDATE`;<br>• policy-checked ids everywhere, and a seller sees a delivery address only for their own paid lines;<br>• a strict SSO client (PKCE, nonce, RS256, jti replay guard);<br>• hashed, rotatable guest links;<br>• uploads re-encoded by content;<br>• no secrets in the tree or the git history.<br>**Points lost on two reproduced Highs:**<br>• account erasure is undone by the next InfoDot sign-in (D-01);<br>• anyone can hold a listing's stock without paying (F-01).<br>**Also:** self-dealing and fake "verified purchase" reviews (F-02), seller-attested delivery starting the payout clock (F-03), approved listings edited without re-review (F-04), a flat operator role (S-01), the privacy policy out of step with the code (D-02), and 6 framework advisories (S-07). |
| Functional correctness and regression stability | 15% | **7.0** | 1,907 SQLite and 1,810 PostgreSQL tests are green, and the 153-page signed-in smoke passes. Checkout, payment, expiry, returns and the ledger are carefully locked and idempotent.<br>Points lost on:<br>• the cron order, which pauses seller-earnings release, return escalation and price/stock alerts in production (E-01, High);<br>• a late charge on an expired order that needs a manual refund (F-05);<br>• a refund retry after a timeout that can pay twice (F-06);<br>• a small release-versus-return race (F-07);<br>• a one-bad-order-stops-the-sweep loop (F-08). |
| UX/UI quality and usability | 15% | **6.5** (partially verified) | The "Shelf Edge" system is coherent and documented in DESIGN.md. Every shell has a skip link and one `main`.<br>Points lost on:<br>• an empty shop that sends a visitor in a loop: categories, then "See all products", then empty (U-01);<br>• notification-bell items that only mark themselves read and lead nowhere, with no notifications page (U-02).<br>No rendered pass was made yet. |
| Accessibility | 10% | **6.5** (partially verified) | Good base: a global `:focus-visible` ring, reduced motion, `light-dark()` token pairs, `aria-live` toasts, labelled inputs, and no unnamed icon buttons or `img` without alt found.<br>Points lost on:<br>• no automated accessibility check in CI (A-01);<br>• no rendered or keyboard sweep since R-52;<br>• no manual screen-reader pass. |
| Email and notification reliability | 10% | **5.0** | The design is solid: one payload for in-app and mail, after-commit dispatch, POPIA-safe defaults (marketing off).<br>But:<br>• **no notification is queued**: every mail is sent inside checkout, the webhook or seller requests, with a null SMTP timeout and no retry, and a failed send is dropped (E-02);<br>• the cron order stops three notifying jobs (E-01);<br>• production's mail transport has never been confirmed, and under the default `log` mailer, guest magic links and claim codes go into `laravel.log` (E-03);<br>• the bell has no destinations (E-04);<br>• no retention (E-05);<br>• DMARC `p=none` (E-09). |
| Performance and scalability | 10% | **6.5** | Deliberate hot-path indexes, bounded queries (`chunkById`, pagination), an 8.7 kB JS bundle, and a query-count test.<br>But:<br>• production runs an **untuned SQLite** file: `busy_timeout`, `journal_mode` and `synchronous` are all null, transactions are `DEFERRED`, and sessions, cache and the queue share the file. `lockForUpdate` does nothing on SQLite, so concurrent checkouts and webhooks can fail with "database is locked" (P-01, High);<br>• search on SQLite is the portable LIKE fallback and has never been measured (P-02);<br>• no lazy-loading guard (P-03). |
| Code quality and architecture | 10% | **7.0** | Cohesive services, documented invariants, integer cents, append-only ledger corrections, Pint clean, only 3 PHP files over 500 lines.<br>Points lost on:<br>• 477 PHPStan errors, not gated (Q-02);<br>• docs that contradict production: the PostgreSQL claims, "no payment provider", "no cron lines", a stale CI description and the wrong host in the README (Q-01);<br>• the test suite needs more than 128M (Q-03);<br>• small dead and duplicated code (Q-04). |
| Infrastructure and operational reliability | 10% | **5.5** | Deploy engineering is careful:<br>• typed confirm and a concurrency group;<br>• `APP_DEBUG` and `APP_ENV` forced;<br>• host-only migrations quarantined;<br>• a flock-safe crontab write;<br>• a broad smoke check with a leaked-file probe;<br>• a database-aware `/up`;<br>• nightly encrypted backups exist.<br>Points lost on:<br>• deploys not pinned to the commit CI tested (O-01, High);<br>• the only pre-migration restore point is a hot `tar` of a live SQLite file taken before maintenance mode (O-02, High);<br>• no monitoring or alerting in the repo (O-03);<br>• CI without static analysis, audits, the build or an accessibility check, and no Dependabot (O-04);<br>• no `security.txt` (O-05);<br>• debug-level, non-rotating log defaults (O-06). |
| **Weighted total** | 100% | **6.5 / 10** | 7.0×0.20 + 7.0×0.15 + 6.5×0.15 + 6.5×0.10 + 5.0×0.10 + 6.5×0.10 + 7.0×0.10 + 5.5×0.10 = 6.48 |

**Gate:** no Critical finding is open, so the score stands. There are **7 Highs** (D-01, F-01, E-01, P-01, O-01, O-02, plus E-02 as the delivery risk it creates in checkout and webhooks). The brief requires every High resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron order of 2026-11-27.** Only email and notification work runs until the ecosystem is built.
  - Emall's essential list is **not empty**: it holds `orders:expire-unpaid`.
  - But it is **incomplete under the owner's own rule** (E-01).
  - `emall:release-ledger` notifies sellers, `emall:escalate-returns` notifies buyers and sellers, and `emall:alerts-evaluate` sends the alerts people opted into. All three are paused.
  - EA-2 adds them to the essential list. That follows the rule rather than changing it.
  - `emall:reconcile`, the search reindex, recommendations, metrics and discovery pruning send nothing, so they stay paused. EA-2 makes the copy that depends on them honest.
- **Payouts are manual** (R-43 decision): no automated payout exists, and the copy says so.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Security, integrity and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | **High** | "Delete my account" keeps the row's InfoDot link (`infodot_user_uuid`). The person's next InfoDot sign-in logs them back into the "Former customer" row, with its order history, reviews and returns. The erasure is pseudonymisation, not the anonymisation the code and the policy promise. **Reproduced** | `AccountEraser.php:179-191`; the SSO resolver looks up by uuid first; private file |
| F-01 | **High** | Stock can be held without paying. Guest checkout takes stock at order time, and the unpaid-order cap counts per guest e-mail. Fresh addresses get a fresh allowance, so a few clients can keep any listing sold out, and each order sends a link to an address of their choosing. **Reproduced** | `CheckoutService.php:245,274,365,397-419`; `config/emall.php:23-27`; private file |
| F-02 | Medium | Fake "verified purchase" reviews and sales at no cost:<br>• nothing stops a store's own team buying from it;<br>• a 100% promo with free shipping settles at R0 with no payment;<br>• sellers can mark their own parcels delivered;<br>• `sold_count` feeds search rank;<br>• only the owner is barred from reviewing, not team members | `CheckoutService.php`; `PaymentService.php:92-94`; `Seller/ParcelController.php:80-98`; `ReviewPolicy::create`; private file |
| F-03 | Medium | A seller's own "delivered" mark starts the 7-day payout clock, with no carrier evidence | `ParcelController.php:80-98`; `LedgerService.php:170-176` |
| F-04 | Medium | An approved listing can be edited (name, description, category, photos) without going back to review: a bait-and-switch path (an R-43 owner item) | `SellerProductController.php:186-190` |
| S-01 | Medium | The operator role is flat. Any operator can grant or revoke operators, approve payments and mark refunds done, with no second approver and no step-up. The actions are audited | `Operator/OperatorAccess.php:26-46` |
| D-02 | Medium | The privacy policy (6 Aug 2026) omits:<br>• view and search tracking and recommendations;<br>• the optional AI call on assistant questions (a transfer abroad, POPIA s72);<br>• the Dot.Analytics snapshots;<br>• retention periods.<br>Guests have no self-service erasure or export route, and order delivery snapshots are kept with no stated period | `resources/markdown/policy.md`; `Assistant/ShoppingAssistant.php:23,125`; `PrivacyController` (auth only) (**Owner**: approve wording) |
| D-03 | Low | An operator opening `/orders/{id}` sees the full order and its PII with no access-log entry, unlike `/operator/people/orders` | `OrderAccess.php:39` |
| D-04 | Low | Only the operator audit and access logs are append-only, and only at the Eloquent level. `payment_events`, `ledger_entries` and `order_status_histories` have no guard (no UI edits them) | models |
| S-02 | Low | The dev auto-login route is gated only by `APP_ENV`, with no second switch | `routes/web.php:527-553` |
| S-03 | Low | The CSP default in code is report-only (production enforces it). The live CSP allows `'unsafe-eval'` | `SecurityHeaders.php:48`; live header |
| S-04 | Low | The guest magic-link token (valid 180 days) sits in the URL path, is sent to Paystack as `callback_url`, and lands in access logs | `PaymentService.php:208-215` |
| S-05 | Low | A signed-in user can set their local e-mail to someone else's address. That person's later InfoDot sign-in is then refused as "linked elsewhere" | `UpdateUserProfileInformation.php:22` |
| S-06 | Low | When the redeem URL is unset, the InfoDot launch-POST origin check accepts any sibling subdomain | `EcosystemAuthController.php:75-79` (**Owner**: confirm `INFODOT_REDEEM_URL`) |
| S-07 | Medium | 6 advisories in locked PHP packages, including the symfony/routing UrlGenerator host issue and two symfony/mailer issues | `composer audit` |
| S-08 | Low | HSTS without `includeSubDomains`; `frame-ancestors 'self'` where `'none'` would do | live headers |
| F-09 | Low | The guest promo `per_user_limit` is counted per e-mail, so new addresses get around it | `PromoRules` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-05 | Medium | A charge that lands after an order expired is flagged `needs_review` with no automatic refund. The buyer is charged and the stock is back on sale | `PaymentService.php:391-399` |
| F-06 | Medium | A refund that times out stays `refund_pending`. There is no idempotency key, so an operator retry can refund twice, and nothing re-checks pending refunds | `RefundService.php:168-174`; `OperatorDecisions.php:365` |
| F-07 | Low | Ledger release checks for an open return before its conditional update, without locking the order, so a return opened in that window is released anyway | `LedgerService.php:195-205` |
| F-08 | Low | `orders:expire-unpaid` has no per-order catch, so one bad order stops the rest of the sweep | `ExpireUnpaidOrders.php` |
| F-10 | Low | The seller ledger page says Emall reconciles orders, payments and the ledger, which is untrue while `emall:reconcile` is paused | `seller/ledger.blade.php:42` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Medium | An empty shop gives a visitor nowhere to go. Home shows only the hero and the assistant over an empty catalogue, with no "opening soon / sell on Emall" message. Categories send the visitor to "See all products", which is also empty | `welcome.blade.php:34-183`; `discover/categories.blade.php:36-37`; live |
| U-02 | Medium | Bell items are buttons that only mark themselves read. The stored `url` is never used, and there is no full notifications page (only the latest 10) | `livewire/notification-bell.blade.php:16`; `NotificationBell.php:18` |
| A-01 | Medium | No accessibility check in CI. The R-52 harness lives outside the repo | `ci.yml` |
| A-02 | Medium | No rendered axe, keyboard or screen-reader pass recorded since R-43/R-52 | docs |
| A-03 | Low | `outline:none` on the search input and the assistant answer. The container ring covers the input, but this needs confirming | `ds-forms.css:87`; `discover.css:212` |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | The cron essential list misses three jobs that send notifications. Under the owner's own rule they should run:<br>• `emall:release-ledger`: earnings are never released and the seller is never told;<br>• `emall:escalate-returns`: an ignored return never reaches the operator;<br>• `emall:alerts-evaluate`: opted-in alerts never go out.<br>`EssentialCronTest` checks only the listed names, so it cannot catch this. Confirmed with `dot:cron-status` | `config/dot_cron.php:18-20`; `LedgerService.php:217`; `ReturnService.php:251`; `AlertEvaluator.php:64,104,143` |
| E-02 | **High** | No notification or mailable is queued. Mail is sent synchronously inside checkout, the Paystack webhook path and seller actions. The SMTP timeout is null, so a slow mail server holds checkout or the webhook. A failure is logged and dropped, with no retry | `EmallNotification.php:20`; `config/mail.php:48`; `OrderNotifier.php:153` |
| E-03 | Medium | The default mailer is `log`. Production's transport is unconfirmed (an R-43 owner item). Under `log`, guest magic links and SSO claim codes are written to `laravel.log` | `config/mail.php:17`; `CommerceNotification.php:36-39` (**Owner**: confirm, or approve copying InfoDot's `MAIL_*` as done for Files and Design) |
| E-04 | Medium | The bell has no destinations and no full page (same as U-02) | as U-02 |
| E-05 | Low | Notifications are never pruned | none |
| E-06 | Low | Sender fallbacks disagree: `hello@example.com` in config, `hello@infodot.co.za` in `.env.example`, `no-reply@` in the docs | `config/mail.php:114` |
| E-07 | Low | Comments contradict the code: "database notifications only" while mail is sent | `NotifySellersOfNewOrder.php`; `deploy.yml:37-38` |
| E-08 | Low | Gaps: no review request after delivery, and no seller copy when a guest cancels | inventory |
| E-09 | Medium | DMARC `p=none` with no `rua`; SPF softfail | `dig` (**Owner**: DNS) |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | **High** | Production SQLite is untuned: `busy_timeout`, `journal_mode` and `synchronous` are null, transactions are `DEFERRED`, and sessions, cache and the queue share the file. `lockForUpdate` is a no-op on SQLite, so checkout, the webhook and seller writes can collide with "database is locked". This is the same defect Dot.Design measured: 43–56 of 72 concurrent saves lost | `config/database.php` sqlite block |
| P-02 | Medium | Production search is the portable LIKE fallback (SQLite). It has never been measured at catalogue scale | `DiscoveryServiceProvider.php:51` |
| P-03 | Low | No `Model::preventLazyLoading()` outside production; N+1 protection relies on two query-count tests | `AppServiceProvider` |
| M-01 | Medium | No response-time or concurrency figure exists for the production engine | none |

### Code quality
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Medium | Docs contradict production:<br>• `R43_BACKEND_AUDIT.md`, `.env.example` and `deployment.md` say PostgreSQL;<br>• `deployment.md` says "no payment provider", "no cron lines" and "open PR #5";<br>• the README names `emall.infodot.app` |
| Q-02 | Medium | 477 PHPStan level-5 errors, not gated in CI. One real bug-class error (`StoreOnboarding.php:193`) |
| Q-03 | Low | The suite cannot finish at PHP's default 128M |
| Q-04 | Low | Dead `ProductController::whereNameContains()`; active-variant query duplicated (`CartController.php:56`, `ProductCartController.php:108`) |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | **High** | Deploys are not pinned to the tested commit. The workflow can be dispatched from any branch. CI and the build use that run's commit, but the host runs `git reset --hard origin/main` (`deploy.yml:305-308`) | |
| O-02 | **High** | The only pre-migration restore point is `tar` of the app folder, which includes the live SQLite file. It is taken **before** maintenance mode, without `.backup` or `VACUUM INTO` and without an integrity check, so it can be torn. The nightly encrypted copy is up to 24 hours old | partly: InfoDot `backups.yml` run+verify before each EA deploy |
| O-03 | Medium | No uptime check, alerting or restore drill documented in this repo (fleet probes exist elsewhere) | owner: uptime monitor |
| O-04 | Medium | CI runs PHPUnit (SQLite and PostgreSQL) and the smoke check only. Missing: PHPStan, `composer audit`, `npm audit`, the build and an accessibility check. `ci.yml` has no `permissions:`. No Dependabot | |
| O-05 | Low | No `security.txt` and no `SECURITY.md` | |
| O-06 | Low | `LOG_STACK=single` (no rotation) and `LOG_LEVEL=debug` are the defaults | |
| O-07 | Low | Stray files on the host: `.env.bak-secrets`, `.env.before-dotsso.*`, `*.cynet` | **Owner**: remove, or approve removal |

## 4. Remediation plan (one PR per phase)

Each phase is merged on green CI. Each deploy runs on its own, never overlapping another Dot deploy, after an InfoDot `backups.yml` run then verify with `keys=emall`.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Security and marketplace integrity** | • Unlink every ecosystem id on erasure, and test that a re-sign-in creates a new account.<br>• Cap unpaid guest orders per IP and per session; cap held quantity per variant per buyer.<br>• Bar store members from buying from or reviewing their own store.<br>• "Verified purchase" requires a paid, non-zero line.<br>• Re-review on material edits of approved listings.<br>• Second switch on dev routes.<br>• Lock local e-mail changes under SSO.<br>• Strict launch origin.<br>• Dependency updates.<br>• `security.txt` and `SECURITY.md`. | D-01, F-01, F-02, F-04, F-09, S-02, S-05, S-06, S-07, O-05 |
| **EA-2 Money paths and cron** | • Add the three notifying jobs to the essential list, with a test that fails when a scheduled job that notifies is left out.<br>• Automatic refund (or an operator queue with a clear flag) for late charges.<br>• Refund idempotency key and a pending-refund re-check.<br>• Lock the order on ledger release.<br>• Per-order catch in the sweep.<br>• Honest reconcile copy.<br>• An operator-access log on `/orders/{id}`.<br>• Append-only guards on payment, ledger and status history. | E-01, F-03 (evidence note), F-05, F-06, F-07, F-08, F-10, D-03, D-04 |
| **EA-3 Database and deploy reliability** | • SQLite WAL, `busy_timeout`, `synchronous=NORMAL` and `IMMEDIATE` transactions, with a preflight check.<br>• Deploy pinned to the tested `main` SHA.<br>• A consistent `VACUUM INTO` restore point after `artisan down`, with an integrity check.<br>• A concurrency measurement on SQLite (checkout and webhook).<br>• Search timing at scale. | P-01, P-02, M-01, O-01, O-02 |
| **EA-4 Communication** | • Queue every notification (after commit, with retries and backoff).<br>• SMTP timeout.<br>• Bell links plus a notifications page and retention.<br>• Sender fallback.<br>• Mail preflight (transport and sender printed).<br>• Review request after delivery.<br>• Comment fixes.<br>• Privacy policy rewrite (owner approves wording). | E-02..E-08, U-02, D-02 |
| **EA-5 UX and accessibility** | • Empty-shop experience (through the design skills: impeccable).<br>• A rendered axe sweep (WCAG 2.2 AA, light and dark, 1440/768/390) added to CI as a gate.<br>• Focus fixes and a keyboard walk. | U-01, A-01..A-03 |
| **EA-6 Quality and CI** | • PHPStan with a baseline and the real error fixed, gated in CI.<br>• `composer audit`, `npm audit`, build and `permissions:` in CI.<br>• Dependabot.<br>• Lazy-loading guard.<br>• Suite memory.<br>• Docs corrected to production truth.<br>• Dead code removed.<br>• Log defaults. | Q-01..Q-04, O-04, O-06, P-03, S-08 (headers) |
| **EA-7 Independent re-score** | Three fresh reviewers who have not seen this report's reasoning. | |
| **EA-8 Re-score fixes** | Whatever EA-7 finds, then `EA_FINAL_REPORT.md`. | |

## 5. Owner items (listed, not done)

1. **Mail transport:** confirm production `MAIL_MAILER`, or approve copying InfoDot's `MAIL_*` lines (the Files and Design pattern) (E-03).
2. **DNS:** DMARC `p=quarantine` with a `rua`, and SPF `-all` (E-09).
3. **Paystack:** live keys and `PAYSTACK_ALLOW_LIVE` are the owner's. Until then checkout refuses card payment in production (by design, D-1).
4. **Host `.env`:** confirm `INFODOT_REDEEM_URL` (S-06), and remove the stray `.env.bak-*` and `*.cynet` files (O-07).
5. **Privacy policy wording** (D-02) needs the owner's approval before deploy.
6. **Uptime monitor and alerting** (O-03); **branch protection**.
7. **Shop content:** run `emall:seed-categories` and onboard real sellers. The shop is empty until then (U-01 covers what visitors see meanwhile).
