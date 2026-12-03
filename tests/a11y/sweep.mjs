// Rendered accessibility sweep (EA-5, A-01/A-02). Started by tests/a11y/run.sh, which builds the databases and the servers.
//
// For every variant (stocked, empty) x person (guest, buyer, seller, operator) x width (1440, 768, 390) x theme (light, dark)
// it opens each page in Chromium and runs axe-core with the WCAG 2.0/2.1/2.2 A and AA rules. A serious or critical violation
// anywhere fails the run (exit 1). Every violation, of every impact, is printed and, with A11Y_REPORT set, written as JSON.
import { chromium } from 'playwright';
import { AxeBuilder } from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];
const BLOCKING = new Set(['serious', 'critical']);
const list = (v, d) => (v ? v.split(',').map((s) => s.trim()).filter(Boolean) : d);
const WIDTHS = list(process.env.A11Y_WIDTHS, ['1440', '768', '390']).map(Number);
const THEMES = list(process.env.A11Y_THEMES, ['light', 'dark']);
const SHOTS = process.env.A11Y_SCREENSHOTS || '';
const HEIGHT = { 1440: 900, 768: 1024, 390: 844 };

// Demo people (docs/R43_DEMO.md). Pages that need an id are found on the page before them (`find`).
const DEMO = (key) => `${key}@emall-demo.test`;
const STOCKED = {
    guest: { pages: ['/', '/categories', '/products', { find: '/products', link: 'a[href*="/products/"]', as: 'product' }, '/search?q=lamp', '/stores', { find: '/stores', link: '.st-card__name a', as: 'store' }, '/collections', '/help', '/sell/start', '/login', '/cart'] },
    buyer: {
        user: DEMO('thandi'),
        // A line in the cart first, so the cart and the checkout form are swept with something in them.
        prepare: async (page, base) => {
            await page.goto(`${base}/products`);
            const href = await page.locator('a[href*="/products/"]').first().getAttribute('href');
            await page.goto(new URL(href, base).href);
            const add = page.getByRole('button', { name: /add to cart/i }).first();
            if (await add.count()) { await add.click(); await page.waitForLoadState('networkidle'); }
        },
        pages: ['/dashboard', '/cart', '/checkout', '/orders', { find: '/orders', link: 'a[href*="/orders/"]', as: 'order' }, '/wishlist', '/account', '/account/addresses', '/account/notifications', '/notifications', '/account/returns', '/recently-viewed', '/assistant?text=a+lamp+for+a+desk'],
    },
    seller: { user: DEMO('lerato'), pages: ['/sell/dashboard', '/sell/products', '/sell/products/create', '/sell/orders', '/sell/returns', '/sell/reviews', '/sell/ledger', '/sell/shipping', '/sell/store/edit', '/sell/promo-codes', '/sell/analytics'] },
    operator: { user: DEMO('operator'), pages: ['/operator', '/operator/moderation', '/operator/products', '/operator/stores', '/operator/payments', '/operator/returns', '/operator/people', '/operator/ledger', '/operator/reports', '/operator/health', '/operator/catalogue/categories'] },
};
const EMPTY = {
    guest: { pages: ['/', '/categories', '/products', '/search?q=lamp', '/stores', '/collections', '/sell/start', '/cart'] },
};

const variants = [];
if (process.env.A11Y_STOCKED_URL) variants.push(['stocked', process.env.A11Y_STOCKED_URL, STOCKED]);
if (process.env.A11Y_EMPTY_URL) variants.push(['empty', process.env.A11Y_EMPTY_URL, EMPTY]);
if (!variants.length) { console.error('Set A11Y_STOCKED_URL and/or A11Y_EMPTY_URL (tests/a11y/run.sh does).'); process.exit(2); }
if (SHOTS) mkdirSync(SHOTS, { recursive: true });

const browser = await chromium.launch();
const results = [];
let states = 0;

const CONCURRENCY = Number(process.env.A11Y_CONCURRENCY || 4);

async function open({ base, who, spec, width, theme }) {
    const context = await browser.newContext({ viewport: { width, height: HEIGHT[width] ?? 900 }, colorScheme: theme, reducedMotion: 'reduce' });
    // The saved choice dot-theme-boot reads before first paint, so the theme is set without touching the menu.
    await context.addInitScript((t) => { try { localStorage.setItem('emall-theme', t); } catch (e) { /* ignore */ } }, theme);
    const page = await context.newPage();
    if (spec.user) await page.goto(`${base}/dev/login/${encodeURIComponent(spec.user)}?to=/`);
    return { context, page };
}

