/*
 * Checks a field typed into (the admin's combobox) in a real browser: its list open, with no match, and with
 * a result chosen, each with axe-core against WCAG 2.2 A and AA, in light and dark mode, at 1440px, 390px and
 * 320px, where nothing may be wider than the screen (reflow). Exits with 1 on violations.
 *
 *     QUIRE_CHECK_LOGIN=admin:… node combobox.mjs https://quire.localhost /admin/content/publication/<id> least
 *
 * QUIRE_CHECK_SERVER as for check.mjs. The page's first combobox is the one typed into.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const [base = 'https://quire.localhost', path, term] = process.argv.slice(2);
const server = process.env.QUIRE_CHECK_SERVER;
const browser = await chromium.launch({ args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] });
let violations = 0;

async function check(page, what, colorScheme, width) {
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

    for (const violation of results.violations) {
        console.log(`✗ ${what} (${colorScheme}, ${width}px): ${violation.id}: ${violation.help}`);
        for (const node of violation.nodes) {
            console.log(`    ${node.target.join(' ')}`);
        }
        violations++;
    }

    if (overflow > 0) {
        console.log(`✗ ${what} (${colorScheme}, ${width}px): reflow: the page is ${overflow}px wider than the screen`);
        violations++;
    } else if (results.violations.length === 0) {
        console.log(`✓ ${what} (${colorScheme}, ${width}px): ${results.passes.length} rules passed`);
    }
}

for (const colorScheme of ['light', 'dark']) {
    for (const width of [1440, 390, 320]) {
        const context = await browser.newContext({ ignoreHTTPSErrors: true, colorScheme, viewport: { width, height: 900 } });
        const page = await context.newPage();
        const [username, ...password] = (process.env.QUIRE_CHECK_LOGIN ?? '').split(':');
        await page.goto(base + '/login');
        await page.fill('#username', username);
        await page.fill('#password', password.join(':'));
        await Promise.all([page.waitForNavigation(), page.click('form:has(#password) button[type=submit]')]);
        await page.goto(base + path, { waitUntil: 'networkidle' });

        const input = page.locator('[role="combobox"]').first();
        // On a phone, the editor's details are a step of their own, after the text
        const next = page.locator('.editor-bar__step');
        if (!(await input.isVisible()) && await next.isVisible()) {
            await next.click();
        }
        await input.scrollIntoViewIfNeeded();
        await input.fill(term);
        await page.locator('.combobox__option').first().waitFor();
        await check(page, `${path}, its list open`, colorScheme, width);

        await input.fill('zzzz-nothing');
        await page.locator('.combobox__none').waitFor();
        await check(page, `${path}, no match`, colorScheme, width);

        await input.fill(term);
        await page.locator('.combobox__option').first().waitFor();
        await input.press('Enter');
        await page.locator('.combobox__chip').first().waitFor();
        await check(page, `${path}, a result chosen`, colorScheme, width);

        await context.close();
    }
}

await browser.close();
process.exit(violations > 0 ? 1 : 0);
