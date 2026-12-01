// Keyboard walk of the cart and checkout at phone width (EA-5). Started by tests/a11y/run.sh after the sweep (stocked shop only).
//
// As a guest at 390 px, light and dark: put a product in the cart, then press Tab through the cart and the checkout form and record
// every stop. Fails when a stop has no visible focus indicator, when focus lands on something hidden, or when the order of stops
// jumps backwards up the page. Then sends the checkout form empty and checks the error summary takes focus and that its first line
// moves focus into the field it names. With A11Y_SCREENSHOTS set, the checkout with errors is saved there.
import { chromium } from 'playwright';

const base = process.env.A11Y_STOCKED_URL;
if (!base) { console.log('Keyboard walk skipped: no stocked shop.'); process.exit(0); }
const SHOTS = process.env.A11Y_SCREENSHOTS || '';
const problems = [];

// What the focused element shows: an outline, a ring drawn by box-shadow, or a :focus-within ring on its container (the search field).
const inspect = () => {
    const el = document.activeElement;
    if (!el || el === document.body) return null;
    const visibleRing = (node) => {
        const cs = getComputedStyle(node);
        return (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none');
    };
    let ring = visibleRing(el);
    for (let p = el.parentElement, i = 0; !ring && p && i < 3; p = p.parentElement, i++) ring = p.matches(':focus-within') && getComputedStyle(p).outlineStyle !== 'none' && parseFloat(getComputedStyle(p).outlineWidth) > 0;
    const r = el.getBoundingClientRect();
    const name = (el.getAttribute('aria-label') || el.labels?.[0]?.textContent || el.textContent || el.getAttribute('name') || el.id || '').replace(/\s+/g, ' ').trim().slice(0, 60);
    return { tag: el.tagName.toLowerCase(), name, ring, visible: r.width > 0 && r.height > 0, top: r.top + window.scrollY };
};

async function walk(page, label, max = 80) {
    const stops = [];
    await page.keyboard.press('Tab');
    for (let i = 0; i < max; i++) {
        const s = await page.evaluate(inspect);
        if (!s) break;
        stops.push(s);
        if (!s.ring) problems.push(`${label}: no visible focus on ${s.tag} "${s.name}"`);
        if (!s.visible) problems.push(`${label}: focus on a hidden ${s.tag} "${s.name}"`);
        await page.keyboard.press('Tab');
    }
    // Reading order: a stop more than one screen above the one before it (outside the header and footer) is a jump back.
    for (let i = 1; i < stops.length; i++) if (stops[i].top < stops[i - 1].top - 900) problems.push(`${label}: focus jumps back up from "${stops[i - 1].name}" to "${stops[i].name}"`);
    console.log(`${label}: ${stops.length} stops`);
    stops.forEach((s, i) => console.log(`  ${String(i + 1).padStart(2)} ${s.ring ? 'ring' : 'NONE'} ${s.tag} ${s.name}`));
    return stops;
}

const browser = await chromium.launch();
for (const theme of ['light', 'dark']) {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: theme, reducedMotion: 'reduce' });
    await context.addInitScript((t) => { try { localStorage.setItem('emall-theme', t); } catch (e) { /* ignore */ } }, theme);
    const page = await context.newPage();

    await page.goto(`${base}/products`);
    const href = await page.locator('a[href*="/products/"]').first().getAttribute('href');
    await page.goto(new URL(href, base).href);
    await page.getByRole('button', { name: /add to cart/i }).first().click();
    await page.waitForLoadState('networkidle');

    await page.goto(`${base}/cart`, { waitUntil: 'networkidle' });
    await walk(page, `cart ${theme}`);

    await page.goto(`${base}/checkout`, { waitUntil: 'networkidle' });
    await walk(page, `checkout ${theme}`, 120);

    // Send the delivery step empty: the server returns the form with errors.
    await page.getByRole('button', { name: /show delivery options|update delivery options/i }).first().click();
    await page.waitForLoadState('networkidle');
    const focused = await page.evaluate(() => document.activeElement?.id || document.activeElement?.tagName);
    const summary = await page.locator('#form-errors').count();
    if (!summary) problems.push(`checkout ${theme}: no error summary after sending the form empty`);
    else if (focused !== 'form-errors') problems.push(`checkout ${theme}: the error summary did not take focus (focus is on ${focused})`);
    else {
        // WCAG 2.4.11: the focused summary must not sit under the sticky header.
        const hidden = await page.evaluate(() => {
            const header = document.querySelector('header'); const el = document.activeElement;
            return header && el ? header.getBoundingClientRect().bottom - el.getBoundingClientRect().top : 0;
        });
        if (hidden > 4) problems.push(`checkout ${theme}: the focused error summary is ${Math.round(hidden)}px under the sticky header`);
        const role = await page.locator('#form-errors').getAttribute('role');
        if (role !== 'alert') problems.push(`checkout ${theme}: the error summary is not role=alert`);
        await page.keyboard.press('Tab');
        const first = await page.evaluate(() => document.activeElement?.getAttribute('href'));
        await page.keyboard.press('Enter');
        const landed = await page.evaluate(() => document.activeElement?.id);
        if (!first || `#${landed}` !== first) problems.push(`checkout ${theme}: the first summary line (${first}) did not move focus into its field (focus is on ${landed})`);
        const described = await page.evaluate(() => document.activeElement?.getAttribute('aria-describedby') || '');
        if (!/-error\b/.test(described)) problems.push(`checkout ${theme}: the field ${landed} is not described by its error`);
        console.log(`checkout ${theme} errors: summary focused, first line ${first} -> #${landed}, aria-describedby="${described}"`);
    }
    if (SHOTS) await page.screenshot({ path: `${SHOTS}/keyboard-checkout-errors-390-${theme}.png`, fullPage: true });
    await context.close();
}
await browser.close();

problems.forEach((p) => console.log(`PROBLEM ${p}`));
console.log(problems.length ? `\nFAIL: ${problems.length} keyboard problem(s).` : '\nPASS: keyboard walk of cart and checkout.');
process.exit(problems.length ? 1 : 0);
