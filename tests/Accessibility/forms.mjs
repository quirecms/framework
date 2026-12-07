/*
 * Checks a page with a form (quire/forms) in a real browser: the form, the form sent empty (its errors),
 * and the confirmation once sent filled in, each with axe-core against WCAG 2.2 A and AA, in light and
 * dark mode, at desktop width and at 320px. Sending it also proves the browser's own headers pass the
 * site's same-origin check. Exits with 1 on violations.
 *
 *     node forms.mjs https://quire.localhost /contact
 *
 * QUIRE_CHECK_SERVER as for check.mjs. The form takes 5 submissions per 15 minutes from one address:
 * this sends 5.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const [base = 'https://quire.localhost', path = '/contact'] = process.argv.slice(2);
const server = process.env.QUIRE_CHECK_SERVER;
const browser = await chromium.launch({ args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] });
let violations = 0;

async function check(page, what, colorScheme, width) {
    // Colors are measured as they end up: e.g. the cookie banner fades in after a page loads
    await page.evaluate(() => Promise.all(document.getAnimations().filter((animation) => animation.effect?.getComputedTiming().endTime !== Infinity).map((animation) => animation.finished)));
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

async function expect(condition, message) {
    if (!condition) {
        console.log(`✗ ${message}`);
        violations++;
    }
}

let first = true;

for (const colorScheme of ['light', 'dark']) {
    for (const width of [1280, 320]) {
        const context = await browser.newContext({ ignoreHTTPSErrors: true, colorScheme, viewport: { width, height: 900 } });
        const page = await context.newPage();
        const response = await page.goto(base + path, { waitUntil: 'networkidle' });
        await expect(response?.ok(), `${path}: HTTP ${response?.status()}`);
        await expect(!(await response.headerValue('set-cookie')), `${path} sets a cookie`);
        await check(page, path, colorScheme, width);

        // A person takes at least a few seconds: sooner is taken for a script
        await page.waitForTimeout(3500);
        const empty = await Promise.all([page.waitForNavigation(), page.click('.quire-form__submit')]).then(([sent]) => sent);
        await expect(empty?.status() === 422, `the form sent empty: HTTP ${empty?.status()}, not 422`);
        await expect(await page.locator('.quire-form__error').count() === 4, 'the form sent empty doesn\'t say what\'s missing for each required field');
        await check(page, `${path}, sent empty`, colorScheme, width);

        if (first) {
            first = false;
            await page.fill('#form-contact-name', 'Ada Lovelace');
            await page.fill('#form-contact-email', 'ada@example.com');
            await page.fill('#form-contact-message', 'Can we talk?');
            await page.check('#form-contact-consent');
            await page.waitForTimeout(3500);
            await Promise.all([page.waitForNavigation(), page.click('.quire-form__submit')]);
            await expect(new URL(page.url()).searchParams.get('sent') === 'contact', `sending it filled in ended on ${page.url()}`);
            await expect(await page.locator('#form-contact[role="status"]').count() === 1, 'the confirmation isn\'t shown');
            await check(page, `${path}, sent`, colorScheme, width);
        }

        await context.close();
    }
}

await browser.close();
process.exit(violations > 0 ? 1 : 0);
