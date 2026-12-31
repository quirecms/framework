/*
 * Uses the media library with its script, as an editor does: drops, pastes and chooses files, writes alt text
 * and goes on without saving, deletes, and searches in the editor's file field. What a page's markup can't
 * show and the PHP tests can't see. Run it after upload.mjs and library.mjs: it changes the library.
 *
 *     QUIRE_CHECK_LOGIN=admin:password node library-script.mjs https://quire.localhost
 *
 * QUIRE_CHECK_SERVER works as in check.mjs.
 */
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const [base = 'https://quire.localhost'] = process.argv.slice(2);
const server = process.env.QUIRE_CHECK_SERVER;
const [username, ...password] = (process.env.QUIRE_CHECK_LOGIN ?? '').split(':');
const browser = await chromium.launch({ args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] });
const context = await browser.newContext({ ignoreHTTPSErrors: true });
context.setDefaultTimeout(10_000);
const page = await context.newPage();
const errors = [];
page.on('pageerror', (error) => errors.push(String(error)));
// The browser asks before a page is left only when something would be lost
page.on('dialog', async (dialog) => {
    errors.push(`asked before leaving ${page.url()}`);
    await dialog.accept();
});
let failed = 0;

const check = (said, ok, more = '') => {
    console.log(`${ok ? '✓' : '✗'} ${said}${ok || !more ? '' : `: ${more}`}`);
    failed += ok ? 0 : 1;
};
const step = async (said, run) => {
    try {
        await run();
    } catch (error) {
        check(said, false, error.message.split('\n')[0]);
    }
};
const until = (condition, argument) => page.waitForFunction(condition, argument);
const focused = () => page.evaluate(() => document.activeElement?.id || document.activeElement?.tagName);
const violations = async (said) => {
    // From the top: where the page was scrolled to, the bar that stays in view may cover part of a button
    await page.evaluate(() => scrollTo(0, 0));
    const { violations: found } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    check(`${said}: accessible, and no wider than the screen`, found.length === 0 && wide <= 0, `${found.map(({ id, nodes }) => `${id} ${nodes[0].target}`).join(', ')} ${wide}px`);
};
const card = (name) => page.locator('.media-grid a.media-card', { has: page.locator('.media-card__name', { hasText: new RegExp(`^${name.replaceAll('.', '\\.')}$`) }) });
const library = async (query = '') => {
    await page.goto(`${base}/admin/media${query}`, { waitUntil: 'networkidle' });
};
// Files of the page's own making: each color is another file
const files = (list) => page.evaluateHandle(async (wanted) => {
    const transfer = new DataTransfer();

    for (const { name, color, width = 1600, height = 900, text } of wanted) {
        if (text !== undefined) {
            transfer.items.add(new File([text], name, { type: 'text/plain' }));
            continue;
        }

        const canvas = Object.assign(document.createElement('canvas'), { width, height });
        const drawing = canvas.getContext('2d');
        drawing.fillStyle = color;
        drawing.fillRect(0, 0, width, height);
        transfer.items.add(new File([await new Promise((done) => { canvas.toBlob(done, 'image/png'); })], name, { type: 'image/png' }));
    }

    return transfer;
}, list);
const stamp = Date.now().toString(36);
const color = (n) => `#${((Date.now() + n * 7919) % 0xffffff).toString(16).padStart(6, '0')}`;

await page.goto(base + '/login');
await page.fill('#username', username);
await page.fill('#password', password.join(':'));
await Promise.all([page.waitForNavigation(), page.click('form:has(#password) button[type=submit]')]);

const [first, second, third] = ['first', 'second', 'third'].map((name) => `${name}-${stamp}.png`);

