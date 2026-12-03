# Enterprise readiness audit: final report (Dot.Emall)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: the EA-0 audit (`docs/programme/EA_ENTERPRISE_AUDIT.md`, PR #44).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **6.5 / 10**, no Critical, seven High |
| Independent re-score (EA-7, `39b31c9`, main after #52) | **7.9 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers' attacks held on the Paystack webhook and payment idempotency (8 parallel confirmations of one charge: 1 applied, 7
duplicates), the InfoDot sign-in client, guest order links, order and seller scoping, uploads, the CSP and the checkout abuse caps. Twelve concurrent
checkouts on ten units gave exactly five orders and no oversell, and sixty parallel checkouts all succeeded. Money was exact to the cent through
promo, VAT, partial cancel, return and restock, and `emall:reconcile` was clean. The full suite passed (2,026 tests on the re-scored commit, none failing
in a clean environment).

**Why the target is not reached.**

1. **Backups and scheduled protection (O-1, 6.9).** Production is SQLite. The nightly database copy is paused by the essential-only cron order, uploaded
   files are not backed up at all, the copies that exist sit on the same host, and no restore drill has been recorded. The reconcile check is also paused.
2. **Performance (6.6).** Search, `/products` and store pages take 0.5 to 0.8 s at 30,000 listings because each page runs nine to twelve facet aggregate
   queries. A 60-second facet cache exists but is production-only and does not help a cold request. A real fix is a search index, not a patch.
3. **Code quality (7.5).** PHPStan passes only against a baseline of about 480 errors (167 are missing model property docs), no app file declares
   `strict_types`, and 178 inline `style=` attributes keep `style-src-attr 'unsafe-inline'` in the CSP.
4. **Email (7.6).** Retries, queueing and preferences work; the plain-text part showed Markdown backslashes, notices went to the store owner only, and opt-in
   mail had no unsubscribe. (Fixed here, not re-scored.)
5. **Data protection (S-2).** Guests had no export or erasure, and the account export left out what a person wrote. (Fixed here, not re-scored.)

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #44 | Baseline 6.5, findings register, plan |
| EA-3 SQLite tuning and deploy pinning | #45 | Busy timeout, WAL, deploy pinned to the tested commit |
| EA-2 money paths and cron | #46 | Settlement and notification jobs kept on under the essential-only order |
| EA-1 security and marketplace integrity | #47 | Self-dealing, scoping, abuse caps, webhook hardening |
| EA-5 empty-shop experience and accessibility gate | #48 | Empty states, axe sweep in CI |
| Deploy reuse of a passed CI run | #49 | Deploy does not rerun the suite |
| EA-4 communication | #51 | Queued notices with retries, notice page, same-site redirect, prune |
| EA-6 quality and CI | #52 | PHPStan gate, audits, Dependabot, log defaults, lazy-loading report, docs |
| EA-7 independent re-score | (this report) | Three fresh reviewers, private reports |
| EA-8 fixes from the re-score | this PR | Everything below marked **Fixed** |
| Privacy policy rewrite | #50 (draft, do not merge) | Awaiting the owner |

## 3. Final scorecard

