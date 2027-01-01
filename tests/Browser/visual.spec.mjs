/*
 * The admin's screens, compared with the approved screenshots in screenshots/. Times and what changes
 * with them (the latest activity, Home's greeting, week and what waits since when) are masked: the demo site is dated relative to when it was made.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

const screens = {
    home: '/admin',
    posts: '/admin/content/post',
    // Not the calendar: the demo site is dated relative to when it was made, so its month changes.
    'posts-in-motion': '/admin/content/post?mode=board',
    'new-post': '/admin/content/post/new',
    // A draft with what the checks found, opened from the list: its ID changes with each demo site.
    editor: async (page) => {
        await page.goto('/admin/content/post?q=Referee+assignments', { waitUntil: 'networkidle' });
        await page.locator('.content-list__title').first().click();
        await page.waitForURL(/\/admin\/content\/post\/[0-9a-f-]{36}$/);
        await page.waitForLoadState('networkidle');
        // The manuscript is CodeMirror, imported once the page is there: on a busy machine that can end after
        // the network is quiet, and the screenshot would show the textarea it replaces
        await page.locator('.markdown-field .cm-editor').waitFor();
    },
    // Changes waiting for a review, from the home page.
    review: async (page) => {
        await page.goto('/admin', { waitUntil: 'networkidle' });
        await page.locator('a[href*="/changes/"]').first().click();
        await page.waitForURL(/\/changes\/[0-9a-f-]{36}$/);
        await page.waitForLoadState('networkidle');
    },
    // The intent bar, opened with Ctrl+K, with a plan for what's typed.
    intent: async (page) => {
        await page.goto('/admin/content/post', { waitUntil: 'networkidle' });
        await page.keyboard.press('Control+k');
        await page.locator('#intent-dialog-q').fill('unpublish about');
        await page.locator('.intent-plan').waitFor();
    },
    people: '/admin/users',
    // Inviting people: the dialog, with an address that isn't one
    'people-invite': async (page) => {
        await page.goto('/admin/users', { waitUntil: 'networkidle' });
        await page.getByRole('link', { name: 'Invite people' }).click();
        await page.locator('.protected-dialog #invite-emails').fill('ana@example.org, ben@');
        await page.locator('.protected-dialog button[type=submit]').click();
        await page.locator('.protected-dialog #invite-emails-error').waitFor();
    },
    person: async (page) => {
        await page.goto('/admin/users?q=farah', { waitUntil: 'networkidle' });
        await page.getByRole('link', { name: 'Farah Novak' }).click();
        await page.waitForURL(/\/admin\/users\/[0-9a-f-]{36}$/);
        await page.waitForLoadState('networkidle');
    },
    roles: '/admin/roles',
    'role-editor': '/admin/roles/editor',
    // A page that needs a protected permission, for someone who can give it
    'protected-refused': '/admin/personal-data',
    // Giving it: the dialog, with one other person chosen
    'protected-give': async (page) => {
        await page.goto('/admin/personal-data', { waitUntil: 'networkidle' });
        await page.locator('a', { hasText: 'Give it…' }).click();
        await page.locator('.protected-dialog #protected-person').check();
        await page.locator('.protected-dialog #protected-who').fill('grace');
        await page.locator('.protected__shown', { hasText: 'Grace Hopper · grace' }).waitFor();
    },
    settings: '/admin/settings/site',
    'settings-document': '/admin/settings',
    // Keeping less than now asks first: the dialog
    'settings-lowering': async (page) => {
        await page.goto('/admin/settings#value-quire-audit-retention_days', { waitUntil: 'networkidle' });
        await page.locator('#value-quire-audit-retention_days').click();
        await page.locator('#edit-setting-quire-audit-retention_days input[type=number]').fill('30');
        await page.locator('#edit-setting-quire-audit-retention_days button', { hasText: 'Save' }).click();
        await page.locator('.protected-dialog', { hasText: 'Keep less, and delete the rest?' }).waitFor();
    },
    // The site's menus: the header, which the site shows as its top-level pages until it's published
    navigation: '/admin/navigation',
    // Adding an entry, with a row's Move open
    'navigation-add': async (page) => {
        await page.goto('/admin/navigation/header?item=new', { waitUntil: 'networkidle' });
        await page.locator('.menu-row__move > summary').first().click();
        // From the top, where the phone's fixed bars stay put between the two shots
        await page.evaluate(() => window.scrollTo(0, 0));
    },
    // Leaving with typed text asks; after Back and Forward it's put back, with a line that says so
    'unsaved-question': async (page) => {
        await page.goto('/admin/navigation/header?item=new', { waitUntil: 'networkidle' });
        await page.locator('#menu-title').fill('Visit us');
        await page.locator('.q-rail').getByRole('link', { name: 'Home' }).click();
        await page.locator('dialog[open]', { hasText: 'Leave without saving?' }).waitFor();
    },
    'unsaved-line': async (page) => {
        await page.goto('/admin/navigation', { waitUntil: 'networkidle' });
        await page.goto('/admin/navigation/header?item=new', { waitUntil: 'networkidle' });
        await page.locator('#menu-title').fill('Visit us');
        await page.goBack({ waitUntil: 'networkidle' });
        await page.goForward({ waitUntil: 'networkidle' });
        await page.locator('.unsaved-line', { hasText: 'We kept what you typed.' }).waitFor();
        await page.evaluate(() => window.scrollTo(0, 0));
    },
    preferences: '/admin/preferences',
    extensions: '/admin/extensions',
    components: '/admin/ui',
};

const dialogs = ['intent', 'people-invite', 'protected-give', 'settings-lowering', 'unsaved-question'];

test.beforeEach(async ({ page }) => signIn(page));

for (const [name, path] of Object.entries(screens)) {
    test(name, async ({ page }) => {
        typeof path === 'function' ? await path(page) : await page.goto(path, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        // The pointer stays where signing in clicked: off the page, so nothing is shown hovered.
        await page.mouse.move(0, 0);
        // On a new page, "monospace" is another font until the first full-page screenshot, and code wraps
        // differently: this one, which nobody sees, settles it.
        if (!dialogs.includes(name)) await page.screenshot({ fullPage: true });

        await expect(page).toHaveScreenshot(`${name}.png`, {
            // A dialog covers what's on screen, not the whole page.
            fullPage: !dialogs.includes(name),
            // Home says it in words: the time of day, the week and what waits since when. Lists name
            // their months, which the demo site's posts are in (DemoCalendar keeps their shape).
            mask: [page.locator('time'), page.locator('.home-head, .home-week, .latest, .inbox__text, .inbox__meta, .content-list__group')],
            stylePath: new URL('./screenshot.css', import.meta.url).pathname,
        });
    });
}
