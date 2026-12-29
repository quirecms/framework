/*
 * Before unsaved.spec.mjs: requests about a person take a protected permission, which nobody has on the demo site,
 * so Ada gives it to herself. It signs her out everywhere, so it can't run beside tests that are signed in as her.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

test('Ada may answer requests about people', async ({ page, context }) => {
    await signIn(page);

    if ((await page.goto('/admin/personal-data/new')).status() === 403) {
        await page.goto('/admin/roles/protected/quire.personal_data.manage/give');
        await page.locator('#protected-me').check();
        await page.locator('main .protected__form input[type=password]').fill('correct-horse-42');
        await Promise.all([
            page.waitForResponse((response) => response.request().method() === 'POST' && response.status() < 400),
            page.locator('main .protected__form button[type=submit]').click(),
        ]);
        await context.clearCookies();
        await signIn(page);
    }

    expect((await page.goto('/admin/personal-data/new')).status()).toBe(200);
});
