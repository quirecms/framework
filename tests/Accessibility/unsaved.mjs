/*
 * Checks what the admin says about typed text that isn't saved (packages/admin/assets/unsaved.js) in a real
 * browser: the question before leaving, the line above a form that got its text back, text shown to copy, and
 * text that wasn't kept, each with axe-core against WCAG 2.2 A and AA, in light and dark mode, at 1440px, 390px
 * and 320px, where nothing may be wider than the screen (reflow). Exits with 1 on violations.
 *
 *     QUIRE_CHECK_LOGIN=admin:… node unsaved.mjs https://quire.localhost
 *
 * QUIRE_CHECK_SERVER as for check.mjs. It saves nothing.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const [base = 'https://quire.localhost'] = process.argv.slice(2);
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
        const context = await browser.newContext({ ignoreHTTPSErrors: true, colorScheme, reducedMotion: 'reduce', viewport: { width, height: 900 } });
        const page = await context.newPage();
        const line = (text) => page.locator('.unsaved-line', { hasText: text }).waitFor();
        const visit = async (path) => {
            await page.evaluate((url) => window.Turbo.visit(url), path);
            await page.waitForURL(base + path);
            await page.waitForLoadState('networkidle');
        };
        const [username, ...password] = (process.env.QUIRE_CHECK_LOGIN ?? '').split(':');
        await page.goto(base + '/login');
        await page.fill('#username', username);
        await page.fill('#password', password.join(':'));
        await Promise.all([page.waitForNavigation(), page.click('form:has(#password) button[type=submit]')]);

        // Someone else changes the content types between leaving the form and coming back to it
        await page.goto(base + '/admin/schema', { waitUntil: 'networkidle' });
        await page.evaluate(() => document.addEventListener('turbo:before-render', ({ detail }) => {
            if (window.changedMeanwhile) {
                detail.newBody.querySelector('[data-unsaved-version]')?.setAttribute('value', 'another');
            }
        }));
        await visit('/admin/schema/types/new');
        await page.fill('#type-label', 'Venue');
        await page.fill('#field-0-label', 'A label as long as a title can be, for a field of a type that has many');
        await page.evaluate(() => { document.querySelector('main a[href$="/admin/schema"]').click(); });
        await page.locator('dialog[open] [data-answer=stay]').waitFor();
        await check(page, 'the question before leaving', colorScheme, width);
        await page.keyboard.press('Escape');
        await page.goBack();
        await page.locator('main a[href$="/admin/schema/types/new"]').first().waitFor();
        await page.goForward();
        await line('We kept what you typed.');
        await check(page, 'a form with its text back', colorScheme, width);
        await page.evaluate(() => { window.changedMeanwhile = true; });
        await page.goBack();
        await page.locator('main a[href$="/admin/schema/types/new"]').first().waitFor();
        await page.goForward();
        await line('Copy what you still need:');
        await check(page, 'text to copy', colorScheme, width);

        await visit('/admin/personal-data/new');
        await page.fill('#email', 'someone@example.org');
        await page.goBack();
        await page.locator('#type-label').waitFor();
        await page.goForward();
        await line("What you typed here wasn't kept");
        await check(page, 'text that wasn\'t kept', colorScheme, width);

        await context.close();
    }
}

await browser.close();
process.exit(violations > 0 ? 1 : 0);
