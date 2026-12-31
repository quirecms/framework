/*
 * What's typed in a form of the admin is never lost without a word: leaving asks, and after Back and Forward it's
 * put back (packages/admin/assets/unsaved.js). Saves a few things of the demo site, so it runs last
 * (playwright.config.mjs), after unsaved.setup.mjs.
 */
import { test, expect } from '@playwright/test';
import { oneAtATime, signIn } from './sign-in.mjs';

const line = (page) => page.locator('.unsaved-line');
const question = (page) => page.locator('dialog[open]', { hasText: 'Leave without saving?' });
const kept = (page) => page.evaluate(() => sessionStorage.getItem('quire-unsaved'));
const elsewhere = (page) => page.locator('.q-rail').getByRole('link', { name: 'Activity' }).click();
const leave = (page) => question(page).getByRole('button', { name: 'Leave without saving' }).click();
const KEPT = "We kept what you typed. It isn't saved yet.";

async function openPerson(page, username) {
    await page.goto(`/admin/users?q=${username}`);
    await page.locator('main table a[href*="/admin/users/0"]').first().click();
    await expect(page.locator('[name=username]')).toHaveValue(username);
}

async function saveName(page, name) {
    await page.locator('[name=display_name]').fill(name);
    await page.locator('main .settings-form').getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();
}

/** What the server's next pages say otherwise, e.g. a version: a change to each as it arrives. */
async function serverSays(page, change) {
    await page.evaluate((body) => {
        document.addEventListener('turbo:before-render', (event) => { new Function('page', body)(event.detail.newBody); });
    }, change);
}

/** Back to the page before: its address comes first, then the page. */
async function back(page, url, heading) {
    await page.goBack();
    await page.waitForURL(url);
    await expect(page.locator('main h1')).toHaveText(heading);
}

/** Away by a link's address and back, as Back does it: nothing asks. */
async function awayAndBack(page) {
    const url = page.url();
    await page.goBack();
    await page.waitForURL((now) => now.href !== url);
    await expect(page.locator('main h1')).toBeVisible();
    await page.goForward();
    await page.waitForURL(url);
}

test.beforeEach(({ page }) => signIn(page));

const FORMS = {
    'a person': { open: (page) => openPerson(page, 'hana-novak'), field: '[name=display_name]' },
    'settings': { open: (page) => page.goto('/admin/settings/site'), field: 'main .settings-form input[type=text]' },
    'a personal data request': { open: (page) => page.goto('/admin/personal-data/new'), field: '#note' },
    'a menu entry': { open: (page) => page.goto('/admin/navigation/header?item=new'), field: '#menu-title' },
    'a content type': { open: (page) => page.goto('/admin/schema/types/new'), field: '#type-label' },
    'a new role': { open: (page) => page.goto('/admin/roles'), field: 'main form[action$="/roles"] input[type=text], main form.q-form-row input[type=text]' },
};

for (const [name, { open, field }] of Object.entries(FORMS)) {
    test(`leaving asks when something was typed: ${name}`, async ({ page }) => {
        await page.goto('/admin');
        await open(page);
        const control = page.locator(field).first();
        const was = await control.inputValue();
        const url = page.url();

        // Typed and taken back is unchanged
        await control.fill(`${was}x`);
        await control.fill(was);
        await elsewhere(page);
        await page.waitForURL(/\/admin\/audit/);

        await page.goto(url);
        await control.fill('Typed here');
        await elsewhere(page);
        await expect(question(page).getByRole('button', { name: 'Stay on the page' })).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(question(page)).toHaveCount(0);
        await expect(page.locator('.q-rail').getByRole('link', { name: 'Activity' })).toBeFocused();
        await expect(control).toHaveValue('Typed here');

        await elsewhere(page);
        await leave(page);
        await page.waitForURL(/\/admin\/audit/);
        expect(await kept(page)).toBeNull();
        await page.goBack();
        await page.waitForURL(url);
        await expect(control).toHaveValue(was);
        await expect(line(page)).toHaveCount(0);
    });
}

