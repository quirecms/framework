/*
 * The admin's main flows in a browser, with its scripts (Stimulus controllers): what the PHP tests
 * can't see. They change the demo site (see playwright.config.mjs), each a different part of it.
 */
import { test, expect } from '@playwright/test';
import { oneAtATime, signIn } from './sign-in.mjs';

// One after the other: some share the site's state, e.g. the list's count.
test.describe.configure({ mode: 'default' });

test.beforeEach(async ({ page }) => signIn(page));

test('the intent bar finds and does, as a plan first', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    await page.keyboard.press('Control+k');
    const bar = page.locator('#intent-dialog-q');
    await expect(bar).toBeFocused();

    await bar.fill('suspend farah');
    await expect(page.locator('.intent-part')).toHaveText(['Suspend', 'Farah Novak']);
    await expect(page.locator('.intent-steps')).toContainText('can’t sign in any more');
    await bar.press('Enter');
    await page.waitForURL(/\/admin\/users\/[0-9a-f-]{36}$/);
    await expect(page.locator('.q-notice--success')).toContainText('Done');

    // And back, by its own words.
    await page.keyboard.press('Control+k');
    await bar.fill('let farah in again');
    await expect(page.locator('.intent-part').first()).toHaveText('Let in again');
    await bar.press('Enter');
    await expect(page.locator('.q-notice--success')).toContainText('can sign in again');

    // Finding: the arrow keys and Enter open what's found.
    await page.keyboard.press('Control+k');
    await bar.fill('referee list');
    await expect(page.locator('#found-content + ul')).toContainText('Referee list');
    await bar.press('ArrowDown');
    await page.keyboard.press('Enter');
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
});

test('a setting from the bar, and Ctrl Z takes it back', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    await page.keyboard.press('Control+k');
    const bar = page.locator('#intent-dialog-q');

    // A name that fits several settings: the one picked fills in the words, to go on with its value
    await bar.fill('set keep');
    await page.locator('.intent-option', { hasText: 'Keep the audit log' }).click();
    await expect(bar).toHaveValue('set Keep the audit log to ');
    await expect(bar).toBeFocused();

    await bar.fill('set items per page to 12');
    await expect(page.locator('.intent-steps')).toContainText('Items per page: 10 → 12.');
    await bar.press('Enter');
    await page.waitForURL(/\/admin\/settings/);
    await expect(page.locator('form[data-undo]')).toContainText('Done: Items per page: 10 → 12.');
    await expect(page.locator('#value-quire-content-per_page')).toBeFocused();

    // Outside a field, Ctrl Z is the undo
    await page.keyboard.press('Control+z');
    await expect(page.locator('form[data-undo]')).toContainText('Undone: Items per page: 12 → 10.');
    await expect(page.locator('#value-quire-content-per_page')).toBeFocused();
});

test('a long title wraps and grows, and stays one line', async ({ page }) => {
    await page.goto('/admin/content/post/new', { waitUntil: 'networkidle' });
    const title = page.getByLabel('Title', { exact: true });
    const shown = () => title.evaluate((field) => field.scrollWidth <= field.clientWidth && field.scrollHeight <= field.clientHeight + 1);
    await title.focus();
    await page.keyboard.type('Short');
    const height = (await title.boundingBox()).height;

    await page.keyboard.press('Enter');
    await expect(title).toHaveValue('Short');
    await expect(title).toBeFocused();

    await page.keyboard.type(': which check runs first, when health and deploy endpoints are behind one shared secret, or behind nothing at all');
    expect((await title.boundingBox()).height).toBeGreaterThan(height);
    expect(await shown()).toBe(true);

    // Pasted line breaks are spaces, and the caret stays after what was pasted.
    await title.evaluate((field) => field.setSelectionRange(5, 5));
    await page.keyboard.insertText(' one\ntwo');
    await expect(title).toHaveValue(/^Short one two: which check/);
    expect(await title.evaluate((field) => field.selectionStart)).toBe('Short one two'.length);

    await page.setViewportSize({ width: 390, height: 844 });
    await expect.poll(shown).toBe(true);
});

test('the live version\'s label covers neither the count nor the link', async ({ page }) => {
    await page.goto('/admin/content/post?q=Draw+ceremony', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).click();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);

    for (const width of [1280, 800]) {
        await page.setViewportSize({ width, height: 900 });
        const [count, label, link] = await Promise.all(['count', 'live', 'link'].map((part) => page.locator(`.editor-versions__${part}`).boundingBox()));
        const apart = (a, b) => a.x + a.width <= b.x || b.x + b.width <= a.x || a.y + a.height <= b.y || b.y + b.height <= a.y;
        expect(apart(label, count)).toBe(true);
        expect(apart(label, link)).toBe(true);
    }
});

test('changes to a published item save as they are written, and take notes in the margin', async ({ page }) => {
    await page.goto('/admin/content/post?q=Draw+ceremony', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).click();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    await expect(page.locator('.editor-versions__dot').first()).toBeVisible();

    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    // The bar says when it was saved before this too: what tells is the save itself, and the state it leads to
    const saved = page.waitForResponse((response) => (response.request().postData() ?? '').includes('autosave'), { timeout: 10_000 });
    await page.keyboard.type(' Streamed live.');
    expect((await saved).status()).toBe(200);
    await expect(page.locator('.editor-bar__headline')).toContainText('your changes aren\'t published yet');
    await expect(page.locator('[data-content-editor-target="status"]')).toHaveText(/^saved /);

    // Now they're changes of their own: comment on a word of them.
    await page.reload({ waitUntil: 'networkidle' });
    await expect(page.locator('.editor-bar__headline')).toContainText('your changes aren\'t published yet');
    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    await page.keyboard.press('Control+Shift+ArrowLeft');
    await page.keyboard.press('Control+Shift+ArrowLeft');
    await expect(page.locator('.editor-comment')).toBeVisible();
    await page.locator('#new-comment').fill('Which channel?');
    await page.locator('.editor-comment button').click();
    await expect(page.locator('.editor-note--comment')).toContainText('Which channel?');
});

