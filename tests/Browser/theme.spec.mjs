/*
 * The default theme's pages as a visitor sees them, compared with the approved screenshots in screenshots/.
 * The site runs at a fixed date (QUIRE_CLOCK_OFFSET, see .github/workflows/ci.yaml), so its dates are
 * compared too: only an error's reference, which has the real time, is masked. The 404 page is Symfony's
 * error preview, which renders the theme's page.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

// The design's screens a visitor reaches on the demo site, by the handoff's numbers (handoff-v7.json says
// what covers each of the others)
const screens = {
    'theme-home': '/',                                  // 01
    'theme-all-posts': '/blog',                         // 02a
    'theme-archive': '/blog?page=2',                    // 02
    'theme-post': '/blog/spring-draw-all-groups',       // 03
    'theme-child-page': '/about/tickets',               // 04
    'theme-page': '/about',                             // 04b, a page with its section
    'theme-404': '/_error/404',                         // 05b
    'theme-error': '/_error/500',                       // 06
    'theme-sign-in': '/login',                          // 08a
};

const mask = (page) => [page.locator('.qd-reference')];

// The theme's fonts are font-display: optional, as they should be for readers: one that misses a page's first
// paint stays the fallback on that page, and document.fonts.ready doesn't change that. Under a busy run that
// happened to one screen in a few hundred, as a screenshot in another typeface. So every test first loads all
// of the theme's fonts on one page, and each screen finds them in the browser's cache when it first paints.
test.beforeEach(async ({ page }) => {
    await page.goto('/', { waitUntil: 'networkidle' });
    await page.evaluate(() => Promise.all([...document.fonts].map((face) => face.load())));
});

// And a screen that still had to download a font fails here, saying so, not as a screenshot that differs
const fontsFromCache = async (page) => {
    const downloaded = await page.evaluate(() => performance.getEntriesByType('resource')
        .filter((entry) => entry.name.endsWith('.woff2') && entry.transferSize > 0)
        .map((entry) => new URL(entry.name).pathname));
    expect(downloaded, 'fonts the screen downloaded instead of finding them in the cache').toEqual([]);
};

for (const [name, path] of Object.entries(screens)) {
    test(name, async ({ page }) => {
        await page.goto(path, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        await fontsFromCache(page);
        await page.mouse.move(0, 0);

        await expect(page).toHaveScreenshot(`${name}.png`, {
            fullPage: true,
            mask: mask(page),
        });
    });
}

// The screens that need a visitor's action or a session: 08a2, 08i, 07a
const shoot = async (page, name) => {
    await page.evaluate(() => document.fonts.ready);
    await fontsFromCache(page);
    await page.mouse.move(0, 0);
    await expect(page).toHaveScreenshot(`${name}.png`, { fullPage: true, mask: mask(page) });
};

test('theme-sign-in-error', async ({ page }, testInfo) => {
    await page.goto('/login');
    // One unknown name per look: sign-in throttling counts failures per name, so runs never add up to "Too many"
    await page.fill('#username', `nobody-${testInfo.project.name}`);
    await page.fill('#password', 'not-the-password');
    await Promise.all([page.waitForURL(/\/login$/), page.click('form:has(#password) button[type=submit]')]);
    await shoot(page, 'theme-sign-in-error');
});

test('theme-signed-in', async ({ page }) => {
    await signIn(page);
    await page.goto('/login', { waitUntil: 'networkidle' });
    await shoot(page, 'theme-signed-in');
});

test('theme-preview', async ({ page }) => {
    await signIn(page);
    await page.goto('/blog/referee-assignments-explained', { waitUntil: 'networkidle' });
    await shoot(page, 'theme-preview');
});

// A rule whose selector the browser can't read is dropped without a word: the pager's numbers once lost all
// their styles that way ("[data-kind="num"]bers"). Every block of the theme's stylesheet must become a rule.
test('every rule of the theme\'s and the banner\'s stylesheets is one the browser reads', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'light', 'The same in every look');
    await page.goto('/', { waitUntil: 'networkidle' });

    const sheets = await page.evaluate(async () => {
        // A layer order statement ("@layer a, b;") is a rule without a block
        const count = (rules) => [...rules].reduce((n, rule) => n + (rule instanceof CSSLayerStatementRule ? 0 : 1) + (rule.cssRules ? count(rule.cssRules) : 0), 0);
        const results = [];
        for (const link of document.querySelectorAll('link[rel=stylesheet]')) {
            if (!link.href.includes('quire-theme-default/') && !link.href.includes('quire-privacy/')) {
                continue;
            }
            // Blocks in the source, without comments and strings (a "{" in content: "…" isn't one)
            const source = (await (await fetch(link.href)).text()).replace(/\/\*[\s\S]*?\*\//g, '').replace(/"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'/g, '""');
            results.push({ href: new URL(link.href).pathname, blocks: (source.match(/\{/g) ?? []).length, rules: count(link.sheet.cssRules) });
        }

        return results;
    });

    expect(sheets.length, 'the theme\'s stylesheet is on the page').toBeGreaterThan(0);
    for (const sheet of sheets) {
        expect(sheet.rules, `${sheet.href}: rules the browser read, against blocks in the file`).toBe(sheet.blocks);
    }
});

// A note floats from the text into the margin column on wide screens, where the column's own (empty) box came
// later in the page and took every click: the note's "Back to the text" link couldn't be followed. The demo
// site has no notes, so one is put in the way the renderer prints it (DocumentStructure).
test('a note in the margin can be followed back to the text', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'light', 'Wide screens only, the same in every look');
    await page.goto('/blog/spring-draw-all-groups', { waitUntil: 'networkidle' });
    await page.evaluate(() => {
        const paragraph = document.querySelector('.qd-prose > p');
        paragraph.insertAdjacentHTML('beforeend', '<sup id="fnref-1"><a href="#fn-1">1</a></sup><span class="quire-footnote" id="fn-1" role="note" tabindex="-1"><b>1</b>A note. <a class="quire-footnote-back" href="#fnref-1"><span aria-hidden="true">↩</span><span class="visually-hidden">Back to the text</span></a></span>');
    });

    const back = page.locator('.quire-footnote-back');
    const box = await back.boundingBox();
    const prose = await page.locator('.qd-prose').boundingBox();
    expect(box.x, 'the note is in the margin, beside the text').toBeGreaterThan(prose.x + prose.width);
    // What a pointer at the link's middle reaches is the link, not a box over it
    expect(await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.closest('.quire-footnote-back') !== null, { x: box.x + box.width / 2, y: box.y + box.height / 2 })).toBe(true);
    await back.click();
    await expect(page).toHaveURL(/#fnref-1$/);
});