test('checkboxes and lists come back too, and Back, then the link again, does the same', async ({ page }) => {
    await openPerson(page, 'ivan-novak');
    const url = page.url();
    const role = page.locator('main .settings-form input[type=checkbox][value=translator]');
    const before = await role.isChecked();
    await role.setChecked(!before);
    await page.locator('[name=display_name]').fill('Ivan the Second');

    await back(page, /\/admin\/users\?/, /^People \d/);
    await page.locator('main table a[href*="/admin/users/0"]').first().click();
    await page.waitForURL(url);
    await expect(line(page)).toContainText(KEPT);
    await expect(page.locator('[name=display_name]')).toHaveValue('Ivan the Second');
    expect(await role.isChecked()).toBe(!before);

    // Still not saved, so leaving still asks
    await elsewhere(page);
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');

    await line(page).getByRole('button', { name: 'Discard what I typed' }).click();
    await expect(line(page)).toContainText('What you typed was discarded.');
    await expect(page.locator('[name=display_name]')).toHaveValue('Ivan Novak');
    expect(await role.isChecked()).toBe(before);
    await expect(line(page).getByRole('button', { name: 'Undo' })).toBeFocused();
    expect(await kept(page)).toBeNull();
    await page.keyboard.press('Enter');
    await expect(page.locator('[name=display_name]')).toHaveValue('Ivan the Second');
    await expect(line(page).getByRole('button', { name: 'Discard what I typed' })).toBeFocused();
});

test('saving neither asks nor keeps anything', async ({ page }) => {
    await openPerson(page, 'jun-novak');
    await saveName(page, 'Jun N.');
    expect(await kept(page)).toBeNull();
    await expect(line(page)).toHaveCount(0);
    await openPerson(page, 'jun-novak');
    await saveName(page, 'Jun Novak');
    await elsewhere(page);
    await page.waitForURL(/\/admin\/audit/);
});

test('a refused form still asks, and comes back after Back', async ({ page }) => {
    await openPerson(page, 'gustav-novak');
    await page.locator('[name=email]').fill('not an address');
    await page.locator('main .settings-form').getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('main [aria-invalid=true]').first()).toBeVisible();
    await expect(page.locator('[name=email]')).toHaveValue('not an address');
    await elsewhere(page);
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');

    await awayAndBack(page);
    await expect(line(page)).toContainText(KEPT);
    await expect(page.locator('[name=email]')).toHaveValue('not an address');
});

test('a refused form that the browser sent itself still asks, also where scripts are not told the status', async ({ page }) => {
    // As in WebKit
    await page.addInitScript(() => { delete PerformanceResourceTiming.prototype.responseStatus; });
    await openPerson(page, 'gustav-novak');
    await page.locator('main .settings-form').evaluate((form) => { form.dataset.turbo = 'false'; form.noValidate = true; });
    await page.locator('[name=email]').fill('not an address');
    const refused = page.waitForResponse((response) => response.request().method() === 'POST');
    await page.locator('main .settings-form').getByRole('button', { name: 'Save' }).click();
    expect((await refused).status()).toBe(422);
    await expect(page.locator('main [aria-invalid=true]').first()).toBeVisible();
    await expect(page.locator('[name=email]')).toHaveValue('not an address');
    expect(await kept(page)).toContain('not an address');
    await elsewhere(page);
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('[name=email]')).toHaveValue('not an address');
});

test('a password is never kept, also when it is shown', async ({ page }) => {
    // Only one's own has a password field
    await openPerson(page, 'ada');
    await page.locator('[name=display_name]').fill('Someone New');
    await page.locator('main input[name=password]').fill('horse-battery-42');
    await page.locator('main input[name=password]').evaluate((field) => { field.type = 'text'; });
    await back(page, /\/admin\/users\?/, /^People \d/);
    expect(await kept(page)).toContain('Someone New');
    expect(await kept(page)).not.toContain('horse-battery-42');
    await page.goForward();
    await expect(line(page)).toContainText("Passwords and files aren't kept. Please add them again.");
    await expect(page.locator('[name=display_name]')).toHaveValue('Someone New');
    await expect(page.locator('main input[name=password]')).toHaveValue('');
});

test('what someone else saved meanwhile is said, not overwritten without a word', async ({ page, browser }) => {
    await openPerson(page, 'elif-novak');
    const url = page.url();
    await page.locator('[name=display_name]').fill('Elif by me');
    await back(page, /\/admin\/users\?/, /^People \d/);

    const other = await (await browser.newContext()).newPage();
    await signIn(other);
    await other.goto(url);
    await saveName(other, 'Elif by them');

    await page.goForward();
    await page.waitForURL(url);
    await expect(line(page)).toContainText('We kept what you typed, but this field has changed since. Check it before you save:');
    await expect(line(page).locator('li')).toHaveText(['Name, now “Elif by them”']);
    // Said together: the sentence leads into the list
    await expect(line(page).getByRole('status')).toHaveText(/Check it before you save:\s*Name, now “Elif by them”/);
    await expect(page.locator('[name=display_name]')).toHaveValue('Elif by me');
    await line(page).getByRole('button', { name: 'Discard what I typed' }).click();
    await expect(page.locator('[name=display_name]')).toHaveValue('Elif by them');
    await saveName(other, 'Elif Novak');
    await other.context().close();
});

