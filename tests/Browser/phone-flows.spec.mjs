/*
 * The phone's own flows (mockups 11 and 12): writing a quick post, and approving changes, without the
 * top bar and the menu.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

test.beforeEach(async ({ page }) => signIn(page));

test('Focus, chosen on a wider screen, leaves a phone its second step', async ({ page }) => {
    await page.goto('/admin');
    await page.evaluate(() => localStorage.setItem('quire-admin-focus', '1'));
    await page.goto('/admin/content/post/new', { waitUntil: 'networkidle' });
    await expect(page.locator('.editor-page')).toHaveClass(/is-focused/);
    await page.locator('.editor-bar__step').tap();
    await expect(page.locator('.editor-aside')).toBeVisible();
    await expect(page.locator('.editor-bar__focus')).toBeHidden();

    await page.goto('/admin/content/post?q=Draw+ceremony', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).tap();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    await page.getByRole('button', { name: 'More…' }).tap();
    await expect(page.locator('#more-popover').getByRole('button', { name: 'Duplicate' })).toBeVisible();
    await expect(page.locator('#more-popover').getByRole('button', { name: 'Focus' })).toBeHidden();
});

test('a review\'s buttons are all on the screen, and the page scrolls clear of them', async ({ page }) => {
    // From the item: Home lists a review only until another test approves it
    await page.goto('/admin/content/post?q=Spring+draw', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Spring draw' }).tap();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    await page.locator('.editor-bar__step').tap();
    await page.locator('.editor-aside a[href*="/changes/"]').first().tap();
    await page.waitForURL(/\/changes\/[0-9a-f-]{36}$/);

    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });
        // Who may ask, approve and publish has three: the check doesn't depend on who signed in
        const { outside, covered } = await page.evaluate(() => {
            const bar = document.querySelector('.review-bar__actions');

            while (bar.querySelectorAll(':scope > .q-btn').length < 3) {
                bar.append(Object.assign(document.createElement('button'), { type: 'button', className: 'q-btn', textContent: 'Publish the changes' }));
            }

            scrollTo(0, document.documentElement.scrollHeight);
            const last = [...document.querySelectorAll('.review__aside > *')].at(-1).getBoundingClientRect();

            return {
                outside: [...bar.querySelectorAll(':scope > .q-btn')].filter((button) => { const { left, right } = button.getBoundingClientRect(); return left < 0 || right > document.documentElement.clientWidth; }).length,
                covered: last.bottom - bar.getBoundingClientRect().top,
            };
        });
        expect(outside, `buttons off the screen at ${width}px`).toBe(0);
        expect(covered, `the last panel under the buttons at ${width}px`).toBeLessThanOrEqual(0);
    }
});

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

test('a list fits a phone: two lines a row, still a table', async ({ page }) => {
    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });

        for (const type of ['post', 'page', 'publication']) {
            await page.goto(`/admin/content/${type}`, { waitUntil: 'networkidle' });
            const frame = page.locator('.content-list__frame');
            expect(await frame.evaluate((element) => element.scrollWidth <= element.clientWidth), `${type} at ${width} px`).toBe(true);
            await expect(page.getByRole('table')).toBeVisible();
            await expect(page.getByRole('rowheader').last()).toBeVisible();
        }
    }
});

test('a chosen filter is readable on a phone', async ({ page }) => {
    for (const width of [390, 320]) {
        await page.setViewportSize({ width, height: 844 });
        await page.goto('/admin/content/post?f[status][]=draft&f[checks][]=any', { waitUntil: 'networkidle' });

        for (const [name, value] of [['Where it is', 'Draft'], ['To check', 'Any problem']]) {
            const button = page.locator('.facet summary', { hasText: name });
            await expect(button).toHaveText(`${name}: ${value}`);
            const chosen = button.locator('.facet__chosen');
            await expect(chosen).toBeVisible();
            expect(await chosen.evaluate((element) => element.scrollWidth <= element.clientWidth), `${value} at ${width} px`).toBe(true);
            expect(await button.evaluate((element) => element.scrollWidth <= element.clientWidth), `${name}'s button at ${width} px`).toBe(true);
        }
    }
});

test('a role\'s abilities keep the name of their row on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 844 });
    await page.goto('/admin/roles/editor', { waitUntil: 'networkidle' });
    const grid = page.locator('.q-scroll:has(> .ability-grid)');
    const name = grid.locator('tbody th').first();
    const before = (await name.boundingBox()).x;
    expect(await grid.evaluate((element) => { element.scrollLeft = 120; return element.scrollLeft; })).toBeGreaterThan(0);
    expect((await name.boundingBox()).x).toBeCloseTo(before, 0);
});

// The languages' own names for the menu's sections, as many as with the media library, which this site may not have
const SECTIONS = {
    en: ['Home', 'Content', 'Media', 'People', 'Activity', 'Site'],
    de: ['Start', 'Inhalte', 'Medien', 'Personen', 'Aktivität', 'Website'],
    mk: ['Почетна', 'Содржина', 'Медиуми', 'Луѓе', 'Активности', 'Сајт'],
};

for (const [language, names] of Object.entries(SECTIONS)) {
    test(`the names in the bar at the bottom don't touch on phones: ${language}`, async ({ page }) => {
        await page.goto('/admin', { waitUntil: 'networkidle' });
        await page.locator('.q-rail__nav').evaluate((list, names) => {
            while (list.children.length < names.length) {
                list.children[1].after(list.children[1].cloneNode(true));
            }
            [...list.children].forEach((item, i) => {
                if (names[i]) { item.querySelector('.q-rail__name').textContent = names[i]; } else { item.remove(); }
            });
        }, names);

        for (const [width, text] of [430, 412, 390, 360, 320].flatMap((width) => ['', 'lg', 'xl'].map((text) => [width, text]))) {
            await page.setViewportSize({ width, height: 844 });
            // Each section as the current one: its name stands on a tint, and shows when others don't
            const bars = await page.locator('.q-rail').evaluate((rail, text) => {
                document.documentElement.dataset.text = text;
                const items = [...rail.querySelectorAll('.q-rail__nav .q-rail__item')];
                return items.map((current) => {
                    items.forEach((item) => { if (item === current) { item.setAttribute('aria-current', 'page'); } else { item.removeAttribute('aria-current'); } });
                    return {
                        current: current.querySelector('.q-rail__name').textContent,
                        fits: rail.scrollWidth <= rail.clientWidth,
                        targets: [...rail.querySelectorAll('.q-rail__item')].map((item) => item.getBoundingClientRect()).map((box) => Math.min(box.width, box.height)),
                        names: items.map((item) => {
                            const name = item.querySelector('.q-rail__name');
                            const range = document.createRange();
                            range.selectNodeContents(name);
                            const [box, around] = [range.getBoundingClientRect(), item.getBoundingClientRect()];
                            return { text: name.textContent, left: box.left, right: box.right, inside: box.left >= around.left - 0.5 && box.right <= around.right + 0.5, seen: name.getBoundingClientRect().width > 1 };
                        }).filter((name) => name.seen),
                    };
                });
            }, text);
            for (const bar of bars) {
                const at = `${bar.current} at ${width}px ${text}`;
                // The narrowest, and larger text, have room for the current section's name only; the others keep theirs for screen readers
                expect(bar.names.map((name) => name.text), at).toEqual(width < 360 || text ? [bar.current] : names);
                for (let i = 1; i < bar.names.length; i++) {
                    expect(bar.names[i].left - bar.names[i - 1].right, `${bar.names[i - 1].text} and ${bar.names[i].text}, ${at}`).toBeGreaterThanOrEqual(3);
                }
                expect(bar.names.every((name) => name.inside), `each name in its item, ${at}`).toBe(true);
                expect(bar.fits, at).toBe(true);
                expect(Math.min(...bar.targets), at).toBeGreaterThanOrEqual(24);
            }
            await expect(page.locator('.q-rail').getByRole('link', { name: names[1], exact: true })).toBeVisible();
        }
    });
}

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