test('a reviewer approves changes', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    await page.locator('.inbox a[href*="/changes/"]', { hasText: 'Review changes' }).first().click();
    await page.waitForURL(/\/changes\/[0-9a-f-]{36}$/);
    await expect(page.locator('.review-diff')).toBeVisible();
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();
});

test('a list selects all on the page, all that match, and loads more as it is scrolled', async ({ page }) => {
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
    const rows = page.locator('[data-content-list-target="row"]');
    const first = await rows.count();
    const summary = page.locator('[data-content-list-target="summary"]');

    await page.locator('[data-content-list-target="all"]').check();
    await expect(summary).toHaveText(`${first} selected on this page.`);
    await page.locator('[data-content-list-target="matching"]').click();
    await expect(summary).toContainText('that match are selected');
    await page.locator('[data-content-list-target="all"]').uncheck();
    await expect(summary).toHaveText('Select items to act on them.');

    await page.locator('[data-controller="infinite-scroll"]').scrollIntoViewIfNeeded();
    await expect.poll(() => rows.count()).toBeGreaterThan(first);
    await expect(page.locator('#content-added')).toHaveText(/more rows: \d+ of \d+ shown\./);
});

test('a list that can\'t load more says so, and loads it when asked again', async ({ page }) => {
    let refused = 0;
    await page.route(/[?&]page=2/, (route) => (refused++ === 0 ? route.abort() : route.continue()));
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
    const rows = page.locator('[data-content-list-target="row"]');
    const first = await rows.count();
    const more = page.locator('[data-controller="infinite-scroll"]');

    await more.scrollIntoViewIfNeeded();
    await expect(more).toHaveText('Couldn’t load more. Try again.');
    await expect(page.locator('#content-added')).toHaveText('Couldn’t load more. Try again.');
    await more.focus();
    await page.keyboard.press('Enter');
    await expect.poll(() => rows.count()).toBeGreaterThan(first);
    await expect(rows.nth(first).locator('.content-list__title')).toBeFocused();
});

test('a draft is published from the list in one step, and taken back in one', async ({ page }) => {
    await page.goto('/admin/content/post?f[status][]=draft', { waitUntil: 'networkidle' });
    const publish = page.getByRole('button', { name: /^Publish “/ }).first();
    const title = (await publish.innerText()).match(/“(.+)”/)?.[1] ?? '';
    await publish.click();
    const done = page.locator('form[data-undo]');
    await expect(done).toContainText(`Published “${title}”.`);
    await expect(done.getByRole('link', { name: 'View it' })).toBeVisible();
    await done.getByRole('button', { name: 'Undo' }).click();
    await expect(page.locator('.q-notice--success')).toHaveText(`“${title}” is off the site again.`);
    await expect(page.locator('.content-list__title', { hasText: title }).first()).toBeVisible();
});

test('a list\'s filters are menus, and several chosen are chips', async ({ page }) => {
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
    const filter = page.locator('.facet', { hasText: 'Where it is' }).first();
    await filter.locator('summary').click();
    await filter.getByRole('link', { name: /^Draft/ }).click();
    await expect(filter.locator('summary')).toHaveText('Where it is: Draft');
    await expect(page.locator('.q-chip')).toHaveCount(0);
    // Its menu is open again, on what was chosen: a second value takes one more press.
    await expect(filter).toHaveAttribute('open', '');
    await expect(filter.getByRole('link', { name: /^Draft/ })).toBeFocused();
    await filter.getByRole('link', { name: /^Published/ }).click();
    await expect(page.locator('.q-chip')).toHaveCount(2);
    await page.getByRole('link', { name: 'Clear the filters' }).click();
    await expect(page.locator('.q-chip')).toHaveCount(0);
    await expect(page).toHaveURL(/\/admin\/content\/post$/);
});

test('the keyboard alone: going places and selecting', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    await page.keyboard.press('g');
    await page.keyboard.press('c');
    await page.waitForURL(/\/admin\/content\/post$/);
    await page.waitForLoadState('networkidle');

    await page.keyboard.press('j');
    await page.keyboard.press('x');
    await expect(page.locator('[data-content-list-target="summary"]')).toHaveText('1 selected on this page.');
});

// What was just done is said once, on the next page that's asked for: that has to be the one that's opened
test('resting the mouse on a link asks for nothing', async ({ page }) => {
    const ahead = [];
    page.on('request', (request) => { if ('x-sec-purpose' in request.headers()) { ahead.push(request.url()); } });
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });

    for (const link of [page.locator('.q-rail__nav a', { hasText: 'People' }), page.locator('.content-list__frame tbody a').first()]) {
        await link.hover();
        // Turbo waits 100 ms before it asks
        await page.waitForTimeout(400);
    }

    expect(ahead).toEqual([]);
});