test('rows of another version are shown to copy, not put back', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto('/admin/schema');
    await serverSays(page, "const base = page.querySelector('[name=base]'); if (base && window.changedMeanwhile) base.setAttribute('value', 'another');");
    await page.locator('main a[href$="/admin/schema/types/new"]').first().click();
    await page.locator('#type-label').fill('Venue');
    await page.locator('#field-0-label').fill('Seats');
    await back(page, /\/admin\/schema$/, 'Content types');
    await page.evaluate(() => { window.changedMeanwhile = true; });
    await page.goForward();
    await expect(line(page)).toContainText("so we didn't put your text back");
    await expect(line(page).locator('li')).toHaveText(['Label: Venue', 'New field, Label: Seats']);
    await expect(page.locator('#type-label')).toHaveValue('');
    await line(page).getByRole('button', { name: 'Copy all' }).click();
    await expect(line(page)).toContainText('Copied');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('Label: Venue\nNew field, Label: Seats');
    // Seen once isn't gone: it stays until it's discarded
    await awayAndBack(page);
    await expect(line(page).locator('li')).toHaveCount(2);
});

for (const [size, viewport] of Object.entries({ wide: { width: 1440, height: 900 }, phone: { width: 390, height: 844 } })) {
    test(`the line is in view after Forward, wherever the form was scrolled to (${size})`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.goto('/admin/schema');
        await page.locator('main a[href$="/admin/schema/types/new"]').first().click();
        await page.locator('#type-label').fill('Venue');
        const last = page.locator('main .schema-form button[type=submit]').last();
        await last.scrollIntoViewIfNeeded();
        await page.waitForTimeout(300);
        expect(await page.evaluate(() => window.scrollY)).toBeGreaterThan(200);
        await back(page, /\/admin\/schema$/, 'Content types');
        await page.goForward();
        await expect(line(page)).toContainText(KEPT);
        // The page goes to where it was scrolled to after it's shown: not looked at before that
        await page.waitForTimeout(700);
        await expect.poll(() => page.evaluate(() => {
            const box = document.querySelector('.unsaved-line').getBoundingClientRect();
            const at = (y) => Boolean(document.elementFromPoint(box.left + box.width / 2, y)?.closest('.unsaved-line'));

            return at(box.top + 3) && at(box.bottom - 3);
        }), 'nothing covers its top or its bottom').toBe(true);
    });
}

