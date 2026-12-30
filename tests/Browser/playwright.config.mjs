/*
 * Browser tests of a running Quire site with the demo data (bin/console quire:demo:seed). The screenshots
 * show the site on Monday 15 June 2026: start it at that date, then seed it, then run them in the Playwright
 * image, on the Compose network, as CI does (.github/workflows/ci.yaml):
 *
 *     QUIRE_CLOCK_OFFSET=$(( $(date -d '2026-06-15T12:00:00+02:00' +%s) - $(date +%s) )) docker compose up --wait php worker
 *     docker run --rm --network quire_default -e QUIRE_CHECK_SERVER=php -v "$PWD/tests/Browser:/work" -w /work \
 *         mcr.microsoft.com/playwright:v1.55.1-noble sh -c 'npm ci && npx playwright test'
 *
 * Add --update-snapshots=all to approve new screenshots after a deliberate change of the design (without
 * "=all", only those that differ by more than the tolerance are replaced), on a freshly seeded demo site:
 * the browser flows change its data (e.g. Home's count of what waits), so screenshots taken after them
 * are wrong. Look at each one before committing it. visual-tolerance.spec.mjs is skipped then.
 */
import { defineConfig } from '@playwright/test';

const base = process.env.QUIRE_CHECK_BASE ?? 'https://quire.localhost';
const server = process.env.QUIRE_CHECK_SERVER;

export default defineConfig({
    testDir: '.',
    // One image per screen and variant, the same on every machine: they're taken in the same image.
    snapshotPathTemplate: '{testDir}/screenshots/{arg}-{projectName}{ext}',
    fullyParallel: true,
    retries: 0,
    reporter: [['list']],
    expect: {
        // At most 5 pixels may differ: screens taken again on a fresh demo site at the fixed date differ by
        // none, and the smallest change the comparison must catch (a digit of a small text: a version one
        // lower is 8 to 11; visual-tolerance.spec.mjs checks it does). 50 let a changed word through;
        // a share of the page (1%) once let a whole new card and a whole new tab through.
        toHaveScreenshot: { maxDiffPixels: 5, animations: 'disabled', caret: 'hide' },
    },
    use: {
        baseURL: base,
        ignoreHTTPSErrors: true,
        launchOptions: { args: server ? [`--host-resolver-rules=MAP ${new URL(base).hostname} ${server}`] : [] },
    },
    projects: [
        { name: 'light', testIgnore: /flows|together|unsaved/, use: { viewport: { width: 1280, height: 900 }, colorScheme: 'light' } },
        { name: 'dark', testIgnore: /flows|together|unsaved/, use: { viewport: { width: 1280, height: 900 }, colorScheme: 'dark' } },
        { name: 'phone', testIgnore: /flows|together|unsaved/, use: { viewport: { width: 390, height: 844 }, colorScheme: 'light', isMobile: true, hasTouch: true } },
        // The flows change the demo site, so they run after the screenshots were compared with it. Run them
        // again on a fresh demo site.
        { name: 'flows', testMatch: /(^|\/)flows\.spec\.mjs$/, dependencies: ['light', 'dark', 'phone'], use: { viewport: { width: 1280, height: 900 }, colorScheme: 'light' } },
        { name: 'phone-flows', testMatch: /phone-flows\.spec\.mjs/, dependencies: ['flows'], use: { viewport: { width: 390, height: 844 }, colorScheme: 'light', isMobile: true, hasTouch: true } },
        // Two people editing one item at once: it publishes, so after everything else.
        { name: 'together', testMatch: /together\.spec\.mjs/, dependencies: ['phone-flows'], use: { viewport: { width: 1280, height: 900 }, colorScheme: 'light' } },
        // Leaves people, menus and roles as they were, but saves a few of them on the way.
        { name: 'unsaved-setup', testMatch: /unsaved\.setup\.mjs/, dependencies: ['together'], use: { viewport: { width: 1280, height: 900 } } },
        { name: 'unsaved', testMatch: /unsaved\.spec\.mjs/, dependencies: ['unsaved-setup'], use: { viewport: { width: 1280, height: 900 }, colorScheme: 'light' } },
    ],
});