test('preferences change as they are chosen, and stay', async ({ page }) => {
    await page.goto('/admin', { waitUntil: 'networkidle' });
    const dialog = page.locator('#preferences');
    const open = async () => {
        await page.locator('.q-account summary').click();
        await page.getByRole('link', { name: 'Your preferences' }).click();
        await expect(dialog).toBeVisible();
    };
    await open();

    await dialog.getByText('Dark', { exact: true }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.reload({ waitUntil: 'networkidle' });
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    // Back as it was, for the flows after this one.
    await open();
    await dialog.getByText('Like my system').first().click();
    await expect(page.locator('html')).not.toHaveAttribute('data-theme', /./);
});

test('the admin\'s language waits until it is asked for', async ({ page }) => {
    await page.goto('/admin/preferences', { waitUntil: 'networkidle' });
    const form = page.locator('main .prefs');
    const apply = form.getByRole('button', { name: 'Use this language' });
    await expect(apply).toBeHidden();

    // Each arrow key changes a select: nothing is saved, not with another preference either.
    await form.locator('select[name="language"]').focus();
    await page.keyboard.press('ArrowDown');
    await expect(apply).toBeVisible();
    const saved = page.waitForResponse((response) => response.request().method() === 'POST');
    await form.getByText('Light', { exact: true }).click();
    await saved;
    await page.reload({ waitUntil: 'networkidle' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');

    await form.locator('select[name="language"]').selectOption('de');
    await apply.click();
    await expect(page.locator('html')).toHaveAttribute('lang', 'de');

    // Back as it was, for the flows after this one.
    await form.locator('select[name="language"]').selectOption('');
    await form.getByRole('button', { name: 'Diese Sprache verwenden' }).click();
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
    await form.getByText('Like my system').first().click();
    await expect(page.locator('html')).not.toHaveAttribute('data-theme', /./);
});

test('single keys show the shortcuts, until they are switched off', async ({ page }) => {
    await page.goto('/admin/preferences', { waitUntil: 'networkidle' });
    const shortcuts = page.locator('#shortcuts');
    await expect(page.locator('main .prefs__keys')).toBeVisible();
    await page.keyboard.press('?');
    await expect(shortcuts).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(shortcuts).toBeHidden();

    const keys = page.locator('main').getByRole('switch', { name: 'Single-key shortcuts' });
    await keys.click();
    await expect(page.locator('body')).toHaveAttribute('data-shortcuts-single-value', 'false');
    await page.keyboard.press('?');
    await expect(shortcuts).toBeHidden();

    // Back as it was, for the flows after this one.
    await keys.click();
    await expect(page.locator('body')).toHaveAttribute('data-shortcuts-single-value', 'true');
});

test('after a search or a choice in a menu, the focus is where it was', async ({ page }) => {
    await page.goto('/admin/users', { waitUntil: 'networkidle' });
    const role = page.locator('[data-people-filter="role"] summary');
    await role.focus();
    await page.keyboard.press('Enter');
    await page.locator('[data-people-filter="role"] .content-filter__view').nth(1).focus();
    await page.keyboard.press('Enter');
    await page.waitForURL(/role=/);
    await expect(role).toBeFocused();

    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
    const search = page.locator('main input[type="search"][name="q"]');
    await search.fill('draw');
    await search.press('Enter');
    await page.waitForURL(/q=draw/);
    await expect(search).toBeFocused();
    await page.keyboard.type('s');
    await expect(search).toHaveValue('draws');
});

test('menus and the intent bar close as they are expected to, and stay closed', async ({ page }) => {
    await page.goto('/admin/content/post', { waitUntil: 'networkidle' });

    // A row's menu: a click elsewhere closes it, and so does Esc, giving the focus back to its button.
    const menu = page.locator('.content-list__menu').first();
    await menu.locator('summary').click();
    await expect(menu).toHaveAttribute('open', '');
    await page.locator('h1').click();
    await expect(menu).not.toHaveAttribute('open', '');
    await menu.locator('summary').click();
    await page.keyboard.press('Escape');
    await expect(menu).not.toHaveAttribute('open', '');
    await expect(menu.locator('summary')).toBeFocused();

    // The last row's menu isn't cut off by the table's frame: what's at its last entry is that entry.
    const last = page.locator('.content-list__menu').last();
    await last.locator('summary').click();
    const entry = last.locator('.q-menu__panel li').last();
    await expect(entry).toBeVisible();
    const box = await entry.boundingBox();
    expect(await page.evaluate(([x, y]) => Boolean(document.elementFromPoint(x, y)?.closest('.q-menu__panel')), [box.x + box.width / 2, box.y + box.height / 2])).toBe(true);
    await page.keyboard.press('Escape');

    // The intent bar: Esc and a click beside it close it, and it doesn't open again by itself.
    const dialog = page.locator('.intent-dialog');
    await page.locator('#intent-q').click();
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await page.waitForTimeout(300);
    await expect(dialog).toBeHidden();

    await page.locator('#intent-q').click();
    await expect(dialog).toBeVisible();
    await page.mouse.click(5, 5);
    await expect(dialog).toBeHidden();
    await page.waitForTimeout(300);
    await expect(dialog).toBeHidden();
});

test('a new post: its slug follows the title, changing it keeps what is written, and bold toggles', async ({ page }) => {
    await page.goto('/admin/content/post/new', { waitUntil: 'networkidle' });
    // Before a title, the address ends in "…", from the title, with nothing to change yet
    const address = page.locator('.editor-sheet__address');
    await expect(address).toHaveText(/\/… · from the title$/, { useInnerText: true });
    await page.locator('#title').fill('Spring Draw: All Groups');
    await expect(page.locator('#slug')).toHaveValue('spring-draw-all-groups');
    await expect(address).toHaveText(/\/spring-draw-all-groups · from the title · Change address$/, { useInnerText: true });

    // Bold reads as bold: its marks show only while the cursor is in it, and B again takes it off.
    await page.locator('.cm-content').click();
    await page.keyboard.type('Groups are ');
    await page.keyboard.press('Control+b');
    await page.keyboard.type('drawn');
    const bold = page.getByRole('button', { name: 'Bold' });
    await expect(bold).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.press('End');
    await page.keyboard.type(' today.');
    await expect(page.locator('.cm-content')).toHaveText('Groups are drawn today.');
    await expect(page.locator('#body')).toHaveValue('Groups are **drawn** today.');
    for (let step = 0; step < 10; step++) {
        await page.keyboard.press('ArrowLeft');
    }
    await expect(bold).toHaveAttribute('aria-pressed', 'true');
    await bold.click();
    await expect(page.locator('#body')).toHaveValue('Groups are drawn today.');

    // Preview: what's on screen, unsaved, in one new tab; the editor stays as it was
    const [preview] = await Promise.all([page.context().waitForEvent('page'), page.getByRole('button', { name: 'Preview (opens in a new tab)' }).click()]);
    await preview.waitForLoadState();
    await expect(preview.locator('main h1')).toHaveText('Spring Draw: All Groups');
    await expect(preview.locator('.preview-page__banner')).toHaveText('Preview of your draft · not published');
    await expect(preview.locator('.preview-page .q-prose')).toHaveText('Groups are drawn today.');
    expect(page.context().pages()).toHaveLength(2);
    await preview.close();
    await expect(page).toHaveURL(/\/new$/);

    // "Change address": to the slug, with the title and text still there.
    await page.getByRole('link', { name: 'Change address' }).click();
    await expect(page.locator('#slug')).toBeFocused();
    await expect(page).toHaveURL(/\/new$/);
    await expect(page.locator('#title')).toHaveValue('Spring Draw: All Groups');
    await expect(page.locator('#body')).toHaveValue('Groups are drawn today.');

    // Once written by hand, the slug stays.
    await page.locator('#slug').fill('draw');
    await page.locator('#title').fill('Spring draw, again');
    await page.waitForTimeout(1500);
    await expect(page.locator('#slug')).toHaveValue('draw');
    await expect(address).not.toContainText('from the title', { useInnerText: true });
});

test('an item of one kind shows its own fields, and keeps the other kinds\' values when its kind changes', async ({ page }) => {
    // The demo's technical note: its kind and its own fields, at most 12 to see
    await page.goto('/admin/content/publication', { waitUntil: 'networkidle' });
    await page.getByRole('link', { name: 'Hardening the Docker gate' }).first().click();
    await page.waitForURL(/\/admin\/content\/publication\/[0-9a-f-]{36}$/);
    const side = page.locator('[data-controller~="field-kinds"]');
    await expect(page.locator('#details-heading')).toHaveText('Technical note details');
    const shown = await side.locator('input:not([type="hidden"]), select, textarea').evaluateAll((controls) => controls.filter((control) => control.checkVisibility()).length);
    expect(shown).toBeLessThanOrEqual(12);
    // And short enough to take in at a desktop's width
    await page.setViewportSize({ width: 1440, height: 900 });
    expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(2000);
    await expect(side.locator('details.editor-other-kinds')).toBeHidden();
    await expect(side.locator('details.editor-fold--group')).toContainText('0 of 2 filled');

    // A new one: no kind yet, then a paper
    await page.goto('/admin/content/publication/new', { waitUntil: 'networkidle' });
    await expect(page.locator('#details-heading')).toHaveText('Details');
    await page.locator('#title').fill('Kinds of publications');
    await page.locator('#field-kind').selectOption('Paper');
    await expect(page.locator('#details-heading')).toHaveText('Paper details');
    await expect(side.locator('[data-field-kinds-target="status"]')).toHaveText('Showing the fields of Paper. Values of other kinds are kept.');
    await expect(page.locator('#field-doi')).toBeVisible();
    await expect(page.locator('#field-doi')).toHaveAttribute('required', '');
    // Its empty optional fields wait behind "Add details"; one added is in view and focused
    await expect(side.locator('.editor-add-details')).toContainText('Add details · 3 empty');
    await expect(page.locator('#field-venue')).toBeHidden();
    await page.getByRole('button', { name: 'Add Venue' }).click();
    await expect(page.locator('#field-venue')).toBeFocused();
    await page.locator('#field-venue').fill('Infrastructure Notes');
    await page.locator('#field-doi').fill('10.5555/kinds');

    // A technical note: the paper's fields go into the fold, kept, and aren't required
    await page.locator('#field-kind').selectOption('Technical note');
    await expect(page.locator('#details-heading')).toHaveText('Technical note details');
    await expect(page.locator('#field-doi')).toBeHidden();
    await expect(page.locator('#field-doi')).not.toHaveAttribute('required', '');
    await expect(side.locator('details.editor-other-kinds > summary')).toHaveText('Fields of other kinds with values: Paper (2)');

    // And back: the paper's values are still there
    await page.locator('#field-kind').selectOption('Paper');
    await expect(page.locator('#field-doi')).toHaveValue('10.5555/kinds');
    await expect(page.locator('#field-venue')).toHaveValue('Infrastructure Notes');

    // Saved as a technical note with the paper's required DOI empty: a note doesn't need it
    await page.locator('#field-doi').fill('');
    await page.locator('#field-kind').selectOption('Technical note');
    await page.getByRole('button', { name: 'Add Reading time (minutes)' }).click();
    await page.locator('#field-reading_time').fill('5');
    await page.locator('button[name="intent"][value="save"]').click();
    await page.waitForURL(/\/admin\/content\/publication\/[0-9a-f-]{36}$/);
    await expect(page.locator('.q-notice--success')).toBeVisible();

    // After the reload, the field added with a value stays in view; the paper's venue is kept in the fold
    await expect(page.locator('#field-reading_time')).toBeVisible();
    await expect(page.locator('#field-reading_time')).toHaveValue('5');
    await expect(side.locator('details.editor-other-kinds > summary')).toHaveText('Fields of other kinds with values: Paper (1)');
});

test('a relation is typed into with the keyboard, takes at most its limit, and is saved as chosen', async ({ page }) => {
    await page.goto('/admin/content/publication', { waitUntil: 'networkidle' });
    await page.getByRole('link', { name: 'One host, many sites' }).first().click();
    await page.waitForURL(/\/admin\/content\/publication\/[0-9a-f-]{36}$/);
    const input = page.getByRole('combobox', { name: 'Related publications' });
    const field = page.locator('.combobox', { has: input });
    const status = field.locator('[role="status"]');
    const chips = field.locator('.combobox__chip');
    const list = field.getByRole('listbox');
    await expect(input).toHaveAttribute('placeholder', 'Type to add');

    // Nothing found says so; Escape closes the list
    await input.fill('zzzz');
    await expect(list.getByRole('option')).toHaveText(['No match']);
    await expect(status).toHaveText('No match');
    await input.press('Escape');
    await expect(input).toHaveAttribute('aria-expanded', 'false');
    await expect(list).toBeHidden();

    // The arrows move through the results, Enter takes one
    await input.fill('the');
    await expect(input).toHaveAttribute('aria-expanded', 'true');
    const first = await input.getAttribute('aria-activedescendant');
    await input.press('ArrowDown');
    await input.press('ArrowUp');
    await expect(input).toHaveAttribute('aria-activedescendant', first ?? '');
    await input.fill('hardening');
    await expect(list.getByRole('option').first()).toHaveText(/^Hardening the Docker gate/);
    await input.press('Enter');
    await expect(chips).toHaveCount(1);
    await expect(status).toHaveText(/^Added Hardening the Docker gate/);
    await expect(input).toBeFocused();

    // A second fills the list: then it takes no more until one is removed
    await input.fill('least');
    await expect(list.getByRole('option').first()).toHaveText(/^Least privilege for site agents/);
    await input.press('Enter');
    await expect(chips).toHaveCount(2);
    await expect(input).toHaveAttribute('placeholder', 'At most 2: remove one to add another');
    await input.fill('hard');
    await expect(list).toBeHidden();
    await input.fill('');

    // Backspace in the empty field removes the last one, and says which
    await input.press('Backspace');
    await expect(chips).toHaveCount(1);
    await expect(status).toHaveText(/^Removed Least privilege for site agents/);
    await expect(field.getByRole('button', { name: /^Remove Hardening the Docker gate/ })).toBeVisible();

    // Tab leaves the field, the list never in the way
    await input.fill('least');
    await expect(list).toBeVisible();
    await input.press('Tab');
    await expect(input).not.toBeFocused();
    await expect(list).toBeHidden();

    // Saved as chosen: a published item's changes save as they're written, so its button is in More…
    await page.locator('.editor-more__button').click();
    await page.locator('#more-popover button[name="intent"][value="save"]').click();
    await page.waitForURL(/\/admin\/content\/publication\/[0-9a-f-]{36}$/);
    await expect(page.locator('.q-notice--success')).toBeVisible();
    await expect(chips).toHaveText([/^Hardening the Docker gate/]);
});

test('without a script, a relation is its select', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false, ignoreHTTPSErrors: true, baseURL: test.info().project.use.baseURL, storageState: undefined });
    const page = await context.newPage();
    await signIn(page);
    await page.goto('/admin/content/publication/new');
    const select = page.getByLabel('Related publications');
    await expect(select).toHaveJSProperty('tagName', 'SELECT');
    await expect(select).toHaveAttribute('multiple', '');
    await expect(page.locator('input[role="combobox"]')).toHaveCount(0);
    await context.close();
});