test('staying opens the small form of a setting again, also after a click outside', async ({ page }) => {
    await page.goto('/admin/settings');
    await page.locator('#value-site-title').click();
    const small = page.locator('#edit-setting-site-title');
    await small.locator('input[type=text]').fill('Typed title');
    await page.locator('.q-rail').getByRole('link', { name: 'Activity' }).click();
    await question(page).getByRole('button', { name: 'Stay on the page' }).click();
    await expect(small).toBeVisible();
    await expect(small.locator('input[type=text]')).toHaveValue('Typed title');

    // A place on the same page, from the box at the top, which makes way
    await page.keyboard.press('Control+k');
    await page.locator('.intent-dialog input').first().fill('keep the audit log');
    await page.locator('.intent-found__item[href*="/admin/settings#"]').first().click();
    await expect(page).toHaveURL(/\/admin\/settings#value-/);
    await expect(page.locator('.intent-dialog')).toBeHidden();
    await expect(page.locator(new URL(page.url()).hash)).toBeInViewport();
    await expect(small.locator('input[type=text]')).toHaveValue('Typed title');
});

test('staying closes the search it was left from, and goes back to the field', async ({ page }) => {
    const search = async (words, found) => {
        await page.keyboard.press('Control+k');
        await page.locator('.intent-dialog input').first().fill(words);
        await page.locator(`.intent-found__item[href$="${found}"]`).first().click();
        await question(page).getByRole('button', { name: 'Stay on the page' }).click();
        await expect(page.locator('.intent-dialog')).toBeHidden();
    };
    await page.goto('/admin/settings');
    await page.locator('#value-site-title').click();
    const field = page.locator('#edit-setting-site-title input[type=text]');
    await field.fill('Typed title');
    await search('activity', '/admin/audit');
    await expect(field).toBeFocused();
    await expect(field).toHaveValue('Typed title');
    // It can be used: a click in it doesn't close it
    await field.click();
    await expect(field).toBeVisible();
    await page.keyboard.press('Escape');

    await page.goto('about:blank');
    await openPerson(page, 'gustav-novak');
    await page.locator('[name=display_name]').fill('Gustav typed');
    await search('activity', '/admin/audit');
    await expect(page.locator('[name=display_name]')).toBeFocused();
});

test('text of a field that is gone is shown, and the rest is put back', async ({ page }) => {
    await openPerson(page, 'farah-novak');
    const url = page.url();
    await page.locator('[name=display_name]').fill('Farah F.');
    await page.locator('[name=email]').fill('farah@elsewhere.example');
    await back(page, /\/admin\/users\?/, /^People \d/);
    await serverSays(page, "page.querySelector('[name=email]')?.remove();");
    await page.goForward();
    await expect(line(page)).toContainText('A field you typed in is no longer on this form. Your text was:');
    await expect(line(page).locator('li')).toHaveText(['Email: farah@elsewhere.example']);
    await expect(page.locator('[name=display_name]')).toHaveValue('Farah F.');
});

test('a hidden field that holds a choice comes back, and its widget is told', async ({ page }) => {
    await page.goto('/admin/users');
    await serverSays(page, "page.querySelector('main form.q-form-row')?.insertAdjacentHTML('afterbegin', '<input type=\"hidden\" name=\"picked\" value=\"\" data-unsaved-field><input type=\"hidden\" name=\"other\" value=\"\">');");
    await page.locator('main a[href$="/admin/roles"]').first().click();
    await expect(page.locator('[name=picked]')).toBeAttached();
    await page.evaluate(() => {
        document.addEventListener('change', (event) => { document.documentElement.dataset.told = event.target.name; });
        document.querySelector('[name=picked]').value = 'chosen-id';
        document.querySelector('[name=other]').value = 'not-kept';
        document.querySelector('[name=picked]').dispatchEvent(new Event('change', { bubbles: true }));
        delete document.documentElement.dataset.told;
    });
    await page.locator('.q-rail').getByRole('link', { name: 'Home' }).click();
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await awayAndBack(page);
    await expect(line(page)).toContainText(KEPT);
    await expect(page.locator('[name=picked]')).toHaveValue('chosen-id');
    expect(await kept(page) ?? '').not.toContain('not-kept');
});

test('a list typed into shows its choice again', async ({ page }) => {
    await page.goto('/admin/navigation');
    await page.goto('/admin/navigation/header?item=new');
    const typed = page.locator('#menu-content-type');
    await typed.fill('about');
    await page.locator('#menu-content-list [role=option]', { hasText: /about/i }).first().click();
    const chosen = await page.locator('.combobox__chip span').first().textContent();
    await awayAndBack(page);
    await expect(line(page)).toContainText(KEPT);
    await expect(page.locator('.combobox__chip span')).toHaveText([chosen]);
});

test('another form on the page counts as leaving, and an in-page link does not', async ({ page }) => {
    await openPerson(page, 'dmitri-novak');
    await page.locator('[name=display_name]').fill('Dmitri typed');
    await page.locator('.q-account > summary').click();
    await page.getByRole('switch', { name: 'Developer details' }).or(page.getByRole('button', { name: 'Developer details' })).click();
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await page.evaluate(() => {
        const link = document.createElement('a');
        link.href = '#main';
        link.textContent = 'in-page';
        document.querySelector('main').append(link);
    });
    await page.getByRole('link', { name: 'in-page' }).click();
    await expect(page).toHaveURL(/#main$/);
    await expect(page.locator('main')).toBeFocused();
    await expect(question(page)).toHaveCount(0);
    // The same page still, not fetched again
    await expect(page.getByRole('link', { name: 'in-page' })).toHaveCount(1);
    await expect(line(page)).toHaveCount(0);
    await expect(page.locator('[name=display_name]')).toHaveValue('Dmitri typed');
    // Ctrl K's results too
    await page.keyboard.press('Control+k');
    await page.locator('.intent-dialog input').first().fill('time zone');
    await page.locator('.intent-found__item').first().click();
    await expect(question(page)).toBeVisible();
    await leave(page);
    await expect(page.locator('[name=display_name]')).toHaveCount(0);
});

test('closing the tab asks with the browser\'s own question', async ({ page }) => {
    await openPerson(page, 'chloe-novak');
    const asked = [];
    page.on('dialog', async (dialog) => {
        asked.push(dialog.type());
        await dialog.accept();
    });
    await page.reload();
    expect(asked).toEqual([]);
    await page.locator('[name=display_name]').fill('Chloe typed');
    await page.reload();
    expect(asked).toEqual(['beforeunload']);
    await expect(page.locator('[name=display_name]')).toHaveValue('Chloe typed');
    await expect(page.locator('.unsaved-line, [name=display_name]').first()).toBeVisible();
});

test('a role\'s changes survive its review: Cancel brings them back, Save forgets them', async ({ page }) => {
    const open = () => page.goto('/admin/roles/translator');
    const box = page.locator('main .role-form input[type=checkbox]:not(:disabled):not(:checked)').first();
    await open();
    const value = await box.getAttribute('value');
    const ability = page.locator(`main .role-form input[type=checkbox][value="${value}"]`);
    await ability.check({ force: true });
    const review = () => page.locator('main .role-form button[type=submit]').first().click();
    await review();
    await expect(page.locator('meta[name=quire-unsaved]')).toHaveCount(1);
    await page.getByRole('link', { name: 'Cancel' }).click();
    await expect(line(page)).toContainText(KEPT);
    await expect(ability).toBeChecked();

    await review();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();
    await expect(line(page)).toHaveCount(0);
    expect(await kept(page)).toBeNull();
    // As it was
    await ability.uncheck({ force: true });
    await review();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();
});

test('a setting that keeps less is saved from its question, and cancelling leaves nothing behind', async ({ page }) => {
    const open = async () => {
        await page.goto('about:blank');
        await page.goto('/admin/settings#value-quire-audit-retention_days');
        await page.locator('#value-quire-audit-retention_days').click();
        await page.locator('#edit-setting-quire-audit-retention_days input[type=number]').fill('40');
        await page.locator('#edit-setting-quire-audit-retention_days').getByRole('button', { name: 'Save' }).click();
    };
    const dialog = page.locator('dialog.protected-dialog');
    await open();
    await dialog.locator('a', { hasText: 'Cancel' }).click();
    await elsewhere(page);
    await page.waitForURL(/\/admin\/audit/);

    await open();
    await dialog.getByRole('button', { name: 'Save and delete' }).click();
    await expect(page.locator('.q-notice--success')).toBeVisible();
    await expect(question(page)).toHaveCount(0);
    expect(await kept(page)).toBeNull();
    await page.goto('about:blank');
    await page.goto('/admin/settings#value-quire-audit-retention_days');
    await page.locator('#value-quire-audit-retention_days').click();
    await page.locator('#edit-setting-quire-audit-retention_days button', { hasText: 'Back to the default' }).click();
    await expect(page.locator('#value-quire-audit-retention_days')).toHaveText(/^for 365 days/);
});

/** Only the cookie that keeps them signed in, so the site asks who it is before what matters. */
async function keptSignedIn(page, context) {
    await context.clearCookies();
    await page.goto('/login');
    await page.fill('#username', 'ada');
    await page.fill('#password', 'correct-horse-42');
    await page.check('#remember-me');
    await oneAtATime(() => Promise.all([page.waitForURL(/\/(admin)?$/), page.click('form:has(#password) button[type=submit]')]));
    const cookies = (await context.cookies()).filter((cookie) => cookie.name === 'REMEMBERME');
    await context.clearCookies();
    await context.addCookies(cookies);
}

async function confirmItsMe(page) {
    await page.waitForURL(/\/admin\/confirm\?back=/);
    await page.fill('#confirm-password', 'correct-horse-42');
    await page.getByRole('button', { name: 'Confirm' }).click();
}

test('confirming it is you in between loses nothing', async ({ page, context }) => {
    await keptSignedIn(page, context);
    await page.goto('/admin/roles/translator');
    const ability = page.locator('main .role-form input[type=checkbox]:not(:disabled):not(:checked)').first();
    const value = await ability.getAttribute('value');
    await ability.check({ force: true });
    await page.locator('main .role-form button[type=submit]').first().click();
    await confirmItsMe(page);
    await page.waitForURL(/\/admin\/roles\/translator$/);
    await expect(line(page)).toContainText(KEPT);
    await expect(page.locator(`main .role-form input[type=checkbox][value="${value}"]`)).toBeChecked();
});

test('a request about someone else says that nothing was kept, and holds nothing of it', async ({ page, context }) => {
    await keptSignedIn(page, context);
    await page.goto('/admin/personal-data/new?q=kim@tournament.example');
    await page.locator('#email').fill('kim@tournament.example');
    await page.locator('#note').fill('Spoke on the phone');
    await page.goBack();
    await page.goForward();
    await expect(line(page)).toContainText("What you typed here wasn't kept, because it's about another person.");
    await expect(page.locator('#email')).toHaveValue('');
    await line(page).getByRole('button', { name: 'Close' }).click();
    await expect(line(page)).toHaveCount(0);

    await page.locator('#kind-erase').check();
    await page.locator('#email').fill('kim@tournament.example');
    await page.getByRole('button', { name: 'Start the request' }).click();
    await page.waitForURL(/\/admin\/confirm\?back=/);
    const stored = await kept(page);
    expect(stored).toContain('nothing');
    for (const secret of ['kim', 'phone', 'email', 'erase', 'q=']) {
        expect(stored).not.toContain(secret);
    }
    await confirmItsMe(page);
    await page.waitForURL(/\/admin\/personal-data\/new$/);
    await expect(line(page)).toContainText("What you typed here wasn't kept");
    await expect(page.locator('#email')).toHaveValue('');
});

test('a request that the browser filled in again itself is not said to be lost, unless a part of it is', async ({ page, context }) => {
    page.on('dialog', (dialog) => dialog.accept());
    const leaveAndReturn = async () => {
        // Whole page loads, after which the browser fills in what it remembers
        await page.goto('/admin/audit');
        await page.goBack();
        await expect(page.locator('#note')).toBeVisible();
    };
    await keptSignedIn(page, context);
    await page.goto('/admin/personal-data/new');
    await page.locator('#note').fill('Spoke on the phone');
    await leaveAndReturn();
    await expect(page.locator('#note')).toHaveValue('Spoke on the phone');
    await page.waitForTimeout(300);
    await expect(line(page)).toHaveCount(0);

    // Its address isn't one the browser remembers
    await page.locator('#email').fill('kim@tournament.example');
    await leaveAndReturn();
    await expect(page.locator('#email')).toHaveValue('');
    await expect(line(page)).toContainText("What you typed here wasn't kept, because it's about another person.");
    expect(await kept(page) ?? '').not.toContain('kim');
});

test('a note that something was lost waits when a link is faster than the page', async ({ page, context }) => {
    page.on('dialog', (dialog) => dialog.accept());
    await keptSignedIn(page, context);
    await page.goto('/admin/personal-data/new');
    await page.locator('#email').fill('kim@tournament.example');
    await page.goto('/admin/audit');
    // A page that goes on loading while it's there already
    await page.route('**/slow.png', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 2000));
        await route.abort().catch(() => {});
    });
    await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => {
        if (location.pathname === '/admin/personal-data/new') {
            const image = new Image();
            image.src = '/slow.png';
            document.body.append(image);
        }
    }));
    await page.goBack({ waitUntil: 'commit' });
    await expect(page.locator('#email')).toBeVisible();
    await page.waitForFunction(() => window.Turbo && document.readyState === 'interactive');
    await page.locator('.q-rail').getByRole('link', { name: 'Home' }).click();
    await expect(page.locator('#email')).toHaveCount(0);
    await page.waitForFunction(() => document.readyState === 'complete');
    await page.waitForTimeout(200);
    expect(await kept(page)).toContain('nothing');
    await page.goBack();
    await expect(line(page)).toContainText("What you typed here wasn't kept");
});

