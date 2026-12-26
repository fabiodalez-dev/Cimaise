// Run against the seeded test installation with the bundled templates enabled.
// Only session previews are created. No settings are published.
import { test, expect } from '@playwright/test';
import { adminLogin, BASE } from './_helpers.js';

test.use({serviceWorkers: 'block'});

const families = {home: 12, archive: 11, page: 10, photo: 15};
for (const [family, count] of Object.entries(families)) {
    test('Private responsive previews for ' + family, async ({page}) => {
        test.setTimeout(180000);
        await page.route('**/api/analytics/track*', route => route.fulfill({status: 204}));
        await adminLogin(page);
        const editor = BASE + '/admin/appearance?family=' + family;
        await page.goto(editor);
        const models = await page.locator('#ap-model option:not([value=all])').evaluateAll(options => options.map(o => o.value));
        expect(models).toHaveLength(count);
        for (const model of models) {
            await test.step(model, async () => {
                await page.goto(editor + '&model=' + model + (family === 'page' ? '&pair=quiet-masonry' : ''));
                const frame = page.frameLocator('.ap-canvas iframe');
                const target = family === 'photo' ? '#images-gallery' : 'html';
                await expect(frame.locator(target)).toHaveAttribute(family === 'photo' ? 'data-photo-model' : 'data-model', model);
                if (family === 'page') await expect(frame.locator('#images-gallery')).toHaveAttribute('data-photo-model','quiet-masonry');
                const previous = await page.locator('#ap-open').getAttribute('href');
                const gap = page.locator('[name="options[gap]"]');
                // Full-screen homes show one photo at a time: they offer no gap.
                const hasGap = await gap.count() > 0;
                expect(hasGap).toBe(!['snap','slideshow'].includes(model));
                if (hasGap) {
                    await gap.evaluate(el => {el.closest('details').open = true;});
                    await gap.fill('13');
                    await page.selectOption('#ap-device','Mobile');
                    await page.locator('[name="options[gapMobile]"]').fill('7');
                } else {
                    await page.selectOption('#ap-size','390');
                    await page.waitForTimeout(1600); // the same look is not sent twice within 1.5 s
                }
                await page.locator('#ap-after').click();
                await expect(page.locator('#ap-open')).not.toHaveAttribute('href',previous);
                if (hasGap) await expect(frame.locator(target)).toHaveAttribute('data-ap-gap','7');
                await page.waitForFunction(() => {
                    const f = document.querySelector('.ap-canvas iframe');
                    return !f.hasAttribute('aria-busy') && f.contentDocument?.URL === f.src &&
                        f.contentDocument.readyState === 'complete';
                });
                await expect.poll(() => page.locator('.ap-canvas iframe').evaluate(f => {
                    const el = f.contentDocument.documentElement;
                    return el.scrollWidth - el.clientWidth;
                })).toBeLessThanOrEqual(0);
                await page.selectOption('#ap-size','1440');
                if (hasGap) await expect(frame.locator(target)).toHaveAttribute('data-ap-gap','13');
                if (family === 'page' || family === 'photo') {
                    await expect(frame.locator('.series-link[data-image-id]').first()).toBeAttached();
                    const ids = await frame.locator('.series-link[data-image-id]').evaluateAll(links => links.map(a => a.dataset.imageId));
                    expect(ids.length).toBeGreaterThan(0);
                    expect(new Set(ids).size).toBe(ids.length);
                }
            });
        }
    });
}
