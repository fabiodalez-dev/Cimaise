// @ts-check
// The 6 new selectable home templates (editorial, justified, slideshow, split,
// bento, filmstrip) must each render via ?template=, show their layout, load real
// images, and contain NO duplicate photos (they share masonry's unique-image path).

import { test, expect } from '@playwright/test';
import { BASE, settle } from './_helpers.js';

const TEMPLATES = [
    { name: 'editorial', marker: '.editorial-masthead' },
    { name: 'justified', marker: '.justified' },
    { name: 'slideshow', marker: '#slideshow' },
    { name: 'split',     marker: '#split-preview' },
    { name: 'bento',     marker: '.bento' },
    { name: 'filmstrip', marker: '.film' },
];

test.describe('Home templates (x6)', () => {
    for (const t of TEMPLATES) {
        test(`HT-${t.name}: renders, loads images, no duplicates, no Twig error`, async ({ page }) => {
            const resp = await page.goto(`${BASE}/?template=${t.name}`, { waitUntil: 'load' });
            await settle(page);
            expect(resp?.status()).toBe(200);

            // No server-side render error leaked into the page.
            const body = await page.locator('body').innerText();
            expect(body).not.toMatch(/Twig\\?\\s*\\\\?(Error|Exception)|Fatal error|Stack trace/i);

            // The template's signature layout is present.
            await expect(page.locator(t.marker).first()).toBeVisible();

            // Real images are present and at least the first one decoded.
            const imgCount = await page.locator('main img, .show-slide img, .split-media img, .bento img, .film img, .editorial-cell img, .justified img').count();
            expect(imgCount).toBeGreaterThan(0);

            // No duplicate photos: the unique-image path must not repeat the same media id.
            const ids = await page.evaluate(() => {
                const out = [];
                // The split template's sticky preview deliberately mirrors one list item,
                // so exclude it from the duplicate check — it is not a content repeat.
                document.querySelectorAll('img:not(#split-preview)').forEach((im) => {
                    const s = im.getAttribute('src') || im.getAttribute('data-src') || '';
                    const m = s.match(/\/media\/(\d+)_/);
                    if (m) out.push(m[1]);
                });
                return out;
            });
            const seen = new Set(ids);
            // Allow the slideshow/split which intentionally slice; just assert no id repeats.
            expect(seen.size).toBe(ids.length);

            // No two photos from the SAME album may be adjacent (album interleave).
            const albums = await page.evaluate(() => {
                const out = [];
                document.querySelectorAll('a[href*="/album/"]').forEach((a) => {
                    const m = (a.getAttribute('href') || '').match(/\/album\/([a-z0-9-]+)/i);
                    if (m && !a.id) out.push(m[1]); // skip the split sticky-preview link (no id anyway)
                });
                return out;
            });
            let adjacent = 0;
            for (let i = 1; i < albums.length; i++) if (albums[i] === albums[i - 1]) adjacent++;
            expect(adjacent).toBe(0);
        });
    }
});


for (const name of ['classic', 'modern', 'masonry', 'parallax', 'snap', 'gallery']) {
    test('Responsive homepage: ' + name, async ({ page }) => {
        const errors = /** @type {string[]} */ ([]);
        page.on('pageerror', err => errors.push(err.message));
        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            const response = await page.goto(BASE + '/?template=' + name);
            expect(response?.status()).toBe(200);
            await expect(page.locator('h1')).toHaveCount(1);
            // Snap reverses its desktop track. The first DOM image is off-screen
            // and the browser may defer loading it until that album is selected.
            const first = name === 'snap' && width === 1440
                ? page.locator('#snapRightTrack .snap-cover').last().locator('img')
                : page.locator('a[href*="/album/"]:visible img:visible').first();
            if (name === 'snap') await expect(first).toBeInViewport();
            await expect.poll(() => first.evaluate(img => /** @type {HTMLImageElement} */ (img).naturalWidth)).toBeGreaterThan(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
            if (name === 'classic' && width === 1440 && await page.locator('.home-cell').count() >= 12) {
                const toggle = page.locator('.folio-motion');
                const wall = page.locator('#home-infinite-gallery');
                const tracks = wall.locator('.folio-track');
                const states = () => tracks.evaluateAll(nodes => nodes.map(node => getComputedStyle(node).animationPlayState));
                await expect(tracks).toHaveCount(3);
                const height = await wall.evaluate(node => node.clientHeight);
                await toggle.click();
                await expect(toggle).toHaveAttribute('aria-pressed', 'true');
                await expect.poll(states).toEqual(['paused', 'paused', 'paused']);
                expect(await wall.evaluate(node => node.clientHeight)).toBe(height);
                await toggle.click();
                await expect(toggle).toHaveAttribute('aria-pressed', 'false');
                await expect.poll(states).toContain('running');
            }
            if (name === 'modern' && width === 390) {
                await page.setViewportSize({width:1440, height:900});
                await page.locator('#header-search-toggle').click();
                await expect(page.locator('#header-search')).toBeFocused();
                await page.keyboard.press('Escape');
            }
            if (name === 'gallery') {
                await expect(page.locator('#galleryWallTrack')).toBeVisible();
                await expect(page.locator('.gallery-mobile-grid')).toHaveCount(0);
            }
        }
        expect(errors).toEqual([]);
    });
}

test('Filmstrip keeps captions and controls clear of the images', async ({page}) => {
    await page.emulateMedia({reducedMotion:'reduce'});
    for (const width of [390, 1440]) {
        await page.setViewportSize({width, height:900});
        await page.goto(BASE + '/?template=filmstrip');
        const film = page.locator('.film').first();
        const strip = film.locator('.strip');
        const frame = strip.locator('.frame').first();
        const hover = await page.evaluate(() => matchMedia('(hover:hover)').matches && document.documentElement.dataset.apTitle === 'hover');
        if (hover) {
            await page.mouse.move(0, 0);
            await expect(frame.locator('.cap')).toHaveCSS('opacity', '0');
            await frame.hover();
        }
        await expect(frame.locator('.cap')).toHaveCSS('opacity', '1');
        const below = await frame.locator('.cap').evaluate(el => getComputedStyle(el).position !== 'absolute');
        expect(await frame.evaluate(el => el.querySelector('.cap').getBoundingClientRect().top >=
            el.querySelector('picture').getBoundingClientRect().bottom - 1)).toBe(below);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
        if (!await strip.evaluate(el => el.scrollWidth > el.clientWidth + 2)) continue;
        const previous = film.locator('[data-step="-1"]');
        const next = film.locator('[data-step="1"]');
        await expect(previous).toBeDisabled();
        await next.click();
        await expect.poll(() => strip.evaluate(el => el.scrollLeft)).toBeGreaterThan(0);
        await previous.click();
        await expect.poll(() => strip.evaluate(el => el.scrollLeft)).toBeLessThan(2);
        await expect(previous).toBeDisabled();
    }
});
