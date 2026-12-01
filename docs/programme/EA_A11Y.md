# EA-5: UX and accessibility (Dot.Emall)

Phase EA-5 of the enterprise readiness audit (`EA_ENTERPRISE_AUDIT.md`). Findings U-01 and A-01 to A-03.

## What runs now

`npm run build && npm run a11y` (`tests/a11y/run.sh`) builds two throwaway SQLite databases, serves each with `php artisan serve`, and runs:

1. **The axe sweep** (`tests/a11y/sweep.mjs`, Playwright 1.65.1 + `@axe-core/playwright` 4.13.0). Every page below is opened in Chromium at **1440, 768 and 390 px**, in **light and dark**, and checked with the axe rules tagged `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, `wcag22a`, `wcag22aa`. A serious or critical violation fails the run. A page that redirects elsewhere, answers 4xx/5xx or renders in the wrong theme also fails it.
2. **The keyboard walk** (`tests/a11y/keyboard-checkout.mjs`). At 390 px, light and dark, as a guest with one product in the cart: Tab through the cart and the checkout form, recording every stop. It fails on a stop with no visible focus indicator, focus on a hidden element, or focus that jumps back up the page. Then it sends the checkout form empty and checks the error summary: it takes focus, is `role="alert"`, is not hidden under the sticky header, and its first line moves focus into the field it names, which is described by its error (`aria-describedby`).

The **CI job `a11y`** (`.github/workflows/ci.yml`) runs the same on every pull request and on `main`: PHP 8.4 with gd, Node 22, `npm ci`, `npm run build`, `npx playwright install --with-deps chromium`, then `sh tests/a11y/run.sh`. The JSON report is kept as the `a11y-report` artifact.

The two shops:

| Variant | Built with | What it is |
|---|---|---|
| stocked | `emall:demo-seed` (docs/R43_DEMO.md) | 4 stores, products with photos, orders, reviews, a cart and a checkout |
| empty | `emall:seed-categories` | the shop as it is live today: the category tree and nothing for sale |

Sign-in uses the local-only `/dev/login/{email}` route with the demo people (thandi = buyer, lerato = seller, operator = platform operator). The run sets `APP_ENV=local` and `EMALL_DEV_ROUTES=true`, so it works with or without the EA-1 second flag. Neither is set in production; the route does not exist there.

## Pages swept

| Person | Pages |
|---|---|
| guest (stocked) | `/`, `/categories`, `/products`, a product page, `/search?q=lamp`, `/stores`, a store page, `/collections`, `/help`, `/sell/start`, `/login`, `/cart` |
| buyer | `/dashboard`, `/cart` (one line in it), `/checkout`, `/orders`, an order, `/wishlist`, `/account`, `/account/addresses`, `/account/notifications`, `/account/returns`, `/recently-viewed`, `/assistant?text=…` |
| seller | `/sell/dashboard`, `/sell/products`, `/sell/products/create`, `/sell/orders`, `/sell/returns`, `/sell/reviews`, `/sell/ledger`, `/sell/shipping`, `/sell/store/edit`, `/sell/promo-codes`, `/sell/analytics` |
| operator | `/operator`, `/operator/moderation`, `/operator/products`, `/operator/stores`, `/operator/payments`, `/operator/returns`, `/operator/people`, `/operator/ledger`, `/operator/reports`, `/operator/health`, `/operator/catalogue/categories` |
| guest (empty) | `/`, `/categories`, `/products`, `/search?q=lamp`, `/stores`, `/collections`, `/sell/start`, `/cart` |

54 pages, 6 states each: **324 states**.

## Results

| Run | States | Critical | Serious | Moderate | Minor | Page problems |
|---|---|---|---|---|---|---|
| First run of the gate (this branch, 2026-12-01) | 324 | 0 | 0 | 0 | 0 | 0 |
| Final run (after the fixes below) | 324 | 0 | 0 | 0 | 0 | 0 |

Keyboard walk: cart 35 stops and checkout 35 stops, light and dark. Every stop showed a focus ring, none was hidden, and the order followed the page. The error summary took focus and its first line moved focus into the e-mail field (`aria-describedby="co-email-hint co-email-error"`).

The Shelf Edge tokens were already built in `light-dark()` pairs with contrast in mind (R-43, R-52), and the sweep confirmed it. No serious or critical violation existed for the gate to catch. The gate's value is that it now keeps it so.

### What axe could not decide (not failures, checked by hand)

- **`color-contrast`, "background could not be determined due to a pseudo element"** (on 140 to 144 of the 324 states). These are the text inside the price label and the ticket-stub empty state. Both draw the yellow awning strip with `::before`, and axe will not guess the background through a pseudo element. The text uses token pairs. Measured from DESIGN.md:

  | Pair | Light | Dark |
  |---|---|---|
  | ink-3 on surface | 6.54 | 6.71 |
  | ink-3 on sunken | 5.59 | 7.98 |
  | brand on surface (links, the link button) | 6.44 | 7.75 |
  | on-brand on brand (primary button) | 6.44 | 8.73 |
  | ink on surface | 16.34 | 13.35 |

  All pass 4.5:1.
- **`aria-valid-attr-value` on the notification bell** (`.dh-bell`, every signed-in page: 204 states). Its `aria-controls="notifications-panel"` points at a panel that is only in the page once it is opened. Left alone on purpose: EA-4 reworks the bell (U-02). EA-4 should either keep the panel in the DOM (hidden) or set `aria-controls` only while it is open.

## Fixes

| Finding | Fix | Evidence |
|---|---|---|
| U-01 empty shop loops | `App\Support\Catalogue::isOpen()` (one query per request: any browsable product). When false: home says **"Emall is opening"** with *Sell on Emall* (`sell.start`), *How Emall works* (`help.index`) and, for a guest, *Sign in*; the ask row (an assistant over an empty catalogue) gives way to two ruled columns, *If you sell* and *If you buy*. Categories, stores (unfiltered) and search/all-products use one shared empty state (`x-disc-opening`) with the same three ways on. "See all products" and the self-linking "See all stores" are gone. A stocked shop renders as before. | `tests/Feature/Discovery/Pages/EmptyShopTest.php` (7 tests, empty and stocked) |
| Empty home, blank band | The empty `disc-home` block kept its bottom padding and left a blank band above the footer. It is now hidden when it holds no section, so only the layout's normal gap before the footer remains. | screenshots, first and final run |
| A-03 search input | `outline: none` stays only inside `.ds-search__form`, whose `:focus-within` draws the 2px focus outline round the input and its button together (measured by the keyboard walk: "Search the shop" has a ring). A search input outside that form now gets its own `:focus-visible` ring. | keyboard walk |
| A-03 assistant answer | `.disc-assist__answer:focus { outline: none }` replaced by a `:focus-visible` outline, so a keyboard user sees where focus went when the answer arrives. Mouse users still get no ring (base.css). | sweep, `/assistant` |
| Checkout errors | The error summary takes focus when the form comes back (`tabindex="-1"`, `checkout.js`), so a screen reader reads it at once. Each line is a link to its field, and the link moves focus into the field. Field errors were already wired (`aria-invalid`, `aria-describedby`). | `CheckoutTest` (summary links), keyboard walk |

## Harness notes

- The run refuses to start when `bootstrap/cache/config.php` exists: a cached config would silently override its database and drivers. The signed-in smoke check caches config while it runs, so do not run the two at the same time.
- Cache is per request (`array`). The two servers share `storage/`, and a file cache let the empty shop show the stocked shop's category counts.
- `A11Y_SCREENSHOTS=dir` saves a full-page PNG of every state. `A11Y_WIDTHS`, `A11Y_THEMES` and `A11Y_ONLY=stocked|empty` narrow a run. `A11Y_CMD` runs another script against the two servers.
- A full run took 15 to 40 minutes on a busy laptop (324 axe runs, four in parallel); the CI job allows 45.

## Not done here

- No screen-reader pass (VoiceOver/NVDA) was made. The keyboard walk and the ARIA checks are automated stand-ins, not a substitute.
- The bell's `aria-controls` (above) is left to EA-4.
