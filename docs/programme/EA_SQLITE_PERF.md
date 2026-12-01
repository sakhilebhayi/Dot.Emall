# EA-3: SQLite under concurrent writes, and search at scale

Findings P-01 (High), P-02 and M-01 of the enterprise audit. Measured 2026-12-01 on a laptop (Apple M4, 10 cores,
PHP 8.5.9, SQLite 3.54.1), on throwaway SQLite files in a temporary directory. The host is slower and shared with the
other Dot apps, so read these as relative numbers and a floor, not as production latency.

## What changed

`config/database.php`, sqlite connection (each overridable in `.env`; the literal `null` restores SQLite's default):

| setting | R-43 (before) | EA-3 (shipped) | why |
|---|---|---|---|
| `busy_timeout` | unset (PDO's 60 s) | `5000` ms (`DB_BUSY_TIMEOUT`) | a writer waits for the lock instead of failing, but never holds a web worker for a minute |
| `journal_mode` | unset (rollback journal) | `wal` (`DB_JOURNAL_MODE`) | readers never block the writer and the writer never blocks readers |
| `synchronous` | unset (FULL) | `normal` (`DB_SYNCHRONOUS`) | the safe pairing with WAL: a power cut can lose the last commit, never corrupt |
| `transaction_mode` | `DEFERRED` | `IMMEDIATE` (`DB_TRANSACTION_MODE`) | see below |

`lockForUpdate()` is a no-op on SQLite. Checkout reads stock and then writes it; the payment webhook reads the payment and
then applies it; the seller's stock edit reads and then writes. Under `DEFERRED`, when another writer commits between
that read and that write, SQLite refuses the write **at once** with `database is locked`: the busy timeout cannot help,
because waiting would not make the stale read fresh. Under `IMMEDIATE` the transaction takes the write lock at `BEGIN`,
so the others queue (up to the busy timeout) and then run on fresh data.

Two caveats, both checked:

- Laravel issues `BEGIN IMMEDIATE` only on **PHP 8.4 or later**; on 8.3 `transaction_mode` is silently ignored.
  `php artisan emall:db-check` fails in production when that is the case.
- With `IMMEDIATE`, everything inside `DB::transaction()` holds the write lock from its first line, including reads
  that `DEFERRED` would have done without it (the lesson of Dot.Design's re-score finding R2-01, where a whole-workspace
  scan inside a transaction held the lock). The 85 transactions in `app/` were read for that: HTTP calls (Paystack
  initialise, InfoDot, Notify, Analytics) run outside them, notifications and refund submissions are queued with
  `DB::afterCommit()`, listing photos are decoded before the transaction opens, and the search index rows are built
  before the write transaction. None needed a change. Keep it that way: no network call and no unbounded scan inside a
  transaction.

The test suite runs on `:memory:`, where WAL does not apply: SQLite answers `memory` and carries on
(`tests/Feature/Database/SqliteSettingsTest.php` covers both a file and `:memory:`, and shows a stale write refused under
DEFERRED and held off under IMMEDIATE).

## 1. Concurrent writes (`scripts/dev/sqlite-concurrency.php`)

36 PHP processes, each with its own connection, all start their one action at the same instant (after booting and
connecting), on a copy of the same seeded file. Sessions, cache and the queue use that file too, as on the host:

- 12 buyers check out one in-stock product;
- 6 buyers check out one variant while 6 seller stock edits (+1 each) land on it;
- 6 Paystack webhook and callback deliveries report one charge;
- 6 buyers race for the last unit of another product (5 "sold out" answers are correct, not failures).

After each round the end state is checked: stock equals start minus sales plus edits, at most one sale of the last unit,
the charge applied exactly once.

| settings | round | actions | failed | of which "database is locked" | failed per kind | p50 ms | p95 ms | slowest ms | end state |
|---|---:|---:|---:|---:|---|---:|---:|---:|---|
| before | 1 | 36 | 32 | 32 | checkout 22/24, setstock 4/6, charge 6/6 | 294.8 | 382.4 | 424.6 | off: charge applied 0 times, order NOT paid |
| before | 2 | 36 | 31 | 31 | checkout 21/24, setstock 4/6, charge 6/6 | 107.5 | 181.3 | 209.1 | off: charge applied 0 times, order NOT paid |
| before | 3 | 36 | 33 | 33 | checkout 23/24, setstock 4/6, charge 6/6 | 146.5 | 179.6 | 220.1 | off: charge applied 0 times, order NOT paid |
| after | 1 | 36 | 0 | 0 | checkout 0/24, setstock 0/6, charge 0/6 | 457.8 | 966.1 | 1077.2 | hold |
| after | 2 | 36 | 0 | 0 | checkout 0/24, setstock 0/6, charge 0/6 | 797.7 | 1262.2 | 1345.9 | hold |
| after | 3 | 36 | 0 | 0 | checkout 0/24, setstock 0/6, charge 0/6 | 277.5 | 853.7 | 938.8 | hold |

Every failure under the old settings was `SQLSTATE[HY000]: General error: 5 database is locked`. **31 to 33 of 36
simultaneous actions failed** (21 to 23 of 24 checkouts, every webhook delivery of the charge); under the EA-3 settings
**none failed in three rounds** and every end state was right. No round, before or after, oversold or double-applied:
the old setting failed safe (an error page and a retried webhook), it did not corrupt. What the buyer saw was a 500 on
checkout and an order left unpaid until Paystack retried.

The price is waiting: the old p50 is low because most actions failed fast. Under EA-3 the 36 writes queue for SQLite's
single write lock, and the slowest waited 0.9 to 1.3 s, well inside the 5 s busy timeout. At that rate, on this laptop, one SQLite file
absorbs bursts of roughly a hundred simultaneous writes before anyone waits 5 s (fewer on the host); sustained traffic beyond that needs
PostgreSQL, which the suite already runs on.

How to repeat: `php scripts/dev/sqlite-concurrency.php 3` (rounds; an optional second argument names the work
directory). It needs the dev dependencies (factories) and touches no database but its own temporary files.

## 2. Search at catalogue scale (`scripts/dev/sqlite-search-timing.php`)

On SQLite the app uses `PortableSearch` (a word-start `LIKE` over the search documents; no full-text index). The script
migrates a new file with the shipped settings, seeds the category tree, 50 stores and N approved listings from a fixed
vocabulary (25 nouns, 20 adjectives, a few rare words), builds the index with the real `SearchIndexer`, then times the
real `SearchService` with facets on (what the storefront asks for) and the search-box suggestions. Each query runs 7
times; the first is dropped; median and slowest of the other six:

| query | 10,000 listings: median ms (slowest), hits | 50,000 listings: median ms (slowest), hits |
|---|---:|---:|
| one common word: "shirt" | 70.5 (75.4), 412 | 319.5 (480.7), 2009 |
| three words: "red cotton shirt" | 70.9 (82.8), 2 | 302.3 (315.7), 11 |
| word start: "head" | 74.6 (82.1), 478 | 334.7 (371.5), 2381 |
| rare word: "zanzibar" | 64.7 (100.6), 1 | 262 (299.9), 12 |
| no match: "xylophonez" | 12 (14.3), 0 | 45.2 (51.5), 0 |
| "lamp" + category + in stock + price sort | 11.7 (14.2), 3 | 38 (48.4), 26 |
| "mug", page 20 | 93.6 (121.8), 403 | 269.7 (291.5), 2009 |
| browse, no words (category only) | 8.9 (16), 114 | 29.9 (31.7), 491 |
| suggestions while typing "sne" | 5.6 (10.1), 6 | 14.5 (16.5), 6 |

- 10,000 listings: seeded in 0.2 s, index built in 0.4 s, database file 8.7 MB.
- 50,000 listings: seeded in 1 s, index built in 3 s, database file 39.4 MB.

Reading: the cost is linear in the catalogue (every free-text search scans every search document, and the facet counts
repeat that scan), about 7 ms per 1,000 listings here. The live database is about 2.2 MB, a few hundred listings at
most, so search is a few milliseconds today. At 10,000 listings a search is about 70 ms on this laptop (expect two to
four times that on the shared host); at 50,000 about 300 ms, which is too slow for the storefront. Suggestions and
filtered browsing stay fast. The move to make before the catalogue passes roughly 10,000 to 20,000 listings is
PostgreSQL (its full-text engine, `PostgresSearch`, is already built and tested) or an SQLite FTS5 index; neither is
needed for today's catalogue. Recorded as P-02, measured, not changed.

How to repeat: `php scripts/dev/sqlite-search-timing.php 10000,50000`.

## 3. What this does not show

- The real host: its CPU, disk and the other Dot apps on the same account change every absolute number.
- Web-server concurrency: the processes here call the services directly, without PHP-FPM or Apache in front.
- More than ~36 simultaneous writers. SQLite has one writer at a time; `IMMEDIATE` turns contention into waiting
  (bounded by the 5 s timeout) instead of failure.