// Set-up that changes data (the buyer's cart) runs once per person before the sweep; the cart is kept in the database.
for (const [, base, people] of variants) for (const [who, spec] of Object.entries(people)) if (spec.prepare) {
    const { context, page } = await open({ base, who, spec, width: 1440, theme: 'light' });
    await spec.prepare(page, base);
    await context.close();
}

const jobs = [];
for (const [variant, base, people] of variants) for (const [who, spec] of Object.entries(people)) for (const width of WIDTHS) for (const theme of THEMES) jobs.push({ variant, base, who, spec, width, theme });

async function run(job) {
    const { variant, base, who, spec, width, theme } = job;
    const { context, page } = await open(job);
    for (const entry of spec.pages) {
        let path = entry;
        if (typeof entry === 'object') {
            await page.goto(base + entry.find);
            const href = await page.locator(entry.link).first().getAttribute('href').catch(() => null);
            if (!href) { results.push({ variant, who, width, theme, path: `${entry.find} -> ${entry.as}`, error: 'no link found' }); continue; }
            path = new URL(href, base).pathname;
        }
        const response = await page.goto(base + path, { waitUntil: 'networkidle' });
        const status = response ? response.status() : 0;
        const rendered = await page.evaluate(() => document.documentElement.getAttribute('data-theme') || (document.documentElement.classList.contains('dark') ? 'dark' : 'light'));
        const axe = await new AxeBuilder({ page }).withTags(TAGS).analyze();
        states++;
        const violations = axe.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.map((n) => ({ target: n.target.join(' '), summary: n.failureSummary?.split('\n').slice(1, 2).join(' ').trim() })) }));
        // What axe could not decide (mostly contrast over a photograph or a gradient) is kept for the record; it does not fail the run.
        const incomplete = axe.incomplete.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length }));
        const row = { variant, who, width, theme, rendered, path, status, violations, incomplete, passes: axe.passes.length };
        const landed = new URL(page.url()).pathname;
        // A page that sent the person elsewhere (to sign in, say) was not swept at all.
        if (landed !== new URL(base + path).pathname) row.error = `ended on ${landed}`;
        else if (rendered !== theme) row.error = `rendered in ${rendered}, not ${theme}`;
        results.push(row);
        if (SHOTS) await page.screenshot({ path: `${SHOTS}/${variant}-${who}-${width}-${theme}${path.replace(/[^a-z0-9]+/gi, '_')}.png`, fullPage: true });
        const blocking = violations.filter((v) => BLOCKING.has(v.impact));
        const mark = status >= 400 ? `HTTP ${status}` : blocking.length ? `${blocking.length} blocking` : violations.length ? `${violations.length} minor` : 'clean';
        console.log(`${mark.padEnd(12)} ${variant} ${who} ${width} ${theme} ${path}`);
    }
    await context.close();
}

const queue = [...jobs];
await Promise.all(Array.from({ length: CONCURRENCY }, async () => { while (queue.length) await run(queue.shift()); }));
await browser.close();

// Summary: each rule once, with the pages and elements it was found on.
const byRule = new Map();
for (const r of results) for (const v of r.violations ?? []) {
    const key = `${v.impact} ${v.id}`;
    const row = byRule.get(key) ?? { impact: v.impact, id: v.id, help: v.help, states: 0, targets: new Set(), pages: new Set() };
    row.states++;
    v.nodes.forEach((n) => row.targets.add(`${r.path} :: ${n.target}${n.summary ? ` (${n.summary})` : ''}`));
    row.pages.add(`${r.variant} ${r.path}`);
    byRule.set(key, row);
}
const errors = results.filter((r) => r.error || (r.status && r.status >= 400));
const blocking = [...byRule.values()].filter((r) => BLOCKING.has(r.impact));
console.log(`\n${states} states swept (${variants.map((v) => v[0]).join(' + ')}; widths ${WIDTHS.join('/')}; themes ${THEMES.join('/')}).`);
for (const row of [...byRule.values()].sort((a, b) => a.impact.localeCompare(b.impact))) {
    console.log(`\n[${row.impact}] ${row.id}: ${row.help} (${row.states} states)`);
    [...row.targets].slice(0, 12).forEach((t) => console.log(`   ${t}`));
}
errors.forEach((e) => console.log(`\nPAGE PROBLEM ${e.variant} ${e.who} ${e.width} ${e.theme} ${e.path}: ${e.error ?? `HTTP ${e.status}`}`));
if (process.env.A11Y_REPORT) writeFileSync(process.env.A11Y_REPORT, JSON.stringify({ states, results }, null, 1));

const failed = blocking.length > 0 || errors.length > 0;
console.log(failed ? `\nFAIL: ${blocking.length} serious/critical rule(s), ${errors.length} page problem(s).` : '\nPASS: no serious or critical violation.');
process.exit(failed ? 1 : 0);
