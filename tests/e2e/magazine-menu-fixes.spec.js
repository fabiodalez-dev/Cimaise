// @ts-check
// Regression coverage for two frontend fixes:
//  1) Magazine layout (?template=3): narrowing the window must switch to the
//     mobile columns with every photo in them AND load its images.
//  2) Mobile menu must open to its full height in ONE tap. #mobile-menu is nested
//     inside #main-header, so capping by header.offsetHeight was circular and
//     collapsed the menu to a ~23px sliver; the cap is now anchored to the menu's
//     own top edge.
//
// Read-only: navigates existing public content, performs no admin writes.

import { test, expect } from '@playwright/test';
import { BASE } from './_helpers.js';

// Read-only checks against shared public content; under heavy parallel load
// (other specs creating/deleting albums) a navigation can transiently abort,
// so retry a couple of times before failing.
test.describe.configure({ retries: 2 });

async function firstAlbumPath(page) {
    await page.goto(`${BASE}/`, { waitUntil: 'domcontentloaded' });
    const href = await page.locator('a[href*="/album/"]').first().getAttribute('href').catch(() => null);
    if (!href) return null;
    // strip any existing query so we can append ?template=3
    return href.split('?')[0];
}

test.describe('Magazine responsive variant on resize (?template=3)', () => {
    test('narrowing desktop -> mobile keeps every photo and loads its images', async ({ page }) => {
        const albumPath = await firstAlbumPath(page);
        test.skip(!albumPath, 'no public album available to test the magazine layout');

        await page.setViewportSize({ width: 1440, height: 900 });
        // domcontentloaded, NOT networkidle: the magazine marquee animates
        // continuously (and lenis/analytics keep the connection busy), so
        // networkidle can never settle and the navigation gets aborted.
        const resp = await page.goto(`${albumPath}?template=3`, { waitUntil: 'domcontentloaded' });
        expect(resp?.status()).toBe(200);

        const sheet = page.locator('.series-sheet[data-view="magazine"]');
        await expect(sheet).toBeVisible({ timeout: 10000 });
        const photos = () => sheet.locator('a.pswp-link').evaluateAll((links) =>
            links.map((a) => a.getAttribute('data-image-id')).sort());
        const initial = await photos();
        expect(initial.length).toBeGreaterThan(0);

        // Narrow below the mobile breakpoint: the columns are drawn again, with every photo in them.
        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(() => sheet.evaluate((el) =>
            Number(getComputedStyle(el).getPropertyValue('--cols')) || 1)).toBeLessThanOrEqual(2);
        await expect(sheet).toBeVisible();
        expect(await photos()).toEqual(initial);

        const first = sheet.locator('img').first();
        await first.scrollIntoViewIfNeeded();
        await expect.poll(() => first.evaluate((/** @type {HTMLImageElement} */ img) =>
            img.complete && img.naturalWidth > 0)).toBe(true);
    });

    test('the lightbox follows the order of the album, not of the columns', async ({ page }) => {
        const albumPath = await firstAlbumPath(page);
        test.skip(!albumPath, 'no public album available to test the magazine layout');
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`${albumPath}?template=1`, { waitUntil: 'domcontentloaded' });
        const order = await page.locator('#images-gallery a.pswp-link').evaluateAll((links) =>
            links.map((a) => a.getAttribute('data-image-id')));
        test.skip(order.length < 5, 'needs an album with more photos than columns');
        await page.goto(`${albumPath}?template=3`, { waitUntil: 'load' });
        await page.waitForFunction(() => Boolean(/** @type {any} */ (window).__pswpLightbox));
        await page.locator(`a.pswp-link[data-image-id="${order[0]}"]`).focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('.pswp--open')).toBeVisible();
        const current = () => page.evaluate(() => {
            const slide = /** @type {any} */ (window).__pswpLightbox?.pswp?.currSlide;
            return slide?.data?.element?.getAttribute('data-image-id') ?? null;
        });
        for (const id of order.slice(0, 4)) {
            await expect.poll(current).toBe(id);
            await page.keyboard.press('ArrowRight');
        }
    });
});

test.describe('Mobile menu opens full height in one tap', () => {
    for (const variant of [{ name: 'default', q: '' }, { name: 'modern', q: '?template=modern' }]) {
        test(`menu is not clipped to a sliver (${variant.name})`, async ({ page }) => {
            await page.setViewportSize({ width: 390, height: 844 });
            const resp = await page.goto(`${BASE}/${variant.q}`, { waitUntil: 'domcontentloaded' });
            expect(resp?.status()).toBe(200);

            const toggle = page.locator('#mobile-menu-toggle');
            const menu = page.locator('#mobile-menu');
            await expect(toggle).toBeVisible();

            await toggle.click();
            await page.waitForTimeout(150); // rAF + open transition start

            // Menu is shown and NOT collapsed to the ~23px sliver bug.
            await expect(menu).toBeVisible();
            await expect(toggle).toHaveAttribute('aria-expanded', 'true');
            const offset = await menu.evaluate((el) => el.offsetHeight);
            expect(offset).toBeGreaterThan(100);

            // A second tap closes it (clean toggle).
            await toggle.click();
            await page.waitForTimeout(400);
            const closed = await menu.evaluate(
                (el) => el.classList.contains('hidden') || el.style.maxHeight === '0px'
            );
            expect(closed).toBe(true);
            await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        });
    }
});
