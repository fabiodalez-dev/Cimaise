// @ts-check
// Published visual album layouts (issue #158) on the public album page.
//
// Covers what unit tests cannot: the real Apache + page cache + HTML cache
// stack, the lightbox, and the password / NSFW gates. Layouts are written
// through tests/e2e/fixtures/album-layout.php (AlbumLayoutService) until the
// admin save endpoints land.
import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    BASE, adminCsrf, createAlbum, deleteAlbum, publishAlbum, requireServer, requireAdmin, header,
} from './_helpers.js';
import { uploadImages } from './_upload-helpers.js';

// Same QueryCache backend as the web server (file), see the fixture header.
const PHP_ARGS = ['-d', 'apc.enabled=0'];
const FIXTURE = path.join(path.dirname(fileURLToPath(import.meta.url)), 'fixtures', 'album-layout.php');

/** @returns {{revision: number, order: number[]}} */
function layout(albumId, action) {
    const out = execFileSync('php', [...PHP_ARGS, FIXTURE, String(albumId), action], { encoding: 'utf8' });
    return JSON.parse(out.trim().split('\n').pop() || '{}');
}

/** Cookie-less GET, as a first-time anonymous visitor. */
async function anon(browser, urlPath) {
    const ctx = await browser.newContext();
    try {
        const r = await ctx.request.get(`${BASE}${urlPath}`, { failOnStatusCode: false });
        return { status: r.status(), cache: header(r, 'x-cimaise-cache'), body: await r.text() };
    } finally {
        await ctx.close();
    }
}

/** Set a setting through SettingsService; returns the previous value. */
function setSetting(key, value) {
    const out = execFileSync('php', [...PHP_ARGS, FIXTURE, 'setting', key, JSON.stringify(value)], { encoding: 'utf8' });
    return JSON.parse(out.trim().split('\n').pop() || '{}').previous;
}

const imageIds = (html) => [...html.matchAll(/data-image-id="(\d+)"/g)].map((m) => Number(m[1]));

/** Gallery markup without per-request noise (nonces, CSRF, cache-busting). */
function galleryMarkup(html) {
    const start = html.indexOf('id="images-gallery"');
    expect(start, 'gallery container present').toBeGreaterThan(-1);
    return html.slice(start, html.indexOf('</main>', start) > -1 ? html.indexOf('</main>', start) : undefined)
        .replace(/nonce="[^"]*"/g, '')
        .replace(/name="csrf" value="[^"]*"/g, '')
        .replace(/[?&]v=[\w.-]+/g, '');
}

