/*
 * Uploads two images to the media library, as an editor does, without a script of the test's own, and prints
 * the library's pages about them: the grid, a deletion being asked about, choosing a replacement and what it
 * would do. Then check.mjs can check those. Run it after upload.mjs, so the library has a used image too.
 *
 *     QUIRE_CHECK_LOGIN=admin:password node library.mjs https://quire.localhost
 *
 * QUIRE_CHECK_SERVER works as in check.mjs.
 */
import { chromium } from 'playwright';

const [base = 'https://quire.localhost'] = process.argv.slice(2);
const server = process.env.QUIRE_CHECK_SERVER;
const [username, ...password] = (process.env.QUIRE_CHECK_LOGIN ?? '').split(':');
const browser = await chromium.launch({ args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] });
const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();

await page.goto(base + '/login');
await page.fill('#username', username);
await page.fill('#password', password.join(':'));
await Promise.all([page.waitForNavigation(), page.click('form:has(#password) button[type=submit]')]);

const drawn = (color, width, height) => page.evaluate(([fill, w, h]) => {
    const canvas = Object.assign(document.createElement('canvas'), { width: w, height: h });
    const context = canvas.getContext('2d');
    context.fillStyle = fill;
    context.fillRect(0, 0, w, h);

    return canvas.toDataURL('image/png').split(',')[1];
}, [color, width, height]);

const wide = await drawn('#2f6f8f', 900, 300);
const tall = await drawn('#8f4f2f', 300, 900);
await page.goto(base + '/admin/media');
// The page's script uploads what's chosen, then opens the last of it
await Promise.all([page.waitForURL(/file=/), page.setInputFiles('#media-files', [
    { name: 'a-wide-picture-with-a-long-name-that-has-to-wrap-somewhere.png', mimeType: 'image/png', buffer: Buffer.from(wide, 'base64') },
    { name: 'tall.png', mimeType: 'image/png', buffer: Buffer.from(tall, 'base64') },
])]);
const said = await page.locator('.media-progress li').allInnerTexts();
await page.goto(base + '/admin/media');

const path = async (locator) => new URL(await locator.getAttribute('href'), base);
const cards = page.locator('.media-grid a.media-card');

if ((await cards.count()) < 3) {
    console.log(`✗ The library has ${await cards.count()} files, not the saved post's and the two uploaded: ${said}`);
    await browser.close();
    process.exit(1);
}

const used = page.locator('.media-grid a.media-card', { hasText: 'In use' }).first();
const unused = page.locator('.media-grid a.media-card', { hasNotText: 'In use' }).first();
const shown = await path(used);
const asked = await path(unused);
asked.searchParams.set('ask', 'delete');
await page.goto(shown.href);
const choose = await path(page.locator('.media-panel a[href$="/replace"]'));
await page.goto(choose.href);
const effect = await path(page.locator('.media-grid a.media-card').first());
await browser.close();

console.log([new URL('/admin/media', base), shown, asked, new URL('/admin/media?q=nothing-has-this-name', base), choose, effect].map((url) => url.pathname + url.search).join('\n'));
