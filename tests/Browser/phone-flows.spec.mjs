/*
 * The phone's own flows (mockups 11 and 12): writing a quick post, and approving changes, without the
 * top bar and the menu.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

test.beforeEach(async ({ page }) => signIn(page));

test('a quick post: writing, then the rest', async ({ page }) => {
    await page.goto('/admin/content/post/new', { waitUntil: 'networkidle' });
    await expect(page.locator('.q-rail')).toBeHidden();

    await page.locator('#title').fill('Match day 1: what to know');
    await page.locator('.cm-content').tap();
    await page.keyboard.type('Gates open at 16:30.');
    await expect(page.locator('.markdown-toolbar')).toBeVisible();
    await page.locator('.markdown-toolbar button[aria-label^="Bold"]').tap();
    await expect(page.locator('.cm-content')).toBeFocused();

    await page.locator('.editor-bar__step').tap();
    await expect(page.locator('.editor__main')).toBeHidden();
    await expect(page.locator('.editor-bar__step')).toHaveText('Back to the text');
    await page.getByRole('button', { name: 'Save', exact: true }).tap();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    await expect(page.locator('#title')).toHaveValue('Match day 1: what to know');
});

test('approving changes, the verdict in reach of the thumb', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    await page.locator('.inbox a[href*="/changes/"]', { hasText: 'Review changes' }).first().tap();
    await page.waitForURL(/\/changes\/[0-9a-f-]{36}$/);
    const approve = page.getByRole('button', { name: 'Approve', exact: true });
    await expect(approve).toBeInViewport();
    await approve.tap();
    await expect(page.locator('.q-notice--success')).toBeVisible();
});

// A phone's window.innerWidth grows with a page that's too wide, so these compare with the width that was set
test('a long address breaks, and the page stays as wide as the screen', async ({ page }) => {
    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });

        for (const [path, value] of [['/admin/settings', '.settings-doc__value'], ['/admin/setup', '#setup-address + p > code']]) {
            await page.goto(path, { waitUntil: 'networkidle' });
            // A site's own can be any length: the check's is short
            await page.locator(value).first().evaluate((element) => { element.textContent = 'https://a-rather-long-name-of-a-site.203-0-113-148.example.org/'; });
            expect(await page.evaluate(() => document.documentElement.scrollWidth), `${path} at ${width}px`).toBeLessThanOrEqual(width);
        }
    }
});

test('the file control for settings keeps to the screen, however wide the browser draws it', async ({ page }) => {
    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto('/admin/settings', { waitUntil: 'networkidle' });
        await page.locator('#changed > summary').tap();
        const file = page.locator('#settings-file');
        // Its width comes from the browser's own words and the fonts there are: the check's are narrow
        await file.evaluate((element) => { element.style.fontSize = '28px'; });
        expect(await page.evaluate(() => document.documentElement.scrollWidth), `the page at ${width}px`).toBeLessThanOrEqual(width);
        expect(await file.evaluate((element) => element.getBoundingClientRect().right - element.closest('details').getBoundingClientRect().right), `the control in its card at ${width}px`).toBeLessThanOrEqual(0);
    }
});

test('the site\'s pages are folded above the page, and open with the keyboard too', async ({ page }) => {
    await page.goto('/admin/settings/site', { waitUntil: 'networkidle' });
    const pages = page.getByRole('navigation', { name: 'Site', exact: true });
    const look = pages.getByRole('link', { name: 'Look' });
    await expect(look).toBeHidden();

    await pages.getByText('All site pages').focus();
    await page.keyboard.press('Enter');
    await look.click();
    await expect(page).toHaveURL(/\/admin\/themes$/);
    await expect(look).toBeHidden();
});

test('nothing on a touch screen asks for keys', async ({ page }) => {
    await page.goto('/admin/preferences', { waitUntil: 'networkidle' });
    await expect(page.locator('main').getByRole('switch', { name: 'Single-key shortcuts' })).toBeVisible();
    await expect(page.locator('main .prefs__keys')).toBeHidden();
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
    await expect(page.locator('.content-list__keys')).toBeHidden();
});

test('the editor\'s short state is whole on a phone, however narrow', async ({ page }) => {
    await page.goto('/admin/content/post?q=Draw+ceremony', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).tap();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    const editor = page.url();

    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto(editor, { waitUntil: 'networkidle' });
        const short = page.locator('.editor-bar__short');
        await expect(short).toBeVisible();
        await expect(page.locator('.editor-bar__headline')).toBeHidden();
        // The longest of the short forms, in place of the state's own
        await short.evaluate((element) => { element.textContent = 'Published again since you opened it'; });
        const whole = await short.evaluate((element) => element.scrollWidth <= element.clientWidth && element.scrollHeight <= element.clientHeight + 1);
        expect(whole, `the short state at ${width}px`).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth), `the page at ${width}px`).toBeLessThanOrEqual(width);
    }
});

test('More… is in reach on a phone, while writing and after Next, by keyboard', async ({ page }) => {
    await page.goto('/admin/content/post?q=Draw+ceremony', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).tap();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    const more = page.getByRole('button', { name: 'More…' });
    const menu = page.locator('#more-popover');

    for (const step of ['writing', 'the rest']) {
        await expect(more, step).toBeVisible();
        await more.focus();
        await page.keyboard.press('Enter');
        await expect(menu, step).toBeVisible();
        await expect(menu.getByRole('button', { name: 'Duplicate' }), step).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(menu, step).toBeHidden();

        if ('writing' === step) {
            await page.locator('.editor-bar__step').tap();
            await expect(page.locator('.editor__main')).toBeHidden();
        }
    }
});