test.describe.serial('Visual album layouts on the public page', () => {
    let page;
    const album = { id: 0, slug: '', images: /** @type {number[]} */ ([]) };
    let baseline = '';
    // LAY-04 checks the ImageGallery JSON-LD, which an install (or another
    // spec) may have switched off: pin it on for this file, restore after.
    let schemaBefore;

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await requireServer(test, page);
        await requireAdmin(test, page);
        schemaBefore = setSetting('seo.schema_enabled', true);
        const created = await createAlbum(page, `LAY ${Date.now()}`);
        album.id = created.id ?? 0;
        album.slug = created.slug ?? '';
        if (album.id) {
            // 8 photos: the remaining grid (2 columns) then holds 5 photos, i.e.
            // two full rows plus a lone last row.
            album.images = await uploadImages(page, album.id, 8, { labelPrefix: 'lay' });
            await publishAlbum(page, album.id);
        }
    });

    test.afterAll(async () => {
        try {
            if (album.id) {
                layout(album.id, 'clear');
                await deleteAlbum(page, album.id);
            }
        } finally {
            if (schemaBefore !== undefined) setSetting('seo.schema_enabled', schemaBefore);
            await page.close();
        }
    });

    test('LAY-01: an album without a layout keeps the default gallery', async ({ browser }) => {
        test.skip(!album.id || album.images.length < 8, 'album setup failed');
        const r = await anon(browser, `/album/${album.slug}`);
        expect(r.status).toBe(200);
        expect(r.body).not.toContain('album-layout');
        expect(imageIds(r.body)).toEqual(album.images);
        baseline = galleryMarkup(r.body);
    });

    test('LAY-02: the cookie-less album page is served from the HTML cache', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        await anon(browser, `/album/${album.slug}`);
        const r = await anon(browser, `/album/${album.slug}`);
        expect(r.status).toBe(200);
        expect(r.cache).toBe('hit');
    });

    test('LAY-03: a draft stays private', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        layout(album.id, 'draft');
        for (const url of [`/album/${album.slug}`, `/album/${album.slug}?layout_preview=draft`]) {
            const r = await anon(browser, url);
            expect(r.status).toBe(200);
            expect(r.body, url).not.toContain('LAYOUT-E2E-TEXT');
            expect(r.body, url).not.toContain('album-layout');
        }
    });

    test('LAY-04: publishing shows the layout at once, bypassing every cache', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        const { order } = layout(album.id, 'publish');
        const r = await anon(browser, `/album/${album.slug}`);
        expect(r.status).toBe(200);
        expect(r.cache, 'stale HTML cache served after publish').not.toBe('hit');
        expect(r.body).toContain('data-layout="album_blocks"');
        expect(imageIds(r.body)).toEqual(order);
        // Text is plain text: markup is escaped, never rendered.
        expect(r.body).toContain('LAYOUT-E2E-TEXT &lt;b&gt;not html&lt;/b&gt;');
        // Configurable remaining grid (2 columns, 12px gap).
        expect(r.body).toMatch(/data-layout-remaining>\s*<div class="album-layout-grid" style="--block-gap: 12px; --block-columns: 2"/);
        // Structured data lists the displayed photos, in the displayed order.
        const ld = [...r.body.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/g)]
            .map((m) => m[1]).find((s) => s.includes('ImageGallery'));
        expect(ld, 'ImageGallery JSON-LD present').toBeTruthy();
        const gallery = JSON.parse(String(ld));
        const ldIds = gallery.image.map((img) => Number(String(img.contentUrl).match(/\/media\/(\d+)_/)?.[1] ?? 0));
        expect(ldIds).toEqual(order);
        // Rows are sized by aspect ratio: every cell of a full row grows, only
        // the lone last row (5 remaining photos in 2 columns) keeps its width.
        const remaining = r.body.slice(r.body.indexOf('data-layout-remaining'));
        const rows = remaining.split('class="album-layout-row').slice(1);
        expect(rows.length).toBe(3);
        expect(rows.filter((row) => row.startsWith(' album-layout-row--lone')).length).toBe(1);
        const grows = [...remaining.matchAll(/class="album-layout-cell" style="flex-grow: ([^"]*)"/g)].map((m) => m[1]);
        expect(grows.length).toBe(5);
        expect(grows.slice(0, 4).every((g) => Number(g) > 0), `full-row flex-grow: ${grows}`).toBe(true);
        expect(grows[4]).toBe('0');
        expect(r.body, 'a cell got no width share').not.toMatch(/sizes="[^"]*, 1vw"/);
        // Once rebuilt, the layout page itself is cacheable again.
        const again = await anon(browser, `/album/${album.slug}`);
        expect(again.body).toContain('data-layout="album_blocks"');
    });

    test('LAY-05: the lightbox follows the layout order', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        const p = await ctx.newPage();
        try {
            await p.goto(`${BASE}/album/${album.slug}`, { waitUntil: 'load' });
            const links = p.locator('#images-gallery a.pswp-link');
            const expected = await links.evaluateAll((as) => as.map((a) => Number(a.getAttribute('data-image-id'))));
            expect(expected.length).toBe(album.images.length);
            // The lightbox may load another variant (avif/webp) than the link
            // href, so compare the image id encoded in /media/<id>_<variant>.
            const active = p.locator('.pswp__item[aria-hidden="false"] img.pswp__img').last();
            const activeId = async () => Number(((await active.getAttribute('src')) || '').match(/\/media\/(\d+)_/)?.[1] ?? 0);
            await links.first().click();
            const seen = [];
            for (let i = 0; i < expected.length; i++) {
                await expect.poll(activeId, { timeout: 10000 }).toBe(expected[i]);
                seen.push(await activeId());
                await p.keyboard.press('ArrowRight');
            }
            expect(seen).toEqual(expected);
        } finally {
            await ctx.close();
        }
    });

    test('LAY-06: a ?template= override does not bypass the layout', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        const r = await anon(browser, `/album/${album.slug}?template=1`);
        expect(r.status).toBe(200);
        expect(r.body).toContain('data-layout="album_blocks"');
    });

    test('LAY-07: the admin edit page warns that templates are not used', async () => {
        test.skip(!album.id, 'album setup failed');
        await page.goto(`${BASE}/admin/albums/${album.id}/edit`, { waitUntil: 'load' });
        await expect(page.locator('[data-visual-layout-notice]')).toBeVisible();
    });

    test('LAY-07b: a layout that renders nothing shows the empty state, a text-only one does not', async ({ browser }) => {
        test.skip(!album.id, 'album setup failed');
        layout(album.id, 'empty');
        let r = await anon(browser, `/album/${album.slug}`);
        expect(r.status).toBe(200);
        expect(r.body).toContain('data-layout="album_blocks"');
        expect(r.body).toContain('data-album-empty');
        layout(album.id, 'text-only');
        r = await anon(browser, `/album/${album.slug}`);
        expect(r.body).toContain('LAYOUT-E2E-TEXT-ONLY');
        expect(r.body).not.toContain('data-album-empty');
        expect(imageIds(r.body)).toEqual([]);
    });

    test('LAY-08: back to default restores the original gallery markup', async ({ browser }) => {
        test.skip(!album.id || !baseline, 'album setup failed');
        layout(album.id, 'default');
        const r = await anon(browser, `/album/${album.slug}`);
        expect(r.status).toBe(200);
        expect(r.cache).not.toBe('hit');
        expect(r.body).not.toContain('album-layout');
        expect(galleryMarkup(r.body)).toBe(baseline);
        await page.goto(`${BASE}/admin/albums/${album.id}/edit`, { waitUntil: 'load' });
        await expect(page.locator('[data-visual-layout-notice]')).toHaveCount(0);
    });
});

