// @ts-check
import { test, expect } from '@playwright/test';
import { BASE } from './_helpers.js';

test.use({ serviceWorkers: 'block' });

/** @param {import('@playwright/test').Page} page */
async function openAlbum(page) {
    await page.route('**/api/analytics/track', route => route.fulfill({status:204}));
    await page.goto(BASE + '/galleries?sort=published_asc');
    const hrefs = await page.locator('main a[href*="/album/"]').evaluateAll(links =>
        [...new Set(links.map(link => /** @type {HTMLAnchorElement} */ (link).href))]);
    const options = page.locator('#template-switcher .tpl-switch');
    for (const href of hrefs) {
        await page.goto(href);
        if (await options.count() >= 2 && await page.locator('#images-gallery img').count()) break;
    }
    await expect(options.first()).toBeAttached();
}

test('layout picker supports keyboard selection and a failed request keeps the working gallery', async ({ page }) => {
    await page.setViewportSize({width:390, height:844});
    await openAlbum(page);
    const trigger = page.locator('.layout-trigger');
    await expect(trigger).toBeVisible();
    await trigger.click();
    const dialog = page.locator('#template-switcher');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(trigger).toBeFocused();
    await trigger.click();
    const choice = page.locator('.tpl-switch[aria-pressed=false]').first();
    const id = await choice.getAttribute('data-template-id');
    const label = await choice.innerText();
    await choice.press('Enter');
    await expect(dialog).toBeHidden();
    await expect(trigger).toContainText(label);
    expect(new URL(page.url()).searchParams.get('template')).toBe(id);
    const gallery = page.locator('#images-gallery');
    await expect(gallery).toHaveCount(1);
    await expect(gallery).not.toHaveClass(/tpl-switching/);
    const first = await gallery.locator('img').first().elementHandle();
    await page.route('**/api/gallery/template?**', route => route.fulfill({status:503, body:'Unavailable'}));
    await trigger.click();
    await choice.click();
    await expect(page.locator('.layout-feedback')).not.toBeEmpty();
    await expect(trigger).toContainText(label);
    expect(await first.evaluate(el => el.isConnected)).toBe(true);
    await expect(trigger).not.toHaveAttribute('aria-busy','true');
    await expect(page.locator('.tpl-switch[aria-pressed=true]')).toHaveCount(1);
});

test('every gallery layout keeps the same photos across live switches and viewport changes', async ({ page }) => {
    test.setTimeout(180000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await openAlbum(page);
    const trigger = page.locator('.layout-trigger');
    const gallery = page.locator('#images-gallery');
    const choices = page.locator('#template-switcher .tpl-switch');
    const ids = await choices.evaluateAll(buttons => buttons.map(b => b.getAttribute('data-template-id')));
    expect(ids.length).toBeGreaterThan(1);
    const photos = () => gallery.locator('a.pswp-link').evaluateAll(links =>
        links.map(a => a.getAttribute('data-image-id')).sort());
    const initial = await photos();
    expect(initial.length).toBeGreaterThan(0);
    expect(new Set(initial).size).toBe(initial.length);
    for (const id of ids) {
        const button = page.locator('.tpl-switch[data-template-id="' + id + '"]');
        await test.step((await button.textContent()).trim(), async () => {
            await trigger.click();
            await button.click();
            await expect(button).toHaveAttribute('aria-pressed', 'true', {timeout:20000});
            await expect(trigger).not.toHaveAttribute('aria-busy','true');
            await expect(gallery).toHaveCount(1);
            await expect(gallery.locator('.series-sheet')).toBeVisible();
            for (const width of [1440,820,390]) {
                await page.setViewportSize({width,height:844});
                await expect.poll(photos).toEqual(initial);
                await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
                await expect(gallery.locator('a.pswp-link:visible')).toHaveCount(initial.length);
            }
            const first = gallery.locator('a.pswp-link').first();
            const href = await first.getAttribute('href');
            await first.click();
            await expect(page.locator('.pswp--open')).toBeVisible();
            await expect.poll(() => page.evaluate(() => window.__pswpLightbox?.pswp?.currSlide?.data.src)).toBe(new URL(href, page.url()).href);
            await page.keyboard.press('Escape');
            await expect(page.locator('.pswp--open')).toHaveCount(0);
        });
    }
    expect(errors).toEqual([]);
});