test('a session kept by "keep me signed in" confirms it is you before managing someone else', async ({ page, context }) => {
    // Signed in again, kept on this device; then only that cookie is left, as a taken-along session would be
    await context.clearCookies();
    await page.goto('/login');
    await page.fill('#username', 'ada');
    await page.fill('#password', 'correct-horse-42');
    await page.check('#remember-me');
    await oneAtATime(() => Promise.all([page.waitForURL(/\/(admin)?$/), page.click('form:has(#password) button[type=submit]')]));
    const kept = (await context.cookies()).filter((cookie) => cookie.name === 'REMEMBERME');
    expect(kept).toHaveLength(1);
    await context.clearCookies();
    await context.addCookies(kept);

    await page.goto('/admin/users?q=farah', { waitUntil: 'networkidle' });
    await page.getByRole('link', { name: 'Farah Novak' }).first().click();
    await page.waitForURL(/\/admin\/confirm\?back=/);
    await expect(page.locator('main h1')).toHaveText("Confirm it's you");

    await page.fill('#confirm-password', 'not it');
    await page.getByRole('button', { name: 'Confirm' }).click();
    await expect(page.locator('#confirm-password-error')).toBeVisible();
    await expect(page.locator('#confirm-password')).toHaveAttribute('aria-invalid', 'true');

    await page.fill('#confirm-password', 'correct-horse-42');
    await page.getByRole('button', { name: 'Confirm' }).click();
    await page.waitForURL(/\/admin\/users\/[0-9a-f-]{36}$/);
    await expect(page.locator('#display_name, [name=display_name]').first()).toHaveValue('Farah Novak');
});