test.describe.serial('Visual album layouts behind access gates', () => {
    let page;
    /** @type {{id: number, slug: string}[]} */
    const created = [];

    test.beforeAll(async ({ browser }) => {
        page = await browser.newPage();
        await requireServer(test, page);
        await requireAdmin(test, page);
    });

    test.afterAll(async () => {
        try {
            for (const a of created) {
                layout(a.id, 'clear');
                await deleteAlbum(page, a.id);
            }
        } finally {
            await page.close();
        }
    });

    async function albumWithLayout(opts) {
        const a = await createAlbum(page, `LAYG ${Date.now()}`, opts);
        if (!a.id || !a.slug) return null;
        created.push({ id: a.id, slug: a.slug });
        const ids = await uploadImages(page, a.id, 4, { labelPrefix: 'layg' });
        if (ids.length < 4) return null;
        await publishAlbum(page, a.id);
        layout(a.id, 'publish');
        return { id: a.id, slug: a.slug, ids };
    }

    test('LAY-09: a password-protected album hides its layout until unlocked', async ({ browser }) => {
        const a = await albumWithLayout({ password: 'layout-secret' });
        test.skip(!a, 'album setup failed');
        const ctx = await browser.newContext();
        try {
            const gate = await ctx.request.get(`${BASE}/album/${a.slug}`);
            const body = await gate.text();
            expect(body).toContain('album-password-form');
            expect(body).not.toContain('LAYOUT-E2E-TEXT');
            expect(imageIds(body)).toEqual([]);
            const csrf = (body.match(/name="csrf"[^>]*value="([^"]+)"/) || [])[1] || '';
            await ctx.request.post(`${BASE}/album/${a.slug}/unlock`, {
                form: { csrf, password: 'layout-secret' }, maxRedirects: 5, failOnStatusCode: false,
            });
            const open = await (await ctx.request.get(`${BASE}/album/${a.slug}`)).text();
            expect(open).toContain('data-layout="album_blocks"');
            expect(open).toContain('LAYOUT-E2E-TEXT');
        } finally {
            await ctx.close();
        }
    });

    test('LAY-10: an NSFW album shows its layout only after consent', async ({ browser }) => {
        const a = await albumWithLayout({ isNsfw: true });
        test.skip(!a, 'album setup failed');
        const ctx = await browser.newContext();
        try {
            const gate = await ctx.request.get(`${BASE}/album/${a.slug}`);
            const body = await gate.text();
            expect(body).toMatch(/nsfw-confirm|data-nsfw-gate|nsfw-warning/);
            expect(body).not.toContain('LAYOUT-E2E-TEXT');
            const csrf = (body.match(/name="csrf"[^>]*value="([^"]+)"/) || [])[1] || '';
            await ctx.request.post(`${BASE}/album/${a.slug}/nsfw-confirm`, {
                form: { csrf, nsfw_confirmed: 1 }, maxRedirects: 5, failOnStatusCode: false,
            });
            const open = await (await ctx.request.get(`${BASE}/album/${a.slug}`)).text();
            expect(open).toContain('data-layout="album_blocks"');
            expect(open).toContain('LAYOUT-E2E-TEXT');
        } finally {
            await ctx.close();
        }
    });
});

