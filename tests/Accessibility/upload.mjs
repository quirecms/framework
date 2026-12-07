/*
 * Creates a post with an image in its "cover" field, the way an editor does: chooses the file in the
 * editor and saves, without any script of the test's own. Then check.mjs can check the editor with a file.
 *
 *     QUIRE_CHECK_LOGIN=admin:password node upload.mjs https://quire.localhost media-site/photo.png
 *
 * QUIRE_CHECK_SERVER works as in check.mjs.
 */
import { chromium } from 'playwright';

const [base = 'https://quire.localhost', file = 'media-site/photo.png'] = process.argv.slice(2);
const server = process.env.QUIRE_CHECK_SERVER;
const [username, ...password] = (process.env.QUIRE_CHECK_LOGIN ?? '').split(':');
const browser = await chromium.launch({ args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] });
const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();

await page.goto(base + '/login');
await page.fill('#username', username);
await page.fill('#password', password.join(':'));
await Promise.all([page.waitForNavigation(), page.click('form:has(#password) button[type=submit]')]);

await page.goto(base + '/admin/content/post/new');
await page.fill('#title', 'With a cover');
await page.setInputFiles('#field-cover', file);
await page.fill('#field-cover-alt', 'A small test picture');
await Promise.all([page.waitForNavigation(), page.click('button[name=intent][value=save]')]);

const saved = new URL(page.url()).pathname;
await browser.close();

if (!/^\/admin\/content\/post\/[0-9a-f-]{36}$/.test(saved)) {
    console.log(`✗ The post wasn't saved: the editor went to ${saved}`);
    process.exit(1);
}

console.log(saved);