test('what was lost in one form is said there, beside another that is unchanged', async ({ page }) => {
    await page.goto('/admin/roles');
    // A code, which is never kept
    await serverSays(page, "page.querySelector('.role-rename input[type=text]')?.setAttribute('autocomplete', 'one-time-code');");
    await page.locator('main a[href$="/admin/roles/translator"]').first().click();
    await expect(page.locator('main .role-form')).toBeVisible();
    await page.locator('.role-rename input[type=text]').first().evaluate((field) => {
        field.closest('details')?.setAttribute('open', '');
    });
    await page.locator('.role-rename input[type=text]').first().fill('123456');
    await back(page, /\/admin\/roles$/, 'Roles');
    expect(await kept(page)).not.toContain('123456');
    await page.goForward();
    await expect(line(page)).toHaveCount(1);
    await expect(page.locator('.role-rename .unsaved-line')).toContainText("What you typed here wasn't kept. Please enter it again.");
});

test('a note that something was lost holds nothing of the address\'s search', async ({ page }) => {
    await page.goto('/admin/roles');
    await serverSays(page, "page.querySelector('main').insertAdjacentHTML('beforeend', '<form method=\"post\"><label for=\"code\">Code</label><input type=\"text\" id=\"code\" name=\"code\" autocomplete=\"one-time-code\"></form>');");
    await page.evaluate(() => window.Turbo.visit('/admin/users?q=kim@example.org'));
    await page.locator('#code').fill('123456');
    await back(page, /\/admin\/roles$/, 'Roles');
    const stored = await kept(page);
    expect(stored).toContain('mark /admin/users');
    expect(stored).not.toContain('kim');
    expect(stored).not.toContain('123456');
    await page.goForward();
    await expect(line(page)).toContainText("What you typed here wasn't kept");
});

