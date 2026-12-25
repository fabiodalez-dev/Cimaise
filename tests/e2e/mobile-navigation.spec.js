// @ts-check
import { test, expect } from '@playwright/test';
import { BASE } from './_helpers.js';

test.use({ hasTouch: true, viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
test.beforeEach(async ({ page }) => {
    await page.route('**/api/analytics/track*', route => route.fulfill({ status: 204 }));
});

for (const template of ['classic', 'modern']) {
    test(`mobile menu on ${template} handles quick taps and rotation`, async ({ page }) => {
        await page.goto(BASE + '/?template=' + template);
        const toggle = page.locator('#mobile-menu-toggle');
        const menu = page.locator('#mobile-menu');
        await toggle.tap();
        await expect(menu).toBeVisible();
        await toggle.tap();
        await toggle.tap();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator('html')).toHaveClass(/mobile-menu-open/);
        await page.setViewportSize({ width: 844, height: 390 });
        if (template === 'modern') {
            await expect(menu).toBeHidden();
            await expect(toggle).toHaveAttribute('aria-expanded', 'false');
            await expect(page.locator('html')).not.toHaveClass(/mobile-menu-open/);
        } else {
            await expect(menu).toBeVisible();
            await expect.poll(() => menu.evaluate(el => el.getBoundingClientRect().bottom))
                .toBeLessThanOrEqual(390);
        }
        await page.setViewportSize({ width: 320, height: 568 });
        await page.locator('#mobile-search-toggle').tap();
        await expect(menu).toBeHidden();
        await expect(page.locator('html')).not.toHaveClass(/mobile-menu-open/);
        await expect(page.locator('#header-search')).toBeFocused();
        await expect(page.locator('#header-search')).toBeInViewport({ ratio: 1 });
    });
}

test('parallax survives repeated mobile orientation changes', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(BASE + '/?template=parallax');
    const cover = page.locator('[data-parallax-card] img').first();
    await expect(cover).toBeVisible();
    for (const [width, height] of [[844, 390], [320, 568], [844, 390], [390, 844]]) {
        await page.setViewportSize({ width, height });
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBe(width);
        await expect(cover).toBeVisible();
    }
    expect(errors).toEqual([]);
});
