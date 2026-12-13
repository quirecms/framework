import { test } from '@playwright/test';
import { mkdir, rmdir, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const turn = join(tmpdir(), 'quire-browser-sign-in');

/**
 * Runs one sign-in at a time across all workers. Every test signs in as the same account from the same
 * address, and the site's sign-in throttling refuses an account's attempts beyond the first few that are
 * in flight at once, as it should: taking turns keeps the tests independent of each other and of how many
 * run in parallel. Each test still gets a session of its own.
 */
export async function oneAtATime(signIn) {
    for (const started = Date.now(); ; ) {
        try {
            await mkdir(turn);
            break;
        } catch (error) {
            if (error.code !== 'EEXIST') throw error;
            // A turn left behind by a worker that stopped mid-sign-in is over after 30 s
            const left = await stat(turn).catch(() => null);
            if (left && Date.now() - left.mtimeMs > 30_000) await rmdir(turn).catch(() => {});
            if (Date.now() - started > 60_000) throw new Error('Waited a minute for a turn to sign in.');
            await new Promise((resolve) => setTimeout(resolve, 50));
        }
    }
    try {
        return await signIn();
    } finally {
        await rmdir(turn).catch(() => {});
    }
}

/** Signs in as the demo site's admin (see bin/console quire:demo:seed). */
export async function signIn(page) {
    // Waiting for a turn, up to a minute, isn't the test being slow
    test.setTimeout(test.info().timeout + 60_000);
    await page.goto('/login');
    await page.fill('#username', 'ada');
    await page.fill('#password', 'correct-horse-42');
    await oneAtATime(() => Promise.all([page.waitForURL(/\/(admin)?$/), page.click('form:has(#password) button[type=submit]')]));
}