test('album layout endpoints validate saves and keep unpublished previews private', async ({ page, browser }) => {
    await requireServer(test, page);
    await requireAdmin(test, page);
    const { id, slug } = await createAlbum(page, 'Layout endpoint ' + Date.now());
    expect(id).toBeTruthy();
    const visitor = await browser.newContext();
    try {
        const edit = BASE + '/admin/albums/' + id + '/edit';
        await page.goto(edit);
        const form = await page.locator('#album-form').evaluate(element => Object.fromEntries(new FormData(element)));
        delete form.is_published;
        const endpoint = BASE + '/admin/albums/' + id + '/layout';
        const updated = await page.request.post(BASE + '/admin/albums/' + id, { form, maxRedirects: 0 });
        expect(updated.status()).toBe(302);
        const csrf = await adminCsrf(page, edit);
        const headers = { Accept: 'application/json', 'X-CSRF-Token': csrf };
        const [imageId] = await uploadImages(page, id, 1, { labelPrefix: 'layp' });
        const layout = {
            blocks: [
                { id: 'draft-copy', type: 'text', text: 'Private draft text' },
                { id: 'draft-photo', type: 'photo', images: [imageId] },
            ],
        };
        const data = { action: 'draft', revision: 0, layout };

        const noCsrf = await page.request.post(endpoint, { data });
        expect(noCsrf.status()).toBe(400);
        expect((await page.request.post(endpoint, { headers, data: { ...data, layout: null } })).status()).toBe(422);
        expect((await page.request.post(endpoint.replace('/' + id + '/', '/0/'), { headers, data })).status()).toBe(404);
        expect((await visitor.request.get(endpoint + '/preview', { maxRedirects: 0 })).status()).toBe(302);

        const saved = await page.request.post(endpoint, { headers, data });
        expect(saved.status()).toBe(200);
        const snapshot = await saved.json();
        expect(snapshot.revision).toBe(1);
        expect(snapshot.layout.blocks[0].text).toBe('Private draft text');
        expect((await page.request.post(endpoint, { headers, data })).status()).toBe(409);

        // No If-None-Match here: Apache answers `If-None-Match: *` with 304
        // for any existing resource, before PHP sees the request.
        const preview = await page.request.get(endpoint + '/preview');
        expect(preview.status()).toBe(200);
        expect(preview.headers()['cache-control']).toContain('no-store');
        expect(preview.headers()['content-security-policy']).toContain("frame-ancestors 'self'");
        const previewHtml = await preview.text();
        expect(previewHtml).toContain('Private draft text');
        // The unpublished album's photos load through authenticated variant
        // URLs, never the original file (heavy, possibly undecodable HEIC).
        expect(previewHtml).toContain('/admin/media/images/' + imageId + '/variants/');
        expect(previewHtml).not.toContain('/admin/media/images/' + imageId + '/original');
        // No cookie banner over the page being edited, nor the scripts it loads.
        expect(previewHtml).not.toContain('silktide-consent-manager');
        expect(previewHtml).toContain('CimaiseAnalyticsEnabled = false');
        const tracked = [];
        page.on('request', request => {
            if (request.url().includes('/api/analytics/track')) tracked.push(request.postData() || '');
        });
        await page.evaluate(url => {
            const frame = document.createElement('iframe');
            frame.id = 'layout-preview-test';
            frame.src = url;
            document.body.appendChild(frame);
        }, endpoint + '/preview');
        await expect(page.frameLocator('#layout-preview-test').getByText('Private draft text', { exact: true }))
            .toBeVisible();
        // The preview looks like the visitors' page and is never a visit.
        await expect(page.frameLocator('#layout-preview-test').locator('.cm-adminbar')).toHaveCount(0);
        await page.waitForTimeout(1000);
        expect(tracked.filter(body => body.includes('/layout/preview'))).toEqual([]);

        // "View as visitor" must not blank the editor preview.
        const guestOn = await page.request.post(BASE + '/admin/view-as-guest', { form: { csrf }, maxRedirects: 0 });
        expect(guestOn.status()).toBe(302);
        try {
            const guestPreview = await page.request.get(endpoint + '/preview');
            expect(guestPreview.status()).toBe(200);
            expect(await guestPreview.text()).toContain('Private draft text');
        } finally {
            await page.request.post(BASE + '/admin/exit-guest-view', { form: { csrf }, maxRedirects: 0 });
        }
        const unpublished = await visitor.request.get(BASE + '/album/' + slug + '?layout_preview=draft');
        expect(unpublished.status()).toBe(404);

        expect(await publishAlbum(page, id)).toBe(true);
        const publicPage = await visitor.request.get(BASE + '/album/' + slug + '?layout_preview=draft');
        expect(publicPage.status()).toBe(200);
        expect(await publicPage.text()).not.toContain('Private draft text');

        const published = await page.request.post(endpoint, {
            headers, data: { ...data, action: 'publish', revision: 1 },
        });
        expect(published.status()).toBe(200);
        const publishedPage = await visitor.request.get(BASE + '/album/' + slug);
        expect(publishedPage.status()).toBe(200);
        expect(await publishedPage.text()).toContain('Private draft text');
        const reset = await page.request.post(endpoint, {
            headers, data: { action: 'default', revision: 2 },
        });
        expect(reset.status()).toBe(200);
        const defaultPage = await visitor.request.get(BASE + '/album/' + slug);
        expect(defaultPage.status()).toBe(200);
        expect(await defaultPage.text()).not.toContain('Private draft text');
    } finally {
        await visitor.close();
        await deleteAlbum(page, id);
    }
});

