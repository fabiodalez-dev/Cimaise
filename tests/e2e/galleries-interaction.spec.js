// @ts-check
// Read-only checks on the public pages: links, filters, search and lightbox.
import { test, expect } from '@playwright/test';
import { BASE } from './_helpers.js';

test.use({ serviceWorkers: 'block' });

test('album cards are real links and closed filters are out of the tab order', async ({ page }) => {
    await page.goto(`${BASE}/galleries`);
    const links = page.locator('main a[href*="/album/"], #galleries-grid a[href*="/album/"]');
    test.skip(!(await links.count()), 'needs a published album');
    expect(await page.locator('a a, a button, button a').count()).toBe(0);

    const toggle = page.locator('[aria-controls="filters-grid"]');
    if (await toggle.count()) {
        const inert = () => page.locator('#filters-grid').evaluate((el) => /** @type {HTMLElement} */ (el).inert);
        expect(await inert()).toBe(true);
        await toggle.focus();
        await page.keyboard.press('Enter');
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(await inert()).toBe(false);
        await expect(page.locator('#clear-filters')).toHaveCount(1);
    }
});

test('the search text is shown as text', async ({ page }) => {
    const text = '<img src=x data-injected>';
    await page.goto(`${BASE}/galleries?search=${encodeURIComponent(text)}`);
    await page.waitForTimeout(1500);
    await expect(page.locator('[data-injected]')).toHaveCount(0);
});

test('a suggestion survives a slow press', async ({ page }) => {
    await page.goto(`${BASE}/galleries`);
    const toggle = page.locator('#header-search-toggle');
    test.skip(!(await page.locator('a[href*="/album/"]').count()) || !(await toggle.isVisible()), 'needs an album and the inline search');
    const title = await page.locator('a[href*="/album/"]').first().evaluate((a) => {
        const card = a.closest('[data-album-slug], article, .album-card') || a;
        return (card.querySelector('h2, h3')?.textContent || a.textContent || '').trim();
    });
    await toggle.click();
    await page.locator('#header-search').pressSequentially(title.slice(0, 4));
    const hit = page.locator('#header-search-suggestions [data-album-slug]').first();
    await hit.waitFor();
    const slug = await hit.getAttribute('data-album-slug');
    await hit.hover();
    await page.mouse.down();
    await page.waitForTimeout(500);
    await page.mouse.up();
    await page.waitForURL((url) => url.pathname.endsWith(`/album/${slug}`));
});

for (const width of [375, 820, 1440]) {
    test(`every photo opens itself in the lightbox at ${width}px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(`${BASE}/galleries`);
        const albums = await page.locator('a[href*="/album/"]').evaluateAll((as) => [...new Set(as.map((a) => /** @type {HTMLAnchorElement} */ (a).href))]);
        test.skip(!albums.length, 'needs a published album');
        for (const url of albums.slice(0, 4)) {
            await page.goto(url);
            await page.waitForTimeout(1200);
            const tiles = page.locator('a.pswp-link[data-image-id]');
            const count = await tiles.count();
            for (const i of new Set([0, Math.floor(count / 2), count - 1])) {
                if (i < 0 || i >= count) continue;
                const opened = await tiles.nth(i).evaluate(async (a) => {
                    /** @type {HTMLElement} */ (a).click();
                    for (let n = 0; n < 60 && !(/** @type {any} */ (window).pswp?.currSlide); n++) await new Promise((r) => setTimeout(r, 50));
                    const pswp = /** @type {any} */ (window).pswp || /** @type {any} */ (window).__pswpLightbox?.pswp;
                    const got = pswp?.currSlide?.data?.src;
                    pswp?.close();
                    await new Promise((r) => setTimeout(r, 600));
                    return { got, want: /** @type {HTMLAnchorElement} */ (a).href };
                });
                expect(new URL(opened.got, url).href, `${url} tile ${i}`).toBe(opened.want);
            }
        }
    });
}
