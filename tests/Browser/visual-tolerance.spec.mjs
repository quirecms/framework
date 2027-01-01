/*
 * The screenshot comparison can fail: changes it must catch, made to the Extensions screen in the browser,
 * each of which makes it fail (measured: one letter for another 9 pixels, a hovered button about 210, a word
 * about 190 to 270, a row missing about 30,000 to 40,000; the limit is 5). The least that differs still passes:
 * an "l" for an "i" is 2 pixels, an "h" for an "n" 3 to 4. A tolerance that lets one of these through (as 1% of
 * the page once let a whole new card and a whole new tab through) fails this file.
 * Never run while updating screenshots: it would write them.
 */
import { test, expect } from '@playwright/test';
import { signIn } from './sign-in.mjs';

const changes = {
    'a row missing': async (page) => page.evaluate(() => document.querySelectorAll('.extensions-table__row')[1].remove()),
    'a word changed': async (page) => page.evaluate(() => {
        const cell = document.querySelector('.extensions-table__row td');
        cell.textContent = cell.textContent.replace('This', 'That');
        if (!cell.textContent.includes('That')) throw new Error('No such word in the row.');
    }),
    'a button left hovered': async (page) => page.locator('.extensions-table .q-btn').first().hover(),
    'a letter changed': async (page) => page.evaluate(() => {
        // The smallest text of the row: one letter of it, as a release that changed one digit once passed
        const text = document.querySelector('.extensions-table__row .q-btn').firstChild;
        const changed = text.textContent.replace('on', 'en');
        if (changed === text.textContent) throw new Error('No such letter in the button.');
        text.textContent = changed;
    }),
};

test.beforeEach(async ({ page }, testInfo) => {
    test.skip(testInfo.config.updateSnapshots !== 'none' && testInfo.config.updateSnapshots !== 'missing', 'It would write the screenshots it changes.');
    await signIn(page);
});

for (const [name, change] of Object.entries(changes)) {
    test(`the comparison catches ${name}`, async ({ page }, testInfo) => {
        // Touch screens show no hover.
        test.skip(name.includes('hovered') && testInfo.project.use.hasTouch === true, 'No hover on a touch screen.');
        await page.goto('/admin/extensions', { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);
        await page.mouse.move(0, 0);
        await change(page);

        let caught = null;

        try {
            await expect(page).toHaveScreenshot('extensions.png', {
                fullPage: true,
                mask: [page.locator('time'), page.locator('.home-head, .home-week, .latest, .inbox__text, .inbox__meta, .content-list__group')],
                stylePath: new URL('./screenshot.css', import.meta.url).pathname,
                timeout: 3000,
            });
        } catch (error) {
            caught = error;
        }

        expect(caught, `${name} passed as the approved screenshot`).not.toBeNull();
        expect(String(caught?.message)).toMatch(/pixels? .*(are|is) different/);
    });
}