await step('Dropped files are uploaded', async () => {
    await library();
    check('The upload button is only for pages without the script', !(await page.locator('.media-upload button[type=submit]').isVisible()));
    const transfer = await files([{ name: first, color: color(1) }, { name: 'notes.txt', text: 'Not an image' }, { name: second, color: color(2) }]);
    await page.dispatchEvent('main', 'dragover', { dataTransfer: transfer });
    check('A file over the page is shown to be taken', await page.locator('.media-upload--over').count() === 1);
    await page.dispatchEvent('main', 'drop', { dataTransfer: transfer });
    await page.getByRole('link', { name: 'Show the new files' }).waitFor();
    const reason = await page.locator('.media-progress__refused').boundingBox();
    check('A refused file keeps the page at the list, with the reason in view', !page.url().includes('file=') && reason !== null && reason.y >= 0 && reason.y + reason.height <= 720, page.url());
    const lines = await page.locator('.media-progress li').allInnerTexts();
    check('Each file\'s end is said, also the refused one\'s', lines.length === 3 && lines[1].includes('Only images') && lines[2].includes('in the library'), lines.join(' | '));
    check('A live region says how it ended', (await page.locator('.media-upload [role=status]').textContent()).includes('2 of 3'));
    await page.getByRole('link', { name: 'Show the new files' }).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    check('The new file is chosen and focused', await focused() === 'media-file', await focused());
    const picture = await card(second).locator('img').evaluate(async (image) => { await image.decode(); return Math.max(image.naturalWidth, image.naturalHeight); });
    check('The grid shows a small version', picture === 512, `${picture}px`);
    await violations('The list of uploads');
    await page.setViewportSize({ width: 320, height: 800 });
    await violations('The list of uploads at 320px');
    await page.setViewportSize({ width: 1280, height: 720 });
});

await step('A list long enough to scroll', async () => {
    await library();
    await page.dispatchEvent('main', 'drop', { dataTransfer: await files(Array.from({ length: 14 }, (_, n) => ({ name: `notes-${n}.txt`, text: 'Not an image' }))) });
    await page.getByRole('button', { name: 'Close the list' }).waitFor();
    const region = page.getByRole('region', { name: 'Uploads' });
    check('The list scrolls', await region.evaluate((list) => list.scrollHeight > list.clientHeight));
    await region.focus();
    await page.keyboard.press('End');
    await until(() => document.querySelector('.media-progress__list').scrollTop > 0);
    check('The keyboard scrolls it', true);
    await violations('A long list of uploads');
    await page.setViewportSize({ width: 320, height: 800 });
    await violations('A long list of uploads at 320px');
    await page.setViewportSize({ width: 1280, height: 720 });
    await page.getByRole('button', { name: 'Close the list' }).click();
    check('The help names no number of files', !(await page.locator('#media-files-help').innerText()).includes('at a time'));
});

await step('A name with signs', async () => {
    await library();
    await page.evaluate(() => {
        const region = document.querySelector('.media-upload [role=status]');
        window.heard = [];
        new MutationObserver(() => window.heard.push(region.textContent)).observe(region, { childList: true, characterData: true, subtree: true });
    });
    await page.route('**/admin/media/upload', async (route) => { await new Promise((done) => { setTimeout(done, 500); }); return route.abort(); });
    await page.dispatchEvent('main', 'drop', { dataTransfer: await files([{ name: 'a$&b.png', color: color(5) }]) });
    await until(() => window.heard.some((said) => said.includes('b.png')));
    const heard = await page.evaluate(() => window.heard.join(' | '));
    check('A file\'s name is said as it is', heard.includes('a$&b.png'), heard);
    await until(() => document.querySelector('.media-progress li')?.innerText.length > 12 && !document.querySelector('.media-progress progress:not([hidden])'));
    await page.unroute('**/admin/media/upload');
});

await step('A pasted image is uploaded', async () => {
    await library();
    const paste = async (selector, name, n) => page.evaluate(([at, transfer]) => document.querySelector(at).dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true })), [selector, await files([{ name, color: color(n) }])]);
    await paste('.media-describe textarea', 'not-wanted.png', 3);
    check('Pasting into a field uploads nothing', await page.locator('.media-progress li').count() === 0);
    await paste('main', third, 4);
    await until((name) => document.getElementById('media-file')?.textContent === name, third);
    check('A pasted image is uploaded', true);
});