test('a comment on selected text comes back at its passage', async ({ page }) => {
    await page.goto('/admin/content/post?q=Draw+ceremony');
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).click();
    await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
    const url = page.url();
    const words = `How early, at ${Date.now()}?`;
    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    await page.keyboard.type(' Doors open early.');
    await expect(page.locator('[data-content-editor-target="status"]')).toHaveText(/^saved /, { timeout: 10_000 });
    await page.goto('/admin/content/post?q=Draw+ceremony');
    await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).click();
    await page.waitForURL(url);

    // Text that's only selected is nothing to ask about
    const select = async () => {
        await page.locator('.cm-content').click();
        await page.keyboard.press('Control+End');
        await page.keyboard.press('Control+Shift+ArrowLeft');
        await page.keyboard.press('Control+Shift+ArrowLeft');
        await expect(page.locator('.editor-comment')).toBeVisible();
    };
    await select();
    await page.evaluate(() => window.Turbo.visit('/admin/audit'));
    await page.waitForURL(/\/admin\/audit/);
    await page.goBack();
    await page.waitForURL(url);

    await select();
    const comment = page.locator('#new-comment');
    const quote = await page.locator('[name=quote]').inputValue();
    const number = await page.locator('.editor-comment [name=line]').inputValue();
    expect(quote).not.toBe('');
    await comment.fill(words);

    // Another passage selected: the comment stays with its own
    await page.locator('.cm-content').click({ position: { x: 5, y: 5 } });
    await page.keyboard.press('Control+Shift+ArrowRight');
    await expect(comment).toBeVisible();
    await expect(page.locator('[name=quote]')).toHaveValue(quote);

    await page.goBack();
    await page.waitForURL((now) => now.href !== url);
    await expect(page.locator('main h1')).toBeVisible();
    await page.goForward();
    await page.waitForURL(url);
    await expect(comment).toHaveValue(words);
    await expect(page.locator('.editor-comment .unsaved-line')).toContainText(KEPT);
    await expect(page.locator('.editor-comment .unsaved-line')).toBeInViewport();
    await expect(page.locator('[name=quote]')).toHaveValue(quote);
    await expect(page.locator('.editor-comment [name=line]')).toHaveValue(number);
    await page.locator('.editor-comment').getByRole('button', { name: 'Comment', exact: true }).click();
    await expect(page.locator('.editor-note--comment', { hasText: words })).toBeVisible();
    expect(await kept(page)).toBeNull();
});