Scores are the independent reviewers' scores on `39b31c9`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **8.1** | Security and operations | Webhook, SSO, scoping, uploads, CSP held; deducted for a guest checkout that skipped the self-dealing guard, no guest export or erasure, the long-lived order token sent to the gateway, no step-up on operator money actions |
| Functional correctness | 15% | **8.7** | Functional | Concurrency, money, refunds and reconcile held; search ignores a leading minus, returns are whole-line only, order status reads "Packing" after a partial shipment |
| UX/UI quality | 15% | **8.4** | UX and code | Coherent system, no horizontal scroll at 320 px on 15 pages; mobile checkout about 6,000 px with a repeated caveat, a dead-looking price label |
| Accessibility | 10% | **8.3** | UX and code | Focus visible on 56 sampled stops, reduced motion honoured; brand link name did not match its visible text, a 22 px checkbox |
| Email and notifications | 10% | **7.6** | Functional | Queued with retries and preferences; backslashes in plain text, seller notices to the owner only, one-shot alerts with no statement that e-mail is off, no unsubscribe |
| Performance and scalability | 10% | **6.6** | Functional | Product, cart, dashboard and operator pages fast; search and store pages 0.5 to 0.8 s at 30,000 listings; digests re-ran every search every 15 minutes |
| Code quality and architecture | 10% | **7.5** | UX and code | Pint clean, large suite; level 5 with a 374-message baseline, no `strict_types`, inline styles, README out of date |
| Infrastructure and operations | 10% | **6.9** | Security and operations | Careful deploy; nightly copy paused, files not backed up, no restore drill, critical events only in a log |
| **Weighted total** | 100% | **7.9** | | 6.5 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| S-1 | Medium | Guest checkout skipped the seller self-dealing guard, and sign-in then attached the order to the owner | **Fixed**: the guest address is matched to any account holding it and the guard runs; an order that buys from the signing-in account is never attached to it. Tests added |
| S-2 | Medium | No guest export, erasure or retention; the account export left out reviews, questions, answers and messages; erasure kept review and return photos | **Fixed**: `php artisan emall:guest-data export\|erase\|redact`, the export holds what the person wrote, erasure removes review and return photos. The retention period is **off until you set it** (`EMALL_GUEST_CONTACT_DAYS`). Tests added |
| S-3 | Low | The long-lived guest order token went to Paystack in the callback URL | **Fixed**: the return address is signed for the order and expires in six hours; the old tokened route stays for payments already started. Test added |
| S-4 | Low | The login CSRF fallback accepted `Sec-Fetch-Site: same-site` (sibling subdomains) | **Fixed**: `same-origin` only |
| S-5 | Low | CSP keeps `'unsafe-eval'` and inline style attributes | **Open**: needs the Alpine CSP build and moving 178 inline styles to classes |
| S-6 | Low | Operator money actions have no step-up, second approver or amount cap | **Owner decision** (below) |
| S-7 | Low | Raw `{!! !!}` output of search text and collection titles | **Open**: escaped today, a refactor of the highlight helper is needed |
| S-8 | Low | Shopper text and seller product names go to the language model with no disclosure | **Owner**: privacy policy wording (draft #50) |
| S-9 | Low | CSV guard missed tab and CR (operator metrics); https not enforced on the InfoDot redeem address; sessions not encrypted; no trusted-proxy setting | **Fixed** for the CSV guard, https (outside local and tests the redeem address must be https), and a `TRUSTED_PROXIES` setting (empty by default). **Open**: session encryption (signs everyone out once; owner's call) |
| E-1 | Medium | Plain-text mail showed Markdown backslashes | **Fixed**: the text layout shows the words as written. Test added |
| E-2 | Medium | Seller notices went to the store owner only | **Fixed**: they reach everyone who can speak for the store (owner and team). Test added |
| E-3 | Medium | Back-in-stock and price-drop alerts are in-app by default and the button did not say so | **Fixed** for the button (it says the alert appears in the app and links to the e-mail switch). The one-shot claim before delivery stays: the notice itself is queued with retries |
| E-4 | Low | No unsubscribe on opt-in mail | **Fixed**: a line and a `List-Unsubscribe` header on alerts and digests. Test added |
| E-5 | Low | A notice that failed every retry only raised a count | **Fixed**: it raises an operator alert (below) |
| E-6 | Low | Unread notices were never pruned; "mark all read" took 2 s at 20,000 | **Fixed** for pruning (unread older than 365 days go). **Open**: the mark-all-read speed |
| E-7 | Low | Guest order-link lookup used `LOWER(guest_email)` and scanned | **Fixed**: exact match on the stored lower-case address, which the index serves |
| E-8 | Low | The order-placed e-mail said stock is held "a short while" | **Fixed**: it states the minutes from config |
| O-1 | High | Nightly copy paused; files not backed up; same host; no restore drill | **Owner**: cron scope, an off-host copy including uploads, a drill (below) |
| O-2 | Medium | Reconcile paused; critical events only in a log; `/up` checks the database only | **Fixed** for alerting: critical events are e-mailed to `EMALL_ALERT_EMAIL` (once an hour per subject, never throws). **Owner**: turn reconcile on, an outside monitor on `/up` |
| O-3 | Medium | `docs/deployment.md` said "no cron lines at all" | **Fixed**: it now describes the scheduler, the queue worker and what the essential-only order keeps and pauses |
| O-4 | Medium | One SQLite file holds orders, sessions, cache, queue and locks; a failed deploy leaves the site down by design | **Open**: a design decision (separate files for cache and queue, or Postgres) |
| O-5 | Low | Actions pinned by tag, secrets interpolated into shell, no CodeQL, CI on PHP 8.4 | **Open** except the axe pin below |
| O-6 | Low | Debug log level in `.env.example`; no PII redaction; no retention on `payment_events` | **Fixed** for the log level. **Open**: redaction and retention |
| A-1 | Medium | The brand link's name did not contain its visible text | **Fixed**: "Dot Emall, home". `axe-core` is now an explicit override at 4.13.0 so a fresh install cannot drift. **Not re-run in a browser here**: the CI accessibility job is the check |
| A-2 | Low | Remember-me checkbox 22 px | **Fixed**: 24 px |
| A-3, A-4 | Low | A few 16 to 19 px standalone links; incomplete contrast nodes | **Open** |
| A-5 | Low | `/register` titled "Sign in" | **Not a defect**: `/register` redirects to `/login` because accounts come from InfoDot |
| U-1 | Medium | Mobile checkout repeated the delivery caveat in every option | **Fixed**: the page note says it once; the option shows the date only |
| U-2 to U-6 | Low | Dead-looking price label, empty-shop spacing, sidebar rule, operator copy, product page length | **Open** |
| P-1 | High | Search and store pages 0.5 to 0.8 s at 30,000 listings | **Open, partly a measurement artefact**: a 60-second facet cache is on in production only (the reviewer ran locally). A cold request still costs nine to twelve aggregates. The proper fix is a search index |
| P-2 | Medium | Nothing runs `ANALYZE`; `/stores` 440 ms against 21 ms after it | **Deliberately not done**: another platform's audit found `ANALYZE` on the production database risky. Run it by hand on a copy first |
| P-3 | Medium | Saved-search digests re-ran every unchanged search every 15 minutes | **Fixed**: a search that found nothing is not run again until the catalogue (listings, stock, prices) changes. The existing alert test covers a change being noticed |
| P-4 to P-6 | Low | `/operator/health` 130 ms, a repeated count query, deep pagination cost | **Open** |
| F-1 to F-5 | Low | Leading minus in search, whole-line returns, "Packing" after a partial shipment, payment status after a full refund, per-order Paystack call inside the expiry lock | **Open** |
| C-1 to C-8 | Med/Low | Baseline, `strict_types`, inline styles, large classes, legacy stylesheets, docs drift, test environment, two component generations | **Fixed**: the baseline shrank (480 to 477 occurrences), `phpunit.xml` now forces `APP_ENV=testing` (running the suite with other settings gave hundreds of false 419 failures), README and deployment docs corrected. **Open**: the rest |

## 5. Regression check

The guest guard only adds a refusal when the address belongs to someone who speaks for the store. The notice change sends the same notification to more
people. The signed return stays valid for six hours and the tokened route still works. The CSRF change affects only requests that carry neither an
Origin nor a Referer. The digest skip is keyed on the catalogue's latest change, its listing count and its stock total, and falls back to running the
search when the cache is unavailable. The full suite, PHPStan against its (smaller) baseline and Pint pass. Not re-measured: search timings, and the
accessibility sweep in a browser (it runs in CI on this PR).

## 6. What the owner needs to do

1. Decide the cron scope. Turn on at least `emall:reconcile` and the nightly database snapshot (`DOT_CRON_ESSENTIAL_ONLY=false`, or add them to the
   essential list), set an off-host copy that includes uploaded files, and run a restore drill. Set `EMALL_ALERT_EMAIL` so a mismatch reaches a person.
2. Complete the host Mail Config (Emall sends nothing real while the host mailer is `log`), then confirm a test message arrives.
3. Approve the privacy policy rewrite (draft PR #50, **do not merge**) and the retention periods in it, including how long a finished guest order keeps
   its address and phone (`EMALL_GUEST_CONTACT_DAYS`, then `php artisan emall:guest-data redact`).
4. Decide whether operator refunds need a second approver or an amount cap.
5. Turn on required checks and reviews for `main`, DMARC enforcement and an outside uptime monitor on `/up`.
6. Decide on session encryption (everyone signs in again once) and on `TRUSTED_PROXIES` if a proxy is ever placed in front.
7. Decide how search will scale past a few thousand listings (an index, or accept the cold-request cost).
8. Run a screen-reader pass on checkout and the seller order screens.