test('inviting people happens in a dialog, which keeps what was typed when an address is wrong', async ({ page }) => {
    await page.goto('/admin/users', { waitUntil: 'networkidle' });
    const open = page.getByRole('link', { name: 'Invite people' });
    const dialog = page.locator('dialog.protected-dialog');
    const emails = dialog.getByLabel('Email addresses');

    // It takes the focus, Esc closes it, and the focus goes back
    await open.click();
    await expect(dialog.getByRole('heading', { name: 'Invite people' })).toBeVisible();
    await expect(emails).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(open).toBeFocused();

    // What the role chosen may do is said as it changes
    await open.click();
    await dialog.getByLabel('Role').selectOption({ label: 'Editor' });
    await expect(dialog.locator('#invite-sentence')).toContainText('As Editor, they can');

    // Closed by accident: what was typed is there again
    await emails.fill('noor-by-dialog@example.org, ben@');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await open.click();
    await expect(emails).toHaveValue('noor-by-dialog@example.org, ben@');
    await expect(dialog.getByLabel('Role').locator('option:checked')).toHaveText('Editor');
    await expect(dialog.locator('#invite-sentence')).toContainText('As Editor, they can');

    // A wrong address: still the dialog, the text and the role, with the focus where to correct it
    await dialog.locator('button[type=submit]', { hasText: /^\s*Send/ }).click();
    await expect(dialog.locator('#invite-emails-error')).toHaveText('“ben@” isn\'t an email address.');
    await expect(emails).toHaveValue('noor-by-dialog@example.org, ben@');
    await expect(emails).toBeFocused();
    await expect(dialog.getByLabel('Role').locator('option:checked')).toHaveText('Editor');

    // Put right, they're invited, and the list shows those who haven't joined
    await emails.fill('noor-by-dialog@example.org');
    await dialog.locator('button[type=submit]', { hasText: /^\s*Send/ }).click();
    await page.waitForURL(/\/admin\/users\?status=invited$/);
    await expect(page.locator('.q-notice--success')).toContainText('Invited 1 person by email');
    await expect(page.locator('.people-table tbody')).toContainText('noor-by-dialog@example.org');

    // And sent, it isn't kept
    await open.click();
    await expect(emails).toHaveValue('');
    await page.keyboard.press('Escape');

    // Not left behind for the other tests
    await page.locator('.people-table tbody tr', { hasText: 'noor-by-dialog@example.org' }).locator('th a').click();
    await page.waitForURL(/\/admin\/users\/[0-9a-f-]{36}$/);
    await page.getByRole('link', { name: 'Delete' }).click();
    await page.waitForLoadState('networkidle');
    await page.locator('main button[type=submit]', { hasText: /Delete/ }).click();
    await page.waitForURL(/\/admin\/users(\?.*)?$/);
});