test('a comment keeps its passage after Discard and Undo, and says when the passage is gone', async ({ page }) => {
    const open = async () => {
        await page.goto('/admin/content/post?q=Draw+ceremony');
        await page.locator('.content-list__title', { hasText: 'Draw ceremony' }).click();
        await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
        await expect(page.locator('.cm-content')).toBeVisible();
    };
    const word = `ticket${Date.now()}`;
    // The status may still tell of an earlier save, so the save of this change is waited for
    const saved = (change, is) => Promise.all([
        page.waitForResponse((response) => {
            const sent = response.request().postData() ?? '';

            return sent.includes('autosave') && is(sent) && response.ok();
        }),
        change(),
    ]);
    await open();
    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    await page.keyboard.press('Enter');
    await saved(() => page.keyboard.insertText(`Bring the zebra ${word}`), (sent) => sent.includes(word));
    await open();
    const url = page.url();
    const comment = page.locator('#new-comment');
    const gone = page.locator('.editor-comment__passage');
    const quote = page.locator('[name=quote]');
    await page.locator('.cm-content').click();
    await page.keyboard.press('Control+End');
    await page.keyboard.press('Control+Shift+ArrowLeft');
    await expect(quote).toHaveValue(word);
    const number = Number(await page.locator('.editor-comment [name=line]').inputValue());
    await comment.fill('Which one?');
    await awayAndBack(page);
    await expect(comment).toHaveValue('Which one?');
    await expect(gone).toBeHidden();

    // Another passage meanwhile: "Undo" brings the comment back with its own
    await line(page).getByRole('button', { name: 'Discard what I typed' }).click();
    await expect(comment).toHaveValue('');
    await page.locator('.cm-content').focus();
    await page.keyboard.press('Control+End');
    await page.keyboard.press('Control+ArrowLeft');
    await page.keyboard.press('Control+Shift+ArrowLeft');
    await expect(quote).toHaveValue('zebra');
    await line(page).getByRole('button', { name: 'Undo' }).click();
    await expect(comment).toHaveValue('Which one?');
    await expect(quote).toHaveValue(word);
    await expect(gone).toBeHidden();

    // A line above moves the passage, which is still there; without its word it's gone
    await page.locator('.cm-content').focus();
    await page.keyboard.press('Control+Home');
    await page.keyboard.type('First of all');
    await page.keyboard.press('Enter');
    await comment.fill('Which one is it?');
    await comment.blur();
    await expect(page.locator('.editor-comment [name=line]')).toHaveValue(String(number + 1));
    await expect(gone).toBeHidden();
    await page.locator('.cm-content').focus();
    await page.keyboard.press('Control+End');
    await saved(() => page.keyboard.press('Control+Backspace'), (sent) => !sent.includes(word));
    await awayAndBack(page);
    await page.waitForURL(url);
    await expect(comment).toHaveValue('Which one is it?');
    await expect(gone).toHaveText(`The text it's about has changed: “${word}”`);
    await expect(gone).toBeInViewport();
    const [above, below] = [await line(page).boundingBox(), await gone.boundingBox()];
    expect(above.y + above.height, 'below the line').toBeLessThanOrEqual(below.y);
    await line(page).getByRole('button', { name: 'Discard what I typed' }).click();
    await expect(gone).toBeHidden();
});