await step('The mouse on the next file while a text is written', async () => {
    await page.waitForLoadState('networkidle');
    await page.locator('.media-describe textarea').first().fill('Written, then on to the next');
    await card(second).hover();
    await page.waitForTimeout(400);
    await card(second).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    check('The described file\'s card isn\'t an older one', !(await card(third).innerText()).includes('no alt text'));
});

const alt = '.media-describe textarea';
const textOf = async (name) => {
    await library(`?q=${name}`);
    return page.locator(alt).first().inputValue();
};

await step('Alt text is saved while typing', async () => {
    await library();
    await card(first).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, first);
    await page.locator(alt).first().pressSequentially('A plain color');
    await until(() => document.querySelector('.media-describe__said').textContent === 'Alt text saved');
    check('The card\'s "no alt text" is gone at once', !(await card(first).innerText()).includes('no alt text'));
    check('The field keeps the focus', (await focused()).startsWith('media-alt-'), await focused());
});

await step('Choosing another file saves first', async () => {
    await page.locator(alt).first().fill('Typed, then another file');
    await card(second).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    check('Focus is on the chosen file\'s name', await focused() === 'media-file', await focused());
    check('Choosing another file saves the text', await textOf(first) === 'Typed, then another file');
});

await step('Searching saves first', async () => {
    await page.locator(alt).first().fill('Typed, then searched');
    // The text is saved first, then the search is sent
    const saves = page.waitForResponse((response) => response.request().method() === 'POST');
    const searches = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.has('q'));
    // By the keyboard's Enter, without leaving the field first
    await page.evaluate(() => document.querySelector('.media-search').requestSubmit());
    await saves;
    await searches;
    check('Searching saves the text', await textOf(first) === 'Typed, then searched');
});

await step('Back saves', async () => {
    await library();
    await card(first).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, first);
    await page.locator(alt).first().fill('Typed, then went back');
    const saves = page.waitForResponse((response) => response.request().method() === 'POST');
    await page.goBack();
    await saves;
    check('Going back saves the text', await textOf(first) === 'Typed, then went back');
});

await step('Another page saves', async () => {
    await page.locator(alt).first().fill('Typed, then left the admin');
    await page.goto(`${base}/`, { waitUntil: 'networkidle' });
    check('Leaving the admin saves the text', await textOf(first) === 'Typed, then left the admin');
});