test('confirming it is you while inviting people keeps the addresses and the role', async ({ page, context }) => {
    await context.clearCookies();
    await page.goto('/login');
    await page.fill('#username', 'ada');
    await page.fill('#password', 'correct-horse-42');
    await page.check('#remember-me');
    await oneAtATime(() => Promise.all([page.waitForURL(/\/(admin)?$/), page.click('form:has(#password) button[type=submit]')]));
    const kept = (await context.cookies()).filter((cookie) => cookie.name === 'REMEMBERME');
    expect(kept).toHaveLength(1);

    await page.goto('/admin/users', { waitUntil: 'networkidle' });
    const open = page.getByRole('link', { name: 'Invite people' });
    const dialog = page.locator('dialog.protected-dialog');
    await open.click();
    await dialog.getByLabel('Email addresses').fill('noor-by-confirming@example.org, ben@');
    await dialog.getByLabel('Role').selectOption({ label: 'Editor' });

    // The confirmation ends while the dialog is open: only the cookie that keeps them signed in is left
    await context.clearCookies();
    await context.addCookies(kept);
    await dialog.locator('button[type=submit]', { hasText: /^\s*Send/ }).click();
    await page.waitForURL(/\/admin\/confirm\?back=/);
    await page.fill('#confirm-password', 'correct-horse-42');
    await page.getByRole('button', { name: 'Confirm' }).click();
    await page.waitForURL(/\/admin\/users\/invite$/);

    // Back on the page of its own, as it was typed; sending still says what's wrong
    const form = page.locator('main .invite-form');
    await expect(form.getByLabel('Email addresses')).toHaveValue('noor-by-confirming@example.org, ben@');
    await expect(form.getByLabel('Role').locator('option:checked')).toHaveText('Editor');
    await expect(form.locator('#invite-sentence')).toContainText('As Editor, they can');
    await form.locator('button[type=submit]').click();
    await expect(form.locator('#invite-emails-error')).toHaveText('“ben@” isn\'t an email address.');

    // Kept once: opened anew, the dialog is empty
    page.on('dialog', (question) => question.accept());
    await page.goto('/admin/users', { waitUntil: 'networkidle' });
    await open.click();
    await expect(dialog.getByLabel('Email addresses')).toHaveValue('');
});