test('too much to keep is said', async ({ page }) => {
    await openPerson(page, 'ben-novak');
    await page.locator('[name=display_name]').evaluate((field) => {
        field.removeAttribute('maxlength');
        field.value = 'x'.repeat(300 * 1024);
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await awayAndBack(page);
    await expect(line(page)).toContainText("What you typed here wasn't kept. Please enter it again.");
    await expect(page.locator('[name=display_name]')).toHaveValue('Ben Novak');
});

test('nothing is stored while the admin is seen as someone else, and the line still shows', async ({ page }) => {
    await openPerson(page, 'grace');
    await page.getByRole('button', { name: /^See the admin as/ }).click();
    await expect(page.getByRole('button', { name: /Stop seeing/ })).toBeVisible();
    await page.goto('/admin');
    // A form there, as an extension may have one that people without the admin's own rights fill in
    await serverSays(page, "if (page.querySelector('.content-list')) page.querySelector('main').insertAdjacentHTML('beforeend', '<form method=\"post\"><label for=\"t\">Text</label><input type=\"text\" id=\"t\" name=\"t\"></form>');");
    await page.locator('.q-rail').getByRole('link', { name: 'Content' }).click();
    await page.locator('#t').fill('seen as Grace');
    await page.locator('.q-rail').getByRole('link', { name: 'Home' }).click();
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await page.goBack();
    await expect(page.locator('#t')).toHaveCount(0);
    expect(await kept(page)).toBeNull();
    await page.goForward();
    await expect(line(page)).toContainText("What you typed here wasn't kept. Please enter it again.");
    await expect(page.locator('#t')).toHaveValue('');
    expect(await kept(page)).toBeNull();
});

test('signing out empties it, and so does another person signing in', async ({ page, context }) => {
    await openPerson(page, 'lin');
    await page.locator('[name=display_name]').fill('Lin typed');
    await back(page, /\/admin\/users\?/, /^People \d/);
    expect(await kept(page)).toContain('Lin typed');

    // Signed in as someone else in the same tab
    await context.clearCookies();
    await page.goto('/login');
    await page.fill('#username', 'grace');
    await page.fill('#password', 'correct-horse-42');
    await oneAtATime(() => Promise.all([page.waitForURL(/\/(admin)?$/), page.click('form:has(#password) button[type=submit]')]));
    await page.goto('/admin');
    await expect(page.locator('main h1')).toBeVisible();
    expect(await kept(page)).toBeNull();

    await context.clearCookies();
    await signIn(page);
    await openPerson(page, 'lin');
    await page.locator('[name=display_name]').fill('Lin again');
    page.on('dialog', (dialog) => dialog.accept());
    await page.locator('.q-account summary').click();
    await page.getByRole('link', { name: 'Sign out' }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/admin'));
    expect(await kept(page)).toBeNull();
});

test('a session that ended meanwhile loses nothing for the same person', async ({ page, context }) => {
    await openPerson(page, 'ana-novak');
    const url = page.url();
    await page.locator('[name=display_name]').fill('Ana typed');
    await context.clearCookies();
    await page.locator('main .settings-form').getByRole('button', { name: 'Save' }).click();
    await page.waitForURL(/\/login/);
    await page.fill('#username', 'ada');
    await page.fill('#password', 'correct-horse-42');
    await oneAtATime(() => Promise.all([page.waitForURL((now) => !now.pathname.startsWith('/login')), page.click('form:has(#password) button[type=submit]')]));
    await page.goto(url);
    await expect(page.locator('[name=display_name]')).toHaveValue('Ana typed');
    await expect(line(page)).toContainText(KEPT);
});

test('two changed forms on a page: sending one asks about the other', async ({ page }) => {
    await page.goto('/admin/roles/translator');
    // The box first: the name is further down, and from there it would be under the bar at the top
    await page.locator('main .role-form input[type=checkbox]:not(:disabled):not(:checked)').first().check({ force: true });
    await page.locator('.role-rename input[type=text]').first().fill('Translators');
    await page.locator('main .role-form button[type=submit]').first().click();
    await expect(question(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.role-rename input[type=text]').first()).toHaveValue('Translators');
    await page.locator('main .role-form button[type=submit]').first().click();
    await leave(page);
    await expect(page.locator('meta[name=quire-unsaved]')).toHaveCount(1);
});