test('the album editor previews, saves and reopens a draft before publication', async ({ page, browser }) => {
    await requireServer(test, page);
    await requireAdmin(test, page);
    const { id, slug } = await createAlbum(page, 'Visual layout editor ' + Date.now());
    expect(id).toBeTruthy();
    const visitor = await browser.newContext();
    try {
        const albumPath = BASE + '/admin/albums/' + id;
        await page.goto(albumPath + '/edit');
        const form = await page.locator('#album-form').evaluate(element => Object.fromEntries(new FormData(element)));
        delete form.is_published;
        expect((await page.request.post(albumPath, { form, maxRedirects: 0 })).status()).toBe(302);
        await page.reload();
        await page.locator('a[href$="/layout"]').click();

        await expect(page.locator('#album-layout-editor')).toBeVisible();
        const preview = page.frameLocator('#layout-preview');
        await expect(preview.locator('#layout-preview-templates')).toBeAttached();
        await page.locator('[data-add="text"]').click();
        await page.locator('[data-prop="text"]').fill('Visual editor draft');
        await expect(preview.locator('.album-layout-text')).toHaveText('Visual editor draft');

        const posting = page.waitForResponse(response =>
            response.url() === albumPath + '/layout' && response.request().method() === 'POST');
        await page.locator('[data-action="draft"]').click();
        expect((await posting).status()).toBe(200);
        await page.reload();
        await expect(preview.locator('.album-layout-text')).toHaveText('Visual editor draft');
        const publicPage = await visitor.request.get(BASE + '/album/' + slug);
        expect(publicPage.status()).toBe(404);

        expect(await publishAlbum(page, id)).toBe(true);
        await page.goto(albumPath + '/layout');
        const publishing = page.waitForResponse(response =>
            response.url() === albumPath + '/layout' && response.request().method() === 'POST');
        await page.locator('[data-action="publish"]').click();
        expect((await publishing).status()).toBe(200);
        const publishedPage = await visitor.request.get(BASE + '/album/' + slug);
        expect(publishedPage.status()).toBe(200);
        expect(await publishedPage.text()).toContain('Visual editor draft');
    } finally {
        await visitor.close();
        await deleteAlbum(page, id);
    }
});