await step('What can\'t be saved is said', async () => {
    await page.route('**/admin/media/*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
    await page.locator(alt).first().fill('Typed while offline');
    await page.locator('.q-rail__item').first().click();
    await until(() => document.querySelector('.media-describe__said').textContent.includes('Not saved'));
    check('Without a connection, the page and the text stay', page.url().includes('/admin/media') && await page.locator(alt).first().inputValue() === 'Typed while offline');
    await violations('A text that isn\'t saved');
    await page.locator('.q-rail__item').first().click();
    await page.waitForURL((url) => !url.pathname.includes('/media'));
    // Off the link: resting on it, it would be fetched ahead with each page
    await page.mouse.move(640, 5);
    await page.waitForLoadState('networkidle');
    check('Choosing it again leaves', true);
    await page.unroute('**/admin/media/*');
});

await step('Typing on while it\'s saved', async () => {
    let answered = 0;
    await page.route('**/admin/media/*', async (route) => {
        if (route.request().method() !== 'POST') {
            return route.continue();
        }

        if (++answered === 1) {
            return route.abort();
        }

        await new Promise((done) => { setTimeout(done, answered === 2 ? 1000 : 0); });

        return route.continue();
    });
    await textOf(first);
    await page.locator(alt).first().fill('Typed once');
    await until(() => document.querySelector('.media-describe__said').textContent.includes('Not saved'));
    const sent = page.waitForRequest((request) => request.method() === 'POST');
    await page.evaluate(() => { window.before = true; document.querySelector('.media-search').requestSubmit(); });
    await sent;
    await page.locator(alt).first().fill('Typed once, and on');
    await page.waitForResponse((response) => new URL(response.url()).pathname === '/admin/media');
    check('Typing on after a failure doesn\'t keep the page', answered >= 3, `${answered} saves`);
    await page.waitForLoadState('networkidle');
    await page.unroute('**/admin/media/*');
    check('What was typed on is saved', await textOf(first) === 'Typed once, and on');
});

await step('The button after a save while typing', async () => {
    await page.locator(alt).first().fill('Something else');
    await until(() => document.querySelector('.media-describe__said').textContent === 'Alt text saved');
    await page.locator(alt).first().fill('Typed once, and on');
    const saved = page.waitForResponse((response) => response.request().method() === 'POST');
    await page.locator('.media-describe button').click();
    await saved;
    check('Typing the first text again and saving it keeps it', await textOf(first) === 'Typed once, and on');
});

await step('The button when it can\'t be saved', async () => {
    const said = (text) => until((wanted) => document.querySelector('.media-describe__said').textContent.includes(wanted), text);
    await library();
    await card(first).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, first);
    await page.locator('.media-describe button').click();
    await said('Saved.');
    check('With nothing to save, the button says so', true);
    await page.route('**/admin/media/*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
    await page.locator(alt).first().fill('Saved by the button');
    await page.locator('.media-describe button').click();
    await said('Not saved');
    await card(second).click();
    await said('choose it again');
    check('After a failed "Save", another file waits', await page.locator('#media-file').textContent() === first && await page.locator(alt).first().inputValue() === 'Saved by the button');
    await page.unroute('**/admin/media/*');
    const cookies = await page.context().cookies();
    await page.context().clearCookies();
    await page.locator('.media-describe button').click();
    await said('signed out');
    check('Signed out, the button keeps the page and the text', page.url().includes('/admin/media') && await page.locator(alt).first().inputValue() === 'Saved by the button');
    await page.context().addCookies(cookies);
    await card(second).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    check('Signed in again, another file saves it', await textOf(first) === 'Saved by the button');
});

await step('Removing a text that items rely on', async () => {
    // As the server does: refused until the box is ticked, however often it's sent. Leaving the field sends it, and
    // so does the button.
    await page.route('**/admin/media/*', (route) => (route.request().method() === 'POST' && !route.request().postData()?.includes('name="clear"') ? route.fulfill({ status: 409, json: { clear: true, message: '1 item shows this text.' } }) : route.continue()));
    await page.locator(alt).first().fill('');
    await page.locator('.media-describe button').click();
    await page.getByLabel('Remove it anyway').click();
    await until(() => document.querySelector('.media-describe__said').textContent === 'Alt text saved');
    check('Once removed, the focus is on the text\'s field', (await focused()).startsWith('media-alt-') && !(await page.getByLabel('Remove it anyway').isVisible()), await focused());
    await page.unroute('**/admin/media/*');
});

await step('A name is saved when it\'s left', async () => {
    await library(`?q=${third}`);
    await page.fill('#media-name', `renamed-${stamp}`);
    await page.locator(alt).first().focus();
    await until((name) => document.getElementById('media-file').textContent === name, `renamed-${stamp}.png`);
    check('A name is saved when it\'s left, with its ending', await page.inputValue('#media-name') === `renamed-${stamp}.png`);
});

await step('Deleting', async () => {
    await library();
    const names = await page.locator('.media-grid .media-card__name').allTextContents();
    const at = names.indexOf(second);
    await card(second).click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    await page.locator('.media-panel a[href*="ask=delete"]').click();
    await page.locator('#media-ask').waitFor();
    check('The question gets the focus', await focused() === 'media-ask', await focused());
    await page.getByRole('link', { name: 'Keep it' }).click();
    await page.locator('#media-ask').waitFor({ state: 'detached' });
    await page.waitForLoadState('networkidle');
    check('"Keep it" gives it back to the file\'s name', await focused() === 'media-file', await focused());
    await page.locator('.media-panel a[href*="ask=delete"]').click();
    await page.getByRole('button', { name: 'Move to trash' }).click();
    await page.locator('form[data-undo]').waitFor();
    await page.waitForLoadState('networkidle');
    check('After a deletion the next file is chosen, and focused', await page.locator('#media-file').textContent() === names[at + 1] && await focused() === 'media-file', `${await page.locator('#media-file').textContent()}, ${await focused()}`);
    await page.locator('form[data-undo] button').click();
    await until((name) => document.getElementById('media-file')?.textContent === name, second);
    check('Undo brings it back', await focused() === 'media-file', await focused());
});

await step('A missing small version is made', async () => {
    const made = page.waitForResponse((response) => response.url().endsWith('/thumbnail'), { timeout: 5000 }).catch(() => null);
    // A file sent as the form without a script sends it: it has none
    const token = await page.locator('.media-upload input[name=_token]').inputValue();
    await page.evaluate(async ([transfer, _token]) => {
        const body = new FormData();
        body.append('_token', _token);
        body.append('files[]', transfer.files[0]);
        await fetch('/admin/media/upload', { method: 'POST', body });
    }, [await files([{ name: `plain-${stamp}.png`, color: color(5) }]), token]);
    await library();
    const response = await made;
    check('A missing small version is made while a manager looks', response?.status() === 200, String(response?.status()));
});

await step('Searching in the editor\'s file field', async () => {
    // More files than the list shows, so there's something to search for
    const token = await page.locator('.media-upload input[name=_token]').inputValue();
    const more = 26 - await page.locator('.media-grid .media-card').count();

    if (more > 0) {
        await page.evaluate(async ([transfer, _token]) => {
            for (let from = 0; from < transfer.files.length; from += 10) {
                const body = new FormData();
                body.append('_token', _token);
                [...transfer.files].slice(from, from + 10).forEach((file) => body.append('files[]', file));
                await fetch('/admin/media/upload', { method: 'POST', body });
            }
        }, [await files(Array.from({ length: more }, (_, n) => ({ name: `many-${n}-${stamp}.png`, color: color(100 + n), width: 20, height: 20 }))), token]);
    }

    await page.goto(`${base}/admin/content/post/new`, { waitUntil: 'networkidle' });
    await page.locator('.media-field__library').first().evaluate((fold) => { fold.open = true; });
    const field = page.locator('.media-field').first();
    const search = field.locator('input[type=search]');
    check('The name field is a search, and sends nothing', await search.getAttribute('name') === null && await field.getByLabel('Search the library').count() === 1);
    await search.fill(first);
    await until(() => document.querySelector('[data-media-picker-target=found]').textContent === '1 file matches.');
    await field.locator('.media-field__choice', { hasText: first }).click();
    await search.fill('nothing-has-this-name');
    await until(() => document.querySelector('[data-media-picker-target=found]').textContent === 'No files match.');
    check('What\'s chosen stays, whatever is searched for', await field.locator('.media-field__choice input:checked').count() === 1 && (await field.locator('.media-field__choice:has(input:checked)').innerText()).includes(first));
    await violations('The search in the file field');
    await page.setViewportSize({ width: 320, height: 800 });
    await violations('The search in the file field at 320px');
    await page.setViewportSize({ width: 1280, height: 720 });
    await search.press('Enter');
    check('Enter searches, and doesn\'t send the item', new URL(page.url()).pathname.endsWith('/new'));
    await page.fill('#title', `Chosen ${stamp}`);
    await Promise.all([page.waitForURL(/post\/[0-9a-f-]{36}/), page.click('button[name=intent][value=save]')]);
    check('The chosen file is the item\'s', (await page.locator('.media-field__current').first().innerText()).includes(first));
});

check('No script error', errors.length === 0, errors.join(' | '));
await browser.close();
process.exit(failed > 0 ? 1 : 0);