test('a setting that keeps less asks first, in a dialog that says what is deleted', async ({ page }) => {
    // It's in a fold, which opens for it
    const address = '/admin/settings#value-quire-audit-retention_days';
    await page.goto(address, { waitUntil: 'networkidle' });
    const value = page.locator('#value-quire-audit-retention_days');
    const small = page.locator('#edit-setting-quire-audit-retention_days');
    const dialog = page.locator('dialog.protected-dialog');
    await expect(value).toHaveText(/^for 365 days/);

    // Esc and Cancel change nothing, and the focus goes back to the value
    for (const close of [() => page.keyboard.press('Escape'), () => dialog.locator('a', { hasText: 'Cancel' }).click()]) {
        await value.click();
        await small.locator('input[type=number]').fill('30');
        await small.locator('input[type=number]').press('Enter');
        await expect(dialog.getByRole('heading', { name: 'Keep less, and delete the rest?' })).toBeVisible();
        await expect(dialog).toContainText('Entries older than 30 days are deleted at the next daily clean-up');
        await expect(dialog.locator('a', { hasText: 'Cancel' })).toBeFocused();
        await expect(small).toBeHidden();
        await close();
        await expect(dialog).toHaveCount(0);
        await expect(value).toBeFocused();
        await expect(value).toHaveText(/^for 365 days/);
    }

    // From the box at the top too: its dialog makes way
    await page.keyboard.press('Control+k');
    await page.locator('.intent-dialog input').first().fill('set keep the audit log to 30');
    await page.locator('.intent-dialog button', { hasText: 'Do it' }).click();
    await expect(dialog).toContainText('for 30 days');
    await expect(page.locator('.intent-dialog')).toBeHidden();
    await dialog.getByRole('button', { name: 'Save and delete' }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();

    // More again: nothing to ask, and back to the value in its open fold
    await page.goto('about:blank');
    await page.goto(address, { waitUntil: 'networkidle' });
    await expect(value).toHaveText(/^for 30 days/);
    await value.click();
    await small.locator('button', { hasText: 'Back to the default (for 365 days)' }).click();
    await expect(page.locator('.q-notice--success')).toHaveText('The setting is back to its default.');
    await expect(value).toHaveText(/^for 365 days/);
    await expect(value).toBeInViewport();
});

test('a setting in a fold is in view when the box at the top leads to it', async ({ page }) => {
    const value = page.locator('#value-theme-quire-theme-default-accent');

    // From another page, and from the page itself
    for (const from of ['/admin/users', '/admin/settings']) {
        await page.goto(from, { waitUntil: 'networkidle' });
        await page.keyboard.press('Control+k');
        await page.locator('#intent-dialog-q').fill('accent color');
        await page.locator('.intent-dialog a', { hasText: 'Accent color' }).click();
        await page.waitForURL(/\/admin\/settings#value-theme-quire-theme-default-accent$/);
        await expect(value).toBeInViewport();
        await expect(page.locator('.intent-dialog')).toBeHidden();
    }
});

// Whoever opens it once a month reads it, so what's on it at first is kept short
test('the site\'s overview is short, and everything on it is at hand', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/admin/settings', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Overview');
    const seen = await page.locator('main').evaluate((main) => ({
        words: main.innerText.split(/\s+/).filter(Boolean).length,
        controls: [...main.querySelectorAll('a, button, input, summary')].filter((element) => element.checkVisibility() && element.getBoundingClientRect().width > 1).length,
    }));
    expect(seen.words).toBeLessThanOrEqual(350);
    expect(seen.controls).toBeLessThanOrEqual(35);

    // General is further down the same page
    await page.getByRole('navigation', { name: 'Site', exact: true }).getByRole('link', { name: 'General' }).click();
    await expect(page).toHaveURL(/\/admin\/settings#general$/);
    await expect(page.locator('#general-heading')).toBeInViewport();

    // A fold opens with the keyboard
    await page.locator('#more > summary').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#value-quire-content-per_page')).toBeVisible();
});

test('a protected permission is given in a dialog, with the password, and taken back', async ({ page }) => {
    await page.goto('/admin/personal-data', { waitUntil: 'networkidle' });
    const give = page.locator('a', { hasText: 'Give it…' });
    const dialog = page.locator('.protected-dialog');

    // Esc and Cancel close it, and the focus goes back to the link
    for (const close of [() => page.keyboard.press('Escape'), () => dialog.locator('a', { hasText: 'Cancel' }).click()]) {
        await give.click();
        await expect(dialog.getByRole('heading', { name: /^Give “/ })).toBeVisible();
        await expect(dialog.locator('#protected-me')).toBeFocused();
        await expect(dialog.locator('input[name=to]:checked')).toHaveCount(0);
        await close();
        await expect(dialog).toHaveCount(0);
        await expect(give).toBeFocused();
    }

    // A mistake keeps it open, with the focus on the first problem
    await give.click();
    await dialog.getByRole('button', { name: 'Give it' }).click();
    await expect(dialog.locator('.q-error').first()).toHaveText('Choose who gets it.');
    await expect(dialog.locator('#protected-me')).toBeFocused();
    await dialog.locator('#protected-me').check();
    await dialog.locator('#protected-password').fill('not it');
    await dialog.getByRole('button', { name: 'Give it' }).click();
    await expect(dialog.locator('#protected-password-error')).toHaveText(/^That isn't your password/);
    await expect(dialog.locator('.q-error')).toHaveCount(1);
    await expect(dialog.locator('#protected-password')).toBeFocused();
    await expect(dialog.locator('#protected-me')).toBeChecked();

    // Who a username belongs to is shown while typing, and nobody before there's a match
    await dialog.locator('#protected-person').check();
    const shown = dialog.locator('#protected-shown');
    await dialog.locator('#protected-who').fill('kim');
    await expect(shown).toHaveText('Kim Ono · kim');
    const nobody = page.waitForResponse((response) => response.url().endsWith('/person') && response.request().postData().includes('person=kimm'));
    await dialog.locator('#protected-who').fill('kimm');
    await (await nobody).finished();
    // Time for the page to show it, if it did
    await page.waitForTimeout(300);
    await expect(shown).toHaveText('');
    await dialog.locator('#protected-who').fill('grace');
    await expect(shown).toHaveText('Grace Hopper · grace');

    // A late answer, for what's no longer typed, shows nobody
    let late;
    let asked = false;
    await page.route('**/person', async (route) => {
        if (route.request().postData().includes('person=kim')) {
            asked = true;
            late = new Promise((resolve) => setTimeout(resolve, 1500)).then(() => route.fulfill({ json: { person: { id: '0', name: 'Kim Ono', username: 'kim' } } })).catch(() => {});
        } else {
            await route.continue();
        }
    });
    await dialog.locator('#protected-who').fill('kim');
    await expect.poll(() => asked).toBe(true);
    await dialog.locator('#protected-who').fill('grace');
    await expect(shown).toHaveText('Grace Hopper · grace');
    await late;
    // Time for the page to show it, if it did
    await page.waitForTimeout(300);
    await expect(shown).toHaveText('Grace Hopper · grace');
    await page.unroute('**/person');

    // Sent before they were shown: it's not given, and asks to check
    await dialog.locator('#protected-password').fill('correct-horse-42');
    await dialog.locator('#protected-who').fill('kim');
    await dialog.locator('#protected-who').press('Enter');
    await expect(dialog.locator('#protected-password-error')).toHaveText('Check that this is the right person, then enter your password.');
    await expect(shown).toHaveText('Kim Ono · kim');
    await expect(dialog.locator('#protected-password')).toBeFocused();
    await expect(dialog.locator('#protected-password')).toHaveValue('');
    await dialog.locator('#protected-me').check();

    // Given: still signed in, with the result announced, and back to the page that needed it
    await dialog.locator('#protected-password').fill('correct-horse-42');
    await dialog.getByRole('button', { name: 'Give it' }).click();
    await expect(page.locator('#protected-done')).toHaveText(/^Done: you have “.+” now$/);
    await expect(page.locator('#protected-done')).toBeFocused();
    await expect(dialog).toHaveCount(0);
    const result = page.url();
    await page.locator('a', { hasText: 'Go back to the page' }).click();
    await expect(page.locator('h1')).toHaveText('Personal data requests');

    await page.goto(result, { waitUntil: 'networkidle' });
    await page.locator('a', { hasText: 'Take it back…' }).click();
    await expect(dialog.locator('#protected-password')).toBeFocused();
    await dialog.locator('#protected-password').fill('correct-horse-42');
    await dialog.getByRole('button', { name: 'Take it back' }).click();
    await expect(page.locator('#protected-done')).toHaveText(/^Done: you don't have “.+” any more$/);
    expect((await page.goto('/admin/personal-data')).status()).toBe(403);
});

test('a publish says so, and typing then taking it back leaves nothing new to publish', async ({ page }) => {
    // A draft: publishing it needs no reviewer, where the demo's changes to a published item do
    await page.goto('/admin/content/post?q=How+seeding+works', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'How seeding works' }).click();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    const headline = page.locator('.editor-bar__headline');
    const publish = page.locator('.editor-bar__publish');

    await publish.click();
    await page.locator('#publish-popover button[name=intent][value="transition:publish"]').click();
    await expect(headline).toHaveText('Published just now · visitors see this version', { timeout: 10_000 });
    await expect(publish).toHaveAttribute('aria-disabled', 'true');

    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    await page.keyboard.type(' Maybe.');
    await expect(headline).toHaveText('Published · your changes aren\'t published yet', { timeout: 10_000 });
    await expect(publish).not.toHaveAttribute('aria-disabled', 'true');
    for (let i = 0; i < ' Maybe.'.length; i++) {
        await page.keyboard.press('Backspace');
    }
    await expect(headline).toHaveText('Published · your edits are saved as a draft as you write', { timeout: 10_000 });
    await expect(publish).toHaveAttribute('aria-disabled', 'true');
    // Marked, not disabled: it still opens, and says why (Playwright doesn't click what's marked)
    await publish.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#publish-popover [data-content-editor-target=nothingNew]')).toHaveText('Nothing new to publish');
    await expect(page.locator('#publish-popover [data-content-editor-target=publishable]')).toBeHidden();
});

test('a copy is made from More…, and its Undo takes it back to the trash', async ({ page }) => {
    await page.goto('/admin/content/post?q=Venue+update', { waitUntil: 'networkidle' });
    await page.locator('.content-list__title', { hasText: 'Venue update' }).click();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    const original = page.url();

    await page.getByRole('button', { name: 'More…' }).click();
    await page.locator('#more-popover').getByRole('button', { name: 'Duplicate' }).click();
    await page.waitForURL((url) => url.href !== original && /\/admin\/content\/post\/[0-9a-f-]{36}$/.test(url.pathname));
    await expect(page.locator('#title')).toHaveValue('Venue update (copy)');
    await expect(page.locator('.q-undo')).toContainText('Duplicated: this is the copy.');

    await page.locator('.q-undo').getByRole('button', { name: 'Undo' }).click();
    await page.waitForURL(original);
    await expect(page.locator('.q-notice--success')).toHaveText('Undone.');
});

test('a menu\'s rows move with Alt and the arrows as with their Move menu, and Ctrl+Z takes each move back', async ({ page }) => {
    await page.goto('/admin/navigation/header', { waitUntil: 'networkidle' });
    const rows = page.locator('.menu-tree .menu-row__name');
    const row = (name) => page.locator('.menu-row', { has: page.locator('.menu-row__name', { hasText: new RegExp(`^${name}$`) }) }).first();
    const notice = page.locator('.q-notice--success');
    await expect(rows).toHaveText(['About', 'Venues']);
    await expect(page.locator('#menu-move-help')).toContainText('Alt and an arrow key');

    // A move it can't make is said, as the form says it, and changes nothing
    await row('About').focus();
    await page.keyboard.press('Alt+ArrowUp');
    await expect(page.locator('[data-menu-editor-target="status"]')).toHaveText('About can’t move up: it’s the first.');
    await expect(rows).toHaveText(['About', 'Venues']);

    // Each arrow is the Move menu's move; the row keeps the focus, so the next arrow moves it again
    await page.keyboard.press('Alt+ArrowDown');
    await expect(notice).toHaveText('About: position 2 of 2, top level. Not published yet.');
    await expect(row('About')).toBeFocused();
    await page.keyboard.press('Alt+ArrowRight');
    await expect(notice).toHaveText('About: position 1 of 1, under Venues. Not published yet.');
    await expect(row('About')).toBeFocused();
    await page.keyboard.press('Alt+ArrowLeft');
    await expect(notice).toHaveText('About: position 2 of 2, top level. Not published yet.');

    // Ctrl+Z is "Undo my last change", one move at a time, back to what visitors see
    for (const [order, after] of [[['Venues', 'About'], 'under'], [['Venues', 'About'], 'top'], [['About', 'Venues'], 'none']]) {
        await page.keyboard.press('Control+z');
        await expect(notice).toHaveText('Your last change is undone. Not published yet.');
        await expect(rows).toHaveText(order);
        await expect(page.locator('.menu-tree .menu-tree__level .menu-row')).toHaveCount(after === 'under' ? 1 : 0);
    }

    await expect(page.locator('#menu-heading .q-tag')).toHaveCount(0);
});

test('a menu row\'s Move menu closes on Esc and elsewhere, and a row dragged is the same moves in one change', async ({ page }) => {
    await page.goto('/admin/navigation/header', { waitUntil: 'networkidle' });
    const rows = page.locator('.menu-tree .menu-row__name');
    const row = (name) => page.locator('.menu-row', { has: page.locator('.menu-row__name', { hasText: new RegExp(`^${name}$`) }) }).first();
    const move = row('About').locator('.menu-row__move');

    await move.locator('summary').click();
    await expect(move).toHaveAttribute('open', '');
    await page.keyboard.press('Escape');
    await expect(move).not.toHaveAttribute('open');
    await expect(move.locator('summary')).toBeFocused();

    await move.locator('summary').click();
    await page.locator('#menu-heading').click();
    await expect(move).not.toHaveAttribute('open');

    // Dragged by its grip above the row before it: one move up, undone by one undo
    const grip = row('Venues').locator('.menu-row__grip');
    await expect(grip).toBeVisible();
    const from = await grip.boundingBox();
    const to = await row('About').boundingBox();
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
    await page.mouse.down();
    await page.mouse.move(from.x + from.width / 2, to.y + 2, { steps: 8 });
    await page.mouse.up();
    await expect(page.locator('.q-notice--success')).toHaveText('Venues: position 1 of 2, top level. Not published yet.');
    await expect(rows).toHaveText(['Venues', 'About']);

    await page.keyboard.press('Control+z');
    await expect(rows).toHaveText(['About', 'Venues']);
    await expect(page.locator('#menu-heading .q-tag')).toHaveCount(0);
});

test('the page or list an entry goes to shows its title as the name, until one is written', async ({ page }) => {
    await page.goto('/admin/navigation/header?item=new#menu-form', { waitUntil: 'networkidle' });
    const input = page.getByRole('combobox', { name: 'Page or item' });
    const name = page.locator('#menu-title');
    await expect(name).not.toHaveAttribute('placeholder');

    await input.fill('venues');
    await expect(page.locator('.combobox').getByRole('listbox').getByRole('option').first()).toHaveText(/^Venues/);
    await input.press('Enter');
    await expect(name).toHaveAttribute('placeholder', 'Venues');

    // A second choice: the name follows it, as the menu does while none is written
    await input.fill('about');
    await expect(page.locator('.combobox').getByRole('listbox').getByRole('option').first()).toHaveText(/^About/);
    await input.press('Enter');
    await expect(name).toHaveAttribute('placeholder', 'About');

    await page.getByLabel('A link…').check();
    await expect(name).toHaveAttribute('placeholder', '');
});
